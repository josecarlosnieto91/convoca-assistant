<?php
/**
 * Unit tests for Convoca Assistant Settings (option parsing).
 *
 * Verifies that the new FASE 5 settings (direct_threshold and the ranking
 * weights weights_*) are declared with the correct defaults and parsed as
 * floats by Settings::sanitize().
 *
 * @package Convoca\Assistant\Tests
 */

namespace Convoca\Assistant\Tests;

use Convoca\Assistant\Installer;
use Convoca\Assistant\Settings;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Convoca\Assistant\Settings
 */
class SettingsTest extends TestCase {

	/**
	 * Reset the mocked option store before each test.
	 */
	protected function setUp(): void {
		$GLOBALS['_assistant_options'] = array();
	}

	/**
	 * Defaults include direct_threshold (0.40) and the ranking weights.
	 */
	public function test_defaults_include_direct_threshold_and_weights(): void {
		$defaults = Installer::default_settings();

		$this->assertSame( 0.40, $defaults['direct_threshold'] );
		$this->assertSame( 0.45, $defaults['weights_fuzzy'] );
		$this->assertSame( 0.10, $defaults['weights_graph'] );
		$this->assertSame( 0.15, $defaults['weights_exact'] );
		$this->assertSame( 0.15, $defaults['weights_exact_title'] );
	}

	/**
	 * get_all() merges the new defaults even with no stored settings.
	 */
	public function test_get_all_merges_new_defaults(): void {
		$all = Settings::get_all();

		$this->assertSame( 0.40, $all['direct_threshold'] );
		$this->assertSame( 0.45, $all['weights_fuzzy'] );
	}

	/**
	 * sanitize() casts the new settings to float.
	 */
	public function test_sanitize_parses_direct_threshold_and_weights_as_float(): void {
		$sanitized = Settings::sanitize(
			array(
				'direct_threshold'    => '0.70',
				'weights_fuzzy'       => '0.5',
				'weights_graph'       => '0.2',
				'weights_exact'       => '0.25',
				'weights_exact_title' => '0.35',
			)
		);

		$this->assertSame( 0.70, $sanitized['direct_threshold'] );
		$this->assertSame( 0.5, $sanitized['weights_fuzzy'] );
		$this->assertSame( 0.2, $sanitized['weights_graph'] );
		$this->assertSame( 0.25, $sanitized['weights_exact'] );
		$this->assertSame( 0.35, $sanitized['weights_exact_title'] );
	}

	/**
	 * sanitize() keeps defaults when the new keys are absent.
	 */
	public function test_sanitize_defaults_when_keys_absent(): void {
		$sanitized = Settings::sanitize( array() );

		$this->assertSame( 0.40, $sanitized['direct_threshold'] );
		$this->assertSame( 0.45, $sanitized['weights_fuzzy'] );
		$this->assertSame( 0.15, $sanitized['weights_exact_title'] );
	}

	/**
	 * Un valor fuera de rango se acota, no se guarda tal cual (assistant#63).
	 */
	public function test_los_numeros_fuera_de_rango_se_acotan(): void {
		$sanitized = Settings::sanitize(
			array(
				'search_bm25_k1'     => 1e9,
				'search_max_results' => 0,
				'search_threshold'   => -5,
				'log_retention_days' => 99999,
			)
		);

		$this->assertSame( 5.0, $sanitized['search_bm25_k1'] );
		$this->assertSame( 1, $sanitized['search_max_results'] );
		$this->assertSame( 0.0, $sanitized['search_threshold'] );
		$this->assertSame( 3650, $sanitized['log_retention_days'] );
	}

	/**
	 * Una clave que el panel no conoce no se guarda inventada (assistant#64).
	 */
	public function test_una_clave_desconocida_no_entra_en_los_ajustes(): void {
		$sanitized = Settings::sanitize( array( 'clave_inventada' => 'valor' ) );

		$this->assertArrayNotHasKey( 'clave_inventada', $sanitized );
	}

