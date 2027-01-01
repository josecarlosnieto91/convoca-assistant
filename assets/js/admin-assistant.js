/**
 * Convoca Assistant — Admin JS
 *
 * Dashboard analytics, index rebuild, debug search, clear logs,
 * and unanswered query management.
 *
 * @module ConvocaAssistant/Admin
 */

(function () {
	'use strict';

	const admin = window.convocaAssistant || {};
	if (!admin.restUrl) return;

	/* ── Helpers ──────────────────────────────────── */

	/**
	 * Milisegundos legibles: «7,86 ms», con espacio y coma decimal (assistant#118).
	 * @param {number|string} valor
	 * @returns {string}
	 */
	function formatMs(valor) {
		const numero = Math.round((parseFloat(valor) || 0) * 100) / 100;
		return String(numero).replace('.', ',') + ' ms';
	}

	/**
	 * Fecha UTC de la tabla de logs («2027-01-01 12:15:27») en formato legible del sitio
	 * (assistant#115). Si no se puede formatear, devuelve el texto tal cual.
	 * @param {string} valor
	 * @returns {string}
	 */
	function formatFecha(valor) {
		if (!valor) return '—';
		const texto = String(valor).trim();
		const fecha = new Date(texto.includes('T') ? texto : texto.replace(' ', 'T') + 'Z');
		if (isNaN(fecha.getTime())) return texto;
		try {
			const locale = admin.i18n?.dateLocale || 'es-ES';
			return new Intl.DateTimeFormat(locale, {
				day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit',
			}).format(fecha);
		} catch (e) {
			return texto;
		}
	}

	/* ── Dashboard ───────────────────────────────── */

	async function loadDashboardStats() {
		const el = id => document.getElementById(id);
		const totalEl = el('convoca-stat-total');
		if (!totalEl) return;

		try {
			const res = await fetch(admin.restUrl + 'stats?days=30', {
				headers: { 'X-WP-Nonce': admin.nonce },
			});
			const data = await res.json();

			const total = data.total || 0;
			const valEl = el('convoca-stat-total')?.querySelector('.convoca-stat-value');
			if (valEl) valEl.textContent = total;

			// Con 0 consultas la tasa es «—», no un «0%» engañoso (assistant#118).
			const resEl = el('convoca-stat-resolution')?.querySelector('.convoca-stat-value');
			if (resEl) resEl.textContent = total > 0 ? (data.resolution_rate || 0) + '%' : '—';

			const unEl = el('convoca-stat-unanswered')?.querySelector('.convoca-stat-value');
			if (unEl) unEl.textContent = data.not_found || 0;

			const tEl = el('convoca-stat-time')?.querySelector('.convoca-stat-value');
			if (tEl) tEl.textContent = formatMs(data.avg_time_ms);

			// Top queries (all user data rendered via textContent).
			const topList = el('convoca-top-queries');
			if (topList) {
				topList.innerHTML = '';
				if (!data.top_queries || data.top_queries.length === 0) {
					const li = document.createElement('li');
					li.style.color = '#6b7280';
					li.textContent = 'Todavía no hay consultas registradas.';
					topList.appendChild(li);
				} else {
					data.top_queries.forEach(q => {
						const li = document.createElement('li');
						li.textContent = `${q.query} (${q.count}x, puntuación: ${parseFloat(q.avg_score || 0).toFixed(2)})`;
						topList.appendChild(li);
					});
				}
			}

			// Daily mini chart: barras con ancho real y resumen accesible (assistant#98).
			const chartEl = el('convoca-chart-daily');
			if (chartEl) {
				if (!data.daily || data.daily.length === 0) {
					chartEl.innerHTML = '<p style="color:#6b7280;padding:16px;margin:0;">Sin datos todavía.</p>';
				} else {
					const max = Math.max(...data.daily.map(d => parseInt(d.count, 10) || 0), 1);
					const resumen = data.daily.map(d => `${d.day}: ${parseInt(d.count, 10) || 0}`).join(', ');
					chartEl.innerHTML =
						`<div role="img" aria-label="${escapeHtml('Consultas por día: ' + resumen)}" style="display:flex;align-items:flex-end;gap:2px;height:180px;width:100%;box-sizing:border-box;padding:10px;">` +
						data.daily.map(d =>
							`<div aria-hidden="true" title="${escapeHtml(d.day)}: ${parseInt(d.count, 10) || 0}" style="flex:1;background:#2563eb;height:${((parseInt(d.count, 10) || 0) / max) * 100}%;min-height:2px;border-radius:2px 2px 0 0;"></div>`
						).join('') + '</div>';
				}
			}
		} catch (err) {
			console.error('[Convoca Admin] Stats error:', err);
		}
	}

	/* ── Index rebuild ────────────────────────────── */

	/**
	 * Refresca la tabla «Estado del índice» sin recargar (assistant#114).
	 * @param {Object} data Respuesta de rebuild-index.
	 */
	function actualizarEstadoIndice(data) {
		const status = document.getElementById('convoca-index-status');
		if (status) {
			status.innerHTML = '<span style="color:#007a28;">● ' + escapeHtml('Generado') + '</span>';
		}

		const total = document.getElementById('convoca-index-total');
		if (total && typeof data.count !== 'undefined') {
			total.textContent = String(parseInt(data.count, 10) || 0);
		}

		const sizeEl = document.getElementById('convoca-index-size');
		if (sizeEl && typeof data.size !== 'undefined') {
			const bytes = parseInt(data.size, 10) || 0;
			sizeEl.textContent = bytes > 0
				? (bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.round(bytes / 1024) + ' KB')
				: '—';
		}

		const hash = document.getElementById('convoca-index-hash');
		if (hash && data.hash) hash.textContent = String(data.hash);

		const generado = document.getElementById('convoca-index-generated');
		if (generado) generado.textContent = admin.i18n?.regeneratedNow || 'Ahora mismo';
	}

	async function rebuildIndex() {
		const btn = document.getElementById('convoca-rebuild-index') ||
		            document.getElementById('convoca-rebuild-index-tools');
		const msg = document.getElementById('convoca-rebuild-msg') ||
		            document.getElementById('convoca-tools-msg');
		if (!btn) return;

		btn.disabled = true;
		btn.textContent = '⏳ Regenerando…';
		if (msg) msg.textContent = '';

		try {
			const res = await fetch(admin.restUrl + 'rebuild-index', {
				method: 'POST', headers: { 'X-WP-Nonce': admin.nonce },
			});
			const data = await res.json();

			if (data.success && msg) {
				const size = data.size ? Math.round(data.size / 1024) + ' KB' : '';
				msg.textContent = `✅ ${data.count} entradas${size ? ' (' + size + ')' : ''}`;
				msg.style.color = '#007a28';
			} else if (msg) {
				msg.textContent = '❌ ' + (data.error || 'No se ha podido regenerar el índice. Vuelve a intentarlo; si el problema continúa, revisa los Ajustes del asistente.');
				msg.style.color = '#b32d2e';
			}

			if (data.success) {
				actualizarEstadoIndice(data);
			}
		} catch (err) {
			if (msg) { msg.textContent = '❌ No se ha podido conectar con el servidor. Comprueba tu conexión y vuelve a intentarlo.'; msg.style.color = '#b32d2e'; }
		} finally {
			btn.disabled = false;
			btn.textContent = '🔄 Regenerar índice ahora';
		}
	}

	/* ── Clear logs ───────────────────────────────── */

	async function clearLogs() {
		const btn = document.getElementById('convoca-clear-logs');
		const msg = document.getElementById('convoca-tools-msg');
		if (!btn) return;

		if (!confirm('¿Eliminar todos los logs de interacción? Esta acción no se puede deshacer.')) return;

		btn.disabled = true;
		btn.textContent = '⏳ Limpiando…';

		try {
			const res = await fetch(admin.restUrl + 'clear-logs', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': admin.nonce,
					// Nonce propio de la acción de borrado (assistant#67).
					'X-Convoca-Assistant-Nonce': admin.clearNonce,
				},
				body: JSON.stringify({ confirm: true }),
			});
			const data = await res.json();

			if (msg) {
				msg.textContent = data.success ? '✅ Logs eliminados' : '❌ Error';
				msg.style.color = data.success ? '#007a28' : '#b32d2e';
			}
		} catch (err) {
			if (msg) { msg.textContent = '❌ No se ha podido conectar con el servidor. Comprueba tu conexión y vuelve a intentarlo.'; msg.style.color = '#b32d2e'; }
		} finally {
			btn.disabled = false;
			btn.textContent = '🧹 Limpiar logs antiguos';
		}
	}

	/* ── Unanswered queries ───────────────────────── */

	async function loadUnanswered() {
		const tbody = document.getElementById('convoca-unanswered-rows');
		if (!tbody) return;

		try {
			const res = await fetch(admin.restUrl + 'unanswered?limit=50', {
				headers: { 'X-WP-Nonce': admin.nonce },
			});
			const data = await res.json();

			if (data.length === 0) {
				tbody.innerHTML = '<tr><td colspan="4">No hay consultas sin respuesta. 🎉</td></tr>';
				return;
			}

			const pistaPestana = admin.i18n?.newTabHint || 'se abre en una pestaña nueva';
			tbody.innerHTML = data.map(q => {
				const pregunta = q.query || '';
				const enlace = admin.createFaqUrl + '&post_title=' + encodeURIComponent(pregunta);
				const etiqueta = `Crear FAQ para «${pregunta}» (${pistaPestana})`;
				return `<tr>
					<td>${escapeHtml(pregunta)}</td>
					<td>${parseInt(q.count, 10) || 0}</td>
					<td>${escapeHtml(formatFecha(q.last_seen))}</td>
					<td><a class="button button-small" href="${escapeHtml(enlace)}" target="_blank" rel="noopener noreferrer" aria-label="${escapeHtml(etiqueta)}">➕ Crear FAQ</a></td>
				</tr>`;
			}).join('');
		} catch (err) {
			console.error('[Convoca Admin] Unanswered error:', err);
		}
	}

	/* ── Analytics table ──────────────────────────── */

	async function loadAnalytics() {
		const summary = document.getElementById('convoca-analytics-summary');
		const tbody   = document.getElementById('convoca-analytics-rows');
		if (!summary && !tbody) return;

		const notice = el => {
			if (el) el.innerHTML = '<table class="convoca-status-table"><tr><td>' +
				escapeHtml('Se encontró un error al cargar los datos.') + '</td></tr></table>';
		};

		try {
			if (summary) {
				const res  = await fetch(admin.restUrl + 'stats?days=7', { headers: { 'WP-Nonce': admin.nonce, 'X-WP-Nonce': admin.nonce } });
				const data = await res.json();
				const total = data.total || 0;
				summary.innerHTML =
					'<table class="convoca-status-table">' +
					`<tr><td>Consultas (7 días):</td><td><strong>${total}</strong></td></tr>` +
					`<tr><td>Tasa de resolución:</td><td><strong>${total > 0 ? (data.resolution_rate || 0) + '%' : '—'}</strong></td></tr>` +
					`<tr><td>Sin respuesta:</td><td><strong>${data.not_found || 0}</strong></td></tr>` +
					`<tr><td>Tiempo medio:</td><td><strong>${escapeHtml(formatMs(data.avg_time_ms))}</strong></td></tr>` +
					'</table>';
			}

			if (tbody) {
				const res  = await fetch(admin.restUrl + 'recent?limit=20', { headers: { 'X-WP-Nonce': admin.nonce } });
				const rows = await res.json();

				if (!Array.isArray(rows) || rows.length === 0) {
					tbody.innerHTML = '<tr><td colspan="6">' +
						escapeHtml('Todavía no hay consultas registradas.') + '</td></tr>';
					return;
				}

				tbody.innerHTML = rows.map(r =>
					`<tr>
						<td>${escapeHtml(r.query || '')}</td>
						<td>${(parseFloat(r.score) || 0).toFixed(2)}</td>
						<td>${r.source ? escapeHtml(r.source) : (parseInt(r.response_found, 10) ? '—' : escapeHtml('Sin resultado'))}</td>
						<td>${parseInt(r.clicked, 10) ? '✔' : '—'}</td>
						<td>${escapeHtml(formatMs(parseInt(r.time_ms, 10) || 0))}</td>
						<td>${escapeHtml(formatFecha(r.created_at))}</td>
					</tr>`
				).join('');
			}
		} catch (err) {
			console.error('[Convoca Admin] Analytics error:', err);
			notice(tbody || summary);
		}
	}

	/* ── Debug search ─────────────────────────────── */

	function initDebugSearch() {
		const input = document.getElementById('convoca-debug-query');
		const result = document.getElementById('convoca-debug-result');
		const btn = document.getElementById('convoca-debug-search');
		if (!input || !result || !btn) return;

		btn.addEventListener('click', async () => {
			const query = input.value.trim();
			if (!query) return;

			result.style.display = 'block';
			result.textContent = '🔍 Buscando…';

			try {
				const res = await fetch(admin.restUrl + 'search', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': admin.nonce },
					body: JSON.stringify({ query }),
				});
				const data = await res.json();
				result.textContent = JSON.stringify(data, null, 2);
			} catch (err) {
				result.textContent = '❌ Error: ' + err.message;
			}
		});

		// Enter key
		input.addEventListener('keydown', e => {
			if (e.key === 'Enter') btn.click();
		});
	}

	/* ── Helpers ──────────────────────────────────── */

	function escapeHtml(text) {
		const d = document.createElement('div');
		d.textContent = text;
		return d.innerHTML
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#039;');
	}

	/* ── Init ──────────────────────────────────────── */

	function init() {
		loadDashboardStats();
		loadUnanswered();
		loadAnalytics();
		initDebugSearch();

		const rebuildBtn = document.getElementById('convoca-rebuild-index') ||
		                   document.getElementById('convoca-rebuild-index-tools');
		if (rebuildBtn) rebuildBtn.addEventListener('click', rebuildIndex);

		const clearBtn = document.getElementById('convoca-clear-logs');
		if (clearBtn) clearBtn.addEventListener('click', clearLogs);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
