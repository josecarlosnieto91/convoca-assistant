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
