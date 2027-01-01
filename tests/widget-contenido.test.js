/**
 * Contenido del chat: sugerencias, respuestas sin texto y saludos (assistant#104, #105, #112, #118).
 *
 * @jest-environment jsdom
 */

'use strict';

const { montarWidget, enviar } = require('./widget-harness');

describe('sugerencias del chat', () => {
	test('salen del índice (FAQ con texto) y no son las frases fijas', async () => {
		const { flush } = await montarWidget({
			i18n: { suggestionsLabel: 'Sugerencias:' },
			chat: {
				index: {
					entries: [
						{ id: 1, type: 'convoca_faq', title: '¿Cuánto cuesta hacerse socio?', excerpt: 'Cuesta 10 € al año', content: '' },
						{ id: 2, type: 'convoca_faq', title: '¿Dónde está el centro?', excerpt: 'En Lugones', content: '' },
						{ id: 3, type: 'convoca_faq', title: 'Sin texto no sirve', excerpt: '', content: '' },
						{ id: 4, type: 'page', title: 'Inicio', excerpt: 'Portada', content: '' },
					],
				},
			},
		});

		document.getElementById('convoca-assistant-toggle').click();
		await flush();

		const chips = Array.from(document.querySelectorAll('.convoca-suggestion-chip')).map((b) => b.dataset.query);
		expect(chips).toEqual(['¿Cuánto cuesta hacerse socio?', '¿Dónde está el centro?']);
		expect(document.querySelector('.convoca-suggestions-label').textContent).toBe('Sugerencias:');
		expect(document.querySelector('.convoca-chat-suggestions').textContent).not.toContain('¿Cómo funciona?');
	});

	test('sin entradas con texto no se pintan sugerencias', async () => {
		const { flush } = await montarWidget({ chat: { index: { entries: [] } } });
		document.getElementById('convoca-assistant-toggle').click();
		await flush();

		expect(document.querySelectorAll('.convoca-suggestion-chip').length).toBe(0);
	});
});

describe('respuesta directa sin texto', () => {
	test('muestra el título en vez de una burbuja vacía y no ofrece valorar ni copiar', async () => {
		const entrada = { id: 9, type: 'page', title: 'Calendario centro', excerpt: '', content: '', url: 'https://ejemplo.org/calendario' };
		const { flush } = await montarWidget({
			chat: {
				search: jest.fn().mockReturnValue({
					results: [{ entry: entrada, score: 0.9, exactTitle: true }],
					clusters: [{ theme: 'general', entries: [entrada], avgScore: 0.9 }],
					related: [],
				}),
			},
		});

		document.getElementById('convoca-assistant-toggle').click();
		await flush();
		await enviar('horario del centro', flush);

		const tarjeta = document.querySelector('.convoca-result');
		expect(tarjeta).not.toBeNull();
		const texto = tarjeta.querySelector('.convoca-message-text').textContent.trim();
		expect(texto).toBe('Calendario centro');
		expect(tarjeta.querySelector('.convoca-message-actions')).toBeNull();
		expect(tarjeta.querySelector('.convoca-message-source')).not.toBeNull();
	});
});

describe('saludos', () => {
	test('no se registran como consulta y la burbuja no arrastra espacios dobles en class', async () => {
		const { flush } = await montarWidget({ settings: { title: 'Asistente Virtual' } });
		const fetchMock = jest.fn().mockResolvedValue({ ok: true, json: () => Promise.resolve({}) });
		global.fetch = fetchMock;

		document.getElementById('convoca-assistant-toggle').click();
		await flush();
		await enviar('hola', flush);

		expect(fetchMock.mock.calls.some((c) => String(c[0]).endsWith('log'))).toBe(false);

		const burbujas = Array.from(document.querySelectorAll('.convoca-message-bot'));
		const saludo = burbujas[burbujas.length - 1];
		expect(saludo.textContent).toContain('¡Hola! Soy Asistente Virtual.');
		expect(saludo.className).not.toMatch(/\s{2,}/);
		expect(saludo.className).not.toMatch(/\s$/);
	});
});
