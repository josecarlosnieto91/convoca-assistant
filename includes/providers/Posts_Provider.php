<?php
/**
 * Posts Provider: indexes standard WordPress posts.
 *
 * @package Convoca\Assistant\Providers
 */

namespace Convoca\Assistant\Providers;

use Convoca\Assistant\Knowledge_Provider_Interface;
use Convoca\Assistant\Logger;

/**
 * Provider for standard 'post' post type.
 */
class Posts_Provider implements Knowledge_Provider_Interface {

	/**
	 * Entradas que se piden a la base en cada tanda de indexación.
	 */
	protected const LOTE_INDEXACION = 500;

	/**
	 * Tope del HTML que se limpia de una entrada, en bytes.
	 *
	 * Las regex de limpieza llevan `/s` y recorren todo el texto: una entrada de dos megas con el editor
	 * de bloques dispara el coste y puede tocar el límite de backtracking de PCRE. 400 KB son muchas más
	 * palabras de las que el índice llega a guardar (assistant#81).
	 */
	protected const TOPE_LIMPIEZA = 400000;

	/**
	 * Tope de entradas que un proveedor devuelve en una pasada.
	 */
	protected const MAX_ENTRADAS = 20000;

	/**
	 * Get provider ID.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return 'post';
	}

	/**
	 * Get provider name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return __( 'Entradas', 'convoca-assistant' );
	}

	/**
	 * Get provider description.
	 *
	 * @return string
	 */
	public function get_description(): string {
		return __( 'Entradas estándar de WordPress', 'convoca-assistant' );
	}

	/**
	 * Whether this provider is available.
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		return post_type_exists( 'post' );
	}

	/**
	 * Get all entries for indexing.
	 *
	 * @param int $max_content Maximum content length.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_entries( int $max_content = 5000 ): array {
		return $this->entradas_de_ids( $this->ids_por_lotes( 'post' ), $max_content );
	}

	/**
	 * Recorre los identificadores de un tipo por lotes.
	 *
	 * `posts_per_page => -1` traía todas las entradas de golpe: en un sitio con miles de artículos
	 * el proceso se quedaba sin memoria a mitad de la indexación (assistant#65, #75).
	 *
	 * @param string               $post_type Tipo de contenido.
	 * @param array<string, mixed> $extra     Argumentos extra de la consulta.
	 * @return array<int, int>
	 */
	protected function ids_por_lotes( string $post_type, array $extra = array() ): array {
		$ids    = array();
		$pagina = 1;

		do {
			$consulta = new \WP_Query(
				array_merge(
					array(
						'post_type'      => $post_type,
						'post_status'    => 'publish',
						'has_password'   => false,
						'fields'         => 'ids',
						'posts_per_page' => self::LOTE_INDEXACION,
						'paged'          => $pagina,
						'no_found_rows'  => true,
						'meta_query'     => self::exclusion_meta_query(),
					),
					$extra
				)
			);

			$lote = (array) $consulta->posts;

			foreach ( $lote as $id ) {
				$ids[] = $id instanceof \WP_Post ? (int) $id->ID : (int) $id;
			}

			$completo = count( $lote ) === self::LOTE_INDEXACION;
			$total    = count( $ids );
			++$pagina;
		} while ( $completo && $total < self::MAX_ENTRADAS );

		return $ids;
	}

	/**
	 * Construye las entradas de una lista de identificadores.
	 *
	 * @param array<int, int> $ids         Identificadores.
	 * @param int             $max_content Longitud máxima del contenido.
	 * @return array<int, array<string, mixed>>
	 */
	protected function entradas_de_ids( array $ids, int $max_content ): array {
		$entradas = array();

		foreach ( $ids as $post_id ) {
			$post = get_post( $post_id );

			if ( $post ) {
				$entradas[] = $this->build_entry( $post, $max_content );
			}
		}

		return $entradas;
	}

