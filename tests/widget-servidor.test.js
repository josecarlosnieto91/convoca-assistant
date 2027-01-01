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
});
