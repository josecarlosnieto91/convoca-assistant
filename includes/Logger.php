<?php
/**
 * Logger: adaptador de registro del asistente.
 *
 * Usa Convoca\Core\Logger cuando el plugin hermano está activo y, si no, cae a un
 * registro local mínimo. Así Core es de verdad opcional (H-004).
 *
 * @package Convoca\Assistant
 */

namespace Convoca\Assistant;

/**
 * Registro de eventos del plugin.
 */
class Logger {

	/**
	 * Registra un evento informativo.
	 *
	 * @param string $mensaje  Texto.
	 * @param string $contexto Módulo.
	 * @return void
	 */
	public static function info( string $mensaje, string $contexto = '' ): void {
		if ( class_exists( '\\Convoca\\Core\\Logger' ) ) {
			\Convoca\Core\Logger::info( $mensaje, $contexto );
			return;
		}

		self::local( 'info', $mensaje, $contexto );
	}

	/**
	 * Registra un error.
	 *
	 * @param string $mensaje  Texto.
	 * @param string $contexto Módulo.
	 * @return void
	 */
	public static function error( string $mensaje, string $contexto = '' ): void {
		if ( class_exists( '\\Convoca\\Core\\Logger' ) ) {
			\Convoca\Core\Logger::error( $mensaje, $contexto );
			return;
		}

		self::local( 'error', $mensaje, $contexto );
	}

	/**
	 * Registra un aviso.
	 *
	 * @param string $mensaje  Texto.
	 * @param string $contexto Módulo.
	 * @return void
	 */
	public static function warning( string $mensaje, string $contexto = '' ): void {
		if ( class_exists( '\\Convoca\\Core\\Logger' ) ) {
			\Convoca\Core\Logger::warning( $mensaje, $contexto );
			return;
		}

		self::local( 'warning', $mensaje, $contexto );
	}

	/**
	 * Registra una traza.
	 *
	 * @param string $mensaje  Texto.
	 * @param string $contexto Módulo.
	 * @return void
	 */
	public static function debug( string $mensaje, string $contexto = '' ): void {
		if ( class_exists( '\\Convoca\\Core\\Logger' ) ) {
			\Convoca\Core\Logger::debug( $mensaje, $contexto );
			return;
		}

		self::local( 'debug', $mensaje, $contexto );
	}

	/**
	 * Respaldo local: solo escribe si WP_DEBUG está activo.
	 *
	 * @param string $nivel    Nivel.
	 * @param string $mensaje  Texto.
	 * @param string $contexto Módulo.
	 * @return void
	 */
	private static function local( string $nivel, string $mensaje, string $contexto ): void {
		$depurar = defined( 'WP_DEBUG' ) ? (bool) constant( 'WP_DEBUG' ) : false;

		// «Modo de depuración» (Herramientas → Depuración): escribe las trazas del plugin en el
		// registro de PHP aunque WP_DEBUG esté apagado (assistant#91). Antes la casilla se
		// guardaba y no la leía nadie. `function_exists` porque el Logger debe poder usarse sin
		// WordPress cargado (prueba de proceso sin Core) y sin la opción no hay ajuste que leer.
		if ( ! $depurar && function_exists( 'get_option' ) && class_exists( __NAMESPACE__ . '\\Settings' ) ) {
			$depurar = ! empty( Settings::get( 'debug_mode' ) );
		}

		if ( ! $depurar ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( sprintf( '[convoca-assistant][%s] %s (%s)', $nivel, $mensaje, $contexto ) );
	}
}