	/**
	 * Relaciones de varias entradas en una sola pasada.
	 *
	 * `get_relations()` hace hasta dos `WP_Query` por entrada: con cien entradas y cinco proveedores
	 * eran mil consultas para construir el grafo. Aquí se leen los términos de todas las entradas de
	 * una vez y se emparejan en memoria (assistant#47).
	 *
	 * @param array<int, int> $ids Identificadores.
	 * @return array<int, array<int, array{to: int, type: string, weight: float}>>
	 */
	public function get_relations_bulk( array $ids ): array {
		$por_categoria = $this->relaciones_bulk_por_taxonomia( $ids, 'category', 'same_category', 0.3 );
		$por_etiqueta  = $this->relaciones_bulk_por_taxonomia( $ids, 'post_tag', 'same_tag', 0.4 );

		foreach ( $por_etiqueta as $id => $relaciones ) {
			$por_categoria[ $id ] = array_merge( $por_categoria[ $id ] ?? array(), $relaciones );
		}

		return $por_categoria;
	}

	/**
	 * Relaciones de varias entradas a partir de una sola taxonomía.
	 *
	 * Las subclases con taxonomía propia (FAQ y KB) lo usan en `get_relations_bulk()`: antes
	 * heredaban el bulk de entradas, que solo mira `category`/`post_tag` (vacías en esos CPT) y
	 * devolvía un array con clave para cada id, así que `Provider_Registry` nunca llamaba a su
	 * `get_relations()` y las aristas `same_faq_category`/`same_kb_category` no llegaban al
	 * grafo (assistant#94).
	 *
	 * @param array<int, int> $ids       Identificadores.
	 * @param string          $taxonomia Taxonomía a leer.
	 * @param string          $tipo      Tipo de arista.
	 * @param float           $peso      Peso de la arista.
	 * @return array<int, array<int, array{to: int, type: string, weight: float}>>
	 */
	protected function relaciones_bulk_por_taxonomia( array $ids, string $taxonomia, string $tipo, float $peso ): array {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );

		if ( empty( $ids ) ) {
			return array();
		}

		$por_entrada = array_fill_keys( $ids, array() );
		$terminos    = wp_get_object_terms( $ids, array( $taxonomia ), array( 'fields' => 'all_with_object_id' ) );

		if ( is_wp_error( $terminos ) || ! is_array( $terminos ) ) {
			return $por_entrada;
		}

		$por_termino = array();

		foreach ( $terminos as $termino ) {
			if ( ! $termino instanceof \WP_Term ) {
				continue;
			}

			// `object_id` no es una propiedad declarada de `WP_Term`: la añade el `fields` de
			// `all_with_object_id`, así que se lee del objeto como datos.
			$datos  = get_object_vars( $termino );
			$objeto = (int) ( $datos['object_id'] ?? 0 );

			if ( 0 === $objeto ) {
				continue;
			}

			$por_termino[ $termino->term_id ][] = $objeto;
		}

		foreach ( $por_termino as $miembros ) {
			$miembros = array_values( array_unique( $miembros ) );

			foreach ( $miembros as $origen ) {
				$vecinos = array_slice( array_values( array_diff( $miembros, array( $origen ) ) ), 0, 10 );

				foreach ( $vecinos as $destino ) {
					$por_entrada[ $origen ][] = array(
						'to'     => $destino,
						'type'   => $tipo,
						'weight' => $peso,
					);
				}
			}
		}

