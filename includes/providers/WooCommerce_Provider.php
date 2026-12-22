<?php
/**
 * WooCommerce Provider: indexes WooCommerce products.
 *
 * @package Convoca\Assistant\Providers
 */

namespace Convoca\Assistant\Providers;

use Convoca\Assistant\Knowledge_Provider_Interface;

/**
 * Provider for WooCommerce products.
 */
class WooCommerce_Provider implements Knowledge_Provider_Interface {

	/**
	 * Entradas por tanda al indexar.
	 */
	/**
	 * Productos por tanda al indexar.
	 */
	private const LOTE_INDEXACION = 500;

	/**
	 * Tope de entradas por pasada.
	 */
	private const MAX_ENTRADAS = 20000;

	/**
	 * Get provider ID.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return 'product';
	}

	/**
	 * Get provider name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return __( 'Productos WooCommerce', 'convoca-assistant' );
	}

	/**
	 * Get provider description.
	 *
	 * @return string
	 */
	public function get_description(): string {
		return __( 'Productos con precio y SKU', 'convoca-assistant' );
	}

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Cláusula que deja fuera los productos ocultos en la tienda.
	 *
	 * Un producto publicado con visibilidad «oculta» (`exclude-from-catalog` /
	 * `exclude-from-search`) la tienda no lo muestra: puede ser de pruebas, retirado o reservado a un
	 * cliente. Indexarlo hace que el buscador lo saque igual (auditoría 2026-12, assistant#72).
	 *
	 * @return array<string, mixed>
	 */
	private function ocultos_clausula(): array {
		return array(
			'taxonomy' => 'product_visibility',
			'field'    => 'name',
			'terms'    => array( 'exclude-from-catalog', 'exclude-from-search' ),
			'operator' => 'NOT IN',
		);
	}

	/**
	 * Si el producto se puede enseñar en la tienda.
	 *
	 * Segunda barrera: la consulta ya filtra, pero un plugin de terceros puede tocar la taxonomía
	 * después, y `is_visible()` es la respuesta que da WooCommerce a «¿lo enseño?».
	 *
	 * @param int $product_id Producto.
	 * @return bool
	 */
	private function es_visible( int $product_id ): bool {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return true;
		}

		$producto = \wc_get_product( $product_id );

		if ( ! is_object( $producto ) || ! method_exists( $producto, 'is_visible' ) ) {
			return true;
		}

		return (bool) $producto->is_visible();
	}

