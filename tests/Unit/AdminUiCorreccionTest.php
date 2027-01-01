<?php

/**
 * Correcciones de las pantallas del panel (assistant#98, #103, #107, #108, #110, #111, #113, #114, #115, #118).
 *
 * Comprueba que cada control de formulario tiene nombre accesible (axe `label`/`select-name`),
 * que Ajustes avisa al guardar y de lo acotado, que no repite fuentes/pesos de Conocimiento,
 * que lo avanzado está plegado, que los títulos y columnas están en castellano y que las
 * tablas llevan caption/scope.
 *
 * @package Convoca\Assistant\Tests
 */

namespace Convoca\Assistant\Tests;

use Convoca\Assistant\Admin;
use Convoca\Assistant\Settings;
use PHPUnit\Framework\TestCase;

class AdminUiCorreccionTest extends TestCase
{
	protected function setUp(): void
	{
		$GLOBALS['_assistant_options']    = array();
		$GLOBALS['_assistant_transients'] = array();
		$GLOBALS['convoca_as_tipos_registrados'] = array( 'post', 'page', 'convoca_faq', 'convoca_kb' );
		$GLOBALS['convoca_as_tipos']      = array();
		$GLOBALS['convoca_as_terminos']   = array();
		$GLOBALS['convoca_as_posts']      = array();
		unset($_GET['settings-updated'], $_GET['imported'], $_GET['import_error'], $_GET['error'], $_GET['updated'], $_GET['saved'], $_GET['removed'], $_GET['arranque'], $_GET['sinonimos']);
	}

	protected function tearDown(): void
	{
		$GLOBALS['_assistant_options']    = array();
		$GLOBALS['_assistant_transients'] = array();
		unset($_GET['settings-updated'], $_GET['imported'], $_GET['import_error'], $_GET['error'], $_GET['updated'], $_GET['saved'], $_GET['removed'], $_GET['arranque'], $_GET['sinonimos']);
	}

	/**
	 * Pinta una pantalla del panel.
	 *
	 * @param string $metodo Método de Admin.
	 * @return string
	 */
	private function pantalla( string $metodo ): string {
		ob_start();
		Admin::$metodo();

		return (string) ob_get_clean();
	}

	/**
	 * Devuelve los controles de formulario sin nombre accesible.
	 *
	 * @param string $html HTML de la pantalla.
	 * @return array<int, string>
	 */
	private function controles_sin_nombre( string $html ): array {
		$doc = new \DOMDocument();
		@$doc->loadHTML( '<?xml encoding="utf-8" ?><body>' . $html . '</body>' );
		$xpath = new \DOMXPath( $doc );
		$sin   = array();

		foreach ( $xpath->query( '//input|//select|//textarea' ) as $control ) {
			if ( ! $control instanceof \DOMElement ) {
				continue;
			}
			if ( 'input' === strtolower( $control->tagName ) ) {
				$tipo = strtolower( $control->getAttribute( 'type' ) );
				if ( in_array( $tipo, array( 'hidden', 'submit', 'button' ), true ) ) {
					continue;
				}
			}

			$nombre = trim( $control->getAttribute( 'aria-label' ) );

			if ( '' === $nombre && $control->hasAttribute( 'aria-labelledby' ) ) {
				$id = trim( $control->getAttribute( 'aria-labelledby' ) );
				if ( '' !== $id && $xpath->query( '//*[@id="' . $id . '"]' )->length > 0 ) {
					$nombre = 'labelledby';
				}
			}

			if ( '' === $nombre && $control->hasAttribute( 'id' ) ) {
				$id = $control->getAttribute( 'id' );
				if ( $xpath->query( '//label[@for="' . $id . '"]' )->length > 0 ) {
					$nombre = 'label-for';
				}
			}

			if ( '' === $nombre ) {
				$padre = $control->parentNode;
				while ( $padre instanceof \DOMNode && 'body' !== $padre->nodeName ) {
					if ( $padre instanceof \DOMElement && 'label' === strtolower( $padre->tagName ) && '' !== trim( $padre->textContent ) ) {
						$nombre = 'label-envolvente';
						break;
					}
					$padre = $padre->parentNode;
				}
			}

			if ( '' === $nombre ) {
				$sin[] = (string) $doc->saveHTML( $control );
			}
		}

		return $sin;
	}

