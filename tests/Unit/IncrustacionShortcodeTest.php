<?php

/**
 * El shortcode embebido no anida dos role="dialog" y el CSS respeta `hidden` (assistant#102).
 *
 * @package Convoca\Assistant\Tests
 */

namespace Convoca\Assistant\Tests;

use Convoca\Assistant\Widget;
use PHPUnit\Framework\TestCase;

class IncrustacionShortcodeTest extends TestCase
{
	protected function tearDown(): void
	{
		$GLOBALS['_assistant_options'] = [];
	}

	/**
	 * El contenedor del shortcode es neutro: el único diálogo es el interno del chat.
	 */
	public function test_el_shortcode_no_anida_dos_dialogos(): void
	{
		$html = Widget::shortcode( array(), '' );

		$this->assertStringContainsString( 'convoca-assistant-inline', $html );
		$this->assertStringNotContainsString( 'role="dialog"', $html, 'el diálogo con nombre es el #convoca-chat-container, no el envoltorio' );
		$this->assertStringNotContainsString( 'aria-label=', $html, 'el nombre accesible vive en el diálogo interno' );
	}

	/**
	 * La regla que hace ganar a `hidden` sobre `.convoca-assistant-toggle { display: flex }`.
	 */
	public function test_el_css_oculta_el_boton_cuando_lleva_hidden(): void
	{
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/assistant-widget.css' );

		$this->assertMatchesRegularExpression(
			'/\.convoca-assistant-toggle\[hidden\]\s*\{\s*display:\s*none;/',
			$css,
			'sin esta regla el botón flotante se ve encima del chat embebido'
		);
	}
}
