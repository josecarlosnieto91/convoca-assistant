<?php

/**
 * Contraste en modo oscuro y tamaño del campo en móvil (assistant#106, #116).
 *
 * WCAG 2.x: un texto de 13 px necesita 4,5:1. El acento de TEXTO se separa de --convoca-primary
 * (que va de fondo con texto blanco): en oscuro #93c5fd sobre #1f2937 da 8,1:1.
 *
 * @package Convoca\Assistant\Tests
 */

namespace Convoca\Assistant\Tests;

use PHPUnit\Framework\TestCase;

class ContrasteCssTest extends TestCase
{
	/**
	 * Lee un fichero de assets.
	 *
	 * @param string $relativo Ruta relativa a assets/css.
	 * @return string
	 */
	private function css( string $relativo ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/' . $relativo );
	}

	/**
	 * Luminancia relativa WCAG.
	 *
	 * @param string $hex Color #rrggbb.
	 * @return float
	 */
	private function luminancia( string $hex ): float {
		$hex = ltrim( $hex, '#' );
		$rgb = array(
			hexdec( substr( $hex, 0, 2 ) ) / 255,
			hexdec( substr( $hex, 2, 2 ) ) / 255,
			hexdec( substr( $hex, 4, 2 ) ) / 255,
		);
		$lin = array_map(
			static fn( $c ) => $c <= 0.03928 ? $c / 12.92 : ( ( $c + 0.055 ) / 1.055 ) ** 2.4,
			$rgb
		);

		return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
	}

	/**
	 * Ratio de contraste WCAG entre dos colores.
	 *
	 * @param string $a Color.
	 * @param string $b Color.
	 * @return float
	 */
	private function contraste( string $a, string $b ): float {
		$la = $this->luminancia( $a );
		$lb = $this->luminancia( $b );

		return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
	}

	/**
	 * El modo oscuro aclara el acento de texto y los apagados.
	 */
	public function test_el_modo_oscuro_define_acento_y_muted_legibles(): void
	{
		$css = $this->css( 'assistant-widget.css' );
		$this->assertSame( 1, preg_match( '/@media \(prefers-color-scheme: dark\)\s*\{(.*?)\n\t\}/s', $css, $bloque ) );
		$this->assertSame( 1, preg_match( '/--convoca-accent-text:\s*(#[0-9a-fA-F]{6})/', $bloque[1], $acento ) );
		$this->assertSame( 1, preg_match( '/--convoca-muted:\s*(#[0-9a-fA-F]{6})/', $bloque[1], $muted ) );

		$this->assertGreaterThanOrEqual( 4.5, $this->contraste( $acento[1], '#1f2937' ), 'acento sobre el fondo del chat' );
		$this->assertGreaterThanOrEqual( 4.5, $this->contraste( $acento[1], '#374151' ), 'acento sobre la burbuja del bot' );
		$this->assertGreaterThanOrEqual( 4.5, $this->contraste( $muted[1], '#1f2937' ), 'textos apagados sobre el fondo' );
		$this->assertGreaterThanOrEqual( 4.5, $this->contraste( $muted[1], '#374151' ), 'acciones y etiquetas sobre la burbuja' );
	}

	/**
	 * Los enlaces y chips de texto usan el acento de texto, no el color de fondo.
	 */
	public function test_el_texto_de_acento_no_usa_el_primario(): void
	{
		foreach ( array( 'assistant-widget.css', 'assistant-chat.css' ) as $fichero ) {
			$this->assertDoesNotMatchRegularExpression(
				'/(?<![-a-z])color:\s*var\(--convoca-primary\)/',
				$this->css( $fichero ),
				$fichero . ': el primario es para fondos con texto blanco; para texto va --convoca-accent-text'
			);
		}

		$this->assertStringContainsString( '.convoca-suggestion-chip', $this->css( 'assistant-widget.css' ) );
		$this->assertStringContainsString( 'color: var(--convoca-accent-text);', $this->css( 'assistant-chat.css' ) );
	}

	/**
	 * El campo del chat mide 16 px (iOS no hace zoom al enfocar).
	 */
	public function test_el_input_del_chat_mide_16px(): void
	{
		$css = $this->css( 'assistant-chat.css' );
		$this->assertSame( 1, preg_match( '/\.convoca-chat-input\s*\{[^}]*font-size:\s*16px;/s', $css ) );
	}

	/**
	 * El selector de fichero de Herramientas no desborda.
	 */
	public function test_el_input_de_fichero_tiene_max_width(): void
	{
		$css = $this->css( 'admin-assistant.css' );
		$this->assertSame( 1, preg_match( '/\.convoca-assistant-admin input\[type="file"\]\s*\{\s*max-width:\s*100%;/', $css ) );
	}

	/**
	 * Estados del índice y vacío del gráfico con contraste AA (assistant#107).
	 *
	 * «Sin datos todavía.» se pinta sobre el fondo #f0f0f1 del gráfico: con #6b7280 daba 4,24:1
	 * y axe lo marcaba como `color-contrast` serious. La plantilla del panel pinta los estados
	 * (#007a28, #8a5a00, #b32d2e) sobre blanco.
	 */
	public function test_el_vacio_del_grafico_y_los_estados_del_indice_pasan_aa(): void
	{
		$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/admin-assistant.js' );
		if ( ! preg_match( '/<p style="color:(#[0-9a-fA-F]{6});[^"]*">Sin datos todavía\./', $js, $vacio ) ) {
			$this->fail( 'No se encuentra el color de «Sin datos todavía.» en admin-assistant.js: si cambia el marcado, actualiza esta prueba.' );
		}
		$this->assertGreaterThanOrEqual( 4.5, $this->contraste( $vacio[1], '#f0f0f1' ), 'el vacío del gráfico tiene que pasar AA sobre #f0f0f1' );

		$plantilla = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/templates/admin-dashboard.php' );
		preg_match_all( '/color:(#[0-9a-fA-F]{6})/', $plantilla, $colores );
		foreach ( array_unique( $colores[1] ) as $color ) {
			$this->assertGreaterThanOrEqual( 4.5, $this->contraste( $color, '#ffffff' ), 'color del panel ' . $color . ' sobre blanco' );
		}
		foreach ( array( '#007a28', '#8a5a00', '#b32d2e' ) as $estado ) {
			$this->assertContains( $estado, $colores[1], 'falta el color de estado del índice ' . $estado );
			$this->assertGreaterThanOrEqual( 4.5, $this->contraste( $estado, '#ffffff' ), 'estado del índice ' . $estado . ' sobre blanco' );
		}
	}
}
