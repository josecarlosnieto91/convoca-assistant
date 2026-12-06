<?php
/**
 * Export Import: handles knowledge base and settings export/import.
 *
 * @package Convoca\Assistant
 */

namespace Convoca\Assistant;

/**
 * Allows exporting and importing the full knowledge base,
 * synonym list, and plugin configuration as JSON files.
 * Includes file validation, size limits, and version checks.
 */
class Export_Import {

	/** Max import file size (5 MB). */
	private const MAX_IMPORT_SIZE = 5 * 1024 * 1024;

	/**
	 * Initialize admin hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_post_convoca_assistant_export', array( __CLASS__, 'handle_export' ) );
		add_action( 'admin_post_convoca_assistant_import', array( __CLASS__, 'handle_import' ) );
	}

	/* ── Export ─────────────────────────────────── */

	/**
	 * Export knowledge base data as JSON download.
	 *
	 * @return void
	 */
	public static function handle_export(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'No tienes permisos.', 'convoca-assistant' ) );
		}

		check_admin_referer( 'convoca_assistant_export' );

		$type = sanitize_text_field( wp_unslash( $_GET['type'] ?? 'knowledge' ) );

		switch ( $type ) {
			case 'knowledge':
				$data = self::export_knowledge();
				break;
			case 'settings':
				$data = self::export_settings();
				break;
			default:
				wp_die( esc_html__( 'Tipo de exportación no válido.', 'convoca-assistant' ) );
		}

		$filename = sprintf(
			'convoca-assistant-%s-%s.json',
			sanitize_file_name( $type ),
			gmdate( 'Y-m-d' )
		);

		$respuesta = self::cuerpo_y_largo( $data );

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . $respuesta['largo'] );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $respuesta['cuerpo'];
		exit;
	}

	/**
	 * Valida el fichero subido y devuelve su entrada de `$_FILES`.
	 *
	 * Extraído de `handle_import()`: la validación de una subida tiene sus propias ramas y metida
	 * dentro del manejador lo dejaba por encima del umbral sin ganar nada (assistant#42).
	 *
	 * @return array<string, mixed>
	 */
	private static function validar_subida(): array {
		// El nonce y el permiso se comprueban en `handle_import()`, antes de llegar aquí.
		if ( empty( $_FILES['import_file'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			self::import_error( __( 'No se seleccionó ningún archivo.', 'convoca-assistant' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$file = $_FILES['import_file'];

		// `$_FILES` lo escribe el cliente: sin comprobar la forma, un POST con
		// `import_file=texto` hacía que cada `$file['error']` fuese una letra y PHP 8 avisara
		// (assistant#42).
		if ( ! is_array( $file ) || ! isset( $file['error'], $file['size'], $file['name'], $file['tmp_name'] ) ) {
			self::import_error( __( 'El archivo no se ha subido correctamente.', 'convoca-assistant' ) );
		}

		if ( UPLOAD_ERR_OK !== (int) $file['error'] ) {
			self::import_error( self::upload_error_message( (int) $file['error'] ) );
		}

		if ( (int) $file['size'] > self::MAX_IMPORT_SIZE ) {
			self::import_error(
				sprintf(
					/* translators: %s: max file size */
					__( 'El archivo excede el tamaño máximo de %s.', 'convoca-assistant' ),
					size_format( self::MAX_IMPORT_SIZE )
				)
			);
		}

		$ext = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );

		if ( 'json' !== $ext ) {
			self::import_error( __( 'Solo se permiten archivos .json.', 'convoca-assistant' ) );
		}

		self::exigir_subida_real( (string) $file['tmp_name'] );

		return $file;
	}

	/**
	 * Exige que el temporal venga de una subida HTTP de verdad.
	 *
	 * `is_uploaded_file()` no se puede doblar (es nativa), así que el resultado pasa por el filtro
	 * `convoca_assistant_fichero_subido`: las pruebas lo fuerzan y la comprobación queda cubierta.
	 *
	 * @param string $ruta Ruta del temporal.
	 * @return void
	 */
	private static function exigir_subida_real( string $ruta ): void {
		/** This filter is documented in includes/Export_Import.php */
		$subido = (bool) apply_filters( 'convoca_assistant_fichero_subido', is_uploaded_file( $ruta ), $ruta );

		if ( ! $subido ) {
			self::import_error( __( 'El archivo no se ha subido correctamente.', 'convoca-assistant' ) );
		}
	}

	/**
	 * Compone el cuerpo de la descarga y su largo.
	 *
	 * Una sola codificación para las dos cosas: antes el `Content-Length` salía de la versión
	 * compacta y el cuerpo de la versión con sangrado, así que el navegador truncaba la descarga y
	 * el backup quedaba en un JSON inválido sin que nadie se enterara (assistant#41).
	 *
	 * @param array<string, mixed> $datos Datos a exportar.
	 * @return array{cuerpo: string, largo: int}
	 */
	public static function cuerpo_y_largo( array $datos ): array {
		$codificado = wp_json_encode( $datos, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
		$cuerpo     = false === $codificado ? '' : (string) $codificado;

		return array(
			'cuerpo' => $cuerpo,
			'largo'  => strlen( $cuerpo ),
		);
	}

	/* ── Import ─────────────────────────────────── */

	/**
	 * Import knowledge or settings from JSON upload.
	 *
	 * @return void
	 */
	public static function handle_import(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'No tienes permisos.', 'convoca-assistant' ) );
		}

		check_admin_referer( 'convoca_assistant_import' );

		$file = self::validar_subida();

		// Read and parse.
		$content = file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content || empty( $content ) ) {
			self::import_error( __( 'El archivo está vacío o no se pudo leer.', 'convoca-assistant' ) );
		}

		$data = json_decode( $content, true );
		if ( null === $data || ! is_array( $data ) ) {
			self::import_error( __( 'El archivo no contiene JSON válido.', 'convoca-assistant' ) );
		}

		if ( empty( $data['_meta']['type'] ) ) {
			self::import_error( __( 'Formato de archivo no reconocido. Usa un archivo exportado por Convoca Assistant.', 'convoca-assistant' ) );
		}

		switch ( $data['_meta']['type'] ) {
			case 'knowledge':
				self::import_knowledge( $data );
				break;
			case 'settings':
				self::import_settings( $data );
				break;
			default:
				self::import_error( __( 'Tipo de importación no reconocido.', 'convoca-assistant' ) );
		}

		// Redirect back with success.
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'     => 'convoca-assistant-tools',
					'imported' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Show an import error and die.
	 *
	 * @param string $message Error message.
	 * @return never
	 */
	private static function import_error( string $message ): void {
		wp_die( esc_html( $message ) );
	}

	/**
	 * Translate upload error codes to messages.
	 *
	 * @param int $code PHP upload error code.
	 * @return string
	 */
	private static function upload_error_message( int $code ): string {
		$messages = array(
			UPLOAD_ERR_INI_SIZE   => __( 'El archivo excede el tamaño máximo permitido por el servidor.', 'convoca-assistant' ),
			UPLOAD_ERR_FORM_SIZE  => __( 'El archivo excede el tamaño máximo del formulario.', 'convoca-assistant' ),
			UPLOAD_ERR_PARTIAL    => __( 'El archivo se subió parcialmente.', 'convoca-assistant' ),
			UPLOAD_ERR_NO_FILE    => __( 'No se seleccionó ningún archivo.', 'convoca-assistant' ),
			UPLOAD_ERR_NO_TMP_DIR => __( 'Error del servidor: falta directorio temporal.', 'convoca-assistant' ),
			UPLOAD_ERR_CANT_WRITE => __( 'Error del servidor: no se pudo escribir.', 'convoca-assistant' ),
		);

		return $messages[ $code ]
			?? __( 'No se ha podido subir el archivo. Comprueba que sea el fichero exportado por este plugin y vuelve a intentarlo.', 'convoca-assistant' );
	}

	/* ── Data exporters ─────────────────────────── */

	/**
	 * Export knowledge: FAQs, KB articles, synonyms, stop words.
	 *
	 * @return array<string, mixed>
	 */
	private static function export_knowledge(): array {
		$data = array(
			'_meta'      => array(
				'type'     => 'knowledge',
				'version'  => CONVOCA_ASSISTANT_VERSION,
				'exported' => gmdate( 'Y-m-d H:i:s' ),
				'locale'   => get_locale(),
				'site'     => get_bloginfo( 'url' ),
			),
			'synonyms'   => Synonyms::get_all(),
			'stop_words' => Synonyms::get_stop_words(),
			'faqs'       => array(),
			'kb'         => array(),
		);

		// Export FAQs.
		$faq_query = new \WP_Query(
			array(
				'post_type'      => 'convoca_faq',
				'post_status'    => 'any',
				'posts_per_page' => -1,
			)
		);

		/**
		 * WP_Query::$posts contiene WP_Post: el stub oficial lo declara int|WP_Post y añade null.
		 *
		 * @var \WP_Post[] $faqs
		 */
		$faqs = (array) $faq_query->posts;
		foreach ( $faqs as $post ) {
			$exclude        = (bool) get_post_meta( $post->ID, '_convoca_assistant_exclude', true );
			$data['faqs'][] = array(
				'title'    => $post->post_title,
				'content'  => $post->post_content,
				'status'   => $post->post_status,
				'exclude'  => $exclude,
				'keywords' => get_post_meta( $post->ID, '_convoca_assistant_keywords', true ),
				'weight'   => get_post_meta( $post->ID, '_convoca_assistant_weight', true ),
			);
		}

		// Export KB articles.
		$kb_query = new \WP_Query(
			array(
				'post_type'      => 'convoca_kb',
				'post_status'    => 'any',
				'posts_per_page' => -1,
			)
		);

		/**
		 * WP_Query::$posts contiene WP_Post: el stub oficial lo declara int|WP_Post y añade null.
		 *
		 * @var \WP_Post[] $articulos
		 */
		$articulos = (array) $kb_query->posts;
		foreach ( $articulos as $post ) {
			$exclude      = (bool) get_post_meta( $post->ID, '_convoca_assistant_exclude', true );
			$data['kb'][] = array(
				'title'    => $post->post_title,
				'content'  => $post->post_content,
				'excerpt'  => $post->post_excerpt,
				'status'   => $post->post_status,
				'exclude'  => $exclude,
				'keywords' => get_post_meta( $post->ID, '_convoca_assistant_keywords', true ),
				'weight'   => get_post_meta( $post->ID, '_convoca_assistant_weight', true ),
			);
		}

		return $data;
	}

	/**
	 * Export plugin settings.
	 *
	 * @return array<string, mixed>
	 */
	private static function export_settings(): array {
		return array(
			'_meta'    => array(
				'type'     => 'settings',
				'version'  => CONVOCA_ASSISTANT_VERSION,
				'exported' => gmdate( 'Y-m-d H:i:s' ),
				'site'     => get_bloginfo( 'url' ),
			),
			'settings' => Settings::get_all(),
		);
	}

	/* ── Data importers ─────────────────────────── */

	/**
	 * Texto de una entrada importada, o cadena vacía si no lo es.
	 *
	 * Un fichero de importación no es de fiar: `title` como array llega a `wp_insert_post()` y acaba
	 * como «Array» en la portada, `content` como objeto revienta el filtro de bloques
	 * (auditoría 2026-12, assistant#37).
	 *
	 * @param mixed $valor Valor del fichero.
	 * @return string
	 */
	private static function texto_de_importacion( $valor ): string {
		if ( is_string( $valor ) ) {
			return $valor;
		}

		if ( is_int( $valor ) || is_float( $valor ) ) {
			return (string) $valor;
		}

		return '';
	}

	/**
	 * Estado válido para una entrada importada.
	 *
	 * Lista blanca y `draft` por defecto: un fichero sin estado no puede publicar nada solo. Antes
	 * el defecto era `publish`, y un borrador exportado volvía publicado (assistant#37).
	 *
	 * @param mixed $estado Estado del fichero.
	 * @return string
	 */
	private static function estado_de_importacion( $estado ): string {
		$permitidos = array( 'draft', 'pending', 'publish', 'private' );
		$estado     = is_string( $estado ) ? strtolower( trim( $estado ) ) : '';

		return in_array( $estado, $permitidos, true ) ? $estado : 'draft';
	}


	/**
	 * Import knowledge from JSON data.
	 *
	 * @param array<string, mixed> $data Structured import data.
	 * @return void
	 */
	private static function import_knowledge( array $data ): void {
		// Import synonyms: por la misma limpieza que el formulario. Lo que llega en un fichero acaba
		// en el índice público y en el JS del widget, así que no se escribe tal cual (assistant#36).
		if ( ! empty( $data['synonyms'] ) && is_array( $data['synonyms'] ) ) {
			update_option( 'convoca_assistant_synonyms', Synonyms::normalizar( $data['synonyms'] ) );
		}

		// Import stop words.
		if ( ! empty( $data['stop_words'] ) && is_array( $data['stop_words'] ) ) {
			Synonyms::set_stop_words( $data['stop_words'] );
		}

		// Import FAQs.
		if ( ! empty( $data['faqs'] ) && is_array( $data['faqs'] ) ) {
			foreach ( $data['faqs'] as $faq ) {
				$titulo = self::texto_de_importacion( $faq['title'] ?? '' );

				if ( '' === $titulo ) {
					continue;
				}

				$post_id = wp_insert_post(
					array(
						'post_type'    => 'convoca_faq',
						'post_title'   => $titulo,
						'post_content' => self::texto_de_importacion( $faq['content'] ?? '' ),
						'post_excerpt' => self::texto_de_importacion( $faq['excerpt'] ?? '' ),
						'post_status'  => self::estado_de_importacion( $faq['status'] ?? '' ),
					)
				);

				if ( $post_id && ! is_wp_error( $post_id ) ) {
					if ( ! empty( $faq['keywords'] ) ) {
						update_post_meta( $post_id, '_convoca_assistant_keywords', $faq['keywords'] );
					}
					if ( ! empty( $faq['weight'] ) ) {
						update_post_meta( $post_id, '_convoca_assistant_weight', (float) $faq['weight'] );
					}
					if ( ! empty( $faq['exclude'] ) ) {
						update_post_meta( $post_id, '_convoca_assistant_exclude', true );
					}
				}
			}
		}

		// Import KB articles.
		if ( ! empty( $data['kb'] ) && is_array( $data['kb'] ) ) {
			foreach ( $data['kb'] as $article ) {
				$titulo = self::texto_de_importacion( $article['title'] ?? '' );

				if ( '' === $titulo ) {
					continue;
				}

				$post_id = wp_insert_post(
					array(
						'post_type'    => 'convoca_kb',
						'post_title'   => $titulo,
						'post_content' => self::texto_de_importacion( $article['content'] ?? '' ),
						'post_excerpt' => self::texto_de_importacion( $article['excerpt'] ?? '' ),
						'post_status'  => self::estado_de_importacion( $article['status'] ?? '' ),
					)
				);

				if ( $post_id && ! is_wp_error( $post_id ) ) {
					if ( ! empty( $article['keywords'] ) ) {
						update_post_meta( $post_id, '_convoca_assistant_keywords', $article['keywords'] );
					}
					if ( ! empty( $article['weight'] ) ) {
						update_post_meta( $post_id, '_convoca_assistant_weight', (float) $article['weight'] );
					}
					if ( ! empty( $article['exclude'] ) ) {
						update_post_meta( $post_id, '_convoca_assistant_exclude', true );
					}
				}
			}
		}

		Indexer::mark_dirty();
	}

	/**
	 * Import settings from JSON data.
	 *
	 * @param array<string, mixed> $data Structured import data.
	 * @return void
	 */
	private static function import_settings( array $data ): void {
		if ( ! empty( $data['settings'] ) && is_array( $data['settings'] ) ) {
			$sanitized = Settings::sanitize( $data['settings'] );
			update_option( 'convoca_assistant_settings', $sanitized );
		}
	}
}
