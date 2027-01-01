/**
 * @jest-environment jsdom
 */

/**
 * En modo «Servidor» el widget lista todas las fuentes y los relacionados (assistant#97).
 */

'use strict';

const { montarWidget, enviar } = require('./widget-harness');

function entrada(id, titulo, extra = {}) {
	return Object.assign({
		id,
		type: 'page',
		title: titulo,
		excerpt: 'Texto de ' + titulo,
		content: '',
		url: 'https://ejemplo.org/' + id,
		categories: ['Centro'],
	}, extra);
}

describe('modo Servidor', () => {
	test('pinta la lista de fuentes y los relacionados', async () => {
		const { flush } = await montarWidget({
			settings: { searchMode: 'server' },
			chat: {
				getRelatedContent: jest.fn().mockReturnValue([{ entry: entrada(3, 'Relacionada'), weight: 0.3, type: 'same_type_page' }]),
			},
		});
		global.fetch = jest.fn().mockImplementation((url) => {
			if (String(url).endsWith('search')) {
				return Promise.resolve({
					ok: true,
					json: () => Promise.resolve({
						results: [
							{ entry: entrada(1, 'Horarios'), score: 0.8, exact_title: false },
							{ entry: entrada(2, 'Tarifas'), score: 0.7, exact_title: true },
						],
					}),
				});
			}
			return Promise.resolve({ ok: true, json: () => Promise.resolve({}) });
		});

		document.getElementById('convoca-assistant-toggle').click();
		await flush();
		await enviar('centro', flush);

		const mensajes = document.querySelector('.convoca-chat-messages').textContent;
		expect(mensajes).toContain('Horarios');
		expect(mensajes).toContain('Tarifas');
		expect(document.querySelector('.convoca-hybrid')).not.toBeNull();
		expect(mensajes).toContain('Relacionada');
	});

	test('la cabecera cuenta las fuentes que se listan y no más (assistant#121)', async () => {
		const { flush } = await montarWidget({ settings: { searchMode: 'server' } });

		// 5 resultados del servidor en el mismo tema: agruparResultados recorta a 3 entradas,
		// así que la cabecera debe decir 3 y no 5.
		const resultados = [1, 2, 3, 4, 5].map((id) => ({
			entry: entrada(id, 'Fuente ' + id),
			score: 0.9 - id * 0.05,
			exact_title: false,
		}));
		global.fetch = jest.fn().mockImplementation((url) => {
			if (String(url).endsWith('search')) {
				return Promise.resolve({ ok: true, json: () => Promise.resolve({ results: resultados }) });
			}
			return Promise.resolve({ ok: true, json: () => Promise.resolve({}) });
		});

		document.getElementById('convoca-assistant-toggle').click();
		await flush();
		await enviar('centro', flush);

		const burbuja = document.querySelector('.convoca-hybrid');
		expect(burbuja).not.toBeNull();
		const listadas = burbuja.querySelectorAll('.convoca-cluster-entry').length;
		expect(listadas).toBe(3);
		expect(burbuja.querySelector('.convoca-message-text').textContent).toContain(`en ${listadas} fuentes`);
	});
});