	/**
	 * Guardar la pantalla de Herramientas (solo debug_mode) no resetea los campos de Ajustes
	 * ni de Conocimiento (H-002).
	 */
	public function test_guardar_herramientas_no_toca_los_ajustes_de_otras_pantallas(): void {
		update_option(
			'convoca_assistant_settings',
			array(
				'widget_title'       => 'Título guardado',
				'widget_greeting'    => 'Saludo guardado',
				'log_retention_days' => 30,
				'source_woocommerce' => true,
				'contact_email'      => 'hola@example.test',
				'debug_mode'         => false,
			)
		);

		$salida = Settings::sanitize(
			array(
				'_screen'    => 'tools',
				'debug_mode' => '1',
			)
		);

		$this->assertTrue( $salida['debug_mode'], 'la casilla de la pantalla que se guarda sí cambia' );
		$this->assertSame( 'Título guardado', $salida['widget_title'], 'el título de Ajustes no se puede perder al guardar Herramientas' );
		$this->assertSame( 'Saludo guardado', $salida['widget_greeting'] );
		$this->assertSame( 30, $salida['log_retention_days'] );
		$this->assertTrue( $salida['source_woocommerce'], 'lo que se activó en Conocimiento sigue activo' );
		$this->assertSame( 'hola@example.test', $salida['contact_email'] );
	}

	/**
	 * Guardar Ajustes no desactiva una fuente que solo se marca en Conocimiento (H-002).
	 */
	public function test_guardar_ajustes_respeta_woocommerce_y_los_campos_ausentes(): void {
		update_option(
			'convoca_assistant_settings',
			array(
				'widget_title'       => 'Título guardado',
				'widget_enabled'     => true,
				'source_woocommerce' => true,
				'debug_mode'         => true,
				'log_retention_days' => 45,
			)
		);

		$salida = Settings::sanitize(
			array(
				'_screen'     => 'ajustes',
				'widget_title' => 'Título nuevo',
			)
		);

		$this->assertSame( 'Título nuevo', $salida['widget_title'] );
		$this->assertFalse( $salida['widget_enabled'], 'en Ajustes la casilla ausente sí equivale a desmarcada' );
		$this->assertTrue( $salida['source_woocommerce'], 'WooCommerce no está en este formulario: su valor no se toca' );
		$this->assertTrue( $salida['debug_mode'], 'el modo debug de Herramientas no se toca' );
		$this->assertSame( 45, $salida['log_retention_days'], 'la retención no se resetea al no venir en el formulario' );
	}

	/**
	 * Guardar Ajustes no apaga las fuentes de contenido, que se editan en Conocimiento (assistant#120).
	 *
	 * Es la regresión de #110: con `source_*` en CHECKBOXES_POR_PANTALLA['ajustes'], un POST de
	 * Ajustes que no trae esas casillas las ponía a `false` y el índice se regeneraba vacío.
	 */
	public function test_guardar_ajustes_conserva_las_fuentes_de_contenido(): void {
		update_option(
			'convoca_assistant_settings',
			array(
				'widget_title'       => 'Título guardado',
				'widget_enabled'     => true,
				'source_post'        => true,
				'source_page'        => true,
				'source_convoca_faq' => true,
				'source_convoca_kb'  => true,
				'source_woocommerce' => true,
				'priority_types'     => array( 'convoca_faq', 'convoca_kb' ),
				'weight_post'        => 1.5,
			)
		);

		$salida = Settings::sanitize(
			array(
				'_screen'      => 'ajustes',
				'widget_title' => 'Título nuevo',
			)
		);

		foreach ( array( 'source_post', 'source_page', 'source_convoca_faq', 'source_convoca_kb', 'source_woocommerce' ) as $fuente ) {
			$this->assertTrue( $salida[ $fuente ], 'guardar Ajustes sin ' . $fuente . ' no puede apagar las fuentes de Conocimiento' );
		}
		$this->assertSame( array( 'convoca_faq', 'convoca_kb' ), $salida['priority_types'], 'los tipos prioritarios tampoco se resetean si no vienen' );
		$this->assertSame( 1.5, $salida['weight_post'], 'el peso de Conocimiento no se toca' );
		$this->assertSame( 'Título nuevo', $salida['widget_title'] );
	}

