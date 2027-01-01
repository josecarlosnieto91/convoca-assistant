/**
 * Apertura, estados del botón y modo incrustado del widget (assistant#99, #100, #101, #102).
 *
 * @jest-environment jsdom
 */

'use strict';

const { montarWidget, flush, HTML_INLINE } = require('./widget-harness');

describe('apertura y estado del botón', () => {
	test('si falla el índice, el panel se abre y el error se ve; el siguiente clic reintenta', async () => {
		const chat = {
			ready: false,
			init: jest.fn().mockResolvedValueOnce(false).mockResolvedValueOnce(true),
		};
		const { flush } = await montarWidget({ chat });

		document.getElementById('convoca-assistant-toggle').click();
		await flush();

		const contenedor = document.getElementById('convoca-chat-container');
		expect(contenedor.classList.contains('convoca-open')).toBe(true);
		expect(contenedor.getAttribute('aria-hidden')).toBe('false');
		expect(contenedor.textContent).toContain('No se pudo cargar la base de conocimiento.');
		expect(chat.init).toHaveBeenCalledTimes(1);

		document.getElementById('convoca-assistant-toggle').click();
		await flush();

		expect(chat.init).toHaveBeenCalledTimes(2);
		expect(contenedor.querySelector('.convoca-error')).toBeNull();
		expect(contenedor.classList.contains('convoca-open')).toBe(true);
	});

	test('aria-expanded refleja el estado abierto/cerrado', async () => {
		const { flush } = await montarWidget();
		const boton = document.getElementById('convoca-assistant-toggle');

		boton.click();
		await flush();
		expect(boton.getAttribute('aria-expanded')).toBe('true');

		boton.click();
		await flush();
		expect(boton.getAttribute('aria-expanded')).toBe('false');

		boton.click();
		await flush();
		document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
		expect(boton.getAttribute('aria-expanded')).toBe('false');
		expect(document.getElementById('convoca-chat-container').getAttribute('aria-hidden')).toBe('true');
	});
});

describe('modo shortcode (inline)', () => {
	test('Escape no oculta el chat a las tecnologías de apoyo y el botón flotante queda oculto', async () => {
		const { flush } = await montarWidget({ html: HTML_INLINE });
		await flush();

		const contenedor = document.getElementById('convoca-chat-container');
		expect(contenedor.parentElement.classList.contains('convoca-assistant-inline')).toBe(true);
		expect(contenedor.classList.contains('convoca-open')).toBe(true);
		expect(contenedor.getAttribute('aria-hidden')).toBe('false');

		document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
		await flush();

		expect(contenedor.getAttribute('aria-hidden')).toBe('false');
		expect(contenedor.classList.contains('convoca-open')).toBe(true);
		expect(document.getElementById('convoca-assistant-toggle').hidden).toBe(true);
	});
});
