<?php
/**
 * Uninstall handler for Convoca Assistant.
 *
 * Cleans up all plugin data: options, transients, custom tables, index files.
 *
 * @package Convoca\Assistant
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// ─── Modo conservar datos ───
// Constante en wp-config.php (despliegues) o ajuste de la interfaz. Faltaba: este plugin
// borraba siempre, sin opción de conservar.
if (
	( defined( 'CONVOCA_KEEP_DATA_ON_UNINSTALL' ) && CONVOCA_KEEP_DATA_ON_UNINSTALL )
	|| 1 === (int) get_option( 'convoca_uninstall_keep_data', 0 )
) {
	return;
}

/* ── Options ──────────────────────────────────────── */
$convoca_assistant_options = array(
	'convoca_assistant_version',
	'convoca_assistant_db_version',
	'convoca_assistant_settings',
	'convoca_assistant_synonyms',
	'convoca_assistant_stop_words',
	'convoca_assistant_index_hash',
	'convoca_assistant_maintenance',
	'convoca_assistant_index_schema',
	'convoca_assistant_index_generated',
);

foreach ( $convoca_assistant_options as $convoca_assistant_option ) {
	delete_option( $convoca_assistant_option );
}

/* ── Transients ───────────────────────────────────── */
delete_transient( 'convoca_assistant_index_dirty' );
delete_transient( 'convoca_assistant_index_debounce' );
// Los dos transients del reconstruidor (assistant#55): se quedaban huérfanos y el siguiente que
// instalara el plugin heredaba un «quién lo ensució» de la instalación anterior.
delete_transient( 'convoca_assistant_index_last_rebuild' );
delete_transient( 'convoca_assistant_index_dirty_reason' );
delete_transient( 'convoca_assistant_unanswered_week' );

/* ── Scheduled hooks ──────────────────────────────── */
wp_clear_scheduled_hook( 'convoca_assistant_regenerate' );
wp_clear_scheduled_hook( 'convoca_assistant_regenerate_now' );
wp_clear_scheduled_hook( 'convoca_assistant_log_cleanup' );

/* ── Custom table ─────────────────────────────────── */
global $wpdb;
$convoca_assistant_table = $wpdb->prefix . 'convoca_assistant_log';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$convoca_assistant_table}" );

/**
 * Post meta.
 */
//
// Las metas de cada entrada (assistant#55): peso, palabras clave y exclusión. Sobrevivían a la
// desinstalación y, si se volvía a instalar, el índice nacía con pesos y exclusiones que ya nadie había
// configurado.
$convoca_assistant_metas = array(
	'_convoca_assistant_keywords',
	'_convoca_assistant_weight',
	'_convoca_assistant_exclude',
);

foreach ( $convoca_assistant_metas as $convoca_assistant_meta ) {
	delete_post_meta_by_key( $convoca_assistant_meta );
}

/* ── Index files ──────────────────────────────────── */
$convoca_assistant_upload_dir = wp_upload_dir();
$convoca_assistant_index_dir  = $convoca_assistant_upload_dir['basedir'] . '/convoca-assistant/';

// Se comprueba **qué** se va a borrar antes de borrarlo (assistant#55): un `rmdir` recursivo sobre una
// ruta construida con `basedir` lo borra todo si `wp_upload_dir()` devuelve algo inesperado. Tiene que
// ser una carpeta llamada `convoca-assistant` y estar dentro de `uploads`.
$convoca_assistant_real_dir = realpath( $convoca_assistant_index_dir );
$convoca_assistant_real_up  = realpath( $convoca_assistant_upload_dir['basedir'] );

$convoca_assistant_seguro = false !== $convoca_assistant_real_dir
	&& false !== $convoca_assistant_real_up
	&& 'convoca-assistant' === basename( $convoca_assistant_real_dir )
	&& 0 === strpos( $convoca_assistant_real_dir, rtrim( $convoca_assistant_real_up, '/\\' ) . '/' )
	&& $convoca_assistant_real_dir !== $convoca_assistant_real_up;

if ( ! $convoca_assistant_seguro && is_dir( $convoca_assistant_index_dir ) ) {
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	error_log( '[CONVOCA] [WARNING] No se borra el índice: la ruta no está dentro de uploads.' );
}

if ( $convoca_assistant_seguro && is_dir( $convoca_assistant_index_dir ) ) {
	// Cleanup con WP_Filesystem (requisito wp.org; evita unlink/rmdir directos).
	require_once ABSPATH . 'wp-admin/includes/file.php';
	WP_Filesystem();
	global $wp_filesystem;
	if ( $wp_filesystem ) {
		$wp_filesystem->rmdir( $convoca_assistant_index_dir, true );
	}
}
