<?php

/**
 * graph.json se pide con la versión del índice (assistant#92).
 *
 * @package Convoca\Assistant\Tests
 */

namespace Convoca\Assistant\Tests;

use Convoca\Assistant\Indexer;
use PHPUnit\Framework\TestCase;

class GrafoCacheBusterTest extends TestCase
{
	protected function setUp(): void
	{
		$GLOBALS['_assistant_options'] = [];
	}

	protected function tearDown(): void
	{
		$GLOBALS['_assistant_options'] = [];
	}

	/**
	 * La URL del grafo lleva el mismo `?v=` de 8 caracteres que la del índice.
	 */
	public function test_la_url_del_grafo_lleva_la_version_del_indice(): void
	{
		$GLOBALS['_assistant_options']['convoca_assistant_index_hash'] = 'abcdef0123456789';

		$url = Indexer::get_graph_url();

		$this->assertStringContainsString( 'graph.json', $url );
		$this->assertStringContainsString( 'v=abcdef01', $url, 'la misma versión que get_index_url() para invalidar la caché' );

		$GLOBALS['_assistant_options']['convoca_assistant_index_hash'] = 'abcdef0123456789';
		$this->assertStringContainsString( 'v=abcdef01', Indexer::get_index_url() );
	}

	/**
	 * Sin hash, la URL va limpia.
	 */
	public function test_sin_hash_no_inventa_version(): void
	{
		$this->assertStringNotContainsString( 'v=', Indexer::get_graph_url() );
	}
}
