<?php

/**
 * Guardar ajustes ensucia el índice (assistant#89).
 *
 * Cambiar una fuente activa, un peso por tipo o la longitud del contenido cambia lo que debe haber
 * en `index.json`, pero nada marcaba el índice como sucio: el asistente seguía sirviendo entradas
 * de una fuente recién apagada hasta que alguien pulsaba «Regenerar índice».
 *
 * @package Convoca\Assistant\Tests
 */

namespace Convoca\Assistant\Tests;

use Convoca\Assistant\Export_Import;
use Convoca\Assistant\Indexer;
use PHPUnit\Framework\TestCase;

class AjustesEnsucianIndiceTest extends TestCase
{
	protected function setUp(): void
	{
		$GLOBALS['_assistant_options']    = [];
		$GLOBALS['_assistant_transients'] = [];
		$GLOBALS['_assistant_cron']       = [];
		$GLOBALS['convoca_as_acciones']       = [];
		$GLOBALS['convoca_as_acciones_lista'] = [];
		$GLOBALS['convoca_as_filtros']    = [];
	}

	protected function tearDown(): void
	{
		$GLOBALS['_assistant_options']    = [];
		$GLOBALS['_assistant_transients'] = [];
		$GLOBALS['_assistant_cron']       = [];
		$GLOBALS['convoca_as_acciones']       = [];
		$GLOBALS['convoca_as_acciones_lista'] = [];
		$GLOBALS['convoca_as_filtros']    = [];
	}

	/**
	 * Indexer::init() engancha el guardado del option que comparten las tres pantallas.
	 */
	public function test_guardar_ajustes_engancha_mark_dirty(): void
	{
		Indexer::init();

		$enganchados = $GLOBALS['convoca_as_acciones_lista']['update_option_convoca_assistant_settings'] ?? [];

		$this->assertContains(
			array( Indexer::class, 'mark_dirty' ),
			$enganchados,
			'update_option(convoca_assistant_settings) tiene que marcar el índice sucio'
		);
	}

	/**
	 * Importar un JSON de ajustes también ensucia: no pasa por el formulario.
	 */
	public function test_importar_ajustes_deja_el_indice_sucio(): void
	{
		$GLOBALS['convoca_as_posts']      = [];
		$GLOBALS['convoca_as_insertados'] = [];

		$ref = new \ReflectionMethod( Export_Import::class, 'import_settings' );
		$ref->invoke( null, array( 'settings' => array( 'widget_title' => 'Otro título' ) ) );

		$this->assertTrue( Indexer::is_dirty(), 'importar ajustes deja el índice pendiente de reconstruir' );
		$this->assertSame( 'Otro título', $GLOBALS['_assistant_options']['convoca_assistant_settings']['widget_title'] ?? null );
	}

	/**
	 * Y el guardado real del panel (Settings::set actualiza la misma opción) ensucia al pasar por
	 * el gancho: se simula el disparo de WordPress llamando a los callbacks enganchados.
	 */
	public function test_actualizar_el_option_por_el_panel_ensucia(): void
	{
		Indexer::init();
		Indexer::mark_dirty();
		delete_transient( 'convoca_assistant_index_dirty' );
		delete_transient( 'convoca_assistant_index_debounce' );

		$this->assertFalse( Indexer::is_dirty() );

		// Lo que hace WordPress con `update_option_{$option}`.
		$callbacks = $GLOBALS['convoca_as_acciones_lista']['update_option_convoca_assistant_settings'] ?? [];
		foreach ( $callbacks as $callback ) {
			call_user_func( $callback, array(), array( 'source_page' => false ) );
		}

		$this->assertTrue( Indexer::is_dirty(), 'desactivar una fuente desde el panel tiene que marcar el índice sucio' );
	}
}
