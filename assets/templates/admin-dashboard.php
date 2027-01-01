<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap convoca-assistant-admin">
	<h1><?php esc_html_e( 'Convoca Assistant — Resumen', 'convoca-assistant' ); ?></h1>

	<div class="convoca-stats-grid">
		<div class="convoca-stat-card" id="convoca-stat-total">
			<span class="convoca-stat-value">—</span>
			<span class="convoca-stat-label"><?php esc_html_e( 'Consultas (30d)', 'convoca-assistant' ); ?></span>
		</div>
		<div class="convoca-stat-card" id="convoca-stat-resolution">
			<span class="convoca-stat-value">—</span>
			<span class="convoca-stat-label"><?php esc_html_e( 'Tasa de resolución', 'convoca-assistant' ); ?></span>
		</div>
		<div class="convoca-stat-card" id="convoca-stat-unanswered">
			<span class="convoca-stat-value">—</span>
			<span class="convoca-stat-label"><?php esc_html_e( 'Sin respuesta (30d)', 'convoca-assistant' ); ?></span>
		</div>
		<div class="convoca-stat-card" id="convoca-stat-time">
			<span class="convoca-stat-value">—</span>
			<span class="convoca-stat-label"><?php esc_html_e( 'Tiempo medio', 'convoca-assistant' ); ?></span>
		</div>
	</div>

	<div class="convoca-admin-row" style="display:flex;gap:20px;flex-wrap:wrap;">
		<div class="convoca-admin-col" style="flex:2;min-width:300px;">
			<div class="convoca-admin-card">
				<h2><?php esc_html_e( 'Consultas por día', 'convoca-assistant' ); ?></h2>
				<div id="convoca-chart-daily" class="convoca-chart-daily" style="min-height:200px;background:#f0f0f1;border-radius:8px;color:#4b5563;">
					<?php esc_html_e( 'Cargando datos…', 'convoca-assistant' ); ?>
				</div>
			</div>
		</div>
		<div class="convoca-admin-col" style="flex:1;min-width:280px;">
			<div class="convoca-admin-card">
				<h2><?php esc_html_e( 'Consultas más frecuentes', 'convoca-assistant' ); ?></h2>
				<ol id="convoca-top-queries" style="margin:0;">
					<li style="color:#4b5563;"><?php esc_html_e( 'Cargando…', 'convoca-assistant' ); ?></li>
				</ol>
			</div>
		</div>
	</div>

	<div class="convoca-admin-card">
		<h2><?php esc_html_e( 'Estado del índice', 'convoca-assistant' ); ?></h2>
		<table class="convoca-status-table">
			<tr>
				<td><?php esc_html_e( 'Estado:', 'convoca-assistant' ); ?></td>
				<td id="convoca-index-status">
					<?php if ( \Convoca\Assistant\Indexer::index_exists() ) : ?>
						<span style="color:#007a28;">● <?php esc_html_e( 'Generado', 'convoca-assistant' ); ?></span>
						<?php if ( \Convoca\Assistant\Indexer::is_dirty() ) : ?>
							<span style="color:#8a5a00;margin-left:8px;"><?php esc_html_e( '(pendiente de regenerar)', 'convoca-assistant' ); ?></span>
						<?php endif; ?>
					<?php else : ?>
						<span style="color:#b32d2e;">● <?php esc_html_e( 'No generado', 'convoca-assistant' ); ?></span>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<td><?php esc_html_e( 'Entradas:', 'convoca-assistant' ); ?></td>
				<td id="convoca-index-total"><?php echo esc_html( \Convoca\Assistant\Indexer::get_stats()['total'] ); ?></td>
			</tr>
			<tr>
				<td><?php esc_html_e( 'Tamaño:', 'convoca-assistant' ); ?></td>
				<td id="convoca-index-size"><?php echo esc_html( \Convoca\Assistant\Indexer::get_index_size() ); ?></td>
			</tr>
			<tr>
				<td><?php esc_html_e( 'Última generación:', 'convoca-assistant' ); ?></td>
				<td id="convoca-index-generated"><?php echo esc_html( \Convoca\Assistant\Indexer::get_stats()['generated'] ); ?></td>
			</tr>
			<tr>
				<td><?php esc_html_e( 'Hash:', 'convoca-assistant' ); ?></td>
				<td><code id="convoca-index-hash"><?php echo esc_html( \Convoca\Assistant\Indexer::get_stats()['hash'] ); ?></code></td>
			</tr>
		</table>
		<button class="button button-primary" id="convoca-rebuild-index">
			<?php esc_html_e( 'Regenerar índice ahora', 'convoca-assistant' ); ?>
		</button>
		<span id="convoca-rebuild-msg" role="status" aria-live="polite" style="margin-left:10px;"></span>
	</div>
</div>
