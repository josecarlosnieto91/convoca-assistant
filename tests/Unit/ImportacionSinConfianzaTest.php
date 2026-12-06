<?php

/**
 * La importación de FAQs y KB no se fía del fichero.
 *
 * Un JSON importado puede traer `title` como array (acaba «Array» en la portada), `content` como
 * objeto, o `status` inventado; y el defecto era `publish`, así que un borrador exportado volvía
 * publicado y entraba en el índice público (assistant#37).
 */

namespace Convoca\Assistant\Tests;

use Convoca\Assistant\Export_Import;
use PHPUnit\Framework\TestCase;

class ImportacionSinConfianzaTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['convoca_as_insertados'] = [];
        $GLOBALS['convoca_as_posts'] = [];
    }

    protected function tearDown(): void
    {
        $GLOBALS['convoca_as_insertados'] = [];
        $GLOBALS['convoca_as_posts'] = [];
    }

    /**
     * Llama a un método privado.
     *
     * @param string $metodo Método.
     * @param array  $args   Argumentos.
     * @return mixed
     */
    private function privado(string $metodo, array $args = [])
    {
        $ref = new \ReflectionMethod(Export_Import::class, $metodo);

        return $ref->invokeArgs(null, $args);
    }

    /**
     * Estados: solo los de la lista blanca; lo demás, borrador.
     */
    public function test_estado_solo_admite_la_lista_blanca(): void
    {
        $this->assertSame('publish', $this->privado('estado_de_importacion', ['publish']));
        $this->assertSame('draft', $this->privado('estado_de_importacion', ['draft']));
        $this->assertSame('private', $this->privado('estado_de_importacion', ['private']));
        $this->assertSame('pending', $this->privado('estado_de_importacion', ['pending']));

        $this->assertSame('draft', $this->privado('estado_de_importacion', ['']), 'sin estado, borrador');
        $this->assertSame('draft', $this->privado('estado_de_importacion', ['inherit']), 'un estado de WordPress que no toca');
        $this->assertSame('draft', $this->privado('estado_de_importacion', [['publish']]), 'un array no es un estado');
        $this->assertSame('draft', $this->privado('estado_de_importacion', [true]));
    }

    /**
     * Texto: solo cadenas (y números, que se convierten); el resto, vacío.
     */
    public function test_texto_rechaza_lo_que_no_es_texto(): void
    {
        $this->assertSame('Hola', $this->privado('texto_de_importacion', ['Hola']));
        $this->assertSame('42', $this->privado('texto_de_importacion', [42]));
        $this->assertSame('', $this->privado('texto_de_importacion', [['Hola']]), 'un array no es un título');
        $this->assertSame('', $this->privado('texto_de_importacion', [null]));
        $this->assertSame('', $this->privado('texto_de_importacion', [true]));
    }

    /**
     * Al importar de verdad, nada de lo raro llega al post.
     */
    public function test_importar_faqs_sanea_campos(): void
    {
        $this->privado('import_knowledge', [[
            'faqs' => [
                ['title' => ['Hola'], 'content' => 'x'],
                ['title' => 'Buena', 'content' => ['mala'], 'excerpt' => ['mala'], 'status' => 'publicado'],
            ],
        ]]);

        $insertados = array_values($GLOBALS['convoca_as_insertados']);

        $this->assertCount(1, $insertados, 'la FAQ con título array no se crea');
        $this->assertSame('Buena', $insertados[0]['post_title']);
        $this->assertSame('', $insertados[0]['post_content'], 'contenido array no se cuela');
        $this->assertSame('', $insertados[0]['post_excerpt']);
        $this->assertSame('draft', $insertados[0]['post_status'], 'un estado inventado cae a borrador');
    }

    /**
     * Y lo mismo con los artículos de la base de conocimiento.
     */
    public function test_importar_kb_sanea_campos(): void
    {
        $this->privado('import_knowledge', [[
            'kb' => [
                ['title' => 'Artículo', 'content' => 'Texto', 'status' => 'publish'],
                ['title' => '', 'content' => 'Sin título'],
            ],
        ]]);

        $insertados = array_values($GLOBALS['convoca_as_insertados']);

        $this->assertCount(1, $insertados);
        $this->assertSame('Artículo', $insertados[0]['post_title']);
        $this->assertSame('publish', $insertados[0]['post_status'], 'un estado válido se respeta');
    }
}
