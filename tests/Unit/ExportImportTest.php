<?php

/**
 * El exportador e importador de la base de conocimiento: `Export_Import` estaba al **0 %**
 * (187 statements), así que el trasvase de un sitio a otro —sinónimos, palabras vacías, FAQ,
 * artículos y ajustes— no tenía ni una prueba.
 *
 * `handle_export()` y `handle_import()` terminan en `exit` (mandan cabeceras y cortan), así que lo
 * que se ejercita aquí es lo que decide el contenido: los cuatro métodos de datos y las guardas
 * que se pueden alcanzar sin mandar cabeceras (permiso, nonce, tipo no válido, error de subida).
 */

namespace Convoca\Assistant\Tests;

use Convoca\Assistant\Export_Import;
use PHPUnit\Framework\TestCase;

if (!defined('CONVOCA_ASSISTANT_VERSION')) {
    define('CONVOCA_ASSISTANT_VERSION', '0.3.0');
}

class ExportImportTest extends TestCase
{
    protected function setUp(): void
    {
        // `is_uploaded_file()` es nativa y en CLI siempre dice que no: se fuerza por el filtro que
        // el plugin expone para eso.
        $GLOBALS['convoca_as_filtros']['convoca_assistant_fichero_subido'] = [
            static fn( $subido, $ruta ) => file_exists( (string) $ruta ),
        ];

        $GLOBALS['convoca_as_caps'] = ['manage_options' => true];
        $GLOBALS['convoca_as_nonce'] = true;
        $GLOBALS['convoca_as_posts'] = [];
        $GLOBALS['convoca_as_insertados'] = [];
        $GLOBALS['_assistant_meta'] = [];
        $GLOBALS['_assistant_options'] = [];
        $GLOBALS['convoca_as_redirect'] = null;
        unset($_GET, $_FILES);
    }

    protected function tearDown(): void
    {
        // Importar marca el índice como sucio: si se queda puesto, la siguiente prueba que
        // comprueba el estado del índice falla por culpa de ésta (medido: IndexerLegacyTest).
        delete_transient('convoca_assistant_index_dirty');
        delete_transient('convoca_assistant_index_debounce');
        unset(
            $GLOBALS['convoca_as_caps'],
            $GLOBALS['convoca_as_nonce'],
            $GLOBALS['convoca_as_posts'],
            $GLOBALS['convoca_as_insertados'],
            $GLOBALS['_assistant_meta'],
            $GLOBALS['convoca_as_redirect']
        );
        unset($_GET, $_FILES);
    }

    /**
     * Llama a un método privado del exportador.
     *
     * @param string $metodo Nombre del método.
     * @param array  $args   Argumentos.
     * @return mixed
     */
    private function privado(string $metodo, array $args = [])
    {
        $ref = new \ReflectionMethod(Export_Import::class, $metodo);

        return $ref->invokeArgs(null, $args);
    }

    /**
     * Un post falso para el doble de WP_Query.
     *
     * @param int                  $id      Identificador.
     * @param array<string, mixed> $campos  Título, contenido, extracto y estado.
     * @return object
     */
    private function post(int $id, array $campos = []): \WP_Post
    {
        $post               = new \WP_Post();
        $post->ID           = $id;
        $post->post_title   = $campos['title'] ?? 'Pregunta ' . $id;
        $post->post_content = $campos['content'] ?? 'Contenido ' . $id;
        $post->post_excerpt = $campos['excerpt'] ?? '';
        $post->post_status  = $campos['status'] ?? 'publish';

        return $post;
    }

    // ── las guardas ───────────────────────────────────────────────────────────────────

    public function test_sin_permiso_no_se_exporta(): void
    {
        $GLOBALS['convoca_as_caps'] = ['manage_options' => false];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No tienes permisos');

        Export_Import::handle_export();
    }

    public function test_sin_permiso_no_se_importa(): void
    {
        $GLOBALS['convoca_as_caps'] = ['manage_options' => false];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No tienes permisos');

        Export_Import::handle_import();
    }

