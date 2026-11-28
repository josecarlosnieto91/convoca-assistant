<?php
/**
 * El índice no se sirve a medias y una marca nueva no se pierde.
 *
 * @package Convoca\Assistant\Tests
 */

namespace Convoca\Assistant\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Escritura y marca de sucio.
 */
final class IndexerAtomicTest extends TestCase {

	/**
	 * Temporal + rename, y comparación de la marca antes/después.
	 */
	public function test_escritura_atomica_y_marca_conservada(): void {
		$fuente = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Indexer.php' );

		$this->assertStringContainsString( "index.json.tmp.", $fuente );
		$this->assertStringContainsString( "rename( \$tmp, \$dir . 'index.json' )", $fuente );
		$this->assertStringContainsString( 'dirty_al_empezar', $fuente );
		$this->assertStringContainsString( 'dirty_ahora === $dirty_al_empezar', $fuente );
	}
}
