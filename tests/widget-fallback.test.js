/**
 * @jest-environment jsdom
 */

/**
 * El ajuste «Respaldo en servidor» (searchFallback) tiene efecto en el widget (assistant#91).
 */

'use strict';

const { montarWidget, enviar } = require('./widget-harness');

function fetchConResultado() {
	return jest.fn().mockImplementation((url) => {
		if (String(url).endsWith('search')) {
			return Promise.resolve({
				ok: true,
				json: () => Promise.resolve({
					results: [{
						entry: {
							id: 7,
							type: 'convoca_faq',
							title: '¿Cuánto cuesta?',
							excerpt: 'Cuesta 10 €',
							content: '',
							url: 'https://ejemplo.org/faq/cuota',
						},
						score: 0.9,
						exact_title: true,
					}],
				}),
			});
		}
		return Promise.resolve({ ok: true, json: () => Promise.resolve({}) });
	});
}

describe('respaldo en servidor del widget (searchFallback)', () => {
	afterEach(() => {
		jest.restoreAllMocks();
	});

	test('con el modo Cliente y el respaldo activo pregunta al servidor si el cliente no encuentra nada', async () => {
		const { flush } = await montarWidget({ settings: { searchMode: 'client', searchFallback: true } });
		global.fetch = fetchConResultado();

		document.getElementById('convoca-assistant-toggle').click();
		await flush();
		await enviar('cuota', flush);

		const llamadas = global.fetch.mock.calls.map((c) => String(c[0]));
		expect(llamadas.some((u) => u.endsWith('search'))).toBe(true);
		expect(document.querySelector('.convoca-chat-messages').textContent).toContain('Cuesta 10 €');
	});

	test('con el respaldo apagado no pregunta al servidor', async () => {
		const { flush } = await montarWidget({ settings: { searchMode: 'client', searchFallback: false } });
		global.fetch = fetchConResultado();

		document.getElementById('convoca-assistant-toggle').click();
		await flush();
		await enviar('nada', flush);

		const llamadas = global.fetch.mock.calls.map((c) => String(c[0]));
		expect(llamadas.some((u) => u.endsWith('search'))).toBe(false);
		expect(document.querySelector('.convoca-noresult')).not.toBeNull();
	});
});