    public function test_un_tipo_de_exportacion_inventado_no_se_sirve(): void
    {
        $_GET = ['type' => 'todo'];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Tipo de exportación no válido');

        Export_Import::handle_export();
    }

    /**
     * Ejecuta handle_import() en un proceso aparte y devuelve la URL de redirección.
     *
     * `import_error()` termina en `exit` (como antes `wp_die`), así que la única forma de
     * comprobar el efecto real —redirige a Herramientas con el mensaje— es en un hijo.
     *
     * @param array<string, mixed> $ficheros $_FILES a simular.
     * @return string Salida del proceso (incluye la URL de wp_safe_redirect).
     */
    private function importar_en_proceso(array $ficheros): string
    {
        $script = sys_get_temp_dir() . '/convoca-import-' . getmypid() . '-' . uniqid() . '.php';
        $payload = var_export($ficheros, true);
        file_put_contents(
            $script,
            '<?php' . "\n"
            . 'require ' . var_export(dirname(__DIR__) . '/bootstrap.php', true) . ';' . "\n"
            . '$GLOBALS["convoca_as_caps"] = ["manage_options" => true];' . "\n"
            . '$GLOBALS["convoca_as_nonce"] = true;' . "\n"
            . '$GLOBALS["convoca_as_filtros"]["convoca_assistant_fichero_subido"] = [ static fn( $s, $r ) => file_exists( (string) $r ) ];' . "\n"
            . '$_FILES = ' . $payload . ';' . "\n"
            . 'register_shutdown_function( static function () { echo "REDIRECT:" . ( $GLOBALS["convoca_as_redirect"] ?? "" ); } );' . "\n"
            . 'Convoca\\Assistant\\Export_Import::handle_import();' . "\n"
        );

        $lineas = [];
        $codigo = 0;
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- proceso hijo de una prueba.
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $lineas, $codigo);
        unlink($script);

        $salida = implode("\n", $lineas);
        $this->assertSame(0, $codigo, 'el proceso hijo termina bien: ' . $salida);
        $this->assertStringNotContainsString('wp_die', $salida, 'un error de importación no puede acabar en wp_die');

