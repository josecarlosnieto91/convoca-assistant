<?php
/**
 * Settings: handles plugin settings registration via Settings API.
 *
 * @package Convoca\Assistant
 */

namespace Convoca\Assistant;

/**
 * Registers, sanitizes, and returns plugin settings using the
 * WordPress Settings API.
 */
class Settings {

	/**
	 * Option name.
	 */
	private const OPTION_NAME = 'convoca_assistant_settings';

	/**
	 * Casillas del option que se sanean como booleanos.
	 */
	private const CHECKBOXES = array(
		'widget_enabled',
		'source_post',
		'source_page',
		'source_convoca_faq',
		'source_convoca_kb',
		'source_woocommerce',
		'search_fallback',
		'index_auto_regenerate',
		'index_compress',
		'log_anonymous',
		'log_enabled',
		'maintenance_mode',
		'debug_mode',
		'search_rerank',
	);

	/**
	 * Casillas que manda cada pantalla (marca `_screen`): una casilla ausente en un envío con
	 * marca solo significa «desmarcada» en la pantalla que la contiene (H-002).
	 *
	 * `ajustes` lista solo las casillas que pinta su formulario: las fuentes (`source_*`) viven
	 * en Conocimiento (assistant#110) y no pueden estar aquí, o guardar Ajustes las apagaría al
	 * no llegar en el POST (assistant#120).
	 */
	private const CHECKBOXES_POR_PANTALLA = array(
		'ajustes'   => array(
			'widget_enabled',
			'search_fallback',
			'search_rerank',
			'log_enabled',
			'maintenance_mode',
		),
		'tools'     => array( 'debug_mode' ),
		'knowledge' => array(
			'source_post',
			'source_page',
			'source_convoca_faq',
			'source_convoca_kb',
			'source_woocommerce',
		),
	);

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
	}

	/**
	 * Register settings group.
	 *
	 * @return void
	 */
	public static function register_settings(): void {
		register_setting(
			'convoca_assistant',
			self::OPTION_NAME,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => Installer::default_settings(),
			)
		);
	}

	/**
	 * Get a specific setting value.
	 *
	 * Merges stored settings over defaults so new keys always exist.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $defecto Fallback value.
	 * @return mixed
	 */
	public static function get( string $key, $defecto = null ) {
		$settings = self::get_all();
		return $settings[ $key ] ?? $defecto;
	}

	/**
	 * Update a specific setting.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Setting value.
	 * @return bool
	 */
	public static function set( string $key, $value ): bool {
		$settings         = self::get_all();
		$settings[ $key ] = $value;
		return update_option( self::OPTION_NAME, $settings );
	}

	/**
	 * Get all settings, merged over defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_all(): array {
		$stored = get_option( self::OPTION_NAME, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return array_merge( Installer::default_settings(), $stored );
	}

	/**
	 * Sanitize settings before saving.
	 *
	 * @param array<string, mixed> $input Raw input.
	 * @return array<string, mixed>
	 */
	public static function sanitize( array $input ): array {
		$defaults = Installer::default_settings();
		// Partimos de lo guardado, no de los valores por defecto: las tres pantallas
		// (Ajustes, Herramientas y Conocimiento) comparten el mismo option y cada una
		// envía solo su subconjunto de campos. Si se partiese de los defaults, guardar
		// una pantalla borraría lo configurado en las otras (H-002).
		$output = self::get_all();

		// Cada formulario manda su marca para saber qué casillas le pertenecen: una
		// casilla ausente solo significa «desmarcada» en el formulario que la contiene.
		$pantalla = isset( $input['_screen'] ) && is_string( $input['_screen'] )
			? sanitize_key( $input['_screen'] )
			: '';
		unset( $input['_screen'] );

		$output = self::sanear_checkboxes( $output, $input, $pantalla, $defaults );

		// Valores que el panel ha acotado por estar fuera de rango (assistant#108): se guardan para
		// que la pantalla de Ajustes lo diga en vez de acotarlos en silencio.
		$acotados = array();

		// IP y User-Agent se anonimizan siempre (hash con sal del sitio): el antiguo
		// ajuste no tenía efecto y no se puede desactivar (H-003).
		$output['log_anonymous'] = true;

		foreach ( $input as $key => $value ) {
			switch ( $key ) {
				// Booleans (ya gestionados arriba, sin default silencioso).
				case 'widget_enabled':
				case 'source_post':
				case 'source_page':
				case 'source_convoca_faq':
				case 'source_convoca_kb':
				case 'source_woocommerce':
				case 'search_fallback':
				case 'index_auto_regenerate':
				case 'index_compress':
				case 'log_anonymous':
				case 'log_enabled':
				case 'maintenance_mode':
				case 'debug_mode':
				case 'search_rerank':
					break;

				// Floats.
				case 'weight_convoca_faq':
				case 'weight_convoca_kb':
				case 'weight_post':
				case 'weight_page':
				case 'weight_product':
				case 'search_fuse_threshold':
				case 'search_threshold':
				case 'priority_boost':
				case 'direct_threshold':
				case 'weights_fuzzy':
				case 'weights_graph':
				case 'weights_exact':
				case 'weights_exact_title':
				case 'search_bm25_k1':
				case 'search_bm25_b':
				case 'search_rerank_weight':
					$output[ $key ] = self::acotar( (float) $value, $key, $acotados );
					break;

				// Motor del buscador: solo dos valores válidos.
				case 'search_engine':
					$value                   = is_string( $value ) ? sanitize_key( $value ) : '';
					$output['search_engine'] = in_array( $value, array( 'composite', 'fusion' ), true ) ? $value : 'composite';
					break;

				// Arrays.
				case 'priority_types':
					$output[ $key ] = is_array( $value ) ? array_map( 'sanitize_key', $value ) : array( 'convoca_faq', 'convoca_kb' );
					break;

				// Integers.
				case 'search_fuse_distance':
				case 'search_rrf_k':
				case 'search_rerank_depth':
				case 'search_max_results':
				case 'index_max_content':
				case 'answer_max_length':
				case 'log_retention_days':
				case 'widget_auto_open_scroll':
					$output[ $key ] = (int) self::acotar( absint( $value ), $key, $acotados );
					break;

				// Strings.
				case 'widget_position':
					$output[ $key ] = in_array( $value, array( 'bottom-right', 'bottom-left' ), true ) ? $value : 'bottom-right';
					break;
				case 'widget_auto_open':
					$output[ $key ] = in_array( $value, array( 'never', 'always', 'scroll' ), true ) ? $value : 'never';
					break;
				case 'search_mode':
					$output[ $key ] = in_array( $value, array( 'client', 'server', 'both' ), true ) ? $value : 'client';
					break;

				// Sanitized strings.
				case 'widget_primary_color':
					$color          = sanitize_hex_color( self::texto( $value ) );
					$output[ $key ] = $color ? $color : $defaults[ $key ];
					break;
				case 'widget_title':
				case 'widget_greeting':
				case 'maintenance_message':
					$output[ $key ] = sanitize_text_field( self::texto( $value ) );
					break;
				case 'contact_email':
					$output[ $key ] = sanitize_email( self::texto( $value ) );
					break;
				case 'contact_phone':
				case 'contact_whatsapp':
					$output[ $key ] = sanitize_text_field( self::texto( $value ) );
					break;

				default:
					// Una clave desconocida NO entra en los ajustes: antes se guardaba con `null`
					// y el sanitize se inventaba campos que el panel no conoce (assistant#64).
					break;
			}
		}

		self::recordar_acotados( $acotados );

		return $output;
	}

	/**
	 * Deja apuntado (60 s) qué ajustes se han acotado, para que el panel lo diga (assistant#108).
	 *
	 * @param array<int, string> $acotados Claves acotadas.
	 * @return void
	 */
	private static function recordar_acotados( array $acotados ): void {
		if ( array() === $acotados ) {
			delete_transient( 'convoca_assistant_ajustes_acotados' );
			return;
		}

		set_transient( 'convoca_assistant_ajustes_acotados', array_values( array_unique( $acotados ) ), 60 );
	}

	/**
	 * Rangos de los valores numéricos.
	 *
	 * Un valor extremo desde el panel rompía la búsqueda y el reranker: un `bm25_k1` de 10^9 o un
	 * `search_max_results` de 0 no dan error, dan resultados absurdos (assistant#63).
	 */
	private const RANGOS = array(
		'weight_convoca_faq'      => array( 0.0, 10.0 ),
		'weight_convoca_kb'       => array( 0.0, 10.0 ),
		'weight_post'             => array( 0.0, 10.0 ),
		'weight_page'             => array( 0.0, 10.0 ),
		'weight_product'          => array( 0.0, 10.0 ),
		'search_fuse_threshold'   => array( 0.0, 1.0 ),
		'search_threshold'        => array( 0.0, 1.0 ),
		'priority_boost'          => array( 0.0, 10.0 ),
		'direct_threshold'        => array( 0.0, 1.0 ),
		'weights_fuzzy'           => array( 0.0, 1.0 ),
		'weights_graph'           => array( 0.0, 1.0 ),
		'weights_exact'           => array( 0.0, 1.0 ),
		'weights_exact_title'     => array( 0.0, 1.0 ),
		'search_bm25_k1'          => array( 0.0, 5.0 ),
		'search_bm25_b'           => array( 0.0, 1.0 ),
		'search_rerank_weight'    => array( 0.0, 1.0 ),
		'search_fuse_distance'    => array( 0, 200 ),
		'search_rrf_k'            => array( 1, 1000 ),
		'search_rerank_depth'     => array( 1, 200 ),
		'search_max_results'      => array( 1, 100 ),
		'index_max_content'       => array( 0, 1000000 ),
		'answer_max_length'       => array( 50, 10000 ),
		'log_retention_days'      => array( 1, 3650 ),
		'widget_auto_open_scroll' => array( 0, 10000 ),
	);

	/**
	 * Casillas de las tres pantallas: cada formulario manda su marca y solo se tocan las suyas.
	 *
	 * @param array<string, mixed> $output   Valores que se van a guardar.
	 * @param array<string, mixed> $input    Entrada del formulario.
	 * @param string               $pantalla Marca `_screen` ya saneada (vacía si no viene).
	 * @param array<string, mixed> $defaults Valores por defecto.
	 * @return array<string, mixed>
	 */
	private static function sanear_checkboxes( array $output, array $input, string $pantalla, array $defaults ): array {
		if ( isset( self::CHECKBOXES_POR_PANTALLA[ $pantalla ] ) ) {
			foreach ( self::CHECKBOXES_POR_PANTALLA[ $pantalla ] as $cb ) {
				$output[ $cb ] = ! empty( $input[ $cb ] );
			}

			if ( 'ajustes' === $pantalla && ! array_key_exists( 'priority_types', $input ) ) {
				$output['priority_types'] = $defaults['priority_types'];
			}

			return $output;
		}

		// Sin marca (API, importación o un formulario antiguo): solo se tocan las casillas
		// presentes; las ausentes conservan su valor guardado.
		foreach ( self::CHECKBOXES as $cb ) {
			if ( array_key_exists( $cb, $input ) ) {
				$output[ $cb ] = ! empty( $input[ $cb ] );
			}
		}

		return $output;
	}

	/**
	 * Acota un número a su rango, o devuelve el valor por defecto si no hay rango.
	 *
	 * @param float|int          $valor    Valor.
	 * @param string             $clave    Ajuste.
	 * @param array<int, string> $acotados Claves que se han tenido que acotar.
	 * @return float|int
	 */
	private static function acotar( $valor, string $clave, array &$acotados ) {
		if ( ! isset( self::RANGOS[ $clave ] ) ) {
			return $valor;
		}

		[ $minimo, $maximo ] = self::RANGOS[ $clave ];
		$acotado             = max( $minimo, min( $maximo, $valor ) );

		if ( (float) $acotado !== (float) $valor ) {
			$acotados[] = $clave;
		}

		return $acotado;
	}

	/**
	 * Convierte un valor del formulario en texto.
	 *
	 * Un `name="widget_title[]"` llega como array y `sanitize_text_field()` sobre un array devuelve
	 * la cadena vacía: el ajuste se guardaba vacío sin decir nada (assistant#64).
	 *
	 * @param mixed $valor Valor.
	 * @return string
	 */
	private static function texto( $valor ): string {
		if ( is_array( $valor ) ) {
			return '';
		}

		return (string) $valor;
	}
}
