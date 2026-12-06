<?php

/**
 * Los sinónimos importados se limpian como los del formulario.
 *
 * `convoca_assistant_synonyms` acaba en el índice público y en el JS del widget; la importación la
 * escribía tal cual venía en el fichero (assistant#36).
 */

namespace Convoca\Assistant\Tests;

use Convoca\Assistant\Export_Import;
use Convoca\Assistant\Synonyms;
use PHPUnit\Framework\TestCase;

class SinonimosImportadosTest extends TestCase
{
    protected function setUp(): void
    {
        delete_option('convoca_assistant_synonyms');
    }

    protected function tearDown(): void
    {
        delete_option('convoca_assistant_synonyms');
    }

    /**
     * Llama a un método privado de la importación.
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
     * Lo que no es un mapa de cadenas no pasa.
     */
    public function test_normalizar_quita_lo_que_no_es_texto(): void
    {
        $limpio = Synonyms::normalizar([
            'hola'   => ['saludos', 'buenas'],
            'numero' => [7, 'x'],
            'html'   => ['<script>alert(1)</script>'],
            'vacio'  => [],
            'mixto'  => ['ok', ['array'], 42],
        ]);

        $this->assertSame(['saludos', 'buenas'], $limpio['hola']);
        $this->assertArrayNotHasKey('vacio', $limpio, 'un término sin sinónimos no se guarda');
        $this->assertSame(['ok', '42'], $limpio['mixto'], 'el array interior no se cuela; el número sí');
        $this->assertSame(['7', 'x'], $limpio['numero'], 'los números se convierten en texto');
    }

    /**
     * El HTML no llega a la salida del widget.
     */
    public function test_normalizar_quita_el_html(): void
    {
        $limpio = Synonyms::normalizar(['x' => ['<b>negrita</b>']]);

        $this->assertStringNotContainsString('<', $limpio['x'][0]);
        $this->assertStringContainsString('negrita', $limpio['x'][0]);
    }

    /**
     * Topes: un fichero no puede hinchar la opción.
     */
    public function test_normalizar_pone_topes(): void
    {
        $grande = [];
        for ($i = 0; $i < 500; $i++) {
            $grande["t$i"] = ['sinonimo'];
        }
        $this->assertCount(200, Synonyms::normalizar($grande), 'tope de términos');

        $muchos = ['x' => []];
        for ($i = 0; $i < 100; $i++) {
            $muchos['x'][] = "s$i";
        }
        $this->assertCount(20, Synonyms::normalizar($muchos)['x'], 'tope por término');

        $largo = Synonyms::normalizar(['x' => [str_repeat('a', 200)]]);
        $this->assertSame(60, mb_strlen($largo['x'][0]), 'tope de longitud');
    }

    /**
     * Y la importación usa esa limpieza, no la escritura directa.
     */
    public function test_la_importacion_normaliza(): void
    {
        $this->privado('import_knowledge', [[
            'synonyms' => [
                'coche' => ['<b>automóvil</b>', ['array']],
                'moto'  => 'no es una lista',
            ],
        ]]);

        $guardado = get_option('convoca_assistant_synonyms');

        $this->assertIsArray($guardado);
        $this->assertArrayHasKey('coche', $guardado);
        $this->assertArrayNotHasKey('moto', $guardado, 'un valor que no es lista se descarta');
        $this->assertStringNotContainsString('<', $guardado['coche'][0]);
    }
}
