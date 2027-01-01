<?php
/**
 * Statistics: logs interactions and provides analytics.
 *
 * @package Convoca\Assistant
 */

namespace Convoca\Assistant;

/**
 * Handles logging of chat interactions, query analytics,
 * and reporting of unanswered questions.
 */
class Statistics {

	/**
	 * Table name (with prefix).
	 *
	 * @var string
	 */
	private static string $table = '';

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'convoca_assistant_log_cleanup', array( __CLASS__, 'cleanup' ) );
		// La retención configurable no se aplicaba nunca: el hook estaba enganchado pero
		// nadie programaba el evento (H-003). Se autorrepara como el cron del índice.
		self::schedule_cleanup_cron();
	}

	/**
	 * Programa la limpieza diaria de logs si no está ya programada.
	 *
	 * @return bool True si quedó programada (o ya lo estaba).
	 */
	public static function schedule_cleanup_cron(): bool {
		if ( wp_next_scheduled( 'convoca_assistant_log_cleanup' ) ) {
			return true;
		}

		return wp_schedule_event( time(), 'daily', 'convoca_assistant_log_cleanup' );
	}

	/**
	 * Get the full table name.
	 *
	 * @return string
	 */
	private static function table(): string {
		if ( empty( self::$table ) ) {
			global $wpdb;
			self::$table = $wpdb->prefix . 'convoca_assistant_log';
		}
		return self::$table;
	}

	/**
	 * Log a chat interaction.
	 *
	 * @param string      $query          The user's query.
	 * @param int|null    $response_id    Post ID of the response.
	 * @param bool        $response_found Whether a response was found.
	 * @param float       $score          Search score.
	 * @param bool        $clicked        Whether the user clicked the source link.
	 * @param int|null    $time_ms        Query time in milliseconds.
	 * @param string      $user_agent     User-Agent header.
	 * @param string|null $page_url       URL where the query was made.
	 * @return void
	 */
	public static function log(
		string $query,
		?int $response_id,
		bool $response_found,
		float $score,
		bool $clicked,
		?int $time_ms,
		string $user_agent = '',
		?string $page_url = ''
	): void {
		$settings = Settings::get_all();

		if ( empty( $settings['log_enabled'] ) ) {
			return;
		}

		global $wpdb;

		// La columna se llama `user_agent_hash` y ahora lo cumple siempre (assistant#66). Antes, con el
		// registro «no anónimo», guardaba el User-Agent **tal cual**: una cadena que puede traer datos
		// personales y sin tope de longitud. Y un SHA-256 pelado se revierte con un diccionario de
		// navegadores; las sales del sitio lo evitan.
		$ua_hash = '';

		if ( ! empty( $user_agent ) ) {
			$ua_hash = wp_hash( substr( $user_agent, 0, 512 ) );
		}

		// El User-Agent se guarda siempre como hash con sal del sitio; la IP no se guarda nunca.
		// `log_anonymous` se conserva en los ajustes como siempre activado (H-003).
		unset( $settings );

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			self::table(),
			array(
				'session_id'      => self::get_session_id(),
				'query'           => $query,
				// La columna es NOT NULL: un `null` aquí hace fallar el INSERT y la consulta sin
				// respuesta se perdía en silencio (convoca-assistant#24).
				'response_id'     => (int) $response_id,
				'response_found'  => $response_found ? 1 : 0,
				'score'           => $score,
				'clicked'         => $clicked ? 1 : 0,
				'query_time_ms'   => null === $time_ms ? 0 : $time_ms,
				'page_url'        => self::url_sin_query( $page_url ),
				'user_agent_hash' => $ua_hash,
				// Explicit UTC: analytics/cleanup filter with gmdate(), so never rely on
				// the DB server default (which follows the server timezone, not UTC).
				'created_at'      => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s', '%d', '%d', '%f', '%d', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * Deja la URL sin query string ni fragmento.
	 *
	 * La query string de la página que hace la consulta puede llevar correo, teléfono
	 * o cualquier dato personal; para la analítica solo hace falta la ruta (H-003).
	 *
	 * @param string|null $url URL recibida.
	 * @return string URL limpia.
	 */
	private static function url_sin_query( ?string $url ): string {
		$url = trim( (string) $url );

		if ( '' === $url ) {
			return '';
		}

		$limpia = preg_replace( '/[?#].*$/', '', $url );

		return esc_url_raw( is_string( $limpia ) ? $limpia : $url );
	}

	/**
	 * Get analytics data.
	 *
	 * @param int $days Number of days to look back.
	 * @return array<string, mixed>
	 */
	public static function get_stats( int $days = 30 ): array {
		global $wpdb;
		$table = self::table();
		$since = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE created_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$since
			)
		);

		$found = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE created_at >= %s AND response_found = 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$since
			)
		);

		$avg_score = (float) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT AVG(score) FROM {$table} WHERE created_at >= %s AND response_found = 1",
				$since
			)
		);

		$avg_time = (float) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT AVG(query_time_ms) FROM {$table} WHERE created_at >= %s AND query_time_ms IS NOT NULL",
				$since
			)
		);

		$top_queries = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT query, COUNT(*) as count, AVG(score) as avg_score
			FROM {$table} WHERE created_at >= %s
			GROUP BY query ORDER BY count DESC LIMIT 10", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$since
			),
			ARRAY_A
		);

		// Los saludos no son consultas de contenido: no ensucian «Top consultas» (assistant#112).
		$top_queries = array_values(
			array_filter(
				is_array( $top_queries ) ? $top_queries : array(),
				static function ( $fila ) {
					return ! self::es_saludo( (string) ( $fila['query'] ?? '' ) );
				}
			)
		);

		$daily = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(created_at) as day, COUNT(*) as count
			FROM {$table} WHERE created_at >= %s
			GROUP BY day ORDER BY day ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$since
			),
			ARRAY_A
		);

		// «Sin respuesta» es una sola cosa en el panel, el aviso y la pantalla (assistant#112):
		// consultas distintas que se quedaron sin respuesta y que hoy siguen sin contestarse.
		// Antes el panel hacía `total - found` (histórico) y los otros dos usaban esta lista.
		$sin_respuesta = count( self::get_unanswered( 200, $days * DAY_IN_SECONDS ) );

		return array(
			'total'           => $total,
			'found'           => $found,
			'not_found'       => $sin_respuesta,
			'resolution_rate' => $total > 0 ? round( ( $found / $total ) * 100, 1 ) : 0,
			'avg_score'       => round( $avg_score, 4 ),
			'avg_time_ms'     => round( $avg_time, 2 ),
			'top_queries'     => $top_queries,
			'daily'           => $daily,
		);
	}

	/**
	 * ¿La consulta es un saludo de cortesía?
	 *
	 * Los saludos se contestan sin buscar y no son una pregunta de contenido: no cuentan como
	 * «sin respuesta» ni entran en «Top consultas» (assistant#112). Misma lista que el widget.
	 *
	 * @param string $query Consulta.
	 * @return bool
	 */
	public static function es_saludo( string $query ): bool {
		$normalizada = mb_strtolower( trim( $query ) );
		$normalizada = trim( (string) preg_replace( '/[¿?!¡,.;:]+/u', '', $normalizada ) );
		$normalizada = trim( (string) preg_replace( '/\s+/u', ' ', $normalizada ) );

		if ( '' === $normalizada ) {
			return false;
		}

		$saludos = array(
			'hola',
			'buenos días',
			'buenos dias',
			'buenas tardes',
			'buenas noches',
			'hey',
			'hello',
			'hi',
			'saludos',
			'qué tal',
			'que tal',
			'buenass',
		);

		foreach ( $saludos as $saludo ) {
			if ( $normalizada === $saludo || str_starts_with( $normalizada, $saludo . ' ' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get the most recent logged interactions (for the Analytics table).
	 *
	 * @param int $limit Max rows.
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_recent( int $limit = 20 ): array {
		global $wpdb;
		$table = self::table();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, query, response_id, response_found, score, clicked, query_time_ms, created_at
				FROM {$table}
				ORDER BY created_at DESC, id DESC
				LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$limit
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		foreach ( $rows as &$row ) {
			$response_id    = (int) $row['response_id'];
			$row['source']  = $response_id > 0 ? (string) get_the_title( $response_id ) : '';
			$row['score']   = (float) $row['score'];
			$row['time_ms'] = (int) $row['query_time_ms'];
		}
		unset( $row );

		return $rows;
	}

	/**
	 * Cuántas consultas distintas se quedaron sin respuesta en los últimos 7 días.
	 *
	 * Es lo que enseña el aviso del panel: un número que se puede arreglar, con enlace a la pantalla donde
	 * se arregla (assistant#12).
	 */
	public static function unanswered_this_week(): int {
		$cache = get_transient( 'convoca_assistant_unanswered_week' );
		if ( false !== $cache ) {
			return (int) $cache;
		}

		$total = count( self::get_unanswered( 200, WEEK_IN_SECONDS ) );
		set_transient( 'convoca_assistant_unanswered_week', $total, 300 );
		return $total;
	}

	/**
	 * ¿Esta consulta encuentra algo HOY?
	 *
	 * El registro es un registro: guarda lo que pasó, y lo que pasó sigue ahí aunque después se arregle. Sin
	 * esta comprobación, la pantalla «Sin respuesta» mostraba como pendientes consultas que ya se contestan
	 * —y el aviso del panel daba un número que no era un problema—, que es justo lo que pasaba con las cinco
	 * del informe (assistant#12): todas tienen respuesta desde que está el paquete de arranque.
	 *
	 * @param string $query Consulta tal como la escribió la persona.
	 */
	private static function tiene_respuesta( string $query ): bool {
		if ( '' === trim( $query ) || ! class_exists( __NAMESPACE__ . '\\Searcher' ) ) {
			return false;
		}

		// Con el umbral del sitio, el mismo que el widget: sin él, cualquier coincidencia floja valía como
		// respuesta y la pantalla daba por resuelto lo que nadie había contestado (convoca-assistant#13).
		$resultado = Searcher::search( $query, 10, Searcher::umbral_configurado() );
		$lista     = $resultado['results'] ?? $resultado;

		return count( $lista ) > 0;
	}

	/**
	 * Consultas que se quedaron sin respuesta, agrupadas.
	 *
	 * @param int $limit     Cuántas devolver.
	 * @param int $segundos  Ventana de tiempo en segundos (0 = todo el registro).
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_unanswered( int $limit = 50, int $segundos = 0 ): array {
		global $wpdb;
		$table = self::table();

		$desde = '';
		if ( $segundos > 0 ) {
			$desde = $wpdb->prepare( 'AND created_at >= %s', gmdate( 'Y-m-d H:i:s', time() - $segundos ) );
		}

		// El LIMIT se aplica ANTES de descartar las consultas que ya tienen respuesta, así que se pide
		// un margen y se recorta después: antes se devolvían menos filas de las pedidas
		// (assistant#60). El índice NO se relee por fila: `Searcher` lo cachea por petición (#59).
		$margen = min( 500, max( $limit * 4, $limit ) );

		$filas = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT query, COUNT(*) as count, MAX(created_at) as last_seen
				FROM {$table}"
					. " WHERE response_found = 0 {$desde} " // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					. 'GROUP BY query
				ORDER BY count DESC
				LIMIT %d',
				$margen
			),
			ARRAY_A
		);

		// Y de lo registrado, solo lo que SIGUE sin respuesta: lo que ya se contesta no es un pendiente.
		$pendientes = array_values(
			array_filter(
				(array) $filas,
				static function ( $fila ) {
					$consulta = (string) ( $fila['query'] ?? '' );

					return ! self::es_saludo( $consulta ) && ! self::tiene_respuesta( $consulta );
				}
			)
		);

		return array_slice( $pendientes, 0, max( 0, $limit ) );
	}

	/**
	 * Delete old log entries based on retention setting.
	 *
	 * @return void
	 */
	public static function cleanup(): void {
		$settings  = Settings::get_all();
		$retention = (int) ( $settings['log_retention_days'] ?? 90 );

		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $retention * DAY_IN_SECONDS ) );

		$table = self::table();
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE created_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$cutoff
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Identificador anónimo de la consulta, sin sesión PHP.
	 *
	 * @return string
	 */
	private static function get_session_id(): string {
		// Sin `session_start()`: una consulta pública no abre sesión PHP. El identificador
		// anónimo se deriva de la petición y del día; sirve para agrupar una conversación,
		// no para identificar a nadie.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- solo se usa para hash.
		$ip = (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- solo se usa para hash.
		$ua = (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' );

		// Con sal del sitio (assistant#66): un SHA-256 de una IPv4 se revierte probando los 4.300
		// millones de direcciones, y con ellas el User-Agent, en una tarde. `wp_hash()` usa
		// `AUTH_SALT`, que no está en la base de datos.
		return substr( wp_hash( $ip . '|' . substr( $ua, 0, 512 ) . '|' . gmdate( 'Y-m-d' ) ), 0, 32 );
	}
}
