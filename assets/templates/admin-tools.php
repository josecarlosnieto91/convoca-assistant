<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap convoca-assistant-admin">
	<h1><?php esc_html_e( 'Herramientas', 'convoca-assistant' ); ?></h1>

	<?php if ( isset( $_GET['import_error'] ) && '' !== (string) $_GET['import_error'] ) : ?>
		<div class="notice notice-error is-dismissible"><p><?php echo esc_html( sanitize_text_field( wp_unslash( (string) $_GET['import_error'] ) ) ); ?></p></div>
	<?php endif; ?>

	<?php if ( isset( $_GET['imported'] ) ) : ?>
		<div class="notice notice-success is-dismissible"><p>
			<?php
			if ( isset( $_GET['tipo'] ) && 'settings' === sanitize_key( wp_unslash( (string) $_GET['tipo'] ) ) ) {
				printf(
					/* translators: %d: número de ajustes importados. */
					esc_html__( 'Importación completada: se han aplicado %d ajustes.', 'convoca-assistant' ),
					absint( wp_unslash( $_GET['ajustes'] ?? 0 ) )
				);
			} else {
				printf(
					/* translators: 1: FAQs, 2: artículos de KB, 3: sinónimos, 4: palabras vacías. */
					esc_html__( 'Importación completada: %1$d FAQs, %2$d artículos de base de conocimiento, %3$d sinónimos y %4$d palabras vacías.', 'convoca-assistant' ),
					absint( wp_unslash( $_GET['faqs'] ?? 0 ) ),
					absint( wp_unslash( $_GET['articulos'] ?? 0 ) ),
					absint( wp_unslash( $_GET['sinonimos'] ?? 0 ) ),
					absint( wp_unslash( $_GET['palabras_vacias'] ?? 0 ) )
				);
			}
			?>
		</p></div>
	<?php endif; ?>

	<div class="convoca-admin-row">
		<div class="convoca-admin-col">
			<div class="convoca-admin-card">
				<h2><?php esc_html_e( 'Exportar', 'convoca-assistant' ); ?></h2>
				<p><?php esc_html_e( 'Exporta tu base de conocimiento o configuración como archivo JSON.', 'convoca-assistant' ); ?></p>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="convoca_assistant_export" />
					<?php wp_nonce_field( 'convoca_assistant_export' ); ?>
					<select name="type" aria-label="<?php esc_attr_e( 'Qué exportar', 'convoca-assistant' ); ?>">
						<option value="knowledge"><?php esc_html_e( 'Conocimiento (FAQ + KB + sinónimos)', 'convoca-assistant' ); ?></option>
						<option value="settings"><?php esc_html_e( 'Configuración', 'convoca-assistant' ); ?></option>
					</select>
					<?php submit_button( __( 'Exportar', 'convoca-assistant' ), 'primary', 'submit', false ); ?>
				</form>
			</div>
		</div>

		<div class="convoca-admin-col">
			<div class="convoca-admin-card">
				<h2><?php esc_html_e( 'Importar', 'convoca-assistant' ); ?></h2>
				<p><?php esc_html_e( 'Importa un archivo JSON de conocimiento o configuración.', 'convoca-assistant' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
					<input type="hidden" name="action" value="convoca_assistant_import" />
					<?php wp_nonce_field( 'convoca_assistant_import' ); ?>
					<input type="file" name="import_file" accept=".json" required aria-label="<?php esc_attr_e( 'Archivo JSON a importar', 'convoca-assistant' ); ?>" />
					<?php submit_button( __( 'Importar', 'convoca-assistant' ), 'secondary', 'submit', false ); ?>
				</form>
			</div>
		</div>
	</div>

	<div class="convoca-admin-card">
		<h2><?php esc_html_e( 'Mantenimiento', 'convoca-assistant' ); ?></h2>
		<button class="button" id="convoca-rebuild-index-tools">
			<?php esc_html_e( 'Regenerar índice', 'convoca-assistant' ); ?>
		</button>
		<button class="button" id="convoca-clear-logs">
			<?php esc_html_e( 'Limpiar logs antiguos', 'convoca-assistant' ); ?>
		</button>
		<span id="convoca-tools-msg" role="status" aria-live="polite" style="margin-left:10px;"></span>
	</div>

	<div class="convoca-admin-card">
		<h2><?php esc_html_e( 'Depuración', 'convoca-assistant' ); ?></h2>
		<form method="post" action="options.php">
			<?php settings_fields( 'convoca_assistant' ); ?>
			<input type="hidden" name="convoca_assistant_settings[_screen]" value="tools" />
			<?php $settings = Convoca\Assistant\Settings::get_all(); ?>
			<table class="form-table">
				<tr>
					<th scope="row" id="convoca-th-debug-mode"><?php esc_html_e( 'Modo de depuración', 'convoca-assistant' ); ?></th>
					<td>
						<input type="checkbox" id="convoca-field-debug-mode" name="convoca_assistant_settings[debug_mode]" value="1" aria-labelledby="convoca-th-debug-mode" <?php checked( $settings['debug_mode'] ); ?> />
						<p class="description"><?php esc_html_e( 'Escribe las trazas del asistente en el registro de PHP aunque WP_DEBUG esté apagado.', 'convoca-assistant' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Guardar', 'convoca-assistant' ), 'secondary', 'submit', false ); ?>
		</form>

		<h3><?php esc_html_e( 'Probar búsqueda', 'convoca-assistant' ); ?></h3>
		<input type="text" id="convoca-debug-query" class="regular-text" aria-label="<?php esc_attr_e( 'Consulta de prueba', 'convoca-assistant' ); ?>" placeholder="<?php esc_attr_e( 'Escribe una consulta de prueba…', 'convoca-assistant' ); ?>" />
		<button class="button" id="convoca-debug-search"><?php esc_html_e( 'Buscar', 'convoca-assistant' ); ?></button>
		<pre id="convoca-debug-result" style="background:#f0f0f1; padding:10px; margin-top:10px; max-height:400px; overflow:auto; display:none;"></pre>
	</div>
</div>
