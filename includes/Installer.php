<?php
/**
 * Plugin activation/deactivation handler.
 *
 * @package Convoca\Assistant
 */

namespace Convoca\Assistant;

/**
 * Handles plugin lifecycle events.
 */
class Installer {

	/**
	 * Schema version of the log table.
	 *
	 * Bump when the log table schema changes so existing installs migrate
	 * through Installer::maybe_upgrade() instead of silently failing queries.
	 */
	public const DB_VERSION = '2026-10-31-1';

	/**
	 * Option storing the installed schema version.
	 */
	public const DB_VERSION_OPTION = 'convoca_assistant_db_version';

	/**
	 * Get default settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function default_settings(): array {
		return array(
			'widget_title'            => 'Asistente Virtual',
			'widget_greeting'         => __( '¡Hola! Soy el asistente virtual. ¿En qué puedo ayudarte?', 'convoca-assistant' ),
			'widget_primary_color'    => '#2563eb',
			'widget_position'         => 'bottom-right',
			'widget_enabled'          => true,
			'maintenance_mode'        => false,
			'maintenance_message'     => '',
			'log_retention_days'      => 90,
			'enable_analytics'        => true,
			'index_post_types'        => array( 'post', 'page', 'convoca_faq', 'convoca_kb' ),
			'index_max_content'       => 5000,
			'source_post'             => true,
			'source_page'             => true,
			'source_convoca_faq'      => true,
			'source_convoca_kb'       => true,
			'source_woocommerce'      => false,
			'weight_convoca_faq'      => 2.0,
			'weight_convoca_kb'       => 1.5,
			'weight_post'             => 1.0,
			'weight_page'             => 1.0,
			'weight_product'          => 1.0,
			'priority_types'          => array( 'convoca_faq', 'convoca_kb' ),
			'priority_boost'          => 1.35,
			// Umbral de respuesta directa (fuente prioritaria con score >= umbral).
			'direct_threshold'        => 0.40,
			// Pesos del ranking del buscador (composite score, server y mirror cliente).
			'weights_fuzzy'           => 0.45,
			'weights_graph'           => 0.10,
			'weights_exact'           => 0.15,
			'weights_exact_title'     => 0.15,
			'answer_max_length'       => 600,
			'answer_use_excerpt'      => true,
			'search_mode'             => 'client',
			'search_fallback'         => true,
			'search_max_results'      => 10,
			'search_threshold'        => 0.10,
			'search_fuse_threshold'   => 0.4,
			'search_fuse_distance'    => 100,
			// Motor del buscador de servidor: 'composite' (el de siempre) o 'fusion' (Fase 1).
			'search_engine'           => 'composite',
			// BM25 y RRF (motor 'fusion'). k1 y b son los valores estándar.
			'search_bm25_k1'          => 1.2,
			'search_bm25_b'           => 0.75,
			'search_rrf_k'            => 60,
			// Reranking heurístico del top-N (Fase 2). Apagado por defecto.
			'search_rerank'           => false,
			'search_rerank_weight'    => 0.5,
			'search_rerank_depth'     => 20,
			'session_window_minutes'  => 10,
			'index_auto_regenerate'   => true,
			'index_compress'          => false,
			'log_enabled'             => true,
			'log_anonymous'           => true,
			'debug_mode'              => false,
			'widget_auto_open'        => 'never',
			'widget_auto_open_scroll' => 50,
			// Contacto fallback sin match (decisión 2026-09-09): widget «¿Hablamos?».
			'contact_email'           => '',
			'contact_phone'           => '',
			'contact_whatsapp'        => '',
		);
	}

	/**
	 * Get default stop words.
	 *
	 * @return array<int, string>
	 */
	public static function default_stop_words(): array {
		return array(
			'a',
			'al',
			'algo',
			'alas',
			'ambos',
			'ante',
			'aquel',
			'aquellos',
			'aqui',
			'asi',
			'aunque',
			'bajo',
			'bastante',
			'bien',
			'cada',
			'casi',
			'como',
			'con',
			'cual',
			'cualquier',
			'cuando',
			'de',
			'del',
			'demas',
			'desde',
			'donde',
			'dos',
			'durante',
			'e',
			'el',
			'ella',
			'ellas',
			'ellos',
			'en',
			'entre',
			'era',
			'eran',
			'es',
			'esa',
			'esas',
			'ese',
			'eso',
			'esos',
			'esta',
			'estaba',
			'estan',
			'estas',
			'este',
			'esto',
			'etc',
			'fue',
			'gracias',
			'ha',
			'hace',
			'hacen',
			'han',
			'has',
			'hasta',
			'hay',
			'la',
			'las',
			'le',
			'les',
			'lo',
			'los',
			'mas',
			'me',
			'menos',
			'mi',
			'mis',
			'mucha',
			'muchas',
			'mucho',
			'muchos',
			'muy',
			'nada',
			'ni',
			'ningun',
			'no',
			'nos',
			'nosotras',
			'nosotros',
			'nuestra',
			'nuestro',
			'o',
			'os',
			'otra',
			'otro',
			'para',
			'pero',
			'poco',
			'podemos',
			'por',
			'porque',
			'que',
			'quien',
			's',
			'se',
			'segun',
			'ser',
			'si',
			'sido',
			'sin',
			'sobre',
			'solo',
			'son',
			'su',
			'sus',
			'tambien',
			'tampoco',
			'tan',
			'tanto',
			'te',
			'tenemos',
			'tengo',
			'ti',
			'tiene',
			'tienen',
			'todo',
			'todos',
			'tu',
			'tus',
			'un',
			'una',
			'uno',
			'unos',
			'usted',
			'va',
			'van',
			'vosotras',
			'vosotros',
			'vuestra',
			'vuestro',
			'y',
			'ya',
			'yo',
		);
	}

