/**
 * graph.json se pide con la misma versión que index.json (assistant#92).
 *
 * @jest-environment jsdom
 */

'use strict';

function cargarMotor(config) {
	jest.resetModules();
	delete window.ConvocaChat;
	window.ConvocaChat = null;
	window.Fuse = jest.fn().mockImplementation(() => ({ search: jest.fn().mockReturnValue([]) }));
	window.convocaAssistant = config;
	require('../assets/js/assistant-chat.js');
	return new window.ConvocaChat();
}

describe('grafo con cache-buster', () => {
	afterEach(() => {
		jest.restoreAllMocks();
	});

	test('include la versión del índice en la URL de graph.json', async () => {
		global.fetch = jest.fn().mockImplementation((url) => Promise.resolve({
			ok: true,
			json: () => Promise.resolve(String(url).includes('graph.json') ? { edges: [] } : { entries: [] }),
		}));

		const chat = cargarMotor({
			indexUrl: 'https://ejemplo.org/wp-content/uploads/convoca-assistant/index.json?v=abc12345',
			settings: { threshold: 0.4, distance: 100 },
		});

		await chat.init();

		const urls = global.fetch.mock.calls.map((c) => c[0]);
		expect(urls).toContain('https://ejemplo.org/wp-content/uploads/convoca-assistant/graph.json?v=abc12345');
	});

	test('usa graphUrl si PHP lo localiza', async () => {
		global.fetch = jest.fn().mockImplementation((url) => Promise.resolve({
			ok: true,
			json: () => Promise.resolve(String(url).includes('graph.json') ? { edges: [] } : { entries: [] }),
		}));

		const chat = cargarMotor({
			indexUrl: 'https://ejemplo.org/wp-content/uploads/convoca-assistant/index.json?v=abc12345',
			graphUrl: 'https://ejemplo.org/wp-content/uploads/convoca-assistant/graph.json?v=abc12345',
			settings: { threshold: 0.4, distance: 100 },
		});

		await chat.init();

		const urls = global.fetch.mock.calls.map((c) => c[0]);
		expect(urls).toContain('https://ejemplo.org/wp-content/uploads/convoca-assistant/graph.json?v=abc12345');
	});
});
