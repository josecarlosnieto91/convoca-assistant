<?php
/**
 * Indexer: generates the compressed JSON knowledge index.
 *
 * @package Convoca\Assistant
 */

namespace Convoca\Assistant;

// phpcs:disable Generic.Files.LineLength -- @phpstan-type debe declararse en una sola línea.
/**
 * Builds, caches, and maintains the searchable knowledge index from
 * active content sources. Supports automatic regeneration via cron,
 * content change triggers, debounced dirty flags, and WooCommerce.
 *
 * @phpstan-type IndexEntry array{id: int, type: string, title: string, content: string, excerpt: string, url: string, thumbnail: string, categories: string[], tags: string[], keywords: string[], weight: float, date: string, modified: string, price?: string, sku?: string}
 * @phpstan-type KnowledgeIndex array{version: string, generated: int, locale: string, total: int, hash: string, entries: IndexEntry[], synonyms: array<string, string[]>, stop_words: string[], config: array<string, mixed>}
 */
class Indexer {
// phpcs:enable Generic.Files.LineLength

	/**
	 * Cerrojo de reconstrucción del índice.
	 */
	private const MARCA_RECONSTRUCCION = 'convoca_assistant_index_rebuild_lock';

	/**
	 * Marcas de «sucio» leídas por cada regeneración en curso, de la más antigua a la más nueva.
	 *
	 * @var array<int, int>
	 */
	private static array $pila_dirty = array();

