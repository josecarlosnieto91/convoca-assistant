/**
 * Panel: gráfico, formato de cifras y fechas, y refresco tras regenerar (assistant#98, #107, #114, #115, #118).
 *
 * @jest-environment jsdom
 */

'use strict';

const fs = require('fs');
const path = require('path');

const RUTA_ADMIN = path.join(__dirname, '..', 'assets', 'js', 'admin-assistant.js');

const HTML_PANEL = `
<div id="convoca-stat-total"><span class="convoca-stat-value">—</span></div>
<div id="convoca-stat-resolution"><span class="convoca-stat-value">—</span></div>
<div id="convoca-stat-unanswered"><span class="convoca-stat-value">—</span></div>
<div id="convoca-stat-time"><span class="convoca-stat-value">—</span></div>
<div id="convoca-chart-daily"></div>
<ol id="convoca-top-queries"></ol>
<table><tr><td id="convoca-index-status"><span>● Generado</span> <span>(pendiente de regenerar)</span></td></tr>
<tr><td id="convoca-index-total">41</td></tr>
<tr><td id="convoca-index-size">13 KB</td></tr>
<tr><td id="convoca-index-generated">Hace 2 meses</td></tr>
<tr><td><code id="convoca-index-hash">bd916644</code></td></tr></table>
<button id="convoca-rebuild-index">Regenerar índice ahora</button>
<span id="convoca-rebuild-msg" role="status" aria-live="polite"></span>
`;

function flush(veces = 8) {
	return Array.from({ length: veces }).reduce(
		(cadena) => cadena.then(() => new Promise((resolve) => setTimeout(resolve, 0))),
		Promise.resolve()
	);
}

function respuesta(datos) {
	return Promise.resolve({ ok: true, json: () => Promise.resolve(datos) });
}

async function montar(datos = {}) {
	document.body.innerHTML = HTML_PANEL;
	window.convocaAssistant = {
		restUrl: 'https://ejemplo.org/wp-json/convoca/v1/assistant/',
		nonce: 'n',
		clearNonce: 'c',
		createFaqUrl: 'https://ejemplo.org/wp-admin/post-new.php?post_type=convoca_faq',
		i18n: { regeneratedNow: 'Ahora mismo', dateLocale: 'es-ES', newTabHint: 'se abre en una pestaña nueva' },
	};

	global.fetch = jest.fn().mockImplementation((url) => {
		const u = String(url);
		if (u.includes('stats?days=30')) return respuesta(datos.stats30 || {});
		if (u.includes('stats?days=7')) return respuesta(datos.stats7 || {});
		if (u.includes('unanswered')) return respuesta(datos.unanswered || []);
		if (u.includes('recent')) return respuesta(datos.recent || []);
		if (u.includes('rebuild-index')) return respuesta(datos.rebuild || { success: true, count: 1, size: 1024 });
		return respuesta({ success: true });
	});

	const codigo = fs.readFileSync(RUTA_ADMIN, 'utf8');
	new Function(codigo)(); // eslint-disable-line no-new-func
	await flush();
}

