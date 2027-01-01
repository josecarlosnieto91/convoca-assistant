<?php
/**
 * Coherencia entre versión, límites y documentación (H-043).
 *
 * Los textos de instalación guiaban con valores que el código no aplica y con
 * archivos/proveedores inexistentes. Este contrato vigila las cifras y
 * referencias que se pueden volver a desincronizar en silencio.
 *
 * @package Convoca\Assistant\Tests
 */

namespace Convoca\Assistant\Tests;

use PHPUnit\Framework\TestCase;

class CoherenciaDocumentacionTest extends TestCase
{
    private function raiz(): string
    {
        return dirname(__DIR__, 2);
    }

    private function leer(string $relativo): string
    {
        $ruta = $this->raiz() . '/' . $relativo;
        $this->assertFileExists($ruta);

        return (string) file_get_contents($ruta);
    }

    public function test_las_versiones_y_requisitos_dicen_lo_mismo(): void
    {
        $cabecera = $this->leer('convoca-assistant.php');
        $readme = $this->leer('readme.txt');
        $readme_md = $this->leer('README.md');

        $this->assertSame(1, preg_match('/^\s*\*\s*Version:\s*(\S+)/m', $cabecera, $m_version));
        $this->assertSame(1, preg_match('/^\s*\*\s*Tested up to:\s*(\S+)/m', $cabecera, $m_tested));
        $this->assertSame(1, preg_match('/^\s*\*\s*Requires PHP:\s*(\S+)/m', $cabecera, $m_php));

        $version = $m_version[1];
        $this->assertMatchesRegularExpression('/^Stable tag:\s*' . preg_quote($version, '/') . '\s*$/m', $readme);
        $this->assertMatchesRegularExpression('/^Tested up to:\s*' . preg_quote($m_tested[1], '/') . '\s*$/m', $readme, 'readme.txt y la cabecera tienen que declarar el mismo WordPress probado');
        $this->assertMatchesRegularExpression('/^## Versión\s*\n+([0-9][^\n]*)/m', $readme_md);
        preg_match('/^## Versión\s*\n+([0-9][^\n]*)/m', $readme_md, $m_md);
        $this->assertSame($version, trim($m_md[1]), 'README.md no puede quedarse en una versión vieja');
        $this->assertStringContainsString('PHP ' . $m_php[1] . '+', $readme_md, 'los requisitos de README.md tienen que ser los de la cabecera');
        $this->assertStringNotContainsString('PHP 8.1+', $readme_md);
    }

    public function test_el_numero_de_rutas_rest_coincide_con_la_documentacion(): void
    {
        $controlador = $this->leer('includes/REST_Controller.php');
        $rutas = preg_match_all('/register_rest_route\(/', $controlador);
        $this->assertSame(8, $rutas, 'precondición: el código registra 8 rutas');

        $readme = $this->leer('readme.txt');
        $readme_md = $this->leer('README.md');

        $this->assertStringContainsString('8 endpoints', $readme);
        $this->assertStringNotContainsString('7 endpoints', $readme, 'la documentación no puede seguir anunciando 7 rutas');
        $this->assertSame(8, preg_match_all('/\| `\/wp-json\/convoca\/v1\/assistant\//', $readme_md), 'la tabla REST de README.md tiene que listar las 8 rutas');
    }

    public function test_los_limites_de_ajustes_coinciden_con_el_sanitize(): void
    {
        $plantilla = $this->leer('assets/templates/admin-settings.php');

        $this->assertStringContainsString('0.40 por defecto', $plantilla, 'el umbral directo por defecto es 0.40, no 0.55');
        $this->assertStringNotContainsString('0.55 por defecto', $plantilla);

        $this->assertSame(1, preg_match('/name="convoca_assistant_settings\[search_fuse_distance\]"[^\n]*max="200"/', $plantilla), 'Settings acota la distancia a 200: el formulario no puede ofrecer 500');
        $this->assertSame(1, preg_match('/name="convoca_assistant_settings\[log_retention_days\]"[^\n]*max="3650"/', $plantilla), 'la retención se acota a 3650 días en Settings');
        $this->assertSame(1, preg_match('/name="convoca_assistant_settings\[answer_max_length\]"[^\n]*max="10000"/', $plantilla));
    }

    public function test_la_documentacion_no_cita_archivos_ni_licencias_inexistentes(): void
    {
        $soporte = $this->leer('SUPPORT.md');
        $this->assertStringNotContainsString('PRO License', $soporte, 'no hay licencia PRO que prometer');
        $this->assertStringNotContainsString('MANUAL_USUARIO.md', $soporte, 'ese manual no existe en el repo');
        $this->assertStringNotContainsString('docs/DEVELOPER.md', $soporte, 'esa guía no existe en el repo');

        $readme_md = $this->leer('README.md');
        $this->assertStringNotContainsString('class-indexer.php', $readme_md, 'el repo usa includes/Indexer.php, no nombres class-*');
        $this->assertStringNotContainsString('Taxonomies_Provider', $readme_md, 'ese proveedor no existe');
        $this->assertStringNotContainsString('Shortcodes_Provider', $readme_md, 'ese proveedor no existe');
        $this->assertStringContainsString('FAQ_Provider.php', $readme_md);
        $this->assertStringContainsString('WooCommerce_Provider.php', $readme_md);
        $this->assertFileExists($this->raiz() . '/includes/providers/FAQ_Provider.php');
        $this->assertFileExists($this->raiz() . '/includes/providers/WooCommerce_Provider.php');
    }

    public function test_el_plugin_check_usa_la_version_declarada_y_no_da_core_por_requisito(): void
    {
        $cabecera = $this->leer('convoca-assistant.php');
        $ci = $this->leer('.github/workflows/ci.yml');

        $this->assertSame(1, preg_match('/^\s*\*\s*Tested up to:\s*(\S+)/m', $cabecera, $m));
        $this->assertStringContainsString(
            "WP_VERSION: '" . $m[1] . "'",
            $ci,
            'el Plugin Check se ejecuta contra la versión que el plugin declara en Tested up to (assistant#96)'
        );
        $this->assertStringNotContainsString(
            'Requires Plugins: convoca-core',
            $ci,
            'el comentario del CI no puede seguir dando Core por requisito obligatorio: no lo es (H-004)'
        );
    }

    public function test_el_changelog_llega_a_la_version_actual(): void
    {
        $readme = $this->leer('readme.txt');
        $cabecera = $this->leer('convoca-assistant.php');
        preg_match('/^\s*\*\s*Version:\s*(\S+)/m', $cabecera, $m);

        $this->assertStringContainsString('= ' . $m[1] . ' =', $readme, 'el changelog no puede quedarse en 0.2.9 con Stable tag ' . $m[1]);
    }
}