	/**
	 * Toma el cerrojo de escritura del índice.
	 *
	 * @param string $dir Directorio del índice.
	 * @return resource|null
	 */
	private static function tomar_cerrojo_escritura( string $dir ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$manejador = fopen( $dir . 'index.lock', 'c' );

		if ( false === $manejador ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_flock
		if ( ! flock( $manejador, LOCK_EX ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $manejador );

			return null;
		}

		return $manejador;
	}

	/**
	 * Suelta el cerrojo de escritura.
	 *
	 * @param resource $manejador Manejador devuelto por `tomar_cerrojo_escritura()`.
	 * @return void
	 */
	private static function soltar_cerrojo_escritura( $manejador ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_flock
		flock( $manejador, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $manejador );
	}

	/**
	 * Current index schema version. Bump to force full rebuild.
	 */
	private const INDEX_SCHEMA_VERSION = 1;

	/**
	 * Debounce window in seconds: multiple saves within this window
	 * trigger a single regeneration.
	 */
	private const DEBOUNCE_WINDOW = 30;

	/**
	 * Delay in seconds before the one-shot immediate regeneration runs.
	 * Gives the post save request time to finish before the rebuild.
	 */
	private const REGENERATE_DELAY = 5;

	/**
	 * Suelo entre reconstrucciones automáticas, en segundos.
	 *
	 * Sin esto, cualquier gancho que marque el índice sucio (`wp_insert_post` y compañía) encadenaba una
	 * reconstrucción completa detrás de otra: medido en la demo paseando por el panel, 14 en 30 minutos
	 * (issue #11). El cron de respaldo sigue siendo cada 5 minutos; esto sólo pone un tope al ritmo.
	 */
	private const MIN_SECONDS_BETWEEN_REBUILDS = 60;

	/**
	 * Initialize hooks and custom cron schedule.
	 *
	 * @return void
	 */
	public static function init(): void {
		// Register custom cron interval.
		add_filter( 'cron_schedules', array( __CLASS__, 'add_cron_interval' ) );

		// Scheduled regeneration (recurring backup cron, every 5 minutes).
		add_action( 'convoca_assistant_regenerate', array( __CLASS__, 'maybe_regenerate' ) );

		// Immediate regeneration after content changes (one-shot, deduped).
		add_action( 'convoca_assistant_regenerate_now', array( __CLASS__, 'maybe_regenerate' ) );

		// Ensure the recurring backup cron stays scheduled (self-healing).
		self::schedule_backup_cron();

		// Content change triggers (debounced).
		add_action( 'wp_insert_post', array( __CLASS__, 'mark_dirty' ), 10, 3 );
		add_action( 'delete_post', array( __CLASS__, 'mark_dirty' ) );
		add_action( 'trashed_post', array( __CLASS__, 'mark_dirty' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'mark_dirty' ) );

		// Metadata changes.
		add_action( 'updated_post_meta', array( __CLASS__, 'on_meta_change' ), 10, 4 );
		add_action( 'added_post_meta', array( __CLASS__, 'on_meta_change' ), 10, 4 );

		// Un cambio de dominio invalida las URLs absolutas guardadas en el índice (issue #26).
		add_action( 'update_option_home', array( __CLASS__, 'mark_dirty' ) );
		add_action( 'update_option_siteurl', array( __CLASS__, 'mark_dirty' ) );

		// Guardar los ajustes cambia las fuentes activas, los pesos por tipo, la longitud del
		// contenido y el umbral: el índice publicado tiene que reconstruirse (assistant#89). Las
		// tres pantallas (Ajustes, Conocimiento y Herramientas) comparten el mismo option, así que
		// un solo gancho las cubre todas; sinónimos y palabras vacías se enganchan en Synonyms.
		add_action( 'update_option_convoca_assistant_settings', array( __CLASS__, 'mark_dirty' ) );

		// Taxonomy changes.
		add_action( 'set_object_terms', array( __CLASS__, 'mark_dirty' ), 10, 1 );

		// Settings/synonyms changes (class_synonyms hooks into update_option).
	}

	/**
	 * Register the every_5_minutes cron schedule.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules Existing schedules.
	 * @return array<string, array{interval: int, display: string}>
	 */
	public static function add_cron_interval( array $schedules ): array {
		$schedules['every_5_minutes'] = array(
			'interval' => 300,
			'display'  => __( 'Cada 5 minutos', 'convoca-assistant' ),
		);
		return $schedules;
	}

	/* ── Regeneration ──────────────────────────── */

	/**
	 * Rebuild the index only if dirty.
	 *
	 * @return array<string, mixed>
	 */
	public static function maybe_regenerate(): array {
		if ( ! self::is_dirty() && self::index_exists() ) {
			return array(
				'success' => true,
				'skipped' => true,
				'message' => __( 'Index is up to date.', 'convoca-assistant' ),
			);
		}

		// Tope de ritmo (issue #11): reconstruir es caro y cualquier escritura de contenido vuelve a marcar
		// el índice sucio, así que sin este suelo se encadenaban reconstrucciones completas. El trabajo no se
		// pierde: la marca de sucio sigue puesta y entra en la siguiente pasada.
		$ultima = (int) get_transient( 'convoca_assistant_index_last_rebuild' );
		$suelo  = (int) apply_filters( 'convoca_assistant_min_seconds_between_rebuilds', self::MIN_SECONDS_BETWEEN_REBUILDS );

		if ( $ultima > 0 && ( time() - $ultima ) < $suelo ) {
			return array(
				'success' => true,
				'skipped' => true,
				'message' => sprintf(
					/* translators: 1: seconds left, 2: what marked the index dirty */
					__( 'Reconstrucción aplazada %1$d s (la última fue hace poco). Motivo del ensuciado: %2$s', 'convoca-assistant' ),
					$suelo - ( time() - $ultima ),
					(string) get_transient( 'convoca_assistant_index_dirty_reason' )
				),
			);
		}

		// La marca se escribe con `add_option()` y no con un transient: dos procesos (dos peticiones
		// simultáneas, el cron y el panel) leían el transient a la vez, los dos lo veían viejo y los
		// dos reconstruían. `add_option()` es un INSERT sobre clave única: solo uno gana
		// (assistant#40).
		if ( ! add_option( self::MARCA_RECONSTRUCCION, time(), '', false ) ) {
			$ultima = (int) get_option( self::MARCA_RECONSTRUCCION, 0 );

			if ( $ultima > 0 && ( time() - $ultima ) < $suelo ) {
				return array(
					'success' => true,
					'skipped' => true,
					'message' => __( 'Ya hay una reconstrucción en marcha o reciente.', 'convoca-assistant' ),
				);
			}

			update_option( self::MARCA_RECONSTRUCCION, time(), false );
		}

		try {
			$resultado = self::regenerate();
		} finally {
			delete_option( self::MARCA_RECONSTRUCCION );
		}

		Logger::info(
			sprintf( 'Índice reconstruido. Quién lo ensució: %s', (string) get_transient( 'convoca_assistant_index_dirty_reason' ) ),
			'convoca-assistant'
		);

		return $resultado;
	}

	/**
	 * Force-rebuild the full knowledge index.
	 *
	 * @return array{success: bool, count?: int, size?: int, error?: string}
	 */
	public static function regenerate(): array {
		// Estado propio de la clase, no `$GLOBALS` (assistant#48). El nivel de anidamiento se
		// detecta con la pila, que se cierra siempre en el `finally`. Antes se consultaba
		// `get_transient( MARCA_RECONSTRUCCION )` para decidir si la pila estaba sucia, pero el
		// cerrojo se guarda con `add_option()`/`get_option()`: el transient nunca existía, la
		// condición era siempre cierta y la llamada anidada volvía a reconstruir encima de la
		// primera (assistant#90).
		self::$pila_dirty[] = (int) get_transient( 'convoca_assistant_index_dirty' );
		$nivel              = count( self::$pila_dirty );

		if ( $nivel > 1 ) {
			// No se anida: dos reconstrucciones a la vez escriben el mismo `index.json` y la segunda gana.
			array_pop( self::$pila_dirty );

			Logger::warning(
				'Regeneración del índice ya en curso; se descarta la segunda (' . $nivel . ').',
				'Assistant/Indexer'
			);

			return array(
				'success' => false,
				'error'   => __( 'Ya hay una reconstrucción del índice en curso.', 'convoca-assistant' ),
			);
		}

		try {
			return self::reconstruir_indice();
		} finally {
			// Salga como salga (éxito, error temprano o excepción), el nivel se cierra: la pila no
			// queda desequilibrada y la siguiente reconstrucción no se confunde con una anidada.
			array_pop( self::$pila_dirty );
		}
	}

	/**
	 * Cuerpo de la reconstrucción, sin la guarda de anidamiento ni la pila (las lleva regenerate()).
	 *
	 * @return array{success: bool, count?: int, size?: int, error?: string}
	 */
	private static function reconstruir_indice(): array {
		/**
		 * Fires before the index is regenerated.
		 */
		do_action( 'convoca_assistant/before_index' );

		// Version migration: if stored schema is old, force full reset.
		$stored_schema = (int) get_option( 'convoca_assistant_index_schema', 0 );
		if ( $stored_schema < self::INDEX_SCHEMA_VERSION ) {
			self::clear_index_files();
			update_option( 'convoca_assistant_index_schema', self::INDEX_SCHEMA_VERSION );
		}

		try {
			$entries = self::collect_entries();
		} catch ( \Throwable $e ) {
			Logger::error( 'Index collection failed: ' . $e->getMessage(), 'convoca-assistant' );
			return array(
				'success' => false,
				'error'   => $e->getMessage(),
			);
		}

		$synonyms   = get_option( 'convoca_assistant_synonyms', array() );
		$stop_words = get_option( 'convoca_assistant_stop_words', Installer::default_stop_words() );
		$settings   = Settings::get_all();

		$index = array(
			'version'    => CONVOCA_ASSISTANT_VERSION,
			'schema'     => self::INDEX_SCHEMA_VERSION,
			'generated'  => time(),
			'locale'     => get_locale(),
			'site_name'  => get_bloginfo( 'name' ),
			'total'      => count( $entries ),
			'hash'       => '',
			'entries'    => $entries,
			'synonyms'   => $synonyms,
			'stop_words' => $stop_words,
			'config'     => array(
				'fuse_threshold' => (float) ( $settings['search_fuse_threshold'] ?? 0.4 ),
				'fuse_distance'  => (int) ( $settings['search_fuse_distance'] ?? 100 ),
				'weights'        => array(
					'title'      => 4,
					'keywords'   => 3,
					'categories' => 2,
					'content'    => 1,
					'tags'       => 1,
				),
			),
		);

		// Generate hash before writing (without hash in JSON so hash is stable).
		$json_no_hash = wp_json_encode( $index, JSON_UNESCAPED_UNICODE );
		if ( false === $json_no_hash ) {
			return array(
				'success' => false,
				'error'   => __( 'JSON encoding failed.', 'convoca-assistant' ),
			);
		}
		$hash          = md5( $json_no_hash );
		$index['hash'] = $hash;

		$json_final = wp_json_encode( $index, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $json_final ) {
			return array(
				'success' => false,
				'error'   => __( 'JSON encoding failed (final).', 'convoca-assistant' ),
			);
		}

		// Ensure directory exists.
		$dir = CONVOCA_ASSISTANT_INDEX_DIR;
		if ( ! is_dir( $dir ) ) {
			$created = wp_mkdir_p( $dir );
			if ( ! $created ) {
				return array(
					'success' => false,
					'error'   => __( 'Could not create index directory.', 'convoca-assistant' ),
				);
			}
		}

		// El índice y el grafo son contenido público: el widget los carga directamente desde
		// `uploads/`. Un `.htaccess` con `Deny from all` los bloqueaba en Apache (issue #25).
		// Se retira también en instalaciones que ya lo tengan de versiones anteriores.
		$htaccess = $dir . '.htaccess';
		if ( file_exists( $htaccess ) ) {
			wp_delete_file( $htaccess );
		}

		// Escritura atómica: se escribe a un temporal en el mismo directorio y se renombra.
		// Un lector público nunca ve un index.json a medias.
		//
		// El temporal lleva un sufijo aleatorio, no el pid: `uploads/` es un directorio que puede
		// leer cualquiera, y un nombre adivinable dejaba preparar un symlink antes de la escritura
		// (assistant#39). Las escrituras se serializan con un cerrojo sobre un fichero aparte.
		$cerrojo = self::tomar_cerrojo_escritura( $dir );

		if ( null === $cerrojo ) {
			return array(
				'success' => false,
				'error'   => __( 'Could not lock index.json for writing.', 'convoca-assistant' ),
			);
		}

		$tmp = $dir . 'index.json.tmp.' . wp_generate_password( 16, false );

		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$escritos = file_put_contents( $tmp, $json_final );
			$bytes    = false === $escritos ? 0 : (int) $escritos;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- mismo directorio, reemplazo atómico.
			$movido = false !== $escritos && rename( $tmp, $dir . 'index.json' );
		} finally {
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}

			self::soltar_cerrojo_escritura( $cerrojo );
		}

