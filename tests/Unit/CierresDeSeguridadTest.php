<?php
/**
 * Los cierres de seguridad y operación de assistant.
 *
 * @package Convoca\Assistant\Tests
 */

namespace Convoca\Assistant\Tests;

use PHPUnit\Framework\TestCase;

/**
 * #48, #53, #54, #58, #67 y el límite de #71.
 */
final class CierresDeSeguridadTest extends TestCase {

	/**
	 * Fuente de un fichero del plugin.
	 *
	 * @param string $relativo Ruta relativa.
	 * @return string
	 */
	private function fuente( string $relativo ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- leer un fichero del propio plugin en una prueba.
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $relativo );
	}

	/**
	 * #67: el borrado del registro exige nonce propio.
	 */
	public function test_el_borrado_exige_nonce_propio(): void {
		$fuente = $this->fuente( 'includes/REST_Controller.php' );

		$this->assertStringContainsString( "wp_verify_nonce( \$nonce, 'convoca_assistant_clear_logs' )", $fuente );
		$this->assertStringContainsString( "'X-Convoca-Assistant-Nonce'", $fuente );
	}

	/**
	 * #67: y una confirmación explícita.
	 */
	public function test_el_borrado_exige_confirmacion(): void {
		$fuente = $this->fuente( 'includes/REST_Controller.php' );

		$this->assertStringContainsString( "true !== \$request->get_param( 'confirm' )", $fuente );
		$this->assertStringContainsString( 'convoca_assistant_confirm', $fuente );
	}

	/**
	 * #67: el panel manda las dos cosas.
	 */
	public function test_el_panel_manda_nonce_y_confirmacion(): void {
		$js = $this->fuente( 'assets/js/admin-assistant.js' );

		$this->assertStringContainsString( "'X-Convoca-Assistant-Nonce': admin.clearNonce", $js );
		$this->assertStringContainsString( 'JSON.stringify({ confirm: true })', $js );
	}

	/**
	 * #48: el estado de la regeneración no vive en `$GLOBALS`.
	 */
	public function test_la_regeneracion_no_usa_globales(): void {
		$fuente = $this->fuente( 'includes/Indexer.php' );

		$this->assertStringNotContainsString( '$GLOBALS[\'convoca_assistant_dirty_al_empezar\']', $fuente );
		$this->assertStringContainsString( 'private static array $pila_dirty', $fuente );
	}

	/**
	 * #48: y no se anida.
	 */
	public function test_la_regeneracion_no_se_anida(): void {
		$fuente = $this->fuente( 'includes/Indexer.php' );

		$this->assertStringContainsString( 'if ( $nivel > 1 ) {', $fuente );
		$this->assertStringContainsString( 'Ya hay una reconstrucción del índice en curso.', $fuente );
	}

	/**
	 * #58: la fecha del fichero va en la zona del sitio.
	 */
	public function test_la_fecha_del_exportacion_es_local(): void {
		$fuente = $this->fuente( 'includes/Export_Import.php' );

		$this->assertStringContainsString( "wp_date( 'Y-m-d' )", $fuente );
		$this->assertStringNotContainsString( "gmdate( 'Y-m-d' )", $fuente );
	}

	/**
	 * #54: un índice que no se construye al activar deja aviso.
	 */
	public function test_un_indice_fallido_al_activar_avisa(): void {
		$installer = $this->fuente( 'includes/Installer.php' );
		$admin     = $this->fuente( 'includes/Admin.php' );

		$this->assertStringContainsString( "set_transient(\n\t\t\t\t\t'convoca_assistant_aviso_activacion'", $installer );
		$this->assertStringContainsString( 'public static function aviso_activacion', $admin );
		$this->assertStringContainsString( "add_action( 'admin_notices', array( __CLASS__, 'aviso_activacion' ) )", $admin );
	}

	/**
	 * #53: los CPT propios no exponen la meta de otros plugins por REST.
	 */
	public function test_los_cpt_no_exponen_custom_fields(): void {
		$fuente = $this->fuente( 'includes/Knowledge_Base.php' );

		$this->assertStringNotContainsString( "'custom-fields'", $fuente );
	}

	/**
	 * #71: el índice tiene límite de peticiones.
	 */
	public function test_el_indice_tiene_limite_de_peticiones(): void {
		$fuente = $this->fuente( 'includes/REST_Controller.php' );

		$this->assertStringContainsString( 'convoca_assistant_rate_limited', $fuente );
		$this->assertStringContainsString( '$vistas >= 30', $fuente );
	}
}
