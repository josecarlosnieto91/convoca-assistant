<?php
/**
 * Graph Builder: generates the knowledge graph (graph.json).
 *
 * @package Convoca\Assistant
 */

namespace Convoca\Assistant;

/**
 * Builds and manages the weighted knowledge graph that relates
 * content nodes through shared taxonomies, internal links, and
 * custom relations from providers.
 */
class Graph_Builder {

	/**
	 * Build the full knowledge graph.
	 *
	 * Collects edges from all active providers, deduplicates,
	 * and returns the graph structure.
	 *
	 * @return array{version: string, generated: int, nodes: int, edges: array<int, array<string, mixed>>}
	 */
	public static function build(): array {
		/**
		 * Fires before the graph is built.
		 */
		do_action( 'convoca_assistant/before_graph' );

		$edges = Provider_Registry::collect_relations();
		$nodes = self::nodos_de( $edges );

		// Fallback: cadena entre entradas del mismo tipo (ver `aristas_por_tipo()`).
		$edges = array_merge( $edges, self::aristas_por_tipo( $nodes ) );
		$nodes = self::nodos_de( $edges );

		/**
		 * Filter the graph edges before serialization.
		 *
		 * @param array $edges Array of edge definitions.
		 */
		$edges = apply_filters( 'convoca_assistant/graph_data', $edges );

		$graph = array(
			'version'   => CONVOCA_ASSISTANT_VERSION,
			'generated' => time(),
			'nodes'     => count( $nodes ),
			'edges'     => array_values( $edges ),
		);

		return $graph;
	}

	/**
	 * Identificadores únicos que aparecen en una lista de aristas.
	 *
	 * @param array<int, array<string, mixed>> $edges Aristas.
	 * @return array<int, bool>
	 */
	private static function nodos_de( array $edges ): array {
		$nodos = array();

		foreach ( $edges as $edge ) {
			$nodos[ $edge['from'] ] = true;
			$nodos[ $edge['to'] ]   = true;
		}

		return $nodos;
	}

	/**
	 * Aristas que encadenan las entradas del mismo tipo del índice.
	 *
	 * Una entrada sin `id` no puede formar aristas y se descarta (assistant#46).
	 *
	 * @param array<int, bool> $nodes Nodos ya presentes en el grafo.
	 * @return array<int, array<string, mixed>>
	 */
	private static function aristas_por_tipo( array $nodes ): array {
		$aristas = array();

		foreach ( self::entradas_por_tipo() as $tipo => $ids ) {
			if ( ! empty( $nodes[ $ids[0] ] ?? false ) ) {
				continue; // Ya tiene aristas del proveedor.
			}

			// Volcado por referencia: `array_merge()` dentro del bucle copiaba el array entero en
			// cada tipo y el coste era cuadrático con el tamaño del índice (assistant#45).
			self::encadenar_en( $ids, 'same_type_' . $tipo, $aristas );
		}

		return $aristas;
	}

	/**
	 * Identificadores del índice agrupados por tipo.
	 *
	 * @return array<string, array<int, int>>
	 */
	private static function entradas_por_tipo(): array {
		$por_tipo = array();

		foreach ( self::leer_entradas() as $entrada ) {
			$id = self::id_de( $entrada );

			if ( null !== $id ) {
				$por_tipo[ self::tipo_de( $entrada ) ][] = $id;
			}
		}

		return $por_tipo;
	}

