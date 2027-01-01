<?php

/**
 * Las aristas por categoría de FAQ y KB llegan al grafo (assistant#94).
 *
 * `FAQ_Provider` y `KB_Provider` heredaban el `get_relations_bulk()` de entradas, que solo mira
 * `category`/`post_tag` (vacías en esos CPT) y devuelve un array con clave para cada id: como la
 * clave existía siempre, `Provider_Registry::collect_relations()` nunca llamaba a su
 * `get_relations()` y las aristas `same_faq_category`/`same_kb_category` eran código muerto.
 *
 * @package Convoca\Assistant\Tests
 */

namespace Convoca\Assistant\Tests;

use Convoca\Assistant\Graph_Builder;
use Convoca\Assistant\Indexer;
use Convoca\Assistant\Provider_Registry;
use Convoca\Assistant\Providers\FAQ_Provider;
use Convoca\Assistant\Providers\KB_Provider;
use PHPUnit\Framework\TestCase;

class RelacionesDeCategoriaTest extends TestCase
{
	protected function setUp(): void
	{
		$GLOBALS['_assistant_options']           = array( 'convoca_assistant_settings' => array(
			'source_convoca_faq' => true,
			'source_convoca_kb'  => true,
		) );
		$GLOBALS['_assistant_transients']        = array();
		$GLOBALS['convoca_as_tipos_registrados'] = array( 'post', 'page', 'convoca_faq', 'convoca_kb' );
		$GLOBALS['convoca_as_terminos']          = array();
		$GLOBALS['convoca_as_posts']             = array();
		$GLOBALS['_assistant_meta']              = array();
		$GLOBALS['convoca_as_filtros']           = array();
	}

	protected function tearDown(): void
	{
		Indexer::clear_index_files();
		foreach ( array( 'graph.json', 'index.lock' ) as $fichero ) {
			if ( file_exists( CONVOCA_ASSISTANT_INDEX_DIR . $fichero ) ) {
				unlink( CONVOCA_ASSISTANT_INDEX_DIR . $fichero );
			}
		}
		$GLOBALS['convoca_as_terminos']          = array();
		$GLOBALS['convoca_as_posts']             = array();
		$GLOBALS['_assistant_meta']              = array();
		$GLOBALS['_assistant_options']           = array();
		$GLOBALS['convoca_as_tipos_registrados'] = array( 'post', 'page' );
	}

	/**
	 * Registra proveedores concretos en el registro (la propiedad es privada).
	 *
	 * @param array<string, object> $providers Proveedores.
	 */
	private function sembrar_proveedores( array $providers ): void {
		$prop = new \ReflectionProperty( Provider_Registry::class, 'providers' );
		$prop->setValue( null, $providers );
	}

	/**
	 * Un post de un CPT para el doble de WP_Query.
	 *
	 * @param int    $id   Identificador.
	 * @param string $tipo Tipo.
	 * @return \WP_Post
	 */
	private function post( int $id, string $tipo ): \WP_Post {
		$post            = new \WP_Post();
		$post->ID        = $id;
		$post->post_type = $tipo;
		$post->post_status = 'publish';
		$post->post_title  = 'Entrada ' . $id;

		return $post;
	}

	/**
	 * Dos FAQs de la misma categoría producen `same_faq_category` y no la cadena `same_type`.
	 */
	public function test_dos_faq_de_la_misma_categoria_se_relacionan_por_categoria(): void
	{
		$GLOBALS['convoca_as_posts']['convoca_faq']        = array( $this->post( 101, 'convoca_faq' ), $this->post( 102, 'convoca_faq' ) );
		$GLOBALS['convoca_as_terminos'][101]['convoca_faq_cat'] = array( (object) array( 'term_id' => 3, 'name' => 'Socios' ) );
		$GLOBALS['convoca_as_terminos'][102]['convoca_faq_cat'] = array( (object) array( 'term_id' => 3, 'name' => 'Socios' ) );

		$this->sembrar_proveedores( array( 'convoca_faq' => new FAQ_Provider() ) );

		$aristas = Provider_Registry::collect_relations();

		$tipos = array_column( $aristas, 'type' );
		$this->assertContains( 'same_faq_category', $tipos, 'la relación por categoría de FAQ tiene que llegar al grafo' );

		$deCategoria = array_values( array_filter( $aristas, static fn( $a ) => 'same_faq_category' === $a['type'] ) );
		$this->assertSame( 101, (int) $deCategoria[0]['from'] );
		$this->assertSame( 102, (int) $deCategoria[0]['to'] );
		$this->assertSame( 0.3, (float) $deCategoria[0]['weight'] );

		// En Graph_Builder, una FAQ con aristas de proveedor ya no recibe la cadena same_type.
		if ( ! is_dir( CONVOCA_ASSISTANT_INDEX_DIR ) ) {
			mkdir( CONVOCA_ASSISTANT_INDEX_DIR, 0777, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		}
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			CONVOCA_ASSISTANT_INDEX_DIR . 'index.json',
			(string) json_encode(
				array(
					'entries' => array(
						array( 'id' => 101, 'type' => 'convoca_faq' ),
						array( 'id' => 102, 'type' => 'convoca_faq' ),
					),
				)
			)
		);

		$grafo = Graph_Builder::build();
		$tipos = array_column( $grafo['edges'], 'type' );

		$this->assertContains( 'same_faq_category', $tipos );
		$this->assertNotContains( 'same_type_convoca_faq', $tipos, 'ya tiene aristas de su proveedor: no se añade la cadena de respaldo' );
	}

	/**
	 * Lo mismo para dos artículos de KB en la misma categoría.
	 */
	public function test_dos_kb_de_la_misma_categoria_se_relacionan_por_categoria(): void
	{
		$GLOBALS['convoca_as_posts']['convoca_kb']              = array( $this->post( 201, 'convoca_kb' ), $this->post( 202, 'convoca_kb' ) );
		$GLOBALS['convoca_as_terminos'][201]['convoca_kb_cat'] = array( (object) array( 'term_id' => 9, 'name' => 'Estatutos' ) );
		$GLOBALS['convoca_as_terminos'][202]['convoca_kb_cat'] = array( (object) array( 'term_id' => 9, 'name' => 'Estatutos' ) );

		$this->sembrar_proveedores( array( 'convoca_kb' => new KB_Provider() ) );

		$aristas = Provider_Registry::collect_relations();
		$tipos   = array_column( $aristas, 'type' );

		$this->assertContains( 'same_kb_category', $tipos, 'la relación por categoría de KB tiene que llegar al grafo' );
	}
}
