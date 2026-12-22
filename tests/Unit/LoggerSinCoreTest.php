<?php

/**
 * El plugin tiene que arrancar y registrar avisos sin Convoca Core (H-004).
 *
 * La cabecera declaraba `Requires Plugins: convoca-core` y el código llamaba
 * directamente a `\Convoca\Core\Logger`: sin Core, una regeneración o un índice
 * corrupto lanzaban un fatal. El adaptador local mantiene la integración cuando
 * Core está, pero no lo necesita.
 *
 * @package Convoca\Assistant\Tests
 */

namespace Convoca\Assistant\Tests;

use PHPUnit\Framework\TestCase;

class LoggerSinCoreTest extends TestCase
{
    private function raiz(): string
    {
        return dirname(__DIR__, 2);
    }

    public function test_el_adaptador_existe(): void
    {
        $this->assertTrue(
            class_exists('Convoca\\Assistant\\Logger'),
            'sin un Logger propio, las llamadas a Core revientan cuando Core no está'
        );
    }

    public function test_ningun_fichero_de_producto_llama_directamente_a_core(): void
    {
        $ficheros = array_merge(
            glob($this->raiz() . '/includes/*.php') ?: [],
            glob($this->raiz() . '/includes/providers/*.php') ?: [],
            [$this->raiz() . '/convoca-assistant.php']
        );

        $directos = [];
        foreach ($ficheros as $fichero) {
            if (basename($fichero) === 'Logger.php') {
                continue;
            }
            $fuente = (string) file_get_contents($fichero);
            if (str_contains($fuente, 'Convoca\\Core\\Logger')) {
                $directos[] = basename($fichero);
            }
        }

        $this->assertSame([], $directos, 'solo el adaptador puede nombrar a Convoca\\Core\\Logger: ' . implode(', ', $directos));
    }

    public function test_el_plugin_deja_de_declarar_core_como_requisito(): void
    {
        $cabecera = (string) file_get_contents($this->raiz() . '/convoca-assistant.php');

        $this->assertStringNotContainsString(
            'Requires Plugins:',
            $cabecera,
            'la cabecera bloquea la activación sin Core en WordPress 6.5+, contra la documentación'
        );
    }

    public function test_registrar_un_aviso_funciona_en_un_proceso_sin_core(): void
    {
        $script = sys_get_temp_dir() . '/convoca-logger-sin-core.php';
        file_put_contents(
            $script,
            '<?php' . "\n"
            . 'require ' . var_export($this->raiz() . '/vendor/autoload.php', true) . ';' . "\n"
            . 'if ( class_exists( "Convoca\\\\Core\\\\Logger" ) ) { fwrite( STDERR, "Core cargado en la prueba" ); exit( 2 ); }' . "\n"
            . 'Convoca\\Assistant\\Logger::warning( "aviso", "prueba" );' . "\n"
            . 'Convoca\\Assistant\\Logger::info( "info", "prueba" );' . "\n"
            . 'Convoca\\Assistant\\Logger::error( "error", "prueba" );' . "\n"
            . 'Convoca\\Assistant\\Logger::debug( "debug", "prueba" );' . "\n"
            . 'echo "ok";' . "\n"
        );

        $lineas = [];
        $codigo = 0;
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- proceso hijo de una prueba, sin entrada de usuario.
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $lineas, $codigo);
        unlink($script);

        $this->assertSame(0, $codigo, 'sin Core el adaptador no puede lanzar un fatal: ' . implode("\n", $lineas));
        $this->assertSame('ok', trim(implode("\n", $lineas)));
    }
}
