<?php

/**
 * graph.json se escribe de forma atómica y se lee con forma validada (assistant#95).
 *
 * `Graph_Builder::write()` hacía `file_put_contents()` directo sobre el fichero final: una
 * petición pública que lo leyera a la vez podía recibir el JSON truncado. Ahora va a un temporal
 * en el mismo directorio y `rename` bajo el mismo cerrojo que usa el índice.
 *
 * @package Convoca\Assistant\Tests
 */

namespace Convoca\Assistant\Tests;

use Convoca\Assistant\Graph_Builder;
use Convoca\Assistant\Indexer;
use PHPUnit\Framework\TestCase;

class GrafoAtomicoTest extends TestCase
{
	protected function setUp(): void
	{
		$GLOBALS['_assistant_options']    = [];
		$GLOBALS['_assistant_transients'] = [];
		$GLOBALS['convoca_as_filtros']    = [];
	}

	protected function tearDown(): void
	{
		Indexer::clear_index_files();
		foreach ( array( 'graph.json', 'index.lock', 'graph.json.tmp.prueba' ) as $fichero ) {
			$ruta = CONVOCA_ASSISTANT_INDEX_DIR . $fichero;
			if ( file_exists( $ruta ) ) {
				unlink( $ruta ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		$GLOBALS['_assistant_options'] = [];
	}

	/**
	 * `write()` publica un graph.json válido y no deja temporales sueltos.
	 */
	public function test_escribe_el_grafo_sin_dejar_temporales(): void
	{
		$resultado = Graph_Builder::write();

		$this->assertTrue( $resultado['success'] );
		$this->assertFileExists( CONVOCA_ASSISTANT_INDEX_DIR . 'graph.json' );

		$grafo = Graph_Builder::load();
		$this->assertIsArray( $grafo );
		$this->assertArrayHasKey( 'edges', $grafo );

		$sobrantes = glob( CONVOCA_ASSISTANT_INDEX_DIR . 'graph.json.tmp.*' );
		$this->assertSame( [], $sobrantes ?: [], 'no puede quedar ningún temporal tras el rename' );
	}

	/**
	 * La escritura va por temporal + rename (mismo patrón que el índice).
	 */
	public function test_la_escritura_usa_temporal_y_rename(): void
	{
		$fuente = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Graph_Builder.php' );

		$this->assertStringContainsString( "graph.json.tmp.", $fuente );
		$this->assertStringContainsString( "rename( \$tmp, \$dir . 'graph.json' )", $fuente );
		$this->assertStringNotContainsString( "file_put_contents( \$dir . 'graph.json'", $fuente, 'no debe volver el file_put_contents directo sobre el fichero final' );
	}

	/**
	 * `load()` devuelve null si el fichero no contiene un grafo (un escalar, por ejemplo).
	 */
	public function test_load_rechaza_un_json_que_no_es_un_grafo(): void
	{
		if ( ! is_dir( CONVOCA_ASSISTANT_INDEX_DIR ) ) {
			mkdir( CONVOCA_ASSISTANT_INDEX_DIR, 0777, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		}
		file_put_contents( CONVOCA_ASSISTANT_INDEX_DIR . 'graph.json', '"solo texto"' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$this->assertNull( Graph_Builder::load(), 'un escalar no es un grafo: mejor null que romper al leer edges' );
	}
}