describe('dashboard del panel', () => {
	afterEach(() => {
		jest.restoreAllMocks();
	});

	test('dibuja las barras con ancho real y resumen accesible, y las cifras con unidad', async () => {
		await montar({
			stats30: {
				total: 10,
				resolution_rate: 60,
				not_found: 1,
				avg_time_ms: 7.86,
				top_queries: [{ query: 'cuota', count: 1, avg_score: 0.9 }],
				daily: [{ day: '2027-01-01', count: 7 }],
			},
		});

		const graderia = document.querySelector('#convoca-chart-daily > div');
		expect(graderia).not.toBeNull();
		expect(graderia.getAttribute('role')).toBe('img');
		expect(graderia.getAttribute('aria-label')).toContain('2027-01-01: 7');
		expect(graderia.getAttribute('style')).toContain('width:100%');

		const barra = graderia.querySelector('div');
		expect(barra.getAttribute('aria-hidden')).toBe('true');
		expect(barra.getAttribute('title')).toContain('2027-01-01: 7');

		expect(document.querySelector('#convoca-stat-time .convoca-stat-value').textContent).toBe('7,86 ms');
		expect(document.querySelector('#convoca-stat-resolution .convoca-stat-value').textContent).toBe('60%');
		expect(document.querySelector('#convoca-top-queries li').textContent).toBe('cuota (1x, puntuación: 0.90)');
	});

	test('con 0 consultas la tasa es «—» y no «0%»', async () => {
		await montar({ stats30: { total: 0, resolution_rate: 0, not_found: 0, avg_time_ms: 0, top_queries: [], daily: [] } });

		expect(document.querySelector('#convoca-stat-resolution .convoca-stat-value').textContent).toBe('—');
		expect(document.querySelector('#convoca-chart-daily').innerHTML).not.toContain('#999');
		const vacio = document.querySelector('#convoca-chart-daily > p');
		expect(vacio.textContent).toBe('Sin datos todavía.');
		expect(vacio.getAttribute('style')).not.toContain('#6b7280');
		expect(vacio.getAttribute('style')).toContain('#4b5563');
	});

	test('regenerar índice actualiza estado, entradas, tamaño y hash sin recargar', async () => {
		await montar({ rebuild: { success: true, count: 46, size: 16384, hash: 'deadbeef01' } });

		document.getElementById('convoca-rebuild-index').click();
		await flush();

		expect(document.getElementById('convoca-rebuild-msg').textContent).toContain('✅ 46 entradas');
		expect(document.getElementById('convoca-index-status').textContent).toContain('Generado');
		expect(document.getElementById('convoca-index-status').textContent).not.toContain('pendiente de regenerar');
		expect(document.getElementById('convoca-index-total').textContent).toBe('46');
		expect(document.getElementById('convoca-index-size').textContent).toBe('16 KB');
		expect(document.getElementById('convoca-index-hash').textContent).toBe('deadbeef01');
		expect(document.getElementById('convoca-index-generated').textContent).toBe('Ahora mismo');
	});
});

describe('fechas y enlaces en las tablas', () => {
	test('«Sin respuesta» formatea la fecha y abre FAQ en pestaña nueva con rel y aviso', async () => {
		document.body.innerHTML = '<table><tbody id="convoca-unanswered-rows"></tbody></table>';
		window.convocaAssistant = {
			restUrl: 'https://ejemplo.org/wp-json/convoca/v1/assistant/',
			nonce: 'n',
			createFaqUrl: 'https://ejemplo.org/wp-admin/post-new.php?post_type=convoca_faq',
			i18n: { dateLocale: 'es-ES', newTabHint: 'se abre en una pestaña nueva' },
		};
		global.fetch = jest.fn().mockImplementation((url) => {
			if (String(url).includes('unanswered')) {
				return respuesta([{ query: 'horario', count: 2, last_seen: '2027-01-01 12:15:27' }]);
			}
			return respuesta([]);
		});

		new Function(fs.readFileSync(RUTA_ADMIN, 'utf8'))(); // eslint-disable-line no-new-func
		await flush();

		const fila = document.querySelector('#convoca-unanswered-rows tr');
		expect(fila.textContent).not.toContain('2027-01-01 12:15:27');
		expect(fila.textContent).toContain('2027');
		expect(fila.textContent).toContain('enero');

		const enlace = fila.querySelector('a');
		expect(enlace.getAttribute('target')).toBe('_blank');
		expect(enlace.getAttribute('rel')).toBe('noopener noreferrer');
		expect(enlace.getAttribute('aria-label')).toContain('se abre en una pestaña nueva');
	});

	test('«Últimas consultas» formatea la fecha y la tasa vacía es «—»', async () => {
		document.body.innerHTML = '<div id="convoca-analytics-summary"></div><table><tbody id="convoca-analytics-rows"></tbody></table>';
		window.convocaAssistant = {
			restUrl: 'https://ejemplo.org/wp-json/convoca/v1/assistant/',
			nonce: 'n',
			i18n: { dateLocale: 'es-ES' },
		};
		global.fetch = jest.fn().mockImplementation((url) => {
			if (String(url).includes('stats?days=7')) return respuesta({ total: 0, resolution_rate: 0, not_found: 0, avg_time_ms: 0 });
			if (String(url).includes('recent')) {
				return respuesta([{ query: 'cuota', score: 0.5, source: '', response_found: 1, clicked: 0, time_ms: 31, created_at: '2027-01-01 12:15:27' }]);
			}
			return respuesta({});
		});

		new Function(fs.readFileSync(RUTA_ADMIN, 'utf8'))(); // eslint-disable-line no-new-func
		await flush();

		expect(document.getElementById('convoca-analytics-summary').textContent).toContain('Tasa de resolución:—');
		const fila = document.querySelector('#convoca-analytics-rows tr');
		expect(fila.textContent).not.toContain('2027-01-01 12:15:27');
		expect(fila.textContent).toContain('31 ms');
	});
});
