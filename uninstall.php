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
	// El cerrojo del reconstruidor y la bandera de conservar datos (assistant#93): el cerrojo
	// persiste si una reconstrucción muere a medias y la bandera es una huérfana en cuanto se
	// desinstala sin ella.
	'convoca_assistant_index_rebuild_lock',
	'convoca_uninstall_keep_data',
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
// El aviso de fallo de activación (assistant#93): dura una hora y podía reaparecer en una
// instalación nueva del mismo sitio.
delete_transient( 'convoca_assistant_aviso_activacion' );

// Límites por IP (assistant#93): el nombre lleva un hash del cliente, así que no hay una clave
// fija que borrar. Se buscan los dos prefijos —el del índice (`idx_`) y el del respaldo sin Core
// (`ratelimit_`)— y se borra cada transient por su API, junto con su `_timeout`.
global $wpdb;
$convoca_assistant_patrones = array(
	'_transient_convoca_assistant_idx_%',
	'_transient_timeout_convoca_assistant_idx_%',
	'_transient_convoca_ratelimit_%',
	'_transient_timeout_convoca_ratelimit_%',
);

foreach ( $convoca_assistant_patrones as $convoca_assistant_patron ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$convoca_assistant_sql = $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $convoca_assistant_patron );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$convoca_assistant_claves = $wpdb->get_col( $convoca_assistant_sql );

	foreach ( (array) $convoca_assistant_claves as $convoca_assistant_clave ) {
		$convoca_assistant_clave   = (string) $convoca_assistant_clave;
		$convoca_assistant_prefijo = str_starts_with( $convoca_assistant_clave, '_transient_timeout_' ) ? '_transient_timeout_' : '_transient_';

		if ( ! str_starts_with( $convoca_assistant_clave, $convoca_assistant_prefijo ) ) {
			continue;
		}

		delete_transient( substr( $convoca_assistant_clave, strlen( $convoca_assistant_prefijo ) ) );
	}
}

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
	// La marca de las piezas del paquete de arranque (assistant#93): persiste siempre que se haya
	// instalado el paquete y el siguiente que instalara el plugin heredaba unas FAQs «de arranque».
	'_convoca_assistant_arranque',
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