	/**
	 * Todos los controles visibles de las cuatro pantallas con formulario tienen nombre.
	 */
	public function test_todos_los_controles_del_panel_tienen_nombre_accesible(): void {
		foreach ( array( 'render_settings', 'render_knowledge', 'render_tools', 'render_synonyms' ) as $metodo ) {
			$sin = $this->controles_sin_nombre( $this->pantalla( $metodo ) );
			$this->assertSame( array(), $sin, $metodo . ' tiene controles sin etiqueta: ' . implode( ' | ', $sin ) );
		}
	}

	/**
	 * Guardar Ajustes confirma y dice qué valores se acotaron (assistant#108).
	 */
	public function test_ajustes_avisa_al_guardar_y_de_los_valores_acotados(): void {
		$_GET['settings-updated'] = 'true';
		$html = $this->pantalla( 'render_settings' );
		$this->assertStringContainsString( 'Ajustes guardados.', $html );

		unset( $_GET['settings-updated'] );
		set_transient( 'convoca_assistant_ajustes_acotados', array( 'search_max_results' ), 60 );
		$html = $this->pantalla( 'render_settings' );
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'search_max_results', $html, 'dice qué ajuste se ha acotado en vez de hacerlo en silencio' );
		$this->assertFalse( get_transient( 'convoca_assistant_ajustes_acotados' ), 'el aviso se muestra una vez' );
	}

	/**
	 * El sanitize apunta los ajustes que ha tenido que acotar.
	 */
	public function test_el_sanitize_apunta_los_ajustes_acotados(): void {
		$salida = Settings::sanitize( array( 'search_max_results' => 999 ) );

		$this->assertSame( 100, $salida['search_max_results'] );
		$this->assertContains( 'search_max_results', (array) get_transient( 'convoca_assistant_ajustes_acotados' ) );
	}

	/**
	 * Un único sitio por ajuste: fuentes y pesos viven en Conocimiento (assistant#110).
	 */
	public function test_ajustes_no_duplica_fuentes_ni_pesos_de_conocimiento(): void {
		$ajustes = $this->pantalla( 'render_settings' );

		$this->assertStringNotContainsString( 'convoca_assistant_settings[source_page]', $ajustes, 'las fuentes activas se editan en Conocimiento' );
		$this->assertStringNotContainsString( 'convoca_assistant_settings[weight_page]', $ajustes, 'los pesos también' );
		$this->assertStringContainsString( 'page=convoca-assistant-knowledge', $ajustes, 'y Ajustes enlaza a Conocimiento' );

		$conocimiento = $this->pantalla( 'render_knowledge' );
		$this->assertStringContainsString( 'convoca_assistant_settings[source_page]', $conocimiento );
		$this->assertStringContainsString( 'convoca_assistant_settings[weight_page]', $conocimiento );
	}

	/**
	 * La pantalla de Ajustes pliega lo avanzado y no muestra notas internas (assistant#111).
	 *
	 * Prioridad de respuesta y Contacto viven dentro de «Avanzado» (plegado): con ellos fuera,
	 * la pantalla medía 2,8 pantallas de alto (decisión de Mika en la ronda 2).
	 */
	public function test_ajustes_pliega_lo_avanzado_y_no_muestra_notas_internas(): void {
		$html = $this->pantalla( 'render_settings' );

		$this->assertStringContainsString( '<details', $html, 'lo avanzado va plegado' );
		$this->assertStringContainsString( 'Avanzado', $html );
		$this->assertStringNotContainsString( 'nDCG', $html, 'no se citan mediciones internas en la UI' );
		$this->assertStringNotContainsString( 'revisión del set', $html );
		$this->assertStringNotContainsString( 'en pruebas: mide mejor', $html );

		foreach ( array( 'search_engine', 'search_bm25_k1', 'search_rerank_weight', 'search_fuse_threshold', 'weights_fuzzy', 'direct_threshold' ) as $campo ) {
			$this->assertStringContainsString( 'convoca_assistant_settings[' . $campo . ']', $html, 'sigue siendo posible cambiar ' . $campo );
		}

		// Prioridad y Contacto, dentro del bloque plegado (y no antes de él).
		$this->assertSame( 1, preg_match( '/<details\b([^>]*)>(.*?)<\/details>/s', $html, $bloque ), 'falta el bloque Avanzado' );
		$this->assertStringNotContainsString( 'open', $bloque[1], 'Avanzado tiene que salir plegado por defecto' );

		$antes = substr( $html, 0, (int) strpos( $html, '<details' ) );
		foreach ( array( 'priority_types', 'priority_boost', 'answer_max_length', 'contact_email', 'contact_phone', 'contact_whatsapp' ) as $campo ) {
			$nombre = 'convoca_assistant_settings[' . $campo . ']';
			$this->assertStringNotContainsString( $nombre, $antes, $campo . ' debe estar plegado en Avanzado, no a la vista' );
			$this->assertStringContainsString( $nombre, $bloque[2], 'sigue siendo posible cambiar ' . $campo . ' dentro de Avanzado' );
		}
		$this->assertStringContainsString( 'Prioridad de respuesta', $bloque[2] );
		$this->assertStringContainsString( 'Contacto cuando no hay respuesta', $bloque[2] );
	}

	/**
	 * Títulos, columnas y menús en el mismo idioma y con el mismo nombre (assistant#113).
	 */
	public function test_textos_del_panel_y_readme_en_castellano(): void {
		$dashboard = $this->pantalla( 'render_dashboard' );
		$this->assertStringContainsString( 'Convoca Assistant — Resumen', $dashboard );
		$this->assertStringNotContainsString( 'Dashboard', $dashboard );
		$this->assertStringContainsString( 'Consultas más frecuentes', $dashboard );

		$analytics = $this->pantalla( 'render_analytics' );
		$this->assertStringContainsString( '<h1>Estadísticas</h1>', $analytics );
		$this->assertStringNotContainsString( '>Analytics<', $analytics );
		$this->assertStringContainsString( 'Puntuación', $analytics );
		$this->assertStringContainsString( 'Clic', $analytics );

		$synonyms = $this->pantalla( 'render_synonyms' );
		$this->assertStringContainsString( 'Palabras vacías', $synonyms );
		$this->assertStringNotContainsString( 'Stop Words', $synonyms );

		$tools = $this->pantalla( 'render_tools' );
		$this->assertStringContainsString( 'Depuración', $tools );
		$this->assertStringContainsString( 'Modo de depuración', $tools );
		$this->assertStringNotContainsString( '<h2>Debug</h2>', $tools );

		$readme = (string) file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' );
		$this->assertStringContainsString( 'Convoca Assistant > Ajustes', $readme );
		$this->assertStringContainsString( 'Convoca Assistant > Conocimiento', $readme );
		$this->assertStringNotContainsString( 'Convoca Assistant > Settings', $readme );
		$this->assertStringNotContainsString( 'Convoca Assistant > Knowledge', $readme );
		$this->assertStringNotContainsString( '== Screenshots ==', $readme, 'no se prometen capturas que no están en el repo' );
	}

	/**
	 * Regenerar índice anuncia el resultado y la tabla tiene ids para refrescarse (assistant#114).
	 */
	public function test_regenerar_indice_anuncia_y_la_tabla_tiene_ids(): void {
		$dashboard = $this->pantalla( 'render_dashboard' );
		$this->assertMatchesRegularExpression( '/id="convoca-rebuild-msg"[^>]*role="status"[^>]*aria-live="polite"/', $dashboard );
		foreach ( array( 'convoca-index-status', 'convoca-index-total', 'convoca-index-size', 'convoca-index-generated', 'convoca-index-hash' ) as $id ) {
			$this->assertStringContainsString( 'id="' . $id . '"', $dashboard, 'el JS refresca la tabla sin recargar: falta ' . $id );
		}

		$tools = $this->pantalla( 'render_tools' );
		$this->assertMatchesRegularExpression( '/id="convoca-tools-msg"[^>]*role="status"[^>]*aria-live="polite"/', $tools );
	}

	/**
	 * Tablas con caption y scope, y «Últimas consultas» dice su rango (assistant#115).
	 */
	public function test_tablas_de_consultas_con_caption_scope_y_rango(): void {
		$unanswered = $this->pantalla( 'render_unanswered' );
		$this->assertStringContainsString( '<caption', $unanswered );
		$this->assertStringContainsString( 'scope="col"', $unanswered );

		$analytics = $this->pantalla( 'render_analytics' );
		$this->assertStringContainsString( '<caption', $analytics );
		$this->assertStringContainsString( 'scope="col"', $analytics );
		$this->assertStringContainsString( '20 más recientes, sin límite de fecha', $analytics );
	}

	/**
	 * Sinónimos avisa del término vacío y de la actualización (assistant#118).
	 */
	public function test_sinonimos_avisa_de_termino_vacio_y_actualizacion(): void {
		$_GET['error'] = 'empty_term';
		$html = $this->pantalla( 'render_synonyms' );
		$this->assertStringContainsString( 'Escribe un término para el sinónimo.', $html );

		unset( $_GET['error'] );
		$_GET['updated'] = '1';
		$html = $this->pantalla( 'render_synonyms' );
		$this->assertStringContainsString( 'Sinónimo actualizado.', $html );
	}
}