	/**
	 * Los ajustes guardados de las fuentes en Conocimiento no cambian al guardar Ajustes con las
	 * cuatro casillas marcadas en pantalla (el POST real no las envía) (assistant#120).
	 */
	public function test_la_pantalla_de_ajustes_no_pinta_fuentes_y_el_sanitize_no_las_apaga(): void {
		$html = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/templates/admin-settings.php' );
		foreach ( array( 'source_post', 'source_page', 'source_convoca_faq', 'source_convoca_kb', 'source_woocommerce' ) as $fuente ) {
			$this->assertStringNotContainsString( 'convoca_assistant_settings[' . $fuente . ']', $html, 'Ajustes no pinta ' . $fuente );
		}

		update_option(
			'convoca_assistant_settings',
			array(
				'source_post'        => true,
				'source_page'        => true,
				'source_convoca_faq' => true,
				'source_convoca_kb'  => true,
			)
		);
		$salida = Settings::sanitize( array( '_screen' => 'ajustes' ) );

		$this->assertTrue( $salida['source_post'] );
		$this->assertTrue( $salida['source_page'] );
		$this->assertTrue( $salida['source_convoca_faq'] );
		$this->assertTrue( $salida['source_convoca_kb'] );
	}

	/**
	 * Guardar Conocimiento no resetea Ajustes ni Herramientas (H-002).
	 */
	public function test_guardar_conocimiento_no_toca_las_otras_pantallas(): void {
		update_option(
			'convoca_assistant_settings',
			array(
				'widget_title'       => 'Título guardado',
				'log_retention_days' => 60,
				'debug_mode'         => true,
				'source_post'        => true,
				'source_page'        => true,
			)
		);

		$salida = Settings::sanitize(
			array(
				'_screen'            => 'knowledge',
				'source_woocommerce' => '1',
				'weight_product'     => '2.5',
			)
		);

		$this->assertTrue( $salida['source_woocommerce'] );
		$this->assertSame( 2.5, $salida['weight_product'] );
		$this->assertFalse( $salida['source_post'], 'en Conocimiento la casilla ausente sí equivale a desmarcada' );
		$this->assertSame( 'Título guardado', $salida['widget_title'] );
		$this->assertSame( 60, $salida['log_retention_days'] );
		$this->assertTrue( $salida['debug_mode'] );
	}

	/**
	 * Las tres pantallas que comparten el option llevan su marca para que el sanitize sepa
	 * qué casillas pertenecen a cada formulario (H-002).
	 */
	public function test_las_tres_pantallas_marcan_su_formulario(): void {
		$raiz = dirname( __DIR__, 2 ) . '/assets/templates/';

		foreach ( array( 'admin-settings.php' => 'ajustes', 'admin-tools.php' => 'tools', 'admin-knowledge.php' => 'knowledge' ) as $fichero => $pantalla ) {
			$html = (string) file_get_contents( $raiz . $fichero );
			$this->assertStringContainsString( 'name="convoca_assistant_settings[_screen]"', $html, $fichero . ' tiene que identificar su formulario' );
			$this->assertStringContainsString( 'value="' . $pantalla . '"', $html, $fichero . ' tiene que llevar la marca ' . $pantalla );
		}
	}

	/**
	 * Un campo de texto que llega como array no vacía el ajuste en silencio (assistant#64).
	 */
	public function test_un_texto_que_llega_como_array_no_rompe_el_sanitize(): void {
		$sanitized = Settings::sanitize(
			array(
				'widget_title'    => array( 'lista' ),
				'contact_whatsapp' => array( 'x' ),
				'widget_primary_color' => array( '#fff' ),
			)
		);

		$this->assertIsString( $sanitized['widget_title'] );
		$this->assertIsString( $sanitized['contact_whatsapp'] );
		$this->assertIsString( $sanitized['widget_primary_color'] );
	}
}
