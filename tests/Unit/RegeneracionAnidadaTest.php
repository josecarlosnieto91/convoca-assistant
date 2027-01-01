<?php

/**
 * Una reconstrucción anidada del índice se descarta (assistant#90).
 *
 * La guarda leía `get_transient('convoca_assistant_index_rebuild_lock')` mientras el cerrojo se
 * escribe con `add_option()`/`get_option()`: el transient no existía nunca, la pila se reiniciaba
 * y la llamada anidada reconstruía otra vez encima de la primera.
 *
 * @package Convoca\Assistant\Tests
 */

namespace Convoca\Assistant\Tests;

use Convoca\Assistant\Indexer;
use PHPUnit\Framework\TestCase;

class RegeneracionAnidadaTest extends TestCase
{
	protected function setUp(): void
	{
		$GLOBALS['_assistant_options']    = [];
		$GLOBALS['_assistant_transients'] = [];
		$GLOBALS['_assistant_cron']       = [];
		$GLOBALS['convoca_as_filtros']    = [];
		$GLOBALS['convoca_as_posts']      = [];
		$GLOBALS['convoca_as_tipos_registrados'] = array( 'post', 'page' );
	}

	protected function tearDown(): void
	{
		Indexer::clear_index_files();
		foreach ( array( 'graph.json', 'index.lock' ) as $fichero ) {
			if ( file_exists( CONVOCA_ASSISTANT_INDEX_DIR . $fichero ) ) {
				unlink( CONVOCA_ASSISTANT_INDEX_DIR . $fichero );
			}
		}
		$GLOBALS['_assistant_options']    = [];
		$GLOBALS['_assistant_transients'] = [];
		$GLOBALS['convoca_as_filtros']    = [];
		$GLOBALS['convoca_as_posts']      = [];
		$GLOBALS['_assistant_meta']       = [];
	}

	/**
	 * Llamar a regenerate() desde dentro de la recolección devuelve error y no escribe dos veces.
	 */
	public function test_la_regeneracion_anidada_se_descarta(): void
	{
		$anidada   = null;
		$llamadas  = 0;
		$GLOBALS['convoca_as_filtros']['convoca_assistant/index_data'] = array(
			static function ( $entradas ) use ( &$anidada, &$llamadas ) {
				++$llamadas;
				if ( 1 === $llamadas ) {
					$anidada = Indexer::regenerate();
				}
				return $entradas;
			},
		);

		$externa = Indexer::regenerate();

		$this->assertTrue( $externa['success'], 'la reconstrucción externa termina bien' );
		$this->assertIsArray( $anidada );
		$this->assertFalse( $anidada['success'], 'la anidada no puede reconstruir encima de la primera' );
		$this->assertSame( 'Ya hay una reconstrucción del índice en curso.', $anidada['error'] );
		$this->assertSame( 1, $llamadas, 'la anidada no vuelve a recolectar entradas' );
	}

	/**
	 * La pila queda equilibrada: la siguiente reconstrucción (no anidada) funciona.
	 */
	public function test_la_pila_queda_equilibrada_tras_una_anidada(): void
	{
		$GLOBALS['convoca_as_filtros']['convoca_assistant/index_data'] = array(
			static function ( $entradas ) {
				Indexer::regenerate();
				return $entradas;
			},
		);

		Indexer::regenerate();
		$GLOBALS['convoca_as_filtros'] = [];

		$siguiente = Indexer::regenerate();

		$this->assertTrue( $siguiente['success'], 'después de una anidada descartada se puede reconstruir otra vez' );
	}
}
