<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap convoca-assistant-admin">
	<h1><?php esc_html_e( 'Ajustes', 'convoca-assistant' ); ?></h1>

	<?php if ( isset( $_GET['settings-updated'] ) ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Ajustes guardados.', 'convoca-assistant' ); ?></p></div>
	<?php endif; ?>

	<?php
	$convoca_acotados = get_transient( 'convoca_assistant_ajustes_acotados' );
	if ( is_array( $convoca_acotados ) && array() !== $convoca_acotados ) :
		delete_transient( 'convoca_assistant_ajustes_acotados' );
		?>
		<div class="notice notice-warning"><p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: %s: lista de ajustes que se han acotado. */
					__( 'Algunos valores estaban fuera de rango y se han ajustado: %s', 'convoca-assistant' ),
					implode( ', ', array_map( 'sanitize_text_field', $convoca_acotados ) )
				)
			);
			?>
		</p></div>
	<?php endif; ?>

	<form method="post" action="options.php">
		<?php settings_fields( 'convoca_assistant' ); ?>
		<input type="hidden" name="convoca_assistant_settings[_screen]" value="ajustes" />
		<?php $settings = Convoca\Assistant\Settings::get_all(); ?>

		<div class="convoca-admin-card">
			<h2><?php esc_html_e( 'Widget', 'convoca-assistant' ); ?></h2>
			<table class="form-table">
				<tr>
					<th scope="row" id="convoca-th-widget-enabled"><?php esc_html_e( 'Habilitar widget flotante', 'convoca-assistant' ); ?></th>
					<td><input type="checkbox" id="convoca-field-widget-enabled" name="convoca_assistant_settings[widget_enabled]" value="1" aria-labelledby="convoca-th-widget-enabled" <?php checked( $settings['widget_enabled'] ); ?> /></td>
				</tr>
				<tr>
					<th scope="row" id="convoca-th-widget-position"><?php esc_html_e( 'Posición', 'convoca-assistant' ); ?></th>
					<td>
						<select id="convoca-field-widget-position" name="convoca_assistant_settings[widget_position]" aria-labelledby="convoca-th-widget-position">
							<option value="bottom-right" <?php selected( $settings['widget_position'], 'bottom-right' ); ?>><?php esc_html_e( 'Abajo derecha', 'convoca-assistant' ); ?></option>
							<option value="bottom-left" <?php selected( $settings['widget_position'], 'bottom-left' ); ?>><?php esc_html_e( 'Abajo izquierda', 'convoca-assistant' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row" id="convoca-th-widget-color"><?php esc_html_e( 'Color primario', 'convoca-assistant' ); ?></th>
					<td><input type="text" id="convoca-field-widget-color" name="convoca_assistant_settings[widget_primary_color]" value="<?php echo esc_attr( $settings['widget_primary_color'] ); ?>" aria-labelledby="convoca-th-widget-color" class="convoca-color-picker" /></td>
				</tr>
				<tr>
					<th scope="row" id="convoca-th-widget-title"><?php esc_html_e( 'Título', 'convoca-assistant' ); ?></th>
					<td><input type="text" id="convoca-field-widget-title" name="convoca_assistant_settings[widget_title]" value="<?php echo esc_attr( $settings['widget_title'] ); ?>" aria-labelledby="convoca-th-widget-title" class="regular-text" /></td>
				</tr>
				<tr>
					<th scope="row" id="convoca-th-widget-greeting"><?php esc_html_e( 'Mensaje de bienvenida', 'convoca-assistant' ); ?></th>
					<td><textarea id="convoca-field-widget-greeting" name="convoca_assistant_settings[widget_greeting]" rows="2" aria-labelledby="convoca-th-widget-greeting" class="large-text"><?php echo esc_textarea( $settings['widget_greeting'] ); ?></textarea></td>
				</tr>
				<tr>
					<th scope="row" id="convoca-th-widget-auto-open"><?php esc_html_e( 'Auto-apertura', 'convoca-assistant' ); ?></th>
					<td>
						<select id="convoca-field-widget-auto-open" name="convoca_assistant_settings[widget_auto_open]" aria-labelledby="convoca-th-widget-auto-open">
							<option value="never" <?php selected( $settings['widget_auto_open'], 'never' ); ?>><?php esc_html_e( 'Nunca', 'convoca-assistant' ); ?></option>
							<option value="always" <?php selected( $settings['widget_auto_open'], 'always' ); ?>><?php esc_html_e( 'Siempre', 'convoca-assistant' ); ?></option>
							<option value="scroll" <?php selected( $settings['widget_auto_open'], 'scroll' ); ?>><?php esc_html_e( 'Al hacer scroll', 'convoca-assistant' ); ?></option>
						</select>
					</td>
				</tr>
			</table>
		</div>

		<div class="convoca-admin-card">
			<h2><?php esc_html_e( 'Búsqueda', 'convoca-assistant' ); ?></h2>
			<table class="form-table">
				<tr>
					<th scope="row" id="convoca-th-search-mode"><?php esc_html_e( 'Modo de búsqueda', 'convoca-assistant' ); ?></th>
					<td>
						<select id="convoca-field-search-mode" name="convoca_assistant_settings[search_mode]" aria-labelledby="convoca-th-search-mode">
							<option value="client" <?php selected( $settings['search_mode'], 'client' ); ?>><?php esc_html_e( 'Cliente (Fuse.js)', 'convoca-assistant' ); ?></option>
							<option value="server" <?php selected( $settings['search_mode'], 'server' ); ?>><?php esc_html_e( 'Servidor', 'convoca-assistant' ); ?></option>
							<option value="both" <?php selected( $settings['search_mode'], 'both' ); ?>><?php esc_html_e( 'Ambos', 'convoca-assistant' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row" id="convoca-th-search-fallback"><?php esc_html_e( 'Respaldo en servidor', 'convoca-assistant' ); ?></th>
					<td>
						<input type="checkbox" id="convoca-field-search-fallback" name="convoca_assistant_settings[search_fallback]" value="1" aria-labelledby="convoca-th-search-fallback" <?php checked( $settings['search_fallback'] ); ?> />
						<p class="description"><?php esc_html_e( 'Con el modo Cliente: si la búsqueda en el navegador no encuentra nada, pregunta al servidor.', 'convoca-assistant' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row" id="convoca-th-search-max"><?php esc_html_e( 'Máx. resultados', 'convoca-assistant' ); ?></th>
					<td><input type="number" id="convoca-field-search-max" name="convoca_assistant_settings[search_max_results]" value="<?php echo esc_attr( $settings['search_max_results'] ); ?>" min="1" max="100" aria-labelledby="convoca-th-search-max" /></td>
				</tr>
			</table>
			<p class="description">
				<?php esc_html_e( 'Las fuentes activas y sus pesos por tipo de contenido se configuran en', 'convoca-assistant' ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=convoca-assistant-knowledge' ) ); ?>"><?php esc_html_e( 'Conocimiento', 'convoca-assistant' ); ?></a>.
			</p>
		</div>

		<div class="convoca-admin-card">
			<h2><?php esc_html_e( 'Prioridad de respuesta', 'convoca-assistant' ); ?></h2>
			<table class="form-table">
				<tr>
					<th scope="row" id="convoca-th-priority-types"><?php esc_html_e( 'Tipos prioritarios', 'convoca-assistant' ); ?></th>
					<td aria-labelledby="convoca-th-priority-types">
						<label><input type="checkbox" name="convoca_assistant_settings[priority_types][]" value="convoca_faq" <?php checked( in_array( 'convoca_faq', $settings['priority_types'], true ) ); ?> /> <?php esc_html_e( 'FAQ', 'convoca-assistant' ); ?></label><br />
						<label><input type="checkbox" name="convoca_assistant_settings[priority_types][]" value="convoca_kb" <?php checked( in_array( 'convoca_kb', $settings['priority_types'], true ) ); ?> /> <?php esc_html_e( 'Wiki / Base de conocimiento', 'convoca-assistant' ); ?></label><br />
						<label><input type="checkbox" name="convoca_assistant_settings[priority_types][]" value="page" <?php checked( in_array( 'page', $settings['priority_types'], true ) ); ?> /> <?php esc_html_e( 'Páginas', 'convoca-assistant' ); ?></label><br />
						<label><input type="checkbox" name="convoca_assistant_settings[priority_types][]" value="post" <?php checked( in_array( 'post', $settings['priority_types'], true ) ); ?> /> <?php esc_html_e( 'Entradas (blog)', 'convoca-assistant' ); ?></label>
					</td>
				</tr>
				<tr>
					<th scope="row" id="convoca-th-priority-boost"><?php esc_html_e( 'Boost de prioridad', 'convoca-assistant' ); ?></th>
					<td>
						<input type="number" id="convoca-field-priority-boost" name="convoca_assistant_settings[priority_boost]" value="<?php echo esc_attr( $settings['priority_boost'] ); ?>" step="0.05" min="0" max="10" aria-labelledby="convoca-th-priority-boost" />
						<span class="description"><?php esc_html_e( 'Multiplicador de la puntuación para los tipos prioritarios (1.35 por defecto).', 'convoca-assistant' ); ?></span>
					</td>
				</tr>
				<tr>
					<th scope="row" id="convoca-th-answer-max"><?php esc_html_e( 'Longitud máxima de respuesta', 'convoca-assistant' ); ?></th>
					<td>
						<input type="number" id="convoca-field-answer-max" name="convoca_assistant_settings[answer_max_length]" value="<?php echo esc_attr( $settings['answer_max_length'] ); ?>" min="50" max="10000" step="50" aria-labelledby="convoca-th-answer-max" />
						<span class="description"><?php esc_html_e( 'Caracteres mostrados por respuesta en el chat (600 por defecto).', 'convoca-assistant' ); ?></span>
					</td>
				</tr>
			</table>
		</div>

		<div class="convoca-admin-card">
			<h2><?php esc_html_e( 'Contacto cuando no hay respuesta', 'convoca-assistant' ); ?></h2>
			<table class="form-table">
				<tr>
					<th scope="row" id="convoca-th-contact-email"><?php esc_html_e( 'Email de contacto (sin respuesta)', 'convoca-assistant' ); ?></th>
					<td><input type="email" id="convoca-field-contact-email" name="convoca_assistant_settings[contact_email]" value="<?php echo esc_attr( $settings['contact_email'] ?? '' ); ?>" aria-labelledby="convoca-th-contact-email" class="regular-text" placeholder="hola@asociacion.org" /></td>
				</tr>
				<tr>
					<th scope="row" id="convoca-th-contact-phone"><?php esc_html_e( 'Teléfono / WhatsApp (sin respuesta)', 'convoca-assistant' ); ?></th>
					<td aria-labelledby="convoca-th-contact-phone">
						<label><?php esc_html_e( 'Teléfono', 'convoca-assistant' ); ?> <input type="text" name="convoca_assistant_settings[contact_phone]" value="<?php echo esc_attr( $settings['contact_phone'] ?? '' ); ?>" class="regular-text" placeholder="+34 000 000 000" /></label><br />
						<label><?php esc_html_e( 'WhatsApp (código país + número)', 'convoca-assistant' ); ?> <input type="text" name="convoca_assistant_settings[contact_whatsapp]" value="<?php echo esc_attr( $settings['contact_whatsapp'] ?? '' ); ?>" class="regular-text" placeholder="34000000000" /></label>
						<p class="description"><?php esc_html_e( 'Cuando el asistente no encuentra respuesta, el widget mostrará «¿Hablamos?» con estos datos.', 'convoca-assistant' ); ?></p>
					</td>
				</tr>
			</table>
		</div>

		<div class="convoca-admin-card">
			<h2><?php esc_html_e( 'Privacidad', 'convoca-assistant' ); ?></h2>
			<table class="form-table">
				<tr>
					<th scope="row" id="convoca-th-log-enabled"><?php esc_html_e( 'Registrar interacciones', 'convoca-assistant' ); ?></th>
					<td><input type="checkbox" id="convoca-field-log-enabled" name="convoca_assistant_settings[log_enabled]" value="1" aria-labelledby="convoca-th-log-enabled" <?php checked( $settings['log_enabled'] ); ?> /></td>
				</tr>
				<tr>
					<th scope="row" id="convoca-th-log-anonymous"><?php esc_html_e( 'Anonimizar IP/UA', 'convoca-assistant' ); ?></th>
					<td>
						<input type="checkbox" id="convoca-field-log-anonymous" name="convoca_assistant_settings[log_anonymous]" value="1" aria-labelledby="convoca-th-log-anonymous" <?php checked( true ); ?> disabled="disabled" />
						<span class="description"><?php esc_html_e( 'Siempre activado: la IP y el User-Agent se guardan solo como hash con sal del sitio.', 'convoca-assistant' ); ?></span>
					</td>
				</tr>
				<tr>
					<th scope="row" id="convoca-th-log-retention"><?php esc_html_e( 'Retención (días)', 'convoca-assistant' ); ?></th>
					<td><input type="number" id="convoca-field-log-retention" name="convoca_assistant_settings[log_retention_days]" value="<?php echo esc_attr( $settings['log_retention_days'] ); ?>" min="1" max="3650" aria-labelledby="convoca-th-log-retention" /></td>
				</tr>
			</table>
		</div>

		<div class="convoca-admin-card">
			<h2><?php esc_html_e( 'Mantenimiento', 'convoca-assistant' ); ?></h2>
			<table class="form-table">
				<tr>
					<th scope="row" id="convoca-th-maintenance-mode"><?php esc_html_e( 'Modo mantenimiento', 'convoca-assistant' ); ?></th>
					<td><input type="checkbox" id="convoca-field-maintenance-mode" name="convoca_assistant_settings[maintenance_mode]" value="1" aria-labelledby="convoca-th-maintenance-mode" <?php checked( $settings['maintenance_mode'] ); ?> /></td>
				</tr>
				<tr>
					<th scope="row" id="convoca-th-maintenance-message"><?php esc_html_e( 'Mensaje', 'convoca-assistant' ); ?></th>
					<td><input type="text" id="convoca-field-maintenance-message" name="convoca_assistant_settings[maintenance_message]" value="<?php echo esc_attr( $settings['maintenance_message'] ); ?>" aria-labelledby="convoca-th-maintenance-message" class="regular-text" /></td>
				</tr>
			</table>
		</div>

		<details class="convoca-admin-card convoca-advanced">
			<summary><strong><?php esc_html_e( 'Avanzado', 'convoca-assistant' ); ?></strong></summary>
			<p class="description"><?php esc_html_e( 'Parámetros del motor del buscador. Con los valores por defecto funciona bien; cámbialos solo si sabes qué mides.', 'convoca-assistant' ); ?></p>
			<table class="form-table">
				<tr>
					<th scope="row" id="convoca-th-search-engine"><?php esc_html_e( 'Motor del buscador', 'convoca-assistant' ); ?></th>
					<td>
						<select id="convoca-field-search-engine" name="convoca_assistant_settings[search_engine]" aria-labelledby="convoca-th-search-engine">
							<option value="composite" <?php selected( $settings['search_engine'] ?? 'composite', 'composite' ); ?>><?php esc_html_e( 'Compuesto (por defecto)', 'convoca-assistant' ); ?></option>
							<option value="fusion" <?php selected( $settings['search_engine'] ?? 'composite', 'fusion' ); ?>><?php esc_html_e( 'Fusión BM25 + RRF', 'convoca-assistant' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'Compuesto usa la puntuación de siempre; fusión combina BM25 y RRF. Con la fusión, el umbral de similitud no se aplica.', 'convoca-assistant' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row" id="convoca-th-bm25"><?php esc_html_e( 'BM25 y RRF', 'convoca-assistant' ); ?></th>
					<td>
						<label>k1 <input type="number" name="convoca_assistant_settings[search_bm25_k1]" value="<?php echo esc_attr( $settings['search_bm25_k1'] ?? 1.2 ); ?>" step="0.05" min="0.1" max="5" /></label>
						<label>b <input type="number" name="convoca_assistant_settings[search_bm25_b]" value="<?php echo esc_attr( $settings['search_bm25_b'] ?? 0.75 ); ?>" step="0.05" min="0" max="1" /></label>
						<label>k <input type="number" name="convoca_assistant_settings[search_rrf_k]" value="<?php echo esc_attr( $settings['search_rrf_k'] ?? 60 ); ?>" step="1" min="1" max="1000" /></label>
						<p class="description"><?php esc_html_e( 'Solo se usan con el motor de fusión.', 'convoca-assistant' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row" id="convoca-th-rerank"><?php esc_html_e( 'Reordenar resultados (reranking)', 'convoca-assistant' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="convoca_assistant_settings[search_rerank]" value="1" <?php checked( ! empty( $settings['search_rerank'] ) ); ?> />
							<?php esc_html_e( 'Reordenar las primeras entradas con el heurístico propio', 'convoca-assistant' ); ?>
						</label>
						<p>
							<label>peso <input type="number" name="convoca_assistant_settings[search_rerank_weight]" value="<?php echo esc_attr( $settings['search_rerank_weight'] ?? 0.5 ); ?>" step="0.05" min="0" max="1" /></label>
							<label>profundidad <input type="number" name="convoca_assistant_settings[search_rerank_depth]" value="<?php echo esc_attr( $settings['search_rerank_depth'] ?? 20 ); ?>" step="1" min="1" max="200" /></label>
						</p>
						<p class="description"><?php esc_html_e( 'Apagado por defecto: reordena las primeras entradas con el heurístico propio.', 'convoca-assistant' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row" id="convoca-th-fuse-threshold"><?php esc_html_e( 'Umbral de Fuse', 'convoca-assistant' ); ?></th>
					<td><input type="number" id="convoca-field-fuse-threshold" name="convoca_assistant_settings[search_fuse_threshold]" value="<?php echo esc_attr( $settings['search_fuse_threshold'] ); ?>" step="0.05" min="0" max="1" aria-labelledby="convoca-th-fuse-threshold" /></td>
				</tr>
				<tr>
					<th scope="row" id="convoca-th-fuse-distance"><?php esc_html_e( 'Distancia de Fuse', 'convoca-assistant' ); ?></th>
					<td><input type="number" id="convoca-field-fuse-distance" name="convoca_assistant_settings[search_fuse_distance]" value="<?php echo esc_attr( $settings['search_fuse_distance'] ); ?>" min="0" max="200" aria-labelledby="convoca-th-fuse-distance" /></td>
				</tr>
				<tr>
					<th scope="row" id="convoca-th-direct-threshold"><?php esc_html_e( 'Umbral respuesta directa', 'convoca-assistant' ); ?></th>
					<td>
						<input type="number" id="convoca-field-direct-threshold" name="convoca_assistant_settings[direct_threshold]" value="<?php echo esc_attr( $settings['direct_threshold'] ); ?>" step="0.05" min="0" max="1" aria-labelledby="convoca-th-direct-threshold" />
						<span class="description"><?php esc_html_e( 'Score mínimo para responder directamente con una fuente prioritaria en vez de listar fuentes (0.40 por defecto).', 'convoca-assistant' ); ?></span>
					</td>
				</tr>
				<tr>
					<th scope="row" id="convoca-th-ranking-weights"><?php esc_html_e( 'Pesos del ranking', 'convoca-assistant' ); ?></th>
					<td>
						<label><?php esc_html_e( 'Fuzzy', 'convoca-assistant' ); ?> <input type="number" name="convoca_assistant_settings[weights_fuzzy]" value="<?php echo esc_attr( $settings['weights_fuzzy'] ); ?>" step="0.05" min="0" max="1" class="small-text" /></label>
						<label><?php esc_html_e( 'Grafo', 'convoca-assistant' ); ?> <input type="number" name="convoca_assistant_settings[weights_graph]" value="<?php echo esc_attr( $settings['weights_graph'] ); ?>" step="0.05" min="0" max="1" class="small-text" /></label>
						<label><?php esc_html_e( 'Exacto', 'convoca-assistant' ); ?> <input type="number" name="convoca_assistant_settings[weights_exact]" value="<?php echo esc_attr( $settings['weights_exact'] ); ?>" step="0.05" min="0" max="1" class="small-text" /></label>
						<label><?php esc_html_e( 'Título exacto', 'convoca-assistant' ); ?> <input type="number" name="convoca_assistant_settings[weights_exact_title]" value="<?php echo esc_attr( $settings['weights_exact_title'] ); ?>" step="0.05" min="0" max="1" class="small-text" /></label>
						<p class="description"><?php esc_html_e( 'Peso de cada componente en la puntuación del buscador.', 'convoca-assistant' ); ?></p>
					</td>
				</tr>
			</table>
		</details>

		<?php submit_button( __( 'Guardar ajustes', 'convoca-assistant' ) ); ?>
	</form>
</div>
