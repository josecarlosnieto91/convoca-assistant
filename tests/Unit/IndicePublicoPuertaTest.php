<?php

/**
 * El índice público solo lleva contenido público.
 *
 * `index.json` se sirve desde `uploads/` sin sesión: todo lo que entre es descargable. Los
 * proveedores piden `post_status = publish`, pero son varios y pueden ser de fuera; la puerta única
 * va en `Provider_Registry::collect_entries()` (assistant#38).
 */

namespace Convoca\Assistant\Tests;

use Convoca\Assistant\Provider_Registry;
use PHPUnit\Framework\TestCase;

class IndicePublicoPuertaTest extends TestCase
{
    /**
     * Un post con estado y contraseña.
     *
     * @param int    $id      ID.
     * @param string $estado  post_status.
     * @param string $password post_password.
     * @return \WP_Post
     */
    private function post(int $id, string $estado, string $password = ''): \WP_Post
    {
        $post = new \WP_Post();
        $post->ID = $id;
        $post->post_status = $estado;
        $post->post_password = $password;
        $post->post_type = 'post';
        $post->post_title = "Entrada $id";

        return $post;
    }

    /**
     * Llama al método privado.
     *
     * @param string $metodo Método.
     * @param array  $args   Argumentos.
     * @return mixed
     */
    private function privado(string $metodo, array $args = [])
    {
        $ref = new \ReflectionMethod(Provider_Registry::class, $metodo);

        return $ref->invokeArgs(null, $args);
    }

    protected function setUp(): void
    {
        $GLOBALS['convoca_as_posts'] = [];
    }

    protected function tearDown(): void
    {
        $GLOBALS['convoca_as_posts'] = [];
    }

    /**
     * Una entrada publicada pasa.
     */
    public function test_una_entrada_publicada_pasa(): void
    {
        $GLOBALS['convoca_as_posts'][10] = $this->post(10, 'publish');

        $this->assertTrue($this->privado('entrada_publica', [['id' => 10, 'title' => 'Hola']]));
    }

    /**
     * Un borrador no se publica en el índice.
     */
    public function test_un_borrador_no_pasa(): void
    {
        $GLOBALS['convoca_as_posts'][11] = $this->post(11, 'draft');

        $this->assertFalse($this->privado('entrada_publica', [['id' => 11, 'title' => 'Borrador']]));
    }

    /**
     * Una entrada privada tampoco.
     */
    public function test_una_privada_no_pasa(): void
    {
        $GLOBALS['convoca_as_posts'][12] = $this->post(12, 'private');

        $this->assertFalse($this->privado('entrada_publica', [['id' => 12, 'title' => 'Privada']]));
    }

    /**
     * Ni una publicada con contraseña: el contenido no es público aunque el estado sí.
     */
    public function test_una_protegida_por_contrasena_no_pasa(): void
    {
        $GLOBALS['convoca_as_posts'][13] = $this->post(13, 'publish', 'clave');

        $this->assertFalse($this->privado('entrada_publica', [['id' => 13, 'title' => 'Con clave']]));
    }

    /**
     * Una entrada sin post detrás (sintética) la decide su proveedor, no esta puerta.
     */
    public function test_una_entrada_sin_post_pasa(): void
    {
        $this->assertTrue($this->privado('entrada_publica', [['id' => 0, 'title' => 'FAQ']]));
    }

    /**
     * Y la puerta está enganchada en la recopilación.
     */
    public function test_la_recopilacion_usa_la_puerta(): void
    {
        $fuente = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/Provider_Registry.php');

        $pos = strpos($fuente, 'foreach ( $provider_entries as $entry )');
        $this->assertNotFalse($pos);

        $bloque = substr($fuente, $pos, 400);
        $this->assertStringContainsString('entrada_publica( $entry )', $bloque);
    }
}