		if ( ! $movido ) {
			return array(
				'success' => false,
				'error'   => __( 'Could not write index.json.', 'convoca-assistant' ),
			);
		}

		// Clean up any leftover .gz files from previous versions.
		if ( file_exists( $dir . 'index.json.gz' ) ) {
			wp_delete_file( $dir . 'index.json.gz' );
		}

		update_option( 'convoca_assistant_index_hash', $hash );
		update_option( 'convoca_assistant_index_generated', time() );

		// Build and write knowledge graph.
		$graph_result = Graph_Builder::write();
		if ( $graph_result['success'] ) {
			Logger::info(
				sprintf( 'Graph built: %d nodes, %d edges.', $graph_result['nodes'], $graph_result['edges'] ),
				'convoca-assistant'
			);
		}

		// Si un guardado ensució el índice DURANTE la reconstrucción, su marca es más nueva
		// que la que leímos al empezar: no se borra, para que se reconstruya otra vez.
		$dirty_al_empezar = (int) ( self::$pila_dirty[0] ?? 0 );
		$dirty_ahora      = (int) get_transient( 'convoca_assistant_index_dirty' );
		if ( $dirty_ahora === $dirty_al_empezar ) {
			delete_transient( 'convoca_assistant_index_dirty' );
			delete_transient( 'convoca_assistant_index_debounce' );
		}

