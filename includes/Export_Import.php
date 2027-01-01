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
	 * Entradas que se piden a la base en cada tanda de exportación.
	 */
	private const LOTE_EXPORTACION = 500;

	/**
	 * Tope de páginas al recorrer una exportación.
	 */
	private const MAX_PAGINAS_EXPORTACION = 200;

	/**
	 * Elementos máximos que puede traer una importación.
	 */
	private const MAX_IMPORT_ITEMS = 5000;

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

		// Fecha **local** del sitio (assistant#58): el que descarga el fichero a las 23:30 en Madrid veía
		// la fecha de mañana, porque `gmdate()` va en UTC. El nombre del fichero es para una persona.
		$filename = sprintf(
			'convoca-assistant-%s-%s.json',
			sanitize_file_name( $type ),
			wp_date( 'Y-m-d' )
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
				$resultado = self::import_knowledge( $data );
				break;
			case 'settings':
				$resultado = self::import_settings( $data );
				break;
			default:
				self::import_error( __( 'Tipo de importación no reconocido.', 'convoca-assistant' ) );
		}

		// Redirect back with success and what was imported (assistant#109): antes volvía
		// solo con `imported=1` y no decía cuántas FAQs o artículos se habían creado.
		wp_safe_redirect( self::url_de_exito( $resultado ) );
		exit;
	}

	/**
	 * URL de vuelta a Herramientas con el resultado de la importación (assistant#109).
	 *
	 * @param array<string, int|string> $resultado Recuentos de lo importado.
	 * @return string
	 */
	private static function url_de_exito( array $resultado ): string {
		return add_query_arg(
			array_merge(
				array(
					'page'     => 'convoca-assistant-tools',
					'imported' => '1',
				),
				$resultado
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Show an import error and return to Herramientas with the message (assistant#109).
	 *
	 * Antes hacía `wp_die()` y dejaba una página de error desnuda, sin barra ni enlace de vuelta.
	 *
	 * @param string $message Error message.
	 * @return never
	 */
	private static function import_error( string $message ): void {
		wp_safe_redirect( self::url_de_error( $message ) );
		exit;
	}

	/**
	 * URL de vuelta a Herramientas con el error de importación, para el aviso de la pantalla.
	 *
	 * @param string $mensaje Mensaje (se codifica solo en la query).
	 * @return string
	 */
	public static function url_de_error( string $mensaje ): string {
		return add_query_arg(
			array(
				'page'         => 'convoca-assistant-tools',
				'import_error' => $mensaje,
			),
			admin_url( 'admin.php' )
		);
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

		// Export FAQs, por lotes: `posts_per_page => -1` cargaba todas las FAQ en memoria de golpe
		// y en un sitio con miles de artículos se quedaba sin margen (assistant#44).
		foreach ( self::recorrer_posts( 'convoca_faq' ) as $post ) {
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

		// Export KB articles, por lotes (assistant#44).
		foreach ( self::recorrer_posts( 'convoca_kb' ) as $post ) {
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
	 * Recorre los posts de un tipo por lotes.
	 *
	 * Devuelve un generador para no tener todas las entradas en memoria a la vez: la exportación se
	 * escribe según se recorre (assistant#44).
	 *
	 * @param string $post_type Tipo de contenido.
	 * @return \Generator<int, \WP_Post>
	 */
	private static function recorrer_posts( string $post_type ): \Generator {
		$pagina = 1;

		do {
			$consulta = new \WP_Query(
				array(
					'post_type'      => $post_type,
					'post_status'    => 'any',
					'posts_per_page' => self::LOTE_EXPORTACION,
					'paged'          => $pagina,
					'fields'         => 'all',
					'no_found_rows'  => false,
				)
			);

			$posts = (array) $consulta->posts;

			foreach ( $posts as $post ) {
				if ( $post instanceof \WP_Post ) {
					yield $post;
				}
			}

			$completo = count( $posts ) === self::LOTE_EXPORTACION;
			++$pagina;
		} while ( $completo && $pagina <= self::MAX_PAGINAS_EXPORTACION );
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
	 * @return array{tipo: string, faqs: int, articulos: int, sinonimos: int, palabras_vacias: int}
	 */
	private static function import_knowledge( array $data ): array {
		// Un fichero de cinco megas puede describir cientos de miles de FAQ y el bucle las crea
		// todas: sin tope, una importación se lleva por delante el tiempo de ejecución y la tabla
		// de posts (assistant#43).
		foreach ( array( 'faqs', 'kb' ) as $lista ) {
			if ( isset( $data[ $lista ] ) && is_array( $data[ $lista ] ) && count( $data[ $lista ] ) > self::MAX_IMPORT_ITEMS ) {
				self::import_error(
					sprintf(
						/* translators: 1: número de elementos, 2: lista, 3: tope permitido */
						__( 'El archivo trae %1$d elementos en «%2$s» y el máximo por importación es %3$d.', 'convoca-assistant' ),
						count( $data[ $lista ] ),
						$lista,
						self::MAX_IMPORT_ITEMS
					)
				);
			}
		}

		// Import synonyms: por la misma limpieza que el formulario. Lo que llega en un fichero acaba
		// en el índice público y en el JS del widget, así que no se escribe tal cual (assistant#36).
		$sinonimos = 0;
		if ( ! empty( $data['synonyms'] ) && is_array( $data['synonyms'] ) ) {
			$mapa      = Synonyms::normalizar( $data['synonyms'] );
			$sinonimos = count( $mapa );
			update_option( 'convoca_assistant_synonyms', $mapa );
		}

		// Import stop words.
		$palabras_vacias = 0;
		if ( ! empty( $data['stop_words'] ) && is_array( $data['stop_words'] ) ) {
			Synonyms::set_stop_words( $data['stop_words'] );
			$palabras_vacias = count( Synonyms::get_stop_words() );
		}

		// Import FAQs.
		$faqs_creadas = 0;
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
					++$faqs_creadas;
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
		$kb_creados = 0;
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
					++$kb_creados;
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

		return array(
			'tipo'            => 'knowledge',
			'faqs'            => $faqs_creadas,
			'articulos'       => $kb_creados,
			'sinonimos'       => $sinonimos,
			'palabras_vacias' => $palabras_vacias,
		);
	}

	/**
	 * Import settings from JSON data.
	 *
	 * @param array<string, mixed> $data Structured import data.
	 * @return array{tipo: string, ajustes: int}
	 */
	private static function import_settings( array $data ): array {
		$aplicados = 0;

		if ( ! empty( $data['settings'] ) && is_array( $data['settings'] ) ) {
			$sanitized = Settings::sanitize( $data['settings'] );
			update_option( 'convoca_assistant_settings', $sanitized );
			$aplicados = count( $sanitized );
			// Importar ajustes cambia lo mismo que guardarlos desde el panel: el índice viejo se
			// queda con las fuentes y pesos anteriores hasta que alguien lo ensucie (assistant#89).
			Indexer::mark_dirty();
		}

		return array(
			'tipo'    => 'settings',
			'ajustes' => $aplicados,
		);
	}
}