		return $por_entrada;
	}

	/**
	 * Get entry count.
	 *
	 * @return int
	 */
	public function get_entry_count(): int {
		$query = new \WP_Query(
			array(
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'has_password'   => false, // No indexar contenido protegido por contraseña.
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => false,
				// El mismo filtro que `get_entries()`: si no, el recuento que ve el admin
				// incluye las entradas excluidas y no cuadra con lo indexado (assistant#76).
				'meta_query'     => self::exclusion_meta_query(),
			)
		);
		return (int) $query->found_posts;
	}

	/**
	 * Get relations for a post.
	 *
	 * @param int $entry_id Post ID.
	 * @return array<int, array{to: int, type: string, weight: float}>
	 */
	public function get_relations( int $entry_id ): array {
		$relations = array();
		$post      = get_post( $entry_id );

		if ( ! $post ) {
			return $relations;
		}

		// Same category relations.
		$categories = wp_get_post_categories( $entry_id, array( 'fields' => 'ids' ) );
		if ( ! empty( $categories ) ) {
			$cat_query = new \WP_Query(
				array(
					'post_type'      => 'post',
					'post_status'    => 'publish',
					'has_password'   => false, // No indexar contenido protegido por contraseña.
					'posts_per_page' => 10,
					'fields'         => 'ids',
					'category__in'   => $categories,
					'post__not_in'   => array( $entry_id ),
					'no_found_rows'  => true,
				)
			);
			foreach ( $cat_query->posts as $related_id ) {
				$relations[] = array(
					'to'     => (int) ( $related_id instanceof \WP_Post ? $related_id->ID : $related_id ),
					'type'   => 'same_category',
					'weight' => 0.3,
				);
			}
		}

		// Same tags relations.
		$tags = wp_get_post_tags( $entry_id, array( 'fields' => 'ids' ) );
		if ( ! empty( $tags ) ) {
			$tag_query = new \WP_Query(
				array(
					'post_type'      => 'post',
					'post_status'    => 'publish',
					'has_password'   => false, // No indexar contenido protegido por contraseña.
					'posts_per_page' => 10,
					'fields'         => 'ids',
					'tag__in'        => $tags,
					'post__not_in'   => array( $entry_id ),
					'no_found_rows'  => true,
				)
			);
			foreach ( $tag_query->posts as $related_id ) {
				$relations[] = array(
					'to'     => (int) ( $related_id instanceof \WP_Post ? $related_id->ID : $related_id ),
					'type'   => 'same_tag',
					'weight' => 0.4,
				);
			}
		}

		return $relations;
	}

	/**
	 * Get default weight.
	 *
	 * @return float
	 */
	public function get_default_weight(): float {
		return 1.0;
	}

	/**
	 * Get settings key.
	 *
	 * @return string
	 */
	public function get_setting_key(): string {
		return 'source_post';
	}

	/**
	 * Filtro de exclusión del índice.
	 *
	 * Una entrada con `_convoca_assistant_exclude` a `1` no se indexa; el recuento tiene que usar
	 * exactamente el mismo filtro (assistant#76).
	 *
	 * @return array<int|string, mixed>
	 */
	protected static function exclusion_meta_query(): array {
		// Excluida = la meta vale `1`, y nada más (assistant#77). Antes valía con «no existe o vale 0», así
		// que un `''` o un `false` guardado por otro código excluía la entrada **sin avisar**: existía la
		// meta y no casaba con el `= '0'`.
		//
		// El guardado deja solo `1` o nada, pero la consulta aguanta los valores viejos.
		return array(
			'relation' => 'OR',
			array(
				'key'     => '_convoca_assistant_exclude',
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => '_convoca_assistant_exclude',
				'value'   => '1',
				'compare' => '!=',
			),
		);
	}

	/**
	 * Build a single index entry from a post.
	 *
	 * @param \WP_Post $post        Post object.
	 * @param int      $max_content Max content length.
	 * @return array<string, mixed>
	 */
	protected function build_entry( \WP_Post $post, int $max_content ): array {
		// El contenido se lee con el usuario actual: si el admin regenera el índice desde el panel,
		// `the_content` aplica los filtros de membresía/rol y el texto restringido acaba en un
		// índice que es público. Se indexa como visitante anónimo y se devuelve el usuario al
		// terminar (assistant#73).
		$usuario_previo = get_current_user_id();

		if ( 0 !== $usuario_previo ) {
			wp_set_current_user( 0 );
		}

		try {
			$raw      = get_the_content( null, false, $post );
			$content  = self::clean_content( $raw ?? '' );
			$content  = mb_substr( $content, 0, $max_content );
			$extracto = $post->post_excerpt ? (string) $post->post_excerpt : (string) get_the_excerpt( $post );
		} finally {
			if ( 0 !== $usuario_previo ) {
				wp_set_current_user( $usuario_previo );
			}
		}

		return array(
			'id'         => $post->ID,
			'type'       => $post->post_type,
			// El título también puede llevar marcado del editor.
			'title'      => trim( wp_strip_all_tags( (string) $post->post_title ) ),
			'content'    => $content,
			'excerpt'    => self::clean_content( $extracto ),
			'url'        => get_permalink( $post ),
			'thumbnail'  => get_the_post_thumbnail_url( $post, 'thumbnail' ) ? get_the_post_thumbnail_url( $post, 'thumbnail' ) : '',
			'categories' => self::get_term_names( $post->ID, 'category' ),
			'tags'       => self::get_term_names( $post->ID, 'post_tag' ),
			'keywords'   => self::parse_keywords( $post->ID ),
			'weight'     => \Convoca\Assistant\Knowledge_Base::get_effective_weight( $post->ID, $post->post_type ),
			'date'       => $post->post_date,
			'modified'   => $post->post_modified,
		);
	}

	/**
	 * Clean content: strip blocks, shortcodes, tags.
	 *
	 * @param string $raw Raw content.
	 * @return string
	 */
	/**
	 * Limpia el HTML de una entrada y devuelve texto plano.
	 *
	 * Pública porque el proveedor de WooCommerce la usa (assistant#79): tenía su **propia copia**, con los
	 * mismos defectos. Una sola función para las dos.
	 *
	 * @param string $raw HTML de entrada.
	 * @return string
	 */
	public static function clean_content( string $raw ): string {
		// Se corta **antes** de limpiar (assistant#81): las regex de abajo recorren el texto entero y una
		// entrada enorme las hacía trabajar de más para acabar guardando los mismos primeros caracteres.
		if ( strlen( $raw ) > self::TOPE_LIMPIEZA ) {
			$raw = substr( $raw, 0, self::TOPE_LIMPIEZA );
		}

		$text = $raw;

		// `preg_replace` devuelve `null` cuando el texto no es UTF-8 válido o se agota el backtracking, y
		// el `(string)` de antes lo convertía en cadena vacía **en silencio**: un solo byte inválido dejaba
		// la entrada sin contenido en el índice (assistant#80). Ahora se avisa y se sigue con lo que había.
		foreach ( array( '/<!--\s*wp:.*?-->/s', '/<!--\s*\/wp:.*?-->/s' ) as $patron ) {
			$limpio = preg_replace( $patron, '', $text );

			if ( null === $limpio ) {
				Logger::warning(
					'No se pudo quitar el marcado de bloques de una entrada: el texto no es UTF-8 válido o la regex se agotó.',
					'Assistant/Indexer'
				);
				break;
			}

			$text = $limpio;
		}

		$text = strip_shortcodes( $text );
		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );

		$compacto = preg_replace( '/\s+/u', ' ', $text );

		// Mismo caso: si el UTF-8 no vale, se devuelve el texto sin compactar en vez de nada.
		if ( null === $compacto ) {
			Logger::warning(
				'No se pudo compactar el espacio de una entrada; se guarda el texto sin compactar.',
				'Assistant/Indexer'
			);
			return trim( $text );
		}

		return trim( $compacto );
	}

	/**
	 * Get term names for a post.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $taxonomy Taxonomy slug.
	 * @return string[]
	 */
	private static function get_term_names( int $post_id, string $taxonomy ): array {
		$terms = get_the_terms( $post_id, $taxonomy );
		if ( ! $terms || is_wp_error( $terms ) ) {
			return array();
		}
		return wp_list_pluck( $terms, 'name' );
	}

	/**
	 * Parse keywords from post meta.
	 *
	 * @param int $post_id Post ID.
	 * @return string[]
	 */
	private static function parse_keywords( int $post_id ): array {
		$raw = get_post_meta( $post_id, '_convoca_assistant_keywords', true );
		if ( empty( $raw ) ) {
			return array();
		}
		$keywords = array_map( 'trim', explode( ',', (string) $raw ) );
		$keywords = array_filter( $keywords, fn( $kw ) => strlen( $kw ) > 1 );
		return array_values( $keywords );
	}
}