		/**
		 * Fires after the index has been regenerated.
		 *
		 * @param array $index The complete index data.
		 */
		do_action( 'convoca_assistant/after_index', $index );

		Logger::info(
			sprintf(
				'Index regenerated: %d entries, %s.',
				count( $entries ),
				$bytes > 0 ? size_format( $bytes ) : $bytes . ' bytes'
			),
			'convoca-assistant'
		);

		return array(
			'success' => true,
			'count'   => count( $entries ),
			'size'    => $bytes,
		);
	}

	/* ── Content Collection ────────────────────── */

	/**
	 * Collect all eligible entries from active sources via Provider_Registry.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function collect_entries(): array {
		$settings    = Settings::get_all();
		$max_content = (int) ( $settings['index_max_content'] ?? 5000 );

		/**
		 * Filter the collected entries before indexing.
		 *
		 * @param array $entries The collected entries.
		 */
		return apply_filters( 'convoca_assistant/index_data', Provider_Registry::collect_entries( $max_content ) );
	}

	/**
	 * Whether the index needs regeneration.
	 *
	 * @return bool
	 */
	public static function is_dirty(): bool {
		return false !== get_transient( 'convoca_assistant_index_dirty' );
	}

	/**
	 * Mark the index as dirty with debounce.
	 *
	 * Debounce: if marked dirty within the last DEBOUNCE_WINDOW
	 * seconds by a previous call, skip to avoid flooding.
	 *
	 * @param mixed $reason Primer argumento del gancho que llama (ID, objeto o nada). Sirve para dejar
	 *                      escrito quién ensució el índice y poder explicarlo cuando se mida el ritmo.
	 * @return void
	 */
	public static function mark_dirty( $reason = '' ): void {
		$last = get_transient( 'convoca_assistant_index_debounce' );
		if ( $last && ( time() - (int) $last ) < self::DEBOUNCE_WINDOW ) {
			return;
		}

		// Se guarda QUIÉN ensució el índice: la medida «N reconstrucciones en 30 minutos» (issue #11) no dice
		// por qué, y un guardado normal y un bucle de escritura se ven igual en el log. El gancho que llama
		// pasa su primer argumento (un ID, un objeto o nada) y `current_filter()` dice de dónde viene.
		$gancho = function_exists( 'current_filter' ) ? (string) current_filter() : 'sin gancho';
		$quien  = is_object( $reason ) && isset( $reason->ID ) ? ' #' . $reason->ID : ( is_scalar( $reason ) && '' !== (string) $reason ? ' #' . $reason : '' );
		set_transient( 'convoca_assistant_index_dirty_reason', $gancho . $quien, HOUR_IN_SECONDS );

		set_transient( 'convoca_assistant_index_dirty', time(), HOUR_IN_SECONDS );
		set_transient( 'convoca_assistant_index_debounce', time(), self::DEBOUNCE_WINDOW + 5 );

		// Rebuild immediately after the save finishes (deduped by wp_next_scheduled).
		self::schedule_regenerate_now();
	}

	/**
	 * Schedule a one-shot immediate regeneration, unless one is already pending.
	 *
	 * @return bool True when a new event was scheduled, false when one was pending.
	 */
	public static function schedule_regenerate_now(): bool {
		if ( wp_next_scheduled( 'convoca_assistant_regenerate_now' ) ) {
			return false;
		}

		wp_schedule_single_event( time() + self::REGENERATE_DELAY, 'convoca_assistant_regenerate_now' );
		return true;
	}

	/**
	 * Ensure the recurring every-5-minutes backup cron is scheduled.
	 *
	 * Self-healing: if the event was lost (e.g. stale cron option after an
	 * update), it is re-registered. The one-shot immediate regeneration is
	 * the primary path; this cron is the fallback.
	 *
	 * @return bool True when the event is scheduled, false on failure.
	 */
	public static function schedule_backup_cron(): bool {
		if ( wp_next_scheduled( 'convoca_assistant_regenerate' ) ) {
			return true;
		}

		return wp_schedule_event( time(), 'every_5_minutes', 'convoca_assistant_regenerate' );
	}

	/**
	 * React to metadata changes that affect the index.
	 *
	 * @param int    $meta_id    Meta ID.
	 * @param int    $post_id    Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Meta value.
	 * @return void
	 */
	public static function on_meta_change( int $meta_id, int $post_id, string $meta_key, $meta_value ): void {
		$relevant = array(
			'_convoca_assistant_keywords',
			'_convoca_assistant_weight',
			'_convoca_assistant_exclude',
		);

		if ( in_array( $meta_key, $relevant, true ) ) {
			self::mark_dirty();
		}
	}

	/* ── File management ────────────────────────── */

	/**
	 * Check if index exists and is valid.
	 *
	 * @return bool
	 */
	public static function index_exists(): bool {
		$file = CONVOCA_ASSISTANT_INDEX_DIR . 'index.json';
		return file_exists( $file ) && filesize( $file ) > 50;
	}

	/**
	 * Get the index file URL with cache-busting hash.
	 *
	 * @return string
	 */
	public static function get_index_url(): string {
		$upload = wp_upload_dir();
		$hash   = get_option( 'convoca_assistant_index_hash', '' );
		$url    = $upload['baseurl'] . '/convoca-assistant/index.json';

		if ( $hash ) {
			$url = add_query_arg( 'v', substr( $hash, 0, 8 ), $url );
		}

		/**
		 * Filter the index URL.
		 *
		 * @param string $url The index URL.
		 */
		return apply_filters( 'convoca_assistant/index_url', $url );
	}

	/**
	 * Get the graph file URL with the same cache-busting hash as the index.
	 *
	 * `graph.json` se sirve estático desde `uploads/`; sin la versión, tras reconstruir el índice
	 * el navegador o la CDN podían seguir usando el grafo anterior (assistant#92).
	 *
	 * @return string
	 */
	public static function get_graph_url(): string {
		$upload = wp_upload_dir();
		$hash   = get_option( 'convoca_assistant_index_hash', '' );
		$url    = $upload['baseurl'] . '/convoca-assistant/graph.json';

		if ( $hash ) {
			$url = add_query_arg( 'v', substr( $hash, 0, 8 ), $url );
		}

		return $url;
	}

	/**
	 * Get the index file path.
	 *
	 * @return string
	 */
	public static function get_index_path(): string {
		return CONVOCA_ASSISTANT_INDEX_DIR . 'index.json';
	}

	/**
	 * Get index file size with format.
	 *
	 * @return string Human-readable size or '—'.
	 */
	public static function get_index_size(): string {
		$file = self::get_index_path();
		if ( ! file_exists( $file ) ) {
			return '—';
		}
		$size = filesize( $file );
		return $size ? ( size_format( $size ) ? size_format( $size ) : $size . ' bytes' ) : '—';
	}

	/**
	 * Get index stats for the dashboard.
	 *
	 * @return array{exists: bool, total: int, size: string, generated: string, hash: string, dirty: bool}
	 */
	public static function get_stats(): array {
		$index_file = self::get_index_path();
		$entries    = 0;

		if ( file_exists( $index_file ) ) {
			$data = file_get_contents( $index_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( $data ) {
				$decoded = json_decode( $data, true );
				$entries = is_array( $decoded ) ? count( $decoded['entries'] ?? array() ) : 0;
			}
		}

		$generated = get_option( 'convoca_assistant_index_generated', 0 );

		return array(
			'exists'    => self::index_exists(),
			'total'     => $entries,
			'size'      => self::get_index_size(),
			'generated' => $generated ? sprintf(
				/* translators: %s: human-readable time diff */
				__( 'Hace %s', 'convoca-assistant' ),
				human_time_diff( $generated )
			) : __( 'Nunca', 'convoca-assistant' ),
			'hash'      => get_option( 'convoca_assistant_index_hash', '' ),
			'dirty'     => self::is_dirty(),
		);
	}

	/**
	 * Delete all index files from disk.
	 *
	 * @return void
	 */
	public static function clear_index_files(): void {
		$dir = CONVOCA_ASSISTANT_INDEX_DIR;

		if ( ! is_dir( $dir ) ) {
			return;
		}

		$files = glob( $dir . 'index.*' );

		if ( ! is_array( $files ) ) {
			return;
		}

		foreach ( $files as $fichero ) {
			// Cada borrado se comprueba (assistant#49). Con `array_map( 'unlink', … )` un fallo pasaba
			// desapercibido y el esquema se marcaba como migrado igualmente: quedaba un índice viejo
			// sirviendo resultados que ya no existían.
			//
			// Y no se borra fuera de `uploads/`: `glob` sobre un directorio mal resuelto podría traer
			// ficheros de otro sitio.
			if ( ! self::es_fichero_del_indice( $fichero, $dir ) ) {
				Logger::warning( 'Se descarta borrar un fichero fuera del directorio del índice: ' . $fichero, 'Assistant/Indexer' );
				continue;
			}

			wp_delete_file( $fichero );

			// `wp_delete_file()` no dice si pudo: se comprueba después.
			if ( file_exists( $fichero ) ) {
				Logger::warning( 'No se pudo borrar ' . $fichero . '; el índice puede quedar obsoleto.', 'Assistant/Indexer' );
			}
		}
	}

	/**
	 * ¿El fichero está dentro del directorio del índice y se llama como un índice?
	 *
	 * @param string $fichero Ruta completa.
	 * @param string $dir     Directorio del índice.
	 * @return bool
	 */
	private static function es_fichero_del_indice( string $fichero, string $dir ): bool {
		$real_fichero = realpath( $fichero );
		$real_dir     = realpath( $dir );

		if ( false === $real_fichero || false === $real_dir ) {
			return false;
		}

		// `str_starts_with` no está en PHP 7.4, que el plugin declara soportar.
		if ( 0 !== strpos( $real_fichero, rtrim( $real_dir, '/\\' ) . '/' ) ) {
			return false;
		}

		return 1 === preg_match( '/^index\.[A-Za-z0-9._-]+$/', basename( $real_fichero ) );
	}
}
