<?php
/**
 * REST Controller: public and admin REST API endpoints.
 *
 * @package Convoca\Assistant
 */

namespace Convoca\Assistant;

/**
 * Registers and handles all REST API endpoints for Convoca Assistant.
 * Includes rate limiting, input validation, and CORS support.
 */
class REST_Controller {

	private const API_NAMESPACE = 'convoca/v1';

	/** Rate limit: max requests per window per IP. */
	private const RATE_LIMIT_MAX    = 60;
	private const RATE_LIMIT_WINDOW = 60; // seconds.

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Register all REST routes.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		// Public: get knowledge index (CORS-friendly).
		register_rest_route(
			self::API_NAMESPACE,
			'/assistant/index',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_index' ),
				'permission_callback' => '__return_true',
			)
		);

		// Public: server-side search (rate-limited).
		register_rest_route(
			self::API_NAMESPACE,
			'/assistant/search',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'search' ),
				'permission_callback' => array( __CLASS__, 'check_rate_limit' ),
				'args'                => self::search_args(),
			)
		);

		// Public: log interaction (rate-limited).
		register_rest_route(
			self::API_NAMESPACE,
			'/assistant/log',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'log_interaction' ),
				'permission_callback' => array( __CLASS__, 'check_rate_limit' ),
				'args'                => self::log_args(),
			)
		);

		// Admin: get statistics.
		register_rest_route(
			self::API_NAMESPACE,
			'/assistant/stats',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_stats' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);

		// Admin: get unanswered queries.
		register_rest_route(
			self::API_NAMESPACE,
			'/assistant/unanswered',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_unanswered' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);

		// Admin: get recent interactions.
		register_rest_route(
			self::API_NAMESPACE,
			'/assistant/recent',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_recent' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);

		// Admin: rebuild index.
		register_rest_route(
			self::API_NAMESPACE,
			'/assistant/rebuild-index',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rebuild_index' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);

		// Admin: clear logs.
		register_rest_route(
			self::API_NAMESPACE,
			'/assistant/clear-logs',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'clear_logs' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
				'args'                => array(
					'confirm' => array(
						'type'        => 'boolean',
						'required'    => true,
						'description' => __( 'Confirmación explícita del borrado.', 'convoca-assistant' ),
					),
				),
			)
		);
	}

	/* ── Rate limiting ─────────────────────────── */

	/**
	 * Check rate limit for public endpoints.
	 *
	 * @return bool|\WP_Error
	 */
	public static function check_rate_limit() {
		// Una sola vara para el ecosistema (issue convoca-core#16): esto contaba con un `transient` en
		// lectura-modificacion-escritura, que NO es atomico — dos peticiones simultaneas leen el mismo valor y
		// las dos escriben el mismo incremento, asi que el limite real es mas alto que el anunciado. Core ya
		// resolvio eso con un contador atomico en base (INSERT ... ON DUPLICATE KEY UPDATE), asi que se usa el
		// suyo. Se conservan los umbrales de este plugin (RATE_LIMIT_MAX/WINDOW) y se le pasa una accion
		// propia para que su contador no se mezcle con el de otros subsistemas.
		if ( class_exists( '\\Convoca\\Core\\Utils' ) ) {
			if ( ! \Convoca\Core\Utils::check_rate_limit( 'assistant_rest', self::RATE_LIMIT_MAX, self::RATE_LIMIT_WINDOW ) ) {
				return new \WP_Error(
					'rate_limit_exceeded',
					__( 'Demasiadas solicitudes. Inténtalo de nuevo en un minuto.', 'convoca-assistant' ),
					array( 'status' => 429 )
				);
			}
			return true;
		}

		// Respaldo si core no esta activo: el plugin debe seguir funcionando solo, aunque con el contador
		// no atomico. Es el comportamiento anterior, tal cual.
		$ip     = self::get_client_ip();
		$key    = 'convoca_ratelimit_' . md5( $ip );
		$window = get_transient( $key );

		if ( false !== $window && (int) $window >= self::RATE_LIMIT_MAX ) {
			return new \WP_Error(
				'rate_limit_exceeded',
				__( 'Demasiadas solicitudes. Inténtalo de nuevo en un minuto.', 'convoca-assistant' ),
				array( 'status' => 429 )
			);
		}

		// El TTL se conserva al incrementar: renovarlo en cada acierto convertía el límite en una
		// ventana deslizante que no cerraba nunca mientras llegaran peticiones (assistant#62).
		if ( false === $window ) {
			set_transient( $key, 1, self::RATE_LIMIT_WINDOW );
		} else {
			$expira = (int) get_option( '_transient_timeout_' . $key, 0 );
			$quedan = $expira > 0 ? max( 1, $expira - time() ) : self::RATE_LIMIT_WINDOW;

			set_transient( $key, (int) $window + 1, $quedan );
		}

		return true;
	}

	/**
	 * Get client IP address safely.
	 *
	 * @return string
	 */
	private static function get_client_ip(): string {
		$remota = self::ip_valida( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) ) );

		// Cloudflare pone `CF-Connecting-IP` y no deja que el cliente la escriba... siempre que la
		// petición venga de Cloudflare. Sin la comprobación, cualquiera podría inventarse la
		// cabecera y rotar IPs a voluntad (assistant#62).
		if ( null !== $remota && self::viene_de_cloudflare( $remota ) ) {
			$cf = self::ip_valida( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '' ) ) );

			if ( null !== $cf ) {
				return $cf;
			}
		}

		// Con un proxy propio declarado, el salto que importa es el ÚLTIMO que añadió el proxy:
		// el primero lo escribe el cliente y se lo puede inventar (assistant#62).
		$proxy_de_confianza = defined( 'CONVOCA_ASSISTANT_TRUSTED_PROXY' ) && CONVOCA_ASSISTANT_TRUSTED_PROXY;

		if ( $proxy_de_confianza && ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$saltos = array_reverse( explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) ) );

			foreach ( $saltos as $salto ) {
				$ip = self::ip_valida( $salto );

				if ( null !== $ip && ! self::es_ip_privada( $ip ) ) {
					return $ip;
				}
			}
		}

		return $remota ?? '127.0.0.1';
	}

	/**
	 * Devuelve la IP normalizada, o null si no es válida.
	 *
	 * @param string $valor Valor recibido.
	 * @return string|null
	 */
	private static function ip_valida( string $valor ): ?string {
		$ip = trim( sanitize_text_field( $valor ) );

		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : null;
	}

	/**
	 * ¿La IP es privada o de bucle local?
	 *
	 * @param string $ip IP.
	 * @return bool
	 */
	private static function es_ip_privada( string $ip ): bool {
		return false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * ¿La IP pertenece a un rango de Cloudflare?
	 *
	 * Lista publicada por Cloudflare y estable: sin ella habría que fiarse de `CF-Connecting-IP` de
	 * cualquiera (assistant#62).
	 *
	 * @param string $ip IP normalizada.
	 * @return bool
	 */
	private static function viene_de_cloudflare( string $ip ): bool {
		$rangos = array(
			'173.245.48.0/20',
			'103.21.244.0/22',
			'103.22.200.0/22',
			'103.31.4.0/22',
			'141.101.64.0/18',
			'108.162.192.0/18',
			'190.93.240.0/20',
			'188.114.96.0/20',
			'197.234.240.0/22',
			'198.41.128.0/17',
			'162.158.0.0/15',
			'104.16.0.0/13',
			'104.24.0.0/14',
			'172.64.0.0/13',
			'131.0.72.0/22',
			'2400:cb00::/32',
			'2606:4700::/32',
			'2803:f800::/32',
			'2405:b500::/32',
			'2405:8100::/32',
			'2a06:98c0::/29',
			'2c0f:f248::/32',
		);

		$binaria = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( false === $binaria ) {
			return false;
		}

		foreach ( $rangos as $rango ) {
			[ $red, $bits ] = explode( '/', $rango );
			$red_binaria    = @inet_pton( $red ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			if ( false === $red_binaria || strlen( $red_binaria ) !== strlen( $binaria ) ) {
				continue;
			}

			if ( self::comparte_prefijo( $binaria, $red_binaria, (int) $bits ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * ¿Dos direcciones comparten los primeros N bits?
	 *
	 * @param string $a    Dirección en binario.
	 * @param string $b    Dirección en binario.
	 * @param int    $bits Bits a comparar.
	 * @return bool
	 */
	private static function comparte_prefijo( string $a, string $b, int $bits ): bool {
		$completos = intdiv( $bits, 8 );
		$resto     = $bits % 8;

		if ( 0 !== $completos && substr( $a, 0, $completos ) !== substr( $b, 0, $completos ) ) {
			return false;
		}

		if ( 0 === $resto ) {
			return true;
		}

		$mascara = 0xFF << ( 8 - $resto ) & 0xFF;

		return ( ord( $a[ $completos ] ) & $mascara ) === ( ord( $b[ $completos ] ) & $mascara );
	}

	/* ── Arg schemas ───────────────────────────── */

	/**
	 * Search endpoint argument schema.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function search_args(): array {
		return array(
			'query' => array(
				'required'          => true,
				'type'              => 'string',
				'minLength'         => 2,
				'maxLength'         => 500,
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}

	/**
	 * Log endpoint argument schema.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function log_args(): array {
		return array(
			'query'          => array(
				'required'          => true,
				'type'              => 'string',
				'maxLength'         => 500,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'response_id'    => array(
				// The widget sends null when nothing was found.
				'type'    => array( 'integer', 'null' ),
				'default' => 0,
			),
			'response_found' => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'score'          => array(
				'type'    => 'number',
				'default' => 0.0,
			),
			'clicked'        => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'time_ms'        => array(
				// The search endpoint returns fractional ms and the widget forwards it as-is.
				'type'    => 'number',
				'default' => 0,
			),
			'page_url'       => array(
				'type'              => 'string',
				'sanitize_callback' => 'esc_url_raw',
			),
		);
	}

	/* ── Endpoint callbacks ────────────────────── */

	/**
	 * GET /assistant/index — return the knowledge index.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get_index( $request ) {
		// Límite de peticiones por IP (assistant#71): esto sirve un fichero de varios megas y no cuesta
		// nada pedirlo en bucle. Se permiten 30 al minuto, que es de sobra para el widget —descarga el
		// índice una vez y lo cachea 5 minutos— y deja fuera a quien lo pide en serie.
		$ip     = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? 'sin-ip' ) );
		$clave  = 'convoca_assistant_idx_' . md5( wp_hash( $ip ) );
		$vistas = (int) get_transient( $clave );

		if ( $vistas >= 30 ) {
			return new \WP_Error(
				'convoca_assistant_rate_limited',
				__( 'Demasiadas peticiones. Espera un minuto.', 'convoca-assistant' ),
				array( 'status' => 429 )
			);
		}

		set_transient( $clave, $vistas + 1, \MINUTE_IN_SECONDS );

		$file = CONVOCA_ASSISTANT_INDEX_DIR . 'index.json';

		if ( ! file_exists( $file ) ) {
			return new \WP_Error(
				'index_not_found',
				__( 'Knowledge index not found.', 'convoca-assistant' ),
				array( 'status' => 404 )
			);
		}

		$data = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $data ) {
			return new \WP_Error(
				'index_read_error',
				__( 'Could not read index.', 'convoca-assistant' ),
				array( 'status' => 500 )
			);
		}

		// Solo se comprueba que el JSON es válido; **no** se devuelve decodificado (assistant#71).
		//
		// Antes se hacía `json_decode()` y WordPress volvía a serializar el array: dos pasadas completas
		// sobre un fichero de varios megas, en un GET público sin límite de peticiones. Un cliente podía
		// pedirlo en bucle y tener la CPU del servidor decodificando el mismo fichero.
		//
		// Ahora se sirven los bytes tal cual, con el contenido ya validado: cero JSON de más.
		$decodificado = json_decode( $data, true );

		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decodificado ) ) {
			\Convoca\Core\Logger::warning( 'El índice de conocimiento no es un JSON válido: ' . json_last_error_msg(), 'Assistant/REST' );

			return new \WP_Error(
				'index_parse_error',
				__( 'Index is corrupted.', 'convoca-assistant' ),
				array( 'status' => 500 )
			);
		}

		// El cuerpo se escribe crudo: `WP_REST_Response` volvería a serializar el array.
		$response = new \WP_REST_Response( null, 200 );
		$response->header( 'Content-Length', (string) strlen( $data ) );

		$servir_crudo = static function ( $servido, $resultado ) use ( $response, $data ) {
			if ( $resultado !== $response ) {
				return $servido;
			}

			// El contenido viene de un fichero propio y ya se validó como JSON.
			echo $data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON de un fichero propio, validado arriba.

			return true;
		};

		\add_filter( 'rest_pre_serve_request', $servir_crudo, 10, 2 );

		// Se retira en cuanto sirva: el filtro es de la petición, no del proceso.
		\add_filter(
			'rest_post_dispatch',
			static function ( $respuesta ) use ( $servir_crudo ) {
				\remove_filter( 'rest_pre_serve_request', $servir_crudo, 10 );
				return $respuesta;
			},
			10,
			1
		);
		$response->header( 'Content-Type', 'application/json; charset=utf-8' );
		$response->header( 'Cache-Control', 'public, max-age=300' );
		// El origen abierto es deliberado: este endpoint sirve el índice de conocimiento, que solo
		// contiene contenido **publicado** (todos los providers consultan con `post_status=publish`),
		// no lleva cookies ni datos de usuario, y así el widget puede consumirlo desde cualquier sitio.
		// Si algún día el índice incluyera contenido privado, esto pasa a ser una fuga: el test
		// `IndiceSoloPublicoTest` vigila la premisa.
		$response->header( 'Access-Control-Allow-Origin', '*' );

		return $response;
	}

	/**
	 * POST /assistant/search — server-side search fallback.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function search( $request ) {
		$query = $request->get_param( 'query' );

		if ( strlen( $query ) < 2 ) {
			return new \WP_Error(
				'query_too_short',
				__( 'La consulta debe tener al menos 2 caracteres.', 'convoca-assistant' ),
				array( 'status' => 400 )
			);
		}

		$start       = microtime( true );
		$settings    = Settings::get_all();
		$max_results = (int) ( $settings['search_max_results'] ?? 10 );
		// El umbral, por la misma puerta que la pantalla de «Sin respuesta» y el widget: uno solo.
		$threshold = Searcher::umbral_configurado();
		$results   = Searcher::search( $query, $max_results, $threshold );
		$elapsed   = ( microtime( true ) - $start ) * 1000;

		return new \WP_REST_Response(
			array(
				'query'   => $query,
				'results' => $results,
				'total'   => count( $results ),
				'time_ms' => round( $elapsed, 2 ),
			),
			200
		);
	}

	/**
	 * POST /assistant/log — log a user interaction.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function log_interaction( $request ) {
		$settings = Settings::get_all();

		if ( empty( $settings['log_enabled'] ) ) {
			return new \WP_REST_Response( array( 'logged' => false ), 200 );
		}

		$args = $request->get_params();

		// El endpoint es público: sin acotar, cualquiera infla la tabla de estadísticas con textos de
		// cualquier tamaño y URLs arbitrarias, y `page_url` puede llevar datos personales
		// (assistant#61).
		Statistics::log(
			mb_substr( sanitize_text_field( (string) ( $args['query'] ?? '' ) ), 0, 255 ),
			! empty( $args['response_id'] ) ? absint( $args['response_id'] ) : null,
			! empty( $args['response_found'] ),
			max( 0.0, min( 1.0, (float) ( $args['score'] ?? 0.0 ) ) ),
			! empty( $args['clicked'] ),
			max( 0, min( 600000, (int) ( $args['time_ms'] ?? 0 ) ) ),
			mb_substr( sanitize_text_field( (string) ( $request->get_header( 'User-Agent' ) ? $request->get_header( 'User-Agent' ) : '' ) ), 0, 255 ),
			mb_substr( esc_url_raw( (string) ( $args['page_url'] ?? '' ) ), 0, 500 )
		);

		return new \WP_REST_Response( array( 'logged' => true ), 200 );
	}

	/**
	 * GET /assistant/stats — admin analytics.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public static function get_stats( $request ) {
		// El cero se resuelve **antes** de poner el mínimo (assistant#68): con `max( $days, 1 )` el valor
		// nunca era 0 y el `if` de debajo no se cumplía jamás, así que sin parámetro las estadísticas
		// cubrían **un día** en vez de treinta. Un panel que dice «últimos 30 días» y enseña uno es peor
		// que no tener panel.
		$days = (int) $request->get_param( 'days' );

		if ( $days <= 0 ) {
			$days = 30;
		}

		$days = min( $days, 365 );
		return new \WP_REST_Response( Statistics::get_stats( $days ), 200 );
	}

	/**
	 * GET /assistant/unanswered — admin unmet queries.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public static function get_unanswered( $request ) {
		$limit = min( (int) $request->get_param( 'limit' ), 200 );
		$limit = max( $limit, 1 );
		return new \WP_REST_Response( Statistics::get_unanswered( $limit ), 200 );
	}

	/**
	 * GET /assistant/recent — recent interactions for the Analytics table.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public static function get_recent( $request ) {
		$limit = min( (int) $request->get_param( 'limit' ), 200 );
		$limit = max( $limit, 1 );
		return new \WP_REST_Response( Statistics::get_recent( $limit ), 200 );
	}

	/**
	 * POST /assistant/rebuild-index — force index rebuild.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rebuild_index( $request ) {
		$result = Indexer::regenerate();
		$status = $result['success'] ? 200 : 500;
		return new \WP_REST_Response( $result, $status );
	}

	/**
	 * POST /assistant/clear-logs — delete all log entries.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function clear_logs( $request ) {
		// Dos barreras antes de vaciar la tabla (assistant#67):
		//
		// 1. Nonce **propio** de esta acción. Con solo `X-WP-Nonce` valía cualquier nonce de `wp_rest`
		// que el navegador ya tuviera; la cookie y el nonce de un guardado cualquiera bastaban para
		// borrar todo el histórico de consultas.
		// 2. `confirm` explícito en el cuerpo. Un POST accidental —o un formulario de otra página— no
		// vacía la tabla por llegar.
		$nonce = (string) $request->get_header( 'X-Convoca-Assistant-Nonce' );

		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'convoca_assistant_clear_logs' ) ) {
			return new \WP_Error(
				'convoca_assistant_nonce',
				__( 'La sesión ha caducado. Recarga la página e inténtalo otra vez.', 'convoca-assistant' ),
				array( 'status' => 403 )
			);
		}

		if ( true !== $request->get_param( 'confirm' ) ) {
			return new \WP_Error(
				'convoca_assistant_confirm',
				__( 'Falta la confirmación para borrar los registros.', 'convoca-assistant' ),
				array( 'status' => 400 )
			);
		}

		global $wpdb;
		$table = $wpdb->prefix . 'convoca_assistant_log';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "TRUNCATE TABLE {$table}" );
		return new \WP_REST_Response(
			array(
				'success' => true,
				'message' => __( 'Logs eliminados.', 'convoca-assistant' ),
			),
			200
		);
	}
}