	/**
	 * Get all entries for indexing.
	 *
	 * @param int $max_content Maximum content length.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_entries( int $max_content = 5000 ): array {
		$ids      = $this->ids_por_lotes( array( 'tax_query' => array( $this->ocultos_clausula() ) ) );
		$entradas = array();

		foreach ( $ids as $post_id ) {
			$post = get_post( $post_id );

			// Doble puerta: la cláusula filtra en la consulta y `es_visible()` lo comprueba aquí.
			// Un producto oculto en la tienda puede ser de pruebas o estar reservado (assistant#72).
			if ( ! $post || ! $this->es_visible( $post_id ) ) {
				continue;
			}

			$entry   = $this->build_entry( $post, $max_content );
			$product = \wc_get_product( $post_id );

			if ( is_object( $product ) && method_exists( $product, 'get_price' ) && method_exists( $product, 'get_sku' ) ) {
				// `wc_price()` devuelve `<span class="woocommerce-Price-amount">…</span>`: el
				// índice es JSON y el buscador compara texto, así que el precio va limpio y con el
				// importe numérico aparte para poder ordenar (assistant#74).
				$entry['price']     = wp_strip_all_tags( (string) \wc_price( $product->get_price() ) );
				$entry['price_raw'] = (float) $product->get_price();
				$entry['sku']       = $product->get_sku();
			}

			$entradas[] = $entry;
		}

		return $entradas;
	}

	/**
	 * Get entry count.
	 *
	 * @return int
	 */
	public function get_entry_count(): int {
		$query = new \WP_Query(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'has_password'   => false, // No indexar contenido protegido por contraseña.
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => false,
			)
		);
		return (int) $query->found_posts;
	}

	/**
	 * Get relations for a product.
	 *
	 * @param int $entry_id Product ID.
	 * @return array<int, array{to: int, type: string, weight: float}>
	 */
	public function get_relations( int $entry_id ): array {
		$relations = array();

		// Same category.
		$terms = wp_get_post_terms( $entry_id, 'product_cat', array( 'fields' => 'ids' ) );
		if ( ! empty( $terms ) && ! is_wp_error( $terms ) ) {
			$related = new \WP_Query(
				array(
					'post_type'      => 'product',
					'post_status'    => 'publish',
					'has_password'   => false, // No indexar contenido protegido por contraseña.
					'posts_per_page' => 10,
					'fields'         => 'ids',
					'tax_query'      => array(
						array(
							'taxonomy' => 'product_cat',
							'field'    => 'term_id',
							'terms'    => $terms,
						),
						$this->ocultos_clausula(),
					),
					'post__not_in'   => array( $entry_id ),
					'no_found_rows'  => true,
				)
			);
			foreach ( $related->posts as $rid ) {
				$relations[] = array(
					'to'     => (int) ( $rid instanceof \WP_Post ? $rid->ID : $rid ),
					'type'   => 'same_product_category',
					'weight' => 0.3,
				);
			}
		}

		// Same tag.
		$tags = wp_get_post_terms( $entry_id, 'product_tag', array( 'fields' => 'ids' ) );
		if ( ! empty( $tags ) && ! is_wp_error( $tags ) ) {
			$related = new \WP_Query(
				array(
					'post_type'      => 'product',
					'post_status'    => 'publish',
					'has_password'   => false, // No indexar contenido protegido por contraseña.
					'posts_per_page' => 10,
					'fields'         => 'ids',
					'tax_query'      => array(
						array(
							'taxonomy' => 'product_tag',
							'field'    => 'term_id',
							'terms'    => $tags,
						),
						$this->ocultos_clausula(),
					),
					'post__not_in'   => array( $entry_id ),
					'no_found_rows'  => true,
				)
			);
			foreach ( $related->posts as $rid ) {
				$relations[] = array(
					'to'     => (int) ( $rid instanceof \WP_Post ? $rid->ID : $rid ),
					'type'   => 'same_product_tag',
					'weight' => 0.4,
				);
			}
		}

		return $relations;
	}

	/**
	 * Recorre los identificadores de producto por lotes.
	 *
	 * `posts_per_page => -1` traía el catálogo entero de golpe (assistant#65, #75).
	 *
	 * @param array<string, mixed> $extra Argumentos extra de la consulta.
	 * @return array<int, int>
	 */
	private function ids_por_lotes( array $extra = array() ): array {
		$ids    = array();
		$pagina = 1;

		do {
			$consulta = new \WP_Query(
				array_merge(
					array(
						'post_type'      => 'product',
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
	 * Filtro de exclusión del índice.
	 *
	 * @return array<int|string, mixed>
	 */
	private static function exclusion_meta_query(): array {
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
	 *  /**
	 * Get default weight.
	 *
	 * @return float
	 */
	public function get_default_weight(): float {
		return 0.8;
	}

	/**
	 * Get settings key.
	 *
	 * @return string
	 */
	public function get_setting_key(): string {
		return 'source_woocommerce';
	}

	/**
	 * Build a single index entry.
	 *
	 * @param \WP_Post $post        Post object.
	 * @param int      $max_content Max content length.
	 * @return array<string, mixed>
	 */
	private function build_entry( \WP_Post $post, int $max_content ): array {
		// Se indexa como visitante anónimo, igual que Posts_Provider (assistant#73): si el
		// admin regenera desde el panel, los filtros de membresía/rol no deben meter texto
		// restringido en un índice que se sirve sin autenticación (H-040).
		$usuario_previo = get_current_user_id();

		if ( 0 !== $usuario_previo ) {
			wp_set_current_user( 0 );
		}

		try {
			$raw      = get_the_content( null, false, $post );
			$content  = $this->clean_content( $raw ?? '' );
			$content  = mb_substr( $content, 0, $max_content );
			$extracto = (string) get_the_excerpt( $post );
		} finally {
			if ( 0 !== $usuario_previo ) {
				wp_set_current_user( $usuario_previo );
			}
		}

		return array(
			'id'         => $post->ID,
			'type'       => 'product',
			'title'      => $post->post_title,
			'content'    => $content,
			'excerpt'    => $this->clean_content( $extracto ),
			'url'        => get_permalink( $post ),
			'thumbnail'  => get_the_post_thumbnail_url( $post, 'thumbnail' ) ? get_the_post_thumbnail_url( $post, 'thumbnail' ) : '',
			'categories' => $this->get_term_names( $post->ID, 'product_cat' ),
			'tags'       => $this->get_term_names( $post->ID, 'product_tag' ),
			'keywords'   => $this->parse_keywords( $post->ID ),
			'weight'     => $this->get_effective_weight( $post->ID ),
			'date'       => $post->post_date,
			'modified'   => $post->post_modified,
		);
	}

	/**
	 * Clean content.
	 *
	 * @param string $raw Raw content.
	 * @return string
	 */
	private function clean_content( string $raw ): string {
		// Delegado en la del proveedor de entradas (assistant#79): había dos copias de esto, y los
		// defectos de una no se arreglaban en la otra.
		return Posts_Provider::clean_content( $raw );
	}

	/**
	 * Get term names.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $taxonomy Taxonomy slug.
	 * @return string[]
	 */
	private function get_term_names( int $post_id, string $taxonomy ): array {
		$terms = get_the_terms( $post_id, $taxonomy );
		if ( ! $terms || is_wp_error( $terms ) ) {
			return array();
		}
		return wp_list_pluck( $terms, 'name' );
	}

	/**
	 * Parse keywords from meta.
	 *
	 * @param int $post_id Post ID.
	 * @return string[]
	 */
	private function parse_keywords( int $post_id ): array {
		$raw = get_post_meta( $post_id, '_convoca_assistant_keywords', true );
		if ( empty( $raw ) ) {
			return array();
		}
		$keywords = array_map( 'trim', explode( ',', (string) $raw ) );
		$keywords = array_filter( $keywords, fn( $kw ) => strlen( $kw ) > 1 );
		return array_values( $keywords );
	}

	/**
	 * Get effective weight.
	 *
	 * @param int $post_id Post ID.
	 * @return float
	 */
	private function get_effective_weight( int $post_id ): float {
		// Delegado (assistant#79): aquí había una segunda implementación con el `0.8` fijo en vez del
		// peso por defecto configurado, así que cambiar el peso de los productos en Ajustes no servía de
		// nada. Y `0` se perdía por `empty()`.
		return \Convoca\Assistant\Knowledge_Base::get_effective_weight( $post_id, 'product' );
	}
}