        return $salida;
    }

    public function test_sin_archivo_no_se_importa_nada(): void
    {
        $salida = $this->importar_en_proceso([]);

        $this->assertStringContainsString('page=convoca-assistant-tools', $salida, 'vuelve a Herramientas');
        $this->assertStringContainsString('import_error=', $salida, 'con el error en la query para el aviso');
        $this->assertStringContainsString('No se seleccion', urldecode($salida));
    }

    public function test_un_archivo_que_no_es_json_se_rechaza(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'convoca');
        file_put_contents($ruta, '{"_meta":{"type":"knowledge"}}');
        $salida = $this->importar_en_proceso([
            'import_file' => [
                'error' => UPLOAD_ERR_OK,
                'size' => 100,
                'name' => 'datos.txt',
                'tmp_name' => $ruta,
            ],
        ]);
        @unlink($ruta);

        $this->assertStringContainsString('import_error=', $salida);
        $this->assertStringContainsString('Solo se permiten archivos .json', urldecode($salida));
    }

    public function test_un_archivo_vacio_se_rechaza(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'convoca');
        file_put_contents($ruta, '');
        $salida = $this->importar_en_proceso([
            'import_file' => [
                'error' => UPLOAD_ERR_OK,
                'size' => 0,
                'name' => 'datos.json',
                'tmp_name' => $ruta,
            ],
        ]);
        @unlink($ruta);

        $this->assertStringContainsString('vac', urldecode($salida));
    }

    public function test_un_json_sin_metadatos_no_se_acepta(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'convoca');
        file_put_contents($ruta, '{"faqs":[]}');
        $salida = $this->importar_en_proceso([
            'import_file' => [
                'error' => UPLOAD_ERR_OK,
                'size' => 12,
                'name' => 'datos.json',
                'tmp_name' => $ruta,
            ],
        ]);
        @unlink($ruta);

        $this->assertStringContainsString('Formato de archivo no reconocido', urldecode($salida));
    }

    public function test_un_tipo_de_importacion_inventado_se_rechaza(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'convoca');
        file_put_contents($ruta, '{"_meta":{"type":"inventado"}}');
        $salida = $this->importar_en_proceso([
            'import_file' => [
                'error' => UPLOAD_ERR_OK,
                'size' => 30,
                'name' => 'datos.json',
                'tmp_name' => $ruta,
            ],
        ]);
        @unlink($ruta);

        $this->assertStringContainsString('Tipo de importaci', urldecode($salida));
        $this->assertStringContainsString('no reconocido', urldecode($salida));
    }

    public function test_un_archivo_demasiado_grande_se_rechaza(): void
    {
        $salida = $this->importar_en_proceso([
            'import_file' => [
                'error' => UPLOAD_ERR_OK,
                'size' => 10 * 1024 * 1024,
                'name' => 'datos.json',
                'tmp_name' => '/tmp/no-existe',
            ],
        ]);

        $this->assertStringContainsString('tama', urldecode($salida));
        $this->assertStringContainsString('ximo', urldecode($salida));
    }

    public function test_los_errores_de_subida_se_traducen(): void
    {
        $conocidos = [
            UPLOAD_ERR_INI_SIZE => 'máximo permitido por el servidor',
            UPLOAD_ERR_FORM_SIZE => 'máximo del formulario',
            UPLOAD_ERR_PARTIAL => 'parcialmente',
            UPLOAD_ERR_NO_FILE => 'No se seleccionó',
            UPLOAD_ERR_NO_TMP_DIR => 'directorio temporal',
            UPLOAD_ERR_CANT_WRITE => 'no se pudo escribir',
        ];

        foreach ($conocidos as $codigo => $esperado) {
            $mensaje = $this->privado('upload_error_message', [$codigo]);
            $this->assertStringContainsString($esperado, $mensaje, 'código ' . $codigo . ' sin traducir');
        }

        $desconocido = $this->privado('upload_error_message', [99]);
        $this->assertStringContainsString('No se ha podido subir', $desconocido, 'un código raro no puede salir en blanco');
    }

    // ── exportar conocimiento ────────────────────────────────────────────────────────

    public function test_la_exportacion_lleva_su_metadato_y_los_dos_tipos_de_contenido(): void
    {
        $GLOBALS['convoca_as_posts'] = [
            'convoca_faq' => [$this->post(7, ['title' => '¿Cómo me hago socio?'])],
            'convoca_kb' => [$this->post(9, ['title' => 'Estatutos', 'excerpt' => 'Resumen'])],
        ];
        $GLOBALS['_assistant_meta'][7]['_convoca_assistant_weight'] = 1.5;
        $GLOBALS['_assistant_meta'][9]['_convoca_assistant_exclude'] = true;

        $datos = $this->privado('export_knowledge');

        $this->assertSame('knowledge', $datos['_meta']['type'], 'sin el tipo, el archivo no se puede reimportar');
        $this->assertArrayHasKey('exported', $datos['_meta']);
        $this->assertSame('https://example.test', $datos['_meta']['site']);
        $this->assertCount(1, $datos['faqs']);
        $this->assertSame('¿Cómo me hago socio?', $datos['faqs'][0]['title']);
        $this->assertSame(1.5, (float) $datos['faqs'][0]['weight'], 'el peso viaja: es lo que ordena el buscador');
        $this->assertTrue($datos['kb'][0]['exclude'], 'lo excluido también viaja: si no, al importar vuelve a salir');
        $this->assertSame('Resumen', $datos['kb'][0]['excerpt']);
    }

    public function test_un_sitio_sin_faq_ni_articulos_exporta_listas_vacias(): void
    {
        $datos = $this->privado('export_knowledge');

        $this->assertSame([], $datos['faqs']);
        $this->assertSame([], $datos['kb']);
    }

    public function test_la_exportacion_de_ajustes_lleva_su_tipo(): void
    {
        $datos = $this->privado('export_settings');

        $this->assertSame('settings', $datos['_meta']['type']);
        $this->assertArrayHasKey('settings', $datos);
    }

    // ── importar ────────────────────────────────────────────────────────────────────

    public function test_importar_conocimiento_da_de_alta_faq_y_articulos(): void
    {
        $this->privado(
            'import_knowledge',
            [[
                'synonyms' => ['carnet' => ['licencia']],
                'stop_words' => ['de', 'la'],
                'faqs' => [
                    ['title' => '¿Cómo me hago socio?', 'content' => 'Con el formulario', 'weight' => 2, 'exclude' => true],
                    ['title' => '', 'content' => 'Sin título no entra'],
                ],
                'kb' => [
                    ['title' => 'Estatutos', 'content' => 'Texto', 'excerpt' => 'Resumen'],
                ],
            ]]
        );

        $insertados = $GLOBALS['convoca_as_insertados'];

        $this->assertCount(2, $insertados, 'la FAQ sin título se descarta, no se crea vacía');

        $tipos = array_column($insertados, 'post_type');
        $this->assertSame(['convoca_faq', 'convoca_kb'], $tipos);

        $primero = array_key_first($insertados);
        $this->assertSame(2.0, (float) $GLOBALS['_assistant_meta'][$primero]['_convoca_assistant_weight'], 'el peso se guarda como número');
        $this->assertTrue($GLOBALS['_assistant_meta'][$primero]['_convoca_assistant_exclude']);
    }

    public function test_importar_conocimiento_sin_datos_no_rompe_nada(): void
    {
        $this->privado('import_knowledge', [[]]);

        $this->assertSame([], $GLOBALS['convoca_as_insertados'] ?? []);
    }

    public function test_importar_ajustes_los_sanea(): void
    {
        $this->privado('import_settings', [['settings' => ['log_enabled' => 1]]]);

        $this->assertArrayHasKey('convoca_assistant_settings', $GLOBALS['_assistant_options']);
    }

    public function test_importar_ajustes_sin_bloque_de_ajustes_no_toca_nada(): void
    {
        $this->privado('import_settings', [['otra_cosa' => 1]]);

        $this->assertArrayNotHasKey('convoca_assistant_settings', $GLOBALS['_assistant_options']);
    }

    public function test_los_dos_ganchos_de_admin_quedan_puestos(): void
    {
        Export_Import::init();

        $ganchos = $GLOBALS['convoca_as_acciones'] ?? [];

        $this->assertArrayHasKey('admin_post_convoca_assistant_export', $ganchos);
        $this->assertArrayHasKey('admin_post_convoca_assistant_import', $ganchos);
    }

    /**
     * El cuerpo y su largo salen de UNA sola codificación (assistant#41).
     *
     * El fallo era calcular el `Content-Length` sobre la versión compacta y enviar la versión con
     * sangrado: el navegador truncaba la descarga y el backup quedaba en JSON inválido. Se prueba la
     * función que compone la respuesta, que es donde ocurría.
     */
    public function test_el_largo_corresponde_al_cuerpo_que_se_envia(): void
    {
        $datos = [
            'version' => '0.2.34',
            'contenido' => ['acentos: ñ á é í ó ú', 'comillas "y" barras \\'],
        ];

        $respuesta = Export_Import::cuerpo_y_largo($datos);

        $this->assertSame(strlen($respuesta['cuerpo']), $respuesta['largo'], 'el largo es el del cuerpo real');
        $this->assertNotFalse(json_decode($respuesta['cuerpo'], true), 'el cuerpo es JSON válido');
        $this->assertStringContainsString("
", $respuesta['cuerpo'], 'va con sangrado, como antes');
    }
}
