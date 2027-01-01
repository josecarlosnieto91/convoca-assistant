<?php
/**
 * Widget: floating chat widget and shortcode.
 *
 * @package Convoca\Assistant
 */

namespace Convoca\Assistant;

/**
 * Manages the frontend chat widget: scripts, styles, and shortcode.
 */
class Widget {

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		// Botón flotante en el pie. El método existía y NINGÚN sitio lo llamaba:
		// por eso el widget solo salía donde alguien había puesto su propio
		// mu-plugin (el de Ejemplo). Va antes de que se impriman los scripts del pie
		// para que el HTML ya esté en el DOM cuando el JS se ejecute.
		add_action( 'wp_footer', array( __CLASS__, 'render_floating_widget' ), 10 );
		add_shortcode( 'convoca_assistant', array( __CLASS__, 'shortcode' ) );
		// El escáner de check-in es una pantalla de app a pantalla completa: no lleva
		// flotantes del sitio (assistant#86). Se retiran al final para no depender del
		// orden en que cada plugin los encola.
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'retirar_flotantes_en_escaner' ), 99 );
	}

	/**
	 * ¿Estamos en una pantalla de la app de check-in?
	 *
	 * Se mira la query var de Convoca Enroll y, como respaldo, la ruta: el escáner se sirve
	 * en `/checkin/` y `/checkin/<token>/`. No se depende de las clases de Enroll (el
	 * asistente tiene que funcionar sin él).
	 *
	 * @return bool
	 */
	public static function es_pantalla_de_checkin(): bool {
		if ( get_query_var( 'convoca_enroll_checkin' ) || get_query_var( 'convoca_enroll_checkin_page' ) ) {
			return true;
		}

		$ruta = (string) wp_parse_url( esc_url_raw( wp_unslash( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) ) ), PHP_URL_PATH );

		return (bool) preg_match( '#/checkin(/|$)#', $ruta );
	}

	/**
	 * Quita los flotantes ajenos que se pintan sobre el escáner.
	 *
	 * @return void
	 */
	public static function retirar_flotantes_en_escaner(): void {
		if ( ! self::es_pantalla_de_checkin() ) {
			return;
		}

		// Joinchat / Creame WhatsApp: su burbuja también es fija y cae sobre el panel manual.
		foreach ( array( 'joinchat', 'creame-whatsapp-me', 'joinchat-main' ) as $handle ) {
			wp_dequeue_script( $handle );
			wp_dequeue_style( $handle );
		}
	}

	/**
	 * Enqueue frontend assets.
	 *
	 * @return void
	 */
	public static function enqueue_assets(): void {
		// El escáner no lleva widgets flotantes del sitio (assistant#86).
		if ( self::es_pantalla_de_checkin() ) {
			return;
		}

		$settings = Settings::get_all();

		if ( ! empty( $settings['maintenance_mode'] ) ) {
			return;
		}

		// Con el widget flotante apagado no se encola nada: el JS reconstruía el botón
		// aunque el PHP no imprimiera el HTML (H-038). El shortcode embebido sí sigue
		// funcionando porque necesita los assets.
		$inline_chat = self::page_has_inline_chat();

		if ( empty( $settings['widget_enabled'] ) && ! $inline_chat ) {
			return;
		}

		// Motor del chat: Fuse + memoria de sesión + engine.
		//
		// Se REGISTRAN pero NO se encolan. Pesan ~21 KiB comprimidos y solo hacen
		// falta cuando alguien abre el chat: assistant-widget.js los inyecta en el
		// primer open() (URLs en convocaAssistant.lazyAssets). Encender los tres en
		// cada visita era peso muerto para quien nunca abre el widget.
		wp_register_script(
			'convoca-assistant-fuse',
			CONVOCA_ASSISTANT_ASSETS_URL . 'js/fuse.bundle.js',
			array(),
			'7.1.0',
			true
		);

		wp_register_script(
			'convoca-assistant-session',
			CONVOCA_ASSISTANT_ASSETS_URL . 'js/assistant-session.js',
			array(),
			CONVOCA_ASSISTANT_VERSION,
			true
		);

		wp_register_script(
			'convoca-assistant-chat',
			CONVOCA_ASSISTANT_ASSETS_URL . 'js/assistant-chat.js',
			array( 'convoca-assistant-fuse', 'convoca-assistant-session' ),
			CONVOCA_ASSISTANT_VERSION,
			true
		);

		// Widget UI: sí se encola. Es el botón (y quien construye el DOM si el tema
		// no imprime el pie), así que debe estar desde el principio.
		wp_enqueue_script(
			'convoca-assistant-widget',
			CONVOCA_ASSISTANT_ASSETS_URL . 'js/assistant-widget.js',
			array(),
			CONVOCA_ASSISTANT_VERSION,
			true
		);

		// Estilos: el del botón siempre; el del chat solo al abrirlo.
		wp_enqueue_style(
			'convoca-assistant-widget',
			CONVOCA_ASSISTANT_ASSETS_URL . 'css/assistant-widget.css',
			array(),
			CONVOCA_ASSISTANT_VERSION
		);

		wp_register_style(
			'convoca-assistant-chat',
			CONVOCA_ASSISTANT_ASSETS_URL . 'css/assistant-chat.css',
			array( 'convoca-assistant-widget' ),
			CONVOCA_ASSISTANT_VERSION
		);

		// Con el chat embebido ([convoca_assistant]) el diálogo se ve sin interacción,
		// así que ahí sí se encola todo: no tiene sentido diferir.
		if ( $inline_chat ) {
			wp_enqueue_script( 'convoca-assistant-chat' );
			wp_enqueue_style( 'convoca-assistant-chat' );
		}

		$lazy_assets = $inline_chat ? null : array(
			'css' => array(
				add_query_arg( 'ver', CONVOCA_ASSISTANT_VERSION, CONVOCA_ASSISTANT_ASSETS_URL . 'css/assistant-chat.css' ),
			),
			'js'  => array(
				add_query_arg( 'ver', '7.1.0', CONVOCA_ASSISTANT_ASSETS_URL . 'js/fuse.bundle.js' ),
				add_query_arg( 'ver', CONVOCA_ASSISTANT_VERSION, CONVOCA_ASSISTANT_ASSETS_URL . 'js/assistant-session.js' ),
				add_query_arg( 'ver', CONVOCA_ASSISTANT_VERSION, CONVOCA_ASSISTANT_ASSETS_URL . 'js/assistant-chat.js' ),
			),
		);

		// Pass settings to JS.
		wp_localize_script(
			'convoca-assistant-widget',
			'convocaAssistant',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'restUrl'     => rest_url( 'convoca/v1/assistant/' ),
				'indexUrl'    => Indexer::get_index_url(),
				'graphUrl'    => Indexer::get_graph_url(),
				'indexExists' => Indexer::index_exists(),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'settings'    => array(
					'enabled'         => ! empty( $settings['widget_enabled'] ),
					'primaryColor'    => $settings['widget_primary_color'] ?? '#2563eb',
					'title'           => $settings['widget_title'] ?? __( 'Asistente Virtual', 'convoca-assistant' ),
					'greeting'        => $settings['widget_greeting'] ?? __( '¡Hola! ¿En qué puedo ayudarte?', 'convoca-assistant' ),
					'position'        => $settings['widget_position'] ?? 'bottom-right',
					'autoOpen'        => $settings['widget_auto_open'] ?? 'never',
					'autoOpenScroll'  => (int) ( $settings['widget_auto_open_scroll'] ?? 50 ),
					'searchMode'      => (string) ( $settings['search_mode'] ?? 'client' ),
					// Respaldo en servidor (assistant#91): si el modo es cliente y no encuentra
					// nada, el widget pregunta al endpoint /search.
					'searchFallback'  => ! empty( $settings['search_fallback'] ),
					'threshold'       => (float) ( $settings['search_fuse_threshold'] ?? 0.4 ),
					'distance'        => (int) ( $settings['search_fuse_distance'] ?? 100 ),
					'maxResults'      => (int) ( $settings['search_max_results'] ?? 10 ),
					'maxAnswerLength' => (int) ( $settings['answer_max_length'] ?? 600 ),
					'priorityTypes'   => ! empty( $settings['priority_types'] ) ? (array) $settings['priority_types'] : array( 'convoca_faq', 'convoca_kb' ),
					'priorityBoost'   => (float) ( $settings['priority_boost'] ?? 1.0 ),
					'directThreshold' => (float) ( $settings['direct_threshold'] ?? 0.40 ),
					'rankingWeights'  => array(
						'fuzzy'      => (float) ( $settings['weights_fuzzy'] ?? 0.45 ),
						'graph'      => (float) ( $settings['weights_graph'] ?? 0.10 ),
						'exact'      => (float) ( $settings['weights_exact'] ?? 0.15 ),
						'exactTitle' => (float) ( $settings['weights_exact_title'] ?? 0.15 ),
					),
					'weights'         => array(
						'title'      => 4,
						'keywords'   => 3,
						'categories' => 2,
						'content'    => 1,
						'tags'       => 1,
					),
					// Pesos normales por tipo: el peso de una entrada solo refuerza coincidencias
					// fuertes; en las flojas se usa este valor (issue #5, problema 5).
					'weightDefaults'  => array(
						'convoca_faq' => (float) ( $settings['weight_convoca_faq'] ?? 2.0 ),
						'convoca_kb'  => (float) ( $settings['weight_convoca_kb'] ?? 1.5 ),
						'post'        => (float) ( $settings['weight_post'] ?? 1.0 ),
						'page'        => (float) ( $settings['weight_page'] ?? 1.0 ),
						'product'     => (float) ( $settings['weight_product'] ?? 1.0 ),
					),
					'contact'         => array(
						'email'    => $settings['contact_email'] ?? '',
						'phone'    => $settings['contact_phone'] ?? '',
						'whatsapp' => $settings['contact_whatsapp'] ?? '',
					),
				),
				'i18n'        => array(
					'placeholder'      => __( 'Escribe tu pregunta aquí...', 'convoca-assistant' ),
					'send'             => __( 'Enviar', 'convoca-assistant' ),
					'typing'           => __( 'Escribiendo...', 'convoca-assistant' ),
					'loading'          => __( 'Preparando asistente...', 'convoca-assistant' ),
					'noResults'        => __( 'No encontré una respuesta. Reformula la pregunta o contacta con nosotros.', 'convoca-assistant' ),
					'talkLabel'        => __( '¿Hablamos?', 'convoca-assistant' ),
					'viewSource'       => __( 'Ver fuente', 'convoca-assistant' ),
					'copy'             => __( 'Copiar', 'convoca-assistant' ),
					'copied'           => __( '¡Copiado!', 'convoca-assistant' ),
					'helpful'          => __( '¿Te ha servido?', 'convoca-assistant' ),
					'thanks'           => __( '¡Gracias por tu feedback!', 'convoca-assistant' ),
					'maintenance'      => ! empty( $settings['maintenance_mode'] ) ? ( $settings['maintenance_message'] ?? '' ) : '',
					'resultsLabel'     => __( 'Resultados', 'convoca-assistant' ),
					// Etiqueta y respuesta de cortesía de las sugerencias del chat (assistant#104, #118).
					'suggestionsLabel' => __( 'Sugerencias:', 'convoca-assistant' ),
					/* translators: %s: nombre del asistente configurado en los ajustes. */
					'greetingReply'    => __( '¡Hola! Soy %s. ¿En qué puedo ayudarte? 😊', 'convoca-assistant' ),
				),
				'lazyAssets'  => $lazy_assets,
			)
		);
	}

	/**
	 * Whether the current page embeds the chat inline via [convoca_assistant].
	 *
	 * En esa página el diálogo se ve sin interacción: se encola todo de entrada.
	 *
	 * @return bool
	 */
	private static function page_has_inline_chat(): bool {
		$post = get_post();

		return (bool) ( $post && ! empty( $post->post_content ) && has_shortcode( $post->post_content, 'convoca_assistant' ) );
	}

	/**
	 * Render the floating widget button and chat container in footer.
	 *
	 * @return void
	 */
	public static function render_floating_widget(): void {
		// En el escáner no se pinta: tapa el panel manual (assistant#86).
		if ( self::es_pantalla_de_checkin() ) {
			return;
		}

		// Una sola vez por petición: si un sitio conserva su mu-plugin antiguo,
		// no se pintan dos botones.
		static $pintado = false;
		if ( $pintado ) {
			return;
		}

		$settings = Settings::get_all();

		if ( ! empty( $settings['maintenance_mode'] ) || empty( $settings['widget_enabled'] ) ) {
			return;
		}

		$pintado = true;

		$position = $settings['widget_position'] ?? 'bottom-right';
		$color    = $settings['widget_primary_color'] ?? '#2563eb';
		$title    = esc_html( $settings['widget_title'] ?? __( 'Asistente Virtual', 'convoca-assistant' ) );

		include CONVOCA_ASSISTANT_DIR . 'assets/templates/widget-html.php';
	}

	/**
	 * Shortcode: [convoca_assistant]
	 * Embeds the chat inline instead of floating.
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 * @param string                      $content Shortcode content.
	 * @return string
	 */
	public static function shortcode( $atts, ?string $content = null ): string {
		$settings = Settings::get_all();

		if ( ! empty( $settings['maintenance_mode'] ) ) {
			return sprintf(
				'<p class="convoca-assistant-maintenance">%s</p>',
				esc_html( $settings['maintenance_message'] ?? '' )
			);
		}

		return '<div class="convoca-assistant-inline"></div>';
	}
}