	/**
	 * Entradas del índice, o lista vacía si no hay.
	 *
	 * @return array<int, mixed>
	 */
	private static function leer_entradas(): array {
		$ruta = Indexer::get_index_path();

		if ( ! file_exists( $ruta ) ) {
			return array();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$json = file_get_contents( $ruta );
		$data = false === $json ? null : json_decode( $json, true );

		if ( ! is_array( $data ) || ! isset( $data['entries'] ) || ! is_array( $data['entries'] ) ) {
			return array();
		}

		return $data['entries'];
	}

	/**
	 * Identificador válido de una entrada del índice.
	 *
	 * @param mixed $entrada Entrada.
	 * @return int|null
	 */
	private static function id_de( $entrada ): ?int {
		if ( ! is_array( $entrada ) || ! isset( $entrada['id'] ) ) {
			return null;
		}

		$id = (int) $entrada['id'];

		return $id > 0 ? $id : null;
	}

	/**
	 * Tipo de una entrada del índice.
	 *
	 * @param mixed $entrada Entrada.
	 * @return string
	 */
	private static function tipo_de( $entrada ): string {
		$tipo = is_array( $entrada ) && isset( $entrada['type'] ) ? $entrada['type'] : '';

		return is_string( $tipo ) && '' !== $tipo ? $tipo : 'unknown';
	}

	/**
	 * Encadena una lista de identificadores con aristas consecutivas.
	 *
	 * @param array<int, int>                  $ids     Identificadores.
	 * @param string                           $tipo    Tipo de arista.
	 * @param array<int, array<string, mixed>> $aristas Aristas, por referencia.
	 * @return void
	 */
	private static function encadenar_en( array $ids, string $tipo, array &$aristas ): void {
		$total = count( $ids );

		for ( $i = 1; $i < $total; $i++ ) {
			$aristas[] = array(
				'from'   => $ids[ $i - 1 ],
				'to'     => $ids[ $i ],
				'type'   => $tipo,
				'weight' => 0.15,
			);
		}
	}

	/**
	 * Write graph.json to disk.
	 *
	 * @return array{success: bool, nodes: int, edges: int, size: int}
	 */
	public static function write(): array {
		$graph = self::build();

		$dir = CONVOCA_ASSISTANT_INDEX_DIR;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		$fallo = array(
			'success' => false,
			'nodes'   => 0,
			'edges'   => 0,
			'size'    => 0,
		);

		$json = wp_json_encode( $graph, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			return $fallo;
		}

		$size = self::escribir_bajo_cerrojo( $dir, (string) $json );
		if ( null === $size ) {
			return $fallo;
		}

		/**
		 * Fires after the graph has been written.
		 *
		 * @param array $graph The complete graph data.
		 */
		do_action( 'convoca_assistant/after_graph', $graph );

		return array(
			'success' => true,
			'nodes'   => $graph['nodes'],
			'edges'   => count( $graph['edges'] ),
			'size'    => $size,
		);
	}

	/**
	 * Escribe graph.json a un temporal y lo renombra bajo el mismo cerrojo que el índice.
	 *
	 * Antes era un `file_put_contents()` directo sobre graph.json y un lector podía recibir
	 * el JSON truncado (assistant#95). El cerrojo es `index.lock`, el mismo que usa
	 * `Indexer::regenerate()`.
	 *
	 * @param string $dir  Directorio del índice (con barra final).
	 * @param string $json Contenido ya codificado.
	 * @return int|null Bytes escritos, o null si no se pudo escribir.
	 */
	private static function escribir_bajo_cerrojo( string $dir, string $json ): ?int {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$cerrojo = fopen( $dir . 'index.lock', 'c' );
		if ( false === $cerrojo ) {
			return null;
		}

		$size = null;

		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_flock
			if ( ! flock( $cerrojo, LOCK_EX ) ) {
				return null;
			}

			$tmp = $dir . 'graph.json.tmp.' . wp_generate_password( 16, false );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$escritos = file_put_contents( $tmp, $json );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- mismo directorio, reemplazo atómico.
			$movido = false !== $escritos && rename( $tmp, $dir . 'graph.json' );

			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}

			if ( $movido && false !== $escritos ) {
				$size = (int) $escritos;
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_flock
			flock( $cerrojo, LOCK_UN );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $cerrojo );
		}

		return $size;
	}

	/**
	 * Load graph.json from disk.
	 *
	 * @return array<string, array<int, array<string, mixed>>>|null
	 */
	public static function load(): ?array {
		$file = CONVOCA_ASSISTANT_INDEX_DIR . 'graph.json';
		if ( ! file_exists( $file ) ) {
			return null;
		}
		$data = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! $data ) {
			return null;
		}
		$graph = json_decode( $data, true );
		// Un fichero con un escalar o un objeto vacío no es un grafo: devolverlo hacía que
		// quien lo leía fallara más tarde al indexar `edges`.
		return is_array( $graph ) ? $graph : null;
	}

	/**
	 * Get graph score for an entry ID.
	 *
	 * How many edges connect to this node, normalized.
	 *
	 * @param int                                             $entry_id Entry post ID.
	 * @param array<string, array<int, array<string, mixed>>> $graph Loaded graph data.
	 * @return float Score 0-1.
	 */
	public static function get_node_score( int $entry_id, array $graph ): float {
		if ( empty( $graph['edges'] ) ) {
			return 0.0;
		}

		$edge_count  = 0;
		$total_edges = count( $graph['edges'] );

		foreach ( $graph['edges'] as $edge ) {
			if ( (int) $edge['from'] === $entry_id || (int) $edge['to'] === $entry_id ) {
				++$edge_count;
			}
		}

		return $total_edges > 0 ? min( $edge_count / sqrt( $total_edges ), 1.0 ) : 0.0;
	}

	/**
	 * Get related entry IDs for a given entry from the graph.
	 *
	 * @param int                                             $entry_id Post ID.
	 * @param array<string, array<int, array<string, mixed>>> $graph Loaded graph.
	 * @param int                                             $limit    Max related entries.
	 * @return array<int, array{id: int, type: string, weight: float}>
	 */
	public static function get_related( int $entry_id, array $graph, int $limit = 5 ): array {
		$related = array();

		foreach ( $graph['edges'] as $edge ) {
			$related_id = null;
			$weight     = (float) $edge['weight'];

			if ( (int) $edge['from'] === $entry_id ) {
				$related_id = (int) $edge['to'];
			} elseif ( (int) $edge['to'] === $entry_id ) {
				$related_id = (int) $edge['from'];
			}

			if ( null !== $related_id && ! isset( $related[ $related_id ] ) ) {
				$related[ $related_id ] = array(
					'id'     => $related_id,
					'type'   => $edge['type'],
					'weight' => $weight,
				);
			}
		}

		usort(
			$related,
			function ( $a, $b ) {
				return $b['weight'] <=> $a['weight'];
			}
		);

		return array_slice( $related, 0, $limit );
	}
}