	/**
	 * Run on plugin activation.
	 */
	public static function activate(): void {
		self::db_init();
		self::maybe_upgrade();

		// En la petición de activación `init` ya se disparó: los CPT que Knowledge_Base engancha
		// allí no existen todavía. Si se vacían las reglas antes de registrarlos, la opción
		// `rewrite_rules` se guarda sin `/faq/` ni `/knowledge-base/` y ambas URLs dan 404 hasta
		// guardar Enlaces permanentes (assistant#88); y el índice salía sin las 6 FAQs del paquete
		// de arranque (assistant#87). Se registran primero, como en el ejemplo de la documentación
		// de register_post_type() para vaciar reglas en la activación.
		self::registrar_tipos_de_contenido();
		flush_rewrite_rules();

		// El paquete de arranque: sin él, el asistente nace vacío y las preguntas de siempre (la cuota,
		// dónde está el centro) se quedan sin respuesta hasta que alguien se siente a escribir (assistant#12).
		self::instalar_paquete_de_arranque();

		// Regenerate index on activation so the assistant has content immediately.
		if ( class_exists( 'Convoca\\Assistant\\Indexer' ) ) {
			$indice = null;

			try {
				$indice = Indexer::regenerate();
			} catch ( \Throwable $e ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'Convoca Assistant: index regeneration failed: ' . $e->getMessage() );

				$indice = array(
					'success' => false,
					'error'   => $e->getMessage(),
				);
			}

			// Y se avisa al administrador (assistant#54). Un índice que no se construye deja el buscador
			// mudo, y en el registro de PHP nadie lo mira: se activa el plugin, no funciona, y el
			// formulario de activación ya se ha cerrado.
			if ( empty( $indice['success'] ) ) {
				set_transient(
					'convoca_assistant_aviso_activacion',
					(string) ( $indice['error'] ?? __( 'motivo desconocido', 'convoca-assistant' ) ),
					HOUR_IN_SECONDS
				);
			}
		}
	}

	/**
	 * Instala el paquete de arranque, sin dejar que un fallo aborte la activación.
	 */
	private static function instalar_paquete_de_arranque(): void {
		if ( ! class_exists( 'Convoca\\Assistant\\Starter_Pack' ) ) {
			return;
		}

		try {
			Starter_Pack::instalar();
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Convoca Assistant: no se pudo instalar el paquete de arranque: ' . $e->getMessage() );
		}
	}

	/**
	 * Registra los tipos de contenido y taxonomías del asistente si aún no están.
	 *
	 * En la activación no se ha ejecutado `init`, así que los CPT de `Knowledge_Base` no existen:
	 * sin ellos `Provider_Registry` deja fuera FAQ y KB y el grafo no ve sus taxonomías (assistant#87).
	 */
	private static function registrar_tipos_de_contenido(): void {
		if ( ! class_exists( __NAMESPACE__ . '\\Knowledge_Base' ) ) {
			return;
		}

		if ( ! post_type_exists( 'convoca_faq' ) ) {
			Knowledge_Base::register_faq_cpt();
		}

		if ( ! post_type_exists( 'convoca_kb' ) ) {
			Knowledge_Base::register_kb_cpt();
		}

		if ( ! taxonomy_exists( 'convoca_faq_cat' ) || ! taxonomy_exists( 'convoca_kb_cat' ) ) {
			Knowledge_Base::register_taxonomies();
		}
	}

	/**
	 * Run on plugin deactivation.
	 */
	public static function deactivate(): void {
		flush_rewrite_rules();
	}

	/**
	 * Initialize database tables if needed.
	 */
	private static function db_init(): void {
		// Log table — dbDelta creates it or adds any missing columns.
		self::create_log_table( self::log_table() );

		// Settings defaults.
		if ( ! get_option( 'convoca_assistant_settings' ) ) {
			add_option(
				'convoca_assistant_settings',
				array(
					'widget_title'         => 'Asistente Virtual',
					'widget_greeting'      => __( '¡Hola! Soy el asistente virtual. ¿En qué puedo ayudarte?', 'convoca-assistant' ),
					'widget_primary_color' => '#2563eb',
					'widget_position'      => 'bottom-right',
				)
			);
		}

		// Synonyms defaults.
		if ( ! get_option( 'convoca_assistant_synonyms' ) ) {
			add_option( 'convoca_assistant_synonyms', array() );
		}
	}

	/**
	 * Get the log table name.
	 */
	public static function log_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'convoca_assistant_log';
	}

	/**
	 * Create or upgrade the log table.
	 *
	 * Using dbDelta() adds missing columns to existing installs, so this both
	 * creates fresh tables and migrates legacy ones (see db_version below).
	 *
	 * @param string $table Table name.
	 */
	private static function create_log_table( string $table ): void {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();

		// Canonical schema — must match the columns written/read by Statistics.
		// dbDelta formatting: one column per line, PRIMARY KEY as its own
		// definition followed by two spaces, lowercase types.
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			session_id varchar(64) NOT NULL DEFAULT '',
			query text NOT NULL,
			response_id bigint(20) unsigned NOT NULL DEFAULT 0,
			response_found tinyint(1) NOT NULL DEFAULT 0,
			score float NOT NULL DEFAULT 0,
			clicked tinyint(1) NOT NULL DEFAULT 0,
			query_time_ms int(11) NOT NULL DEFAULT 0,
			page_url varchar(255) NOT NULL DEFAULT '',
			user_agent_hash varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY session_id (session_id),
			KEY response_found (response_found),
			KEY created_at (created_at)
		) {$charset};";

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( $sql );
	}

	/**
	 * Ensure the log table schema is up to date.
	 *
	 * Runs on activation and on admin_init so already-active installs pick up
	 * schema changes without reactivation.
	 */
	public static function maybe_upgrade(): void {
		if ( get_option( self::DB_VERSION_OPTION ) === self::DB_VERSION ) {
			return;
		}

		self::create_log_table( self::log_table() );
		self::migrar_umbral();
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Sube el umbral por defecto de 0.10 a 0.35.
	 *
	 * Con 0.10 cualquier coincidencia floja contaba como respuesta: el panel de «sin respuesta» se
	 * vaciaba y el widget contestaba vaguedades (assistant#24). Se sube **solo** si sigue en el
	 * valor viejo: un umbral elegido a mano se respeta.
	 *
	 * @return void
	 */
	public static function migrar_umbral(): void {
		$ajustes = get_option( 'convoca_assistant_settings', array() );

		if ( ! is_array( $ajustes ) || ! isset( $ajustes['search_threshold'] ) ) {
			return;
		}

		if ( 0.1 !== (float) $ajustes['search_threshold'] ) {
			return;
		}

		$ajustes['search_threshold'] = 0.35;
		update_option( 'convoca_assistant_settings', $ajustes );
	}
}
