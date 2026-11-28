<?php
/**
 * Una consulta pública no abre sesión PHP.
 *
 * @package Convoca\Assistant\Tests
 */

namespace Convoca\Assistant\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Identificador anónimo.
 */
final class SesionCookieTest extends TestCase {

	/**
	 * Sin `session_start()` y con hash de petición + día.
	 */
	public function test_la_consulta_publica_no_abre_sesion(): void {
		$fuente = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Statistics.php' );

		$this->assertStringNotContainsString( 'session_start();', $fuente, 'el widget no necesita sesión' );
		$this->assertStringContainsString( "hash( 'sha256'", $fuente );
		$this->assertStringContainsString( "gmdate( 'Y-m-d' )", $fuente );
	}
}
