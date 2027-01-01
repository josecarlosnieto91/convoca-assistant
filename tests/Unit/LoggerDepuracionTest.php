<?php

/**
 * «Modo de depuración» del panel escribe trazas aunque WP_DEBUG esté apagado (assistant#91).
 *
 * El respaldo local de `Logger` (`local()`) solo entra cuando Convoca Core no está; en la suite
 * hay un doble de `Convoca\Core\Logger` cargado, así que se invoca `local()` por reflexión (el
 * camino sin Core lo cubre `LoggerSinCoreTest` en un proceso aparte).
 *
 * @package Convoca\Assistant\Tests
 */

namespace Convoca\Assistant\Tests;

use Convoca\Assistant\Logger;
use PHPUnit\Framework\TestCase;

class LoggerDepuracionTest extends TestCase
{
	/** @var string */
	private string $log = '';

	/** @var string|false */
	private $anterior = false;

	protected function setUp(): void
	{
		$GLOBALS['_assistant_options'] = [];
		$this->log = sys_get_temp_dir() . '/convoca-logger-debug-' . getmypid() . '.log';
		@unlink( $this->log );
		$this->anterior = ini_get( 'error_log' );
		ini_set( 'error_log', $this->log );
	}

	protected function tearDown(): void
	{
		if ( false !== $this->anterior ) {
			ini_set( 'error_log', (string) $this->anterior );
		}
		if ( file_exists( $this->log ) ) {
			unlink( $this->log );
		}
		$GLOBALS['_assistant_options'] = [];
	}

	/**
	 * Invoca el respaldo local del Logger.
	 *
	 * @param string $mensaje Texto.
	 */
	private function local( string $mensaje ): void
	{
		$metodo = new \ReflectionMethod( Logger::class, 'local' );
		$metodo->invoke( null, 'info', $mensaje, 'prueba' );
	}

	/**
	 * Con la casilla marcada, el registro local escribe.
	 */
	public function test_con_debug_mode_marcado_escribe_en_el_registro(): void
	{
		$GLOBALS['_assistant_options']['convoca_assistant_settings'] = array( 'debug_mode' => true );

		$this->local( 'traza-de-prueba' );

		$this->assertFileExists( $this->log );
		$this->assertStringContainsString( 'traza-de-prueba', (string) file_get_contents( $this->log ) );
	}

	/**
	 * Apagada (y sin WP_DEBUG), sigue en silencio.
	 */
	public function test_sin_debug_mode_no_escribe(): void
	{
		$GLOBALS['_assistant_options']['convoca_assistant_settings'] = array( 'debug_mode' => false );

		$this->local( 'no-debe-salir' );

		$contenido = file_exists( $this->log ) ? (string) file_get_contents( $this->log ) : '';
		$this->assertStringNotContainsString( 'no-debe-salir', $contenido );
	}
}
