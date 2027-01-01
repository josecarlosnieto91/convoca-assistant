<?php

/**
 * La activación registra los CPT antes de vaciar reglas e indexar (assistant#87, #88).
 *
 * En la petición real de activación `init` ya se disparó, así que los CPT que `Knowledge_Base`
 * engancha allí no existen: el índice salía sin las FAQs del paquete de arranque y
 * `flush_rewrite_rules()` guardaba las reglas sin `/faq/` ni `/knowledge-base/`. Estas pruebas
 * reproducen ese orden (sin disparar `init`) y comprueban qué hay registrado en cada momento.
 *
 * @package Convoca\Assistant\Tests
 */

namespace Convoca\Assistant\Tests;

use Convoca\Assistant\Indexer;
use Convoca\Assistant\Installer;
use Convoca\Assistant\Provider_Registry;
use PHPUnit\Framework\TestCase;

class ActivacionIndiceTest extends TestCase
{
	/**
	 * Directorio del índice.
	 *
	 * @return string
	 */
	private function dir(): string
	{
		return CONVOCA_ASSISTANT_INDEX_DIR;
	}

	/**
	 * Estado limpio: nada registrado (como en la petición de activación).
	 */
	protected function setUp(): void
	{
		$GLOBALS['_assistant_options']       = [];
		$GLOBALS['_assistant_transients']    = [];
		$GLOBALS['convoca_as_tipos']         = [];
		$GLOBALS['convoca_as_taxonomias']    = [];
		$GLOBALS['convoca_as_tipos_registrados'] = array( 'post', 'page' );
		$GLOBALS['convoca_as_flush']         = [];
		$GLOBALS['convoca_as_filtros']       = [];
		$GLOBALS['convoca_as_posts']         = [];
		$GLOBALS['convoca_as_insertados']    = [];
		$GLOBALS['convoca_as_pantalla']      = null;

		// Provider_Registry cachea las instancias: para que vea los CPT recién registrados, se vacía.
		$ref = new \ReflectionProperty( Provider_Registry::class, 'providers' );
		$ref->setValue( null, null );
	}

	/**
	 * Deja el índice limpio para no contagiar a otras pruebas.
	 */
	protected function tearDown(): void
	{
		Indexer::clear_index_files();
		foreach ( array( 'graph.json', 'graph.lock', 'index.lock' ) as $fichero ) {
			$ruta = $this->dir() . $fichero;
			if ( file_exists( $ruta ) ) {
				unlink( $ruta );
			}
		}
		$ref = new \ReflectionProperty( Provider_Registry::class, 'providers' );
		$ref->setValue( null, null );

		$GLOBALS['convoca_as_tipos_registrados'] = array( 'post', 'page' );
		$GLOBALS['convoca_as_tipos']             = [];
		$GLOBALS['convoca_as_taxonomias']        = [];
		$GLOBALS['convoca_as_flush']             = [];
		$GLOBALS['convoca_as_filtros']           = [];
		$GLOBALS['convoca_as_posts']             = [];
		$GLOBALS['convoca_as_insertados']        = [];
		$GLOBALS['_assistant_options']           = [];
		$GLOBALS['_assistant_transients']        = [];
		$GLOBALS['_assistant_meta']              = [];
	}

	/**
	 * ¿Estaban registrados los CPT cuando el indexador fue a buscar entradas?
	 *
	 * Sin ellos `Provider_Registry::get_active()` dejaba fuera FAQ y KB, así que las seis FAQs que
	 * el propio plugin crea en la activación no entraban en `index.json` y el índice quedaba
	 * marcado como al día (`maybe_regenerate()` contestaba «Index is up to date.»).
	 */
	public function test_la_activacion_registra_los_cpt_antes_de_indexar(): void
	{
		$visto = [];
		$GLOBALS['convoca_as_filtros']['convoca_assistant/index_data'] = array(
			static function ( $entradas ) use ( &$visto ) {
				$visto = array(
					'faq' => post_type_exists( 'convoca_faq' ),
					'kb'  => post_type_exists( 'convoca_kb' ),
				);
				return $entradas;
			},
		);

		Installer::activate();

		$this->assertSame(
			array( 'faq' => true, 'kb' => true ),
			$visto,
			'cuando el indexador recorre las fuentes, los CPT de FAQ y KB tienen que existir'
		);
		$this->assertArrayHasKey( 'convoca_faq', $GLOBALS['convoca_as_tipos'] );
		$this->assertArrayHasKey( 'convoca_kb', $GLOBALS['convoca_as_tipos'] );
		$this->assertArrayHasKey( 'convoca_faq_cat', $GLOBALS['convoca_as_taxonomias'] );
		$this->assertArrayHasKey( 'convoca_kb_cat', $GLOBALS['convoca_as_taxonomias'] );
	}

	/**
	 * El vaciado de reglas de reescritura ocurre con los CPT ya registrados.
	 *
	 * `flush_rewrite_rules()` guarda en la opción `rewrite_rules` lo que haya registrado en ese
	 * momento: si se llama antes de registrar FAQ y KB, las reglas de `/faq/` y `/knowledge-base/`
	 * desaparecen y dan 404 hasta que alguien guarda Enlaces permanentes (assistant#88).
	 */
	public function test_el_vaciado_de_reglas_ve_los_cpt_registrados(): void
	{
		Installer::activate();

		$this->assertNotEmpty( $GLOBALS['convoca_as_flush'], 'la activación tiene que vaciar las reglas' );
		$ultimo = end( $GLOBALS['convoca_as_flush'] );

		$this->assertContains( 'convoca_faq', $ultimo, 'las reglas de /faq/ se guardan si el CPT existe al vaciar' );
		$this->assertContains( 'convoca_kb', $ultimo, 'y las de /knowledge-base/' );
	}

	/**
	 * Y con los CPT dentro, los proveedores de FAQ y KB quedan activos al indexar.
	 */
	public function test_los_proveedores_de_faq_y_kb_quedan_activos_al_activar(): void
	{
		$activos = [];
		$GLOBALS['convoca_as_filtros']['convoca_assistant/index_data'] = array(
			static function ( $entradas ) use ( &$activos ) {
				$activos = array_keys( Provider_Registry::get_active() );
				return $entradas;
			},
		);

		Installer::activate();

		$this->assertContains( 'convoca_faq', $activos, 'el proveedor de FAQ tiene que estar activo al indexar en la activación' );
		$this->assertContains( 'convoca_kb', $activos, 'y el de la base de conocimiento' );
	}
}
