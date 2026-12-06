<?php

/**
 * La búsqueda pública tiene tope de coste.
 *
 * El coste es entradas × tokens y se puede provocar desde fuera: una consulta de miles de
 * caracteres, o muchas búsquedas seguidas para forzar la recarga del índice (assistant#59).
 */

namespace Convoca\Assistant\Tests;

use Convoca\Assistant\Searcher;
use PHPUnit\Framework\TestCase;

class CosteDeBusquedaTest extends TestCase
{
    /**
     * Llama a un método privado.
     *
     * @param string $metodo Método.
     * @param array  $args   Argumentos.
     * @return mixed
     */
    private function privado(string $metodo, array $args = [])
    {
        $ref = new \ReflectionMethod(Searcher::class, $metodo);

        return $ref->invokeArgs(null, $args);
    }

    /**
     * La consulta no puede traer cien tokens.
     */
    public function test_la_consulta_se_corta_a_diez_tokens(): void
    {
        $texto = implode(' ', array_map(static fn(int $i): string => "palabra$i", range(1, 60)));

        $tokens = $this->privado('tokenize', [$texto, ['de', 'la']]);

        $this->assertCount(10, $tokens);
        $this->assertSame('palabra1', $tokens[0]);
    }

    /**
     * El corte respeta las palabras vacías antes de contar.
     */
    public function test_el_corte_cuenta_solo_palabras_utiles(): void
    {
        $texto = 'de la ' . implode(' ', array_map(static fn(int $i): string => "t$i", range(1, 15)));

        $tokens = $this->privado('tokenize', [$texto, ['de', 'la']]);

        $this->assertCount(10, $tokens);
        $this->assertSame('t1', $tokens[0], 'las vacías no ocupan sitio');
    }

    /**
     * El índice se decodifica una sola vez por petición.
     */
    public function test_el_indice_se_guarda_en_memoria(): void
    {
        $fichero = CONVOCA_ASSISTANT_INDEX_DIR . 'index.json';
        if ( ! is_dir(CONVOCA_ASSISTANT_INDEX_DIR)) {
            mkdir(CONVOCA_ASSISTANT_INDEX_DIR, 0777, true);
        }

        file_put_contents($fichero, json_encode(['entries' => [['id' => 1]]]));
        Searcher::olvidar_indice();

        $this->assertSame([['id' => 1]], $this->privado('load_index')['entries'], 'la primera lectura va al fichero');

        // Se borra el fichero: si la segunda lectura sigue devolviendo datos, está en memoria.
        unlink($fichero);

        $this->assertSame([['id' => 1]], $this->privado('load_index')['entries'], 'la segunda no vuelve al disco');

        Searcher::olvidar_indice();

        $this->assertNull($this->privado('load_index'), 'y al olvidarlo, se lee de nuevo');
    }
}
