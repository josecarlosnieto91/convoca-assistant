/**
 * Arnés para cargar assets/js/assistant-widget.js en jsdom.
 *
 * El fichero es una IIFE que no exporta la clase: se evalúa y se interactúa por el DOM.
 * Se inyecta un ConvocaChat y un ConvocaSession controlables para aislar la interfaz.
 */

'use strict';

const fs = require('fs');
const path = require('path');

const RUTA_WIDGET = path.join(__dirname, '..', 'assets', 'js', 'assistant-widget.js');

const HTML_FLOTANTE = `
<div id="convoca-assistant-widget" class="convoca-assistant-widget" data-position="bottom-right">
	<button id="convoca-assistant-toggle" class="convoca-assistant-toggle"
	        aria-label="Abrir asistente virtual" aria-expanded="false"
	        aria-controls="convoca-chat-container"></button>
	<div id="convoca-chat-container" class="convoca-chat-container" role="dialog"
	     aria-label="Asistente Virtual" aria-hidden="true" aria-modal="true">
		<div class="convoca-chat-header">
			<span class="convoca-chat-title">Asistente Virtual</span>
			<button class="convoca-chat-close" aria-label="Cerrar">&times;</button>
		</div>
		<div class="convoca-chat-messages" role="log" aria-live="polite">
			<div class="convoca-message convoca-message-bot">¡Hola!</div>
		</div>
		<div class="convoca-chat-suggestions"></div>
		<div class="convoca-chat-input-area">
			<input type="text" id="convoca-chat-input" class="convoca-chat-input" aria-label="Pregunta" />
			<button id="convoca-chat-send" class="convoca-chat-send" aria-label="Enviar">&#9654;</button>
		</div>
	</div>
</div>`;

const HTML_INLINE = `
<div id="convoca-assistant-widget" class="convoca-assistant-widget">
	<button id="convoca-assistant-toggle" class="convoca-assistant-toggle"
	        aria-label="Abrir asistente virtual" aria-expanded="false"
	        aria-controls="convoca-chat-container"></button>
	<div class="convoca-chat-header">
		<span class="convoca-chat-title">Asistente Virtual</span>
		<button class="convoca-chat-close" aria-label="Cerrar">&times;</button>
	</div>
	<div id="convoca-chat-container" class="convoca-chat-container" role="dialog"
	     aria-label="Asistente Virtual" aria-hidden="true" aria-modal="true">
		<div class="convoca-chat-messages" role="log" aria-live="polite">
			<div class="convoca-message convoca-message-bot">¡Hola!</div>
		</div>
		<div class="convoca-chat-suggestions"></div>
		<div class="convoca-chat-input-area">
			<input type="text" id="convoca-chat-input" class="convoca-chat-input" aria-label="Pregunta" />
			<button id="convoca-chat-send" class="convoca-chat-send" aria-label="Enviar">&#9654;</button>
		</div>
	</div>
</div>
<div class="convoca-assistant-inline"></div>`;

/** Deja correr las promesas pendientes (init y fetch son asíncronos). */
async function flush(veces = 6) {
	for (let i = 0; i < veces; i++) {
		await new Promise((resolve) => setTimeout(resolve, 0));
	}
}

/**
 * Monta el widget con el DOM y los dobles dados.
 *
 * @param {Object} opciones
 * @returns {Promise<{chat: Object, session: Object, fetch: Function, flush: Function}>}
 */
async function montarWidget(opciones = {}) {
	const settings = Object.assign(
		{
			enabled: true,
			searchMode: 'client',
			searchFallback: false,
			title: 'Asistente Virtual',
			greeting: '¡Hola!',
			maxAnswerLength: 600,
			priorityTypes: ['convoca_faq', 'convoca_kb'],
			directThreshold: 0.4,
			contact: {},
		},
		opciones.settings || {}
	);

	const chat = Object.assign(
		{
			ready: true,
			config: { settings },
			index: { entries: [] },
			search: jest.fn().mockReturnValue({ results: [], clusters: [], related: [] }),
			init: jest.fn().mockResolvedValue(true),
			getRelatedContent: jest.fn().mockReturnValue([]),
		},
		opciones.chat || {}
	);

	const session = { addQuery: jest.fn(), getClicked: jest.fn().mockReturnValue([]), getContextMessage: jest.fn().mockReturnValue('') };

	document.body.innerHTML = opciones.html || HTML_FLOTANTE;
	window.ConvocaChat = jest.fn(() => chat);
	window.ConvocaSession = jest.fn(() => session);

	const base = {
		restUrl: 'https://ejemplo.org/wp-json/convoca/v1/assistant/',
		nonce: 'nonce-de-pruebas',
		indexUrl: 'https://ejemplo.org/uploads/convoca-assistant/index.json?v=abc',
		settings,
		i18n: Object.assign({ loading: 'Preparando asistente…', resultsLabel: 'Resultados' }, opciones.i18n || {}),
		lazyAssets: opciones.lazyAssets || null,
	};
	window.convocaAssistant = base;

	if (!opciones.sinFetch) {
		global.fetch = jest.fn().mockResolvedValue({
			ok: true,
			json: () => Promise.resolve({ success: true }),
		});
	}

	const codigo = fs.readFileSync(RUTA_WIDGET, 'utf8');
	new Function(codigo)(); // eslint-disable-line no-new-func
	await flush();

	return { chat, session, fetch: global.fetch, flush, settings };
}

/** Escribe en el campo y pulsa Enviar. */
async function enviar(texto, flush) {
	const input = document.getElementById('convoca-chat-input');
	const send = document.getElementById('convoca-chat-send');
	input.value = texto;
	send.click();
	await flush();
}

module.exports = { montarWidget, enviar, flush, HTML_FLOTANTE, HTML_INLINE };
