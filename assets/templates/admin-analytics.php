<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap convoca-assistant-admin">
	<h1><?php esc_html_e( 'Estadísticas', 'convoca-assistant' ); ?></h1>
	<p><?php esc_html_e( 'Estadísticas de uso del asistente virtual.', 'convoca-assistant' ); ?></p>

	<div class="convoca-admin-card">
		<h2><?php esc_html_e( 'Resumen', 'convoca-assistant' ); ?></h2>
		<div id="convoca-analytics-summary">
			<p class="description"><?php esc_html_e( 'Cargando datos…', 'convoca-assistant' ); ?></p>
		</div>
	</div>

	<div class="convoca-admin-card">
		<h2><?php esc_html_e( 'Últimas consultas (20 más recientes, sin límite de fecha)', 'convoca-assistant' ); ?></h2>
		<table class="wp-list-table widefat fixed striped" id="convoca-analytics-table">
			<caption class="screen-reader-text"><?php esc_html_e( 'Últimas consultas registradas', 'convoca-assistant' ); ?></caption>
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Consulta', 'convoca-assistant' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Puntuación', 'convoca-assistant' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Fuente', 'convoca-assistant' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Clic', 'convoca-assistant' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Tiempo', 'convoca-assistant' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Fecha', 'convoca-assistant' ); ?></th>
				</tr>
			</thead>
			<tbody id="convoca-analytics-rows">
				<tr><td colspan="6"><?php esc_html_e( 'Cargando…', 'convoca-assistant' ); ?></td></tr>
			</tbody>
		</table>
	</div>
</div>
