/**
 * Convoca Assistant — Widget UI
 *
 * Floating chat widget with full keyboard support, accessibility,
 * suggestion chips, markdown rendering, smart scroll, and feedback.
 *
 * @module ConvocaAssistant/Widget
 */

(function () {
	'use strict';

	class ConvocaWidget {
		constructor() {
			this.chat = null;
			this.isOpen = false;
			this.config = window.convocaAssistant || {};
			this.dom = {};
			this.userScrolledUp = false;
			this.messageCount = 0;
			this.lastQuery = '';
		}

		/**
		 * Initialize the widget.
		 */
		async init() {
			this.dom = {
				widget:      document.getElementById('convoca-assistant-widget'),
				toggle:      document.getElementById('convoca-assistant-toggle'),
				container:   document.getElementById('convoca-chat-container'),
				close:       document.querySelector('.convoca-chat-close'),
				messages:    document.querySelector('.convoca-chat-messages'),
				input:       document.getElementById('convoca-chat-input'),
				send:        document.getElementById('convoca-chat-send'),
				suggestions: document.querySelector('.convoca-chat-suggestions'),
				status:      document.querySelector('.convoca-chat-status'),
			};

			// Initialize session memory
			this.session = null;

			// Create widget DOM if not present (theme may not fire wp_footer). Si el dueño
			// apagó el widget flotante, solo se monta si la página trae el shortcode embebido.
			const inlineHost = document.querySelector('.convoca-assistant-inline');
			const enabled = this.config.settings?.enabled !== false;

			if (!this.dom.widget && (enabled || inlineHost)) {
				this.buildWidgetDOM();
			}

			if (!this.dom.widget) {
				return;
			}

			// Shortcode [convoca_assistant]: el chat se pinta DENTRO de la página y sin toggle
			// flotante. El PHP creaba `.convoca-assistant-inline` y el JS no lo miraba, así que la
			// página se quedaba con un div vacío (assistant#85).
			if (inlineHost) {
				const contenedor = document.getElementById('convoca-chat-container');

				if (contenedor) {
					inlineHost.appendChild(contenedor);
					contenedor.classList.add('convoca-chat-container--inline');
					contenedor.setAttribute('aria-modal', 'false');

					const boton = document.getElementById('convoca-assistant-toggle');
					if (boton) {
						boton.hidden = true;
					}

					this.inline = true;
				}
			}

			// Re-query DOM after potential creation
			this.dom.toggle    = document.getElementById('convoca-assistant-toggle');
			this.dom.container = document.getElementById('convoca-chat-container');
			this.dom.close     = document.querySelector('.convoca-chat-close');
			this.dom.messages  = document.querySelector('.convoca-chat-messages');
			this.dom.input     = document.getElementById('convoca-chat-input');
			this.dom.send      = document.getElementById('convoca-chat-send');
			this.dom.suggestions = document.querySelector('.convoca-chat-suggestions');
			this.dom.status    = document.querySelector('.convoca-chat-status');

			// Check maintenance mode
			if (this.config.i18n?.maintenance) {
				this.showMaintenance();
				return;
			}

			// El motor del chat (Fuse + memoria de sesión + engine) va en carga
			// diferida: se descarga la primera vez que alguien abre el widget, así
			// que quien no abre el chat no lo baja. El índice de conocimiento (cientos
			// de KB) va un paso más allá: solo al abrir, y una sola vez.
			// Si la página ya lo traía encolado (chat embebido con [convoca_assistant])
			// está disponible de entrada y se usa tal cual.
			if (window.ConvocaChat) {
				this.initEngine();
			} else {
				this.preloadOnIntent();
			}

			// Bind events
			if (this.dom.toggle) {
				this.dom.toggle.addEventListener('click', () => this.toggle());
			}
			this.dom.close.addEventListener('click', () => this.close());
			this.dom.send.addEventListener('click', () => this.send());
			this.dom.input.addEventListener('keydown', (e) => this.onInputKey(e));
			this.dom.messages.addEventListener('scroll', () => this.onScroll(), { passive: true });
			document.addEventListener('keydown', (e) => this.onGlobalKey(e));

			// Con el shortcode el chat está a la vista: se abre sin que nadie pulse nada.
			if (this.inline) {
				this.open();
			}

			// Observe auto-open setting
			const autoOpen = this.config.settings?.autoOpen || 'never';
			if (autoOpen === 'always') {
				setTimeout(() => this.open(), 1000);
			} else if (autoOpen === 'scroll') {
				this.initScrollTrigger();
			}

			// Idle pulse
			this.startIdlePulse();
		}

		/* ── Motor del chat en carga diferida ───── */

		/** Instancia sesión y chat si sus clases ya están cargadas. */
		initEngine() {
			this.session = window.ConvocaSession ? new window.ConvocaSession() : null;
			this.chat = window.ConvocaChat ? new window.ConvocaChat() : null;

			return !!this.chat;
		}

		/** Adelanta la descarga al primer gesto sobre el botón (ratón, toque, foco). */
		preloadOnIntent() {
			const preload = () => {
				this.loadEngine().catch(() => {});
			};

			['pointerdown', 'mouseenter', 'touchstart', 'focusin'].forEach((event) => {
				this.dom.toggle.addEventListener(event, preload, { once: true, passive: true });
			});
		}

		/**
		 * Descarga el motor del chat (Fuse + sesión + engine) la primera vez y lo deja
		 * instanciado. Repetir la llamada no vuelve a pedir nada: la promesa se cachea.
		 */
		loadEngine() {
			if (this.enginePromise) return this.enginePromise;

			const lazy = this.config.lazyAssets || {};

			(lazy.css || []).forEach((href) => this.injectCss(href));

			this.enginePromise = (lazy.js || [])
				.reduce((chain, src) => chain.then(() => this.injectScript(src)), Promise.resolve())
				.then(() => this.initEngine())
				.catch((error) => {
					this.enginePromise = null; // permite reintentar en el siguiente clic
					throw error;
				});

			return this.enginePromise;
		}

		injectScript(src) {
			return new Promise((resolve, reject) => {
				const script = document.createElement('script');
				script.src = src;
				script.async = false; // el orden importa: Fuse antes que el chat
				script.onload = () => resolve(true);
				script.onerror = () => reject(new Error('No se pudo cargar ' + src));
				document.head.appendChild(script);
			});
		}

		injectCss(href) {
			if (document.querySelector('link[data-convoca-lazy="' + href + '"]')) return;

			const link = document.createElement('link');
			link.rel = 'stylesheet';
			link.href = href;
			link.setAttribute('data-convoca-lazy', href);
			document.head.appendChild(link);
		}

		/* ── Open / Close / Toggle ──────────────── */

		async open() {
			// Si ya está abierto y cargó bien, nada que hacer. Si el intento anterior falló, se
			// vuelve a intentar (assistant#99).
			if (this.isOpen && !this.loadFailed) return;

			// El panel se abre ANTES de descargar el motor o el índice: el estado «Preparando
			// asistente…» y el mensaje de error se escriben dentro del panel, y antes se pintaban
			// en un contenedor aún oculto (display:none): un fallo de red parecía un clic muerto.
			if (this.loadFailed) {
				this.dom.messages?.querySelectorAll('.convoca-error').forEach((nodo) => nodo.remove());
			}
			this.loadFailed = false;
			this.mostrarPanel();

			// Motor en carga diferida: si todavía no está, se descarga ahora.
			if (!this.chat) {
				this.showStatus(this.config.i18n?.loading || 'Preparando asistente…');

				try {
					await this.loadEngine();
				} catch (error) {
					this.hideStatus();
					this.fallar('No se pudo cargar el asistente. Recarga la página e inténtalo de nuevo.');
					return;
				}

				this.hideStatus();

				if (!this.chat) {
					this.fallar('No se pudo cargar el asistente. Recarga la página e inténtalo de nuevo.');
					return;
				}
			}

			// Lazy: load the knowledge index on first open only.
			if (this.chat && !this.chat.ready && !this.loadingIndex) {
				this.loadingIndex = true;
				this.showStatus(this.config.i18n?.loading || 'Preparando asistente…');
				let loaded = false;
				try {
					loaded = await this.chat.init();
				} catch (error) {
					loaded = false;
				}
				this.loadingIndex = false;
				this.hideStatus();
				if (!loaded) {
					this.fallar('No se pudo cargar la base de conocimiento.');
					return;
				}
			}

			this.showSuggestions();
			this.scrollToBottom();
		}

		/**
		 * Deja el panel visible y el botón con su estado (aria-expanded incluido).
		 */
		mostrarPanel() {
			this.isOpen = true;
			this.dom.container.classList.add('convoca-open');
			this.dom.container.setAttribute('aria-hidden', 'false');
			if (this.dom.toggle) {
				this.dom.toggle.setAttribute('aria-label', 'Cerrar asistente virtual');
				this.dom.toggle.setAttribute('aria-expanded', 'true');
			}
			this.dom.widget?.classList.remove('convoca-idle');
			if (this.dom.input) this.dom.input.focus();
		}

		/**
		 * Marca el intento como fallido y deja el error visible dentro del panel abierto.
		 *
		 * @param {string} mensaje
		 */
		fallar(mensaje) {
			this.loadFailed = true;
			this.showError(mensaje);
		}

		close() {
			// En modo embebido no hay botón que abra ni cierre: cerrar dejaría el chat visible con
			// aria-hidden="true" y el foco de teclado entrando en contenido oculto a AT
			// (assistant#101).
			if (this.inline || !this.isOpen) return;
			this.isOpen = false;
			this.dom.container.classList.remove('convoca-open');
			this.dom.container.setAttribute('aria-hidden', 'true');
			if (this.dom.toggle) {
				this.dom.toggle.setAttribute('aria-label', 'Abrir asistente virtual');
				this.dom.toggle.setAttribute('aria-expanded', 'false');
				this.dom.toggle.focus();
			}
		}

		toggle() {
			// Con un error visible, el clic reintenta en vez de cerrar (assistant#99).
			if (this.isOpen && !this.loadFailed) {
				this.close();
			} else {
				this.open();
			}
		}

		/* ── Send message ───────────────────────── */

		/**
		 * Pregunta al endpoint /search del servidor y devuelve los resultados normalizados.
		 *
		 * El servidor devuelve `exact_title`; el widget mira `exactTitle` (assistant#97).
		 *
		 * @param {string} query
		 * @returns {Promise<Array>}
		 */
		async buscarEnServidor(query) {
			const respuesta = await fetch(this.config.restUrl + 'search', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': this.config.nonce },
				body: JSON.stringify({ query }),
			});
			const datos = respuesta.ok ? await respuesta.json() : { results: [] };
			return this.normalizarResultadosServidor(datos);
		}

		/**
		 * Pasa los resultados de /search a la forma que usa el render del widget.
		 *
		 * @param {Object} datos Respuesta del endpoint.
		 * @returns {Array}
		 */
		normalizarResultadosServidor(datos) {
			const lista = Array.isArray(datos?.results) ? datos.results : [];
			return lista
				.filter(r => r && r.entry && typeof r.entry === 'object')
				.map(r => ({
					entry: r.entry,
					score: parseFloat(r.score) || 0,
					exactTitle: !!(r.exact_title || r.exactTitle),
				}));
		}

		/**
		 * Agrupa resultados por categoría como hace el motor de cliente (para el modo Servidor).
		 *
		 * @param {Array} resultados Resultados normalizados.
		 * @returns {Array}
		 */
		agruparResultados(resultados) {
			const clusters = [];
			const vistos = new Set();

			for (const resultado of resultados) {
				const entry = resultado.entry;
				const cats = entry.categories || [];
				const tema = cats.length > 0 ? cats[0] : '';
				let cluster = clusters.find(c => c.theme === tema);
				if (!cluster) {
					cluster = { theme: tema, entries: [], scores: [] };
					clusters.push(cluster);
				}
				if (!vistos.has(entry.id)) {
					cluster.entries.push(entry);
					cluster.scores.push(resultado.score);
					vistos.add(entry.id);
				}
			}

			for (const c of clusters) {
				c.avgScore = c.scores.reduce((a, b) => a + b, 0) / (c.scores.length || 1);
				c.entries = c.entries.slice(0, 3);
			}

			return clusters.sort((a, b) => b.avgScore - a.avgScore).slice(0, 3);
		}

		async send(text) {
			const query = (text || this.dom.input.value).trim();
			if (!query || !this.chat?.ready) return;

			this.lastQuery = query;
			this.dom.input.value = '';
			this.hideSuggestions();

			this.addMessage(query, 'user');

			// Greeting detection — respond without search.
			const greetings = [
				'hola', 'buenos días', 'buenos dias', 'buenas tardes', 'buenas noches',
				'hey', 'hello', 'hi', 'saludos', 'qué tal', 'que tal', 'buenass',
			];
			const normalized = query.toLowerCase().trim().replace(/[¿?!¡,.]/g, '');
			if (greetings.includes(normalized) || greetings.some(g => normalized === g) || greetings.some(g => normalized.startsWith(g + ' '))) {
				const name = this.config.settings?.title || 'Asistente Virtual';
				const plantilla = this.config.i18n?.welcomeReply || '¡Hola! Soy %s. ¿En qué puedo ayudarte? 😊';
				this.addBotMessage(plantilla.replace('%s', name));
				// El saludo no es una consulta sin respuesta: no se registra (assistant#112).
				return;
			}

			const typingMsg = this.showTyping();

			const start = performance.now();
			const mode = this.config.settings?.searchMode || 'client';
			let results, clusters, related;

			if (mode === 'server' || mode === 'both') {
				// El ajuste «Servidor»/«Ambos» llega al front y cambia el motor de verdad.
				const servidor = await this.buscarEnServidor(query);
				if (mode === 'server') {
					results  = servidor;
					clusters = this.agruparResultados(servidor);
					related  = this.chat.getRelatedContent ? this.chat.getRelatedContent(servidor) : [];
				} else {
					const local = this.chat.search(query);
					const vistos = new Set(servidor.map(r => r.entry?.id));
					results  = servidor.concat(local.results.filter(r => !vistos.has(r.entry?.id)));
					clusters = local.clusters;
					related  = local.related;
				}
			} else {
				({ results, clusters, related } = this.chat.search(query));

				// Respaldo en servidor (assistant#91): con el modo Cliente y el ajuste activo, si
				// el navegador no encuentra nada se pregunta al endpoint /search.
				if (results.length === 0 && this.config.settings?.searchFallback) {
					const servidor = await this.buscarEnServidor(query);
					if (servidor.length > 0) {
						results  = servidor;
						clusters = this.agruparResultados(servidor);
						related  = this.chat.getRelatedContent ? this.chat.getRelatedContent(servidor) : [];
					}
				}
			}
			const elapsed = Math.round(performance.now() - start);

			if (typingMsg) typingMsg.remove();

			// Record in session
			const resultIds = results.map(r => r.entry.id);
			this.session.addQuery(query, resultIds);

			if (results.length > 0) {
				// Show context message from session
				const ctxMsg = this.session.getContextMessage(results);
				if (ctxMsg) {
					this.addBotMessage(ctxMsg, 'convoca-context');
				}

				// Show clustered results
				this.showClusteredResults(clusters, results, query, elapsed);

				// Show related content from graph
				this.showRelatedContent(related, results[0].entry);
			} else {
				this.showNoResults(query);
			}

			this.logInteraction(query, results, elapsed);
		}

		/**
		 * Show clustered results.
		 * @param {Array} clusters
		 * @param {Array} results
		 * @param {string} query
		 * @param {number} elapsed
		 */
		showClusteredResults(clusters, results, query, elapsed) {
			const hasMultipleThemes = clusters.length > 1;
			// En modo «Servidor» se listan todas las fuentes aunque caigan en un solo tema: el
			// endpoint devuelve hasta `search_max_results` y antes solo se veía la primera
			// (assistant#97). En cliente se mantiene el comportamiento de siempre.
			const listarFuentes = hasMultipleThemes || (this.config.settings?.searchMode === 'server' && results.length > 1);

			// Respuesta directa si el mejor resultado es una fuente prioritaria con
			// alta confianza (p. ej. match exacto de título en una FAQ). Así el chat
			// conversa: pregunta -> respuesta, en lugar de listar fuentes siempre.
			const top = results[0];
			const priorityTypes = this.chat?.config?.settings?.priorityTypes || ['convoca_faq', 'convoca_kb'];
			// 0.40 por defecto, no 0.55: con el scoring actual (todo pasa por 0.5 + peso/20) el
			// máximo práctico ronda 0.47, así que 0.55 solo lo alcanzaba una coincidencia exacta
			// de título y el chat contestaba con la lista de fuentes (issue #5, problema 1).
			const directThreshold = parseFloat(this.chat?.config?.settings?.directThreshold) || 0.40;
			const topIsPriority = top && priorityTypes.includes(top.entry.type);
			// Una página o una entrada también responden cuando su título coincide exactamente
			// con la consulta: antes solo podían serlo FAQ y wiki (issue #5, problema 4).
			const topEsRespuesta = topIsPriority || (top && top.exactTitle);
			if (topEsRespuesta && top.score >= directThreshold) {
				this.showResultEntry(top, query);
				return;
			}

			if (listarFuentes && clusters.length >= 1) {
				// La cabecera cuenta las fuentes que se listan debajo (assistant#121): agruparResultados
				// recorta a 3 entradas por tema y 3 temas, así que `results.length` anunciaba 10 y se
				// veían 3.
				const sourceCount = clusters.reduce((total, c) => total + c.entries.length, 0);
				const div = document.createElement('div');
				div.className = 'convoca-message convoca-message-bot convoca-hybrid';

				let html = `<div class="convoca-message-text"><p><strong>He encontrado información en ${sourceCount} fuentes:</strong></p></div>`;

				for (const cluster of clusters) {
					const themeLabel = cluster.theme || this.config.i18n?.resultsLabel || 'Resultados';
					html += `<div class="convoca-cluster"><div class="convoca-cluster-theme">📂 ${this.escapeHtml(themeLabel)}</div>`;
					for (const entry of cluster.entries) {
						const sourceLabel = entry.type === 'convoca_faq' ? 'FAQ' :
						                   entry.type === 'convoca_kb' ? 'Base de Conocimiento' :
						                   entry.type === 'post' ? 'Blog' :
						                   entry.type === 'page' ? 'Página' :
						                   entry.type === 'product' ? 'Producto' : entry.type;
						html += `<div class="convoca-cluster-entry">
							<a href="${this.escapeHtml(entry.url || '#')}" target="_blank" rel="noopener">
							📄 <strong>${this.escapeHtml(entry.title)}</strong></a>
							<span class="convoca-cluster-meta">(${sourceLabel})</span>
						</div>`;
					}
					html += '</div>';
				}

				div.innerHTML = html;
				this.dom.messages.appendChild(div);
				this.scrollToBottom();

			} else {
				// Single result
				this.showResultEntry(results[0], query);
			}
		}

		/**
		 * Show a single result entry.
		 * @param {Object} result
		 * @param {string} query
		 */
		showResultEntry(result, query) {
			const entry = result.entry;
			const div = document.createElement('div');
			div.className = 'convoca-message convoca-message-bot convoca-result';

			const maxLen = parseInt(this.config.settings?.maxAnswerLength, 10) || 600;
			const textoBase = String(entry.excerpt || entry.content || '').trim();
			const tieneTexto = textoBase !== '';
			// Una entrada sin excerpt ni content no se presenta como respuesta vacía: se enseña su
			// título (y sin botones de valorar/copiar, que no tendrían nada que valorar; assistant#105).
			const renderedContent = tieneTexto
				? this.renderMarkdown(this.truncate(textoBase, maxLen))
				: `<p><strong>${this.escapeHtml(entry.title || '')}</strong></p>`;
			const sourceLink = entry.url
				? `<div class="convoca-message-source"><a href="${this.escapeHtml(entry.url)}" target="_blank" rel="noopener noreferrer">→ ${this.escapeHtml(entry.title)}</a></div>`
				: '';
			const actions = tieneTexto
				? `
				<div class="convoca-message-actions">
					<button class="convoca-action-feedback" data-vote="up" data-query="${this.escapeHtml(query)}" data-id="${entry.id}" data-score="${result.score}" title="Me sirvió" aria-label="Me sirvió esta respuesta">👍</button>
					<button class="convoca-action-feedback" data-vote="down" data-query="${this.escapeHtml(query)}" title="No me sirvió" aria-label="No me sirvió esta respuesta">👎</button>
					<button class="convoca-action-copy" title="Copiar respuesta" aria-label="Copiar respuesta">📋</button>
				</div>`
				: '';

			div.innerHTML = `<div class="convoca-message-text">${renderedContent}</div>${sourceLink}${actions}`;

			this.dom.messages.appendChild(div);
			this.scrollToBottom();
			if (tieneTexto) {
				this.bindResultActions(div, query, entry, result.score);
			}
		}

		/**
		 * Show related content from the knowledge graph.
		 * @param {Array} related
		 * @param {Object} currentEntry
		 */
		showRelatedContent(related, currentEntry) {
			if (related.length === 0) return;

			const div = document.createElement('div');
			div.className = 'convoca-message convoca-message-bot convoca-related-section';
			div.innerHTML = '<div class="convoca-message-text"><p>🔗 <strong>También te puede interesar:</strong></p></div>';

			const chips = document.createElement('div');
			chips.className = 'convoca-chips';
			for (const rel of related) {
				const btn = document.createElement('button');
				btn.className = 'convoca-suggestion-chip';
				btn.dataset.query = rel.entry.title;
				btn.textContent = rel.entry.title;
				btn.addEventListener('click', () => {
					this.send(rel.entry.title);
				});
				chips.appendChild(btn);
			}
			div.appendChild(chips);
			this.dom.messages.appendChild(div);

			this.scrollToBottom();
		}

		/**
		 * Add a bot message.
		 * @param {string} text
		 * @param {string} cls
		 */
		addBotMessage(text, cls = '') {
			const div = document.createElement('div');
			div.className = ['convoca-message', 'convoca-message-bot', cls].filter(Boolean).join(' ');
			div.textContent = text;
			this.dom.messages.appendChild(div);
			this.scrollToBottom();
		}

		/* ── Message rendering ──────────────────── */

		addMessage(text, sender) {
			const div = document.createElement('div');
			div.className = `convoca-message convoca-message-${sender}`;

			if (sender === 'user') {
				div.textContent = text;
			}

			this.dom.messages.appendChild(div);
			this.messageCount++;
			this.scrollToBottom();
			return div;
		}

		showTyping() {
			const div = document.createElement('div');
			div.className = 'convoca-message convoca-message-bot convoca-typing';
			div.id = 'convoca-typing';
			div.setAttribute('aria-label', 'Escribiendo…');
			div.innerHTML = '<span></span><span></span><span></span>';
			this.dom.messages.appendChild(div);
			this.scrollToBottom();
			return div;
		}

		showResults(results, query) {
			const top = results[0];
			const entry = top.entry;

			const div = document.createElement('div');
			div.className = 'convoca-message convoca-message-bot convoca-result';

			// Content with markdown-like rendering
			const maxLen = parseInt(this.config.settings?.maxAnswerLength, 10) || 600;
			const text = this.truncate(entry.excerpt || entry.content, maxLen);
			const renderedContent = this.renderMarkdown(text);

			// Source link
			const sourceLink = entry.url
				? `<div class="convoca-message-source"><a href="${this.escapeHtml(entry.url)}" target="_blank" rel="noopener noreferrer">→ ${this.escapeHtml(entry.title)}</a></div>`
				: '';

			// Action buttons
			const actions = `
				<div class="convoca-message-actions">
					<button class="convoca-action-feedback" data-vote="up" data-query="${this.escapeHtml(query)}" data-id="${entry.id}" data-score="${top.score}" title="Me sirvió" aria-label="Me sirvió esta respuesta">👍</button>
					<button class="convoca-action-feedback" data-vote="down" data-query="${this.escapeHtml(query)}" title="No me sirvió" aria-label="No me sirvió esta respuesta">👎</button>
					<button class="convoca-action-copy" title="Copiar respuesta" aria-label="Copiar respuesta">📋</button>
				</div>`;

			div.innerHTML = `<div class="convoca-message-text">${renderedContent}</div>${sourceLink}${actions}`;

			this.dom.messages.appendChild(div);
			this.scrollToBottom();
			this.bindResultActions(div, query, entry, top.score);

			// Show "maybe also" suggestions
			if (results.length > 1) {
				this.showRelated(results.slice(1, 3), query);
			}
		}

		showNoResults(query) {
			const div = document.createElement('div');
			div.className = 'convoca-message convoca-message-bot convoca-noresult';
			// Contacto fallback configurable (decisión 2026-09-09): «¿Hablamos?».
			const contact = this.config.settings?.contact || {};
			const parts = [];
			if (contact.email) parts.push(`<a href="mailto:${this.escapeHtml(contact.email)}">${this.escapeHtml(contact.email)}</a>`);
			if (contact.whatsapp) parts.push(`<a href="https://wa.me/${this.escapeHtml(String(contact.whatsapp).replace(/\D/g, ''))}" target="_blank" rel="noopener">WhatsApp</a>`);
			else if (contact.phone) parts.push(`<a href="tel:${this.escapeHtml(String(contact.phone).replace(/\s/g, ''))}">${this.escapeHtml(contact.phone)}</a>`);
			const talkHtml = parts.length
				? `<div class="convoca-noresult-contact"><strong>${this.escapeHtml(this.config.i18n?.talkLabel || '¿Hablamos?')}</strong> ${parts.join(' · ')}</div>`
				: '';
			div.innerHTML = `<div class="convoca-message-text">${this.escapeHtml(this.config.i18n?.noResults || 'No encontré una respuesta. Reformula la pregunta o contacta con nosotros.')}</div>${talkHtml}
				<div class="convoca-message-actions">
					<button class="convoca-action-feedback" data-vote="down" data-query="${this.escapeHtml(query)}" title="Reportar">📝 Reportar</button>
				</div>`;
			this.dom.messages.appendChild(div);

			// El botón nacía muerto: los listeners se enganchaban solo en el render de resultados y
			// esta tarjeta no pasa por ahí (assistant#84). Aquí va el suyo, con `response_found=false`
			// para que el log distinga «no encontré nada» de un voto normal.
			div.querySelectorAll('.convoca-action-feedback').forEach(btn => {
				btn.addEventListener('click', () => {
					this.logFeedback(query, 0, 0, 'down', false);
					btn.textContent = '✅ Reportado';
					btn.disabled = true;
				});
			});
			this.scrollToBottom();
		}

		showMaintenance() {
			this.dom.toggle.style.display = 'none';
			const msg = document.createElement('div');
			msg.className = 'convoca-maintenance-msg';
			msg.textContent = this.config.i18n.maintenance;
			document.body.appendChild(msg);
		}

		showError(msg) {
			if (this.dom.messages) {
				const div = document.createElement('div');
				div.className = 'convoca-message convoca-message-bot convoca-error';
				div.textContent = msg;
				this.dom.messages.appendChild(div);
			}
		}

		showStatus(msg) {
			if (this.dom.messages) {
				const div = document.createElement('div');
				div.className = 'convoca-message convoca-message-bot convoca-loading';
				div.id = 'convoca-loading';
				div.textContent = msg;
				this.dom.messages.appendChild(div);
			}
		}

		hideStatus() {
			const el = document.getElementById('convoca-loading');
			if (el) el.remove();
		}

		/* ── Suggestions ─────────────────────────── */

		showSuggestions() {
			const container = this.dom.suggestions;
			if (!container) return;

			// Only show suggestions if there are few messages
			if (this.messageCount > 2) {
				container.style.display = 'none';
				return;
			}

			const suggestions = this.sugerenciasDeLaBase();
			if (suggestions.length === 0) {
				container.style.display = 'none';
				return;
			}

			const label = this.config.i18n?.suggestionsLabel || 'Sugerencias:';
			container.innerHTML = `<div class="convoca-suggestions-label">${this.escapeHtml(label)}</div>` +
				suggestions.map(s =>
					`<button class="convoca-suggestion-chip" data-query="${this.escapeHtml(s)}">${this.escapeHtml(s)}</button>`
				).join('');

			container.style.display = 'block';
			container.querySelectorAll('.convoca-suggestion-chip').forEach(btn => {
				btn.addEventListener('click', () => this.send(btn.dataset.query));
			});
		}

		/**
		 * Hasta tres sugerencias tomadas del índice cargado (assistant#104).
		 *
		 * Antes eran tres frases fijas en el JS: ni traducibles ni ligadas a la base, así que
		 * «¿Cómo funciona?» contestaba «No encontré una respuesta». Ahora se usan títulos de
		 * entradas con texto (primero las fuentes prioritarias, FAQ/KB): pulsar una encuentra algo.
		 *
		 * @returns {string[]}
		 */
		sugerenciasDeLaBase() {
			const entries = this.chat?.index?.entries || [];
			const priorityTypes = this.chat?.config?.settings?.priorityTypes || this.config.settings?.priorityTypes || ['convoca_faq', 'convoca_kb'];
			const conTexto = entries.filter(e => e && e.title && String(e.excerpt || e.content || '').trim() !== '');
			const prioritarias = conTexto.filter(e => priorityTypes.includes(e.type));
			const lista = (prioritarias.length > 0 ? prioritarias : conTexto)
				.map(e => String(e.title).trim())
				.filter((t, i, arr) => t !== '' && arr.indexOf(t) === i);

			return lista.slice(0, 3);
		}

		hideSuggestions() {
			if (this.dom.suggestions) {
				this.dom.suggestions.style.display = 'none';
			}
		}

		showRelated(related, query) {
			if (related.length === 0) return;

			const div = document.createElement('div');
			div.className = 'convoca-message convoca-message-bot convoca-related';
			div.innerHTML = '<div style="font-size:12px;color:#6b7280;margin-bottom:6px;">Quizás también te interese:</div>' +
				related.map(r =>
					`<button class="convoca-related-chip" data-query="${this.escapeHtml(r.entry.title)}">${this.escapeHtml(r.entry.title)}</button>`
				).join('');

			this.dom.messages.appendChild(div);
			this.scrollToBottom();

			div.querySelectorAll('.convoca-related-chip').forEach(btn => {
				btn.addEventListener('click', () => this.send(btn.dataset.query));
			});
		}

		/* ── Action buttons ──────────────────────── */

		bindResultActions(div, query, entry, score) {
			const id = entry.id;

			// Feedback
			div.querySelectorAll('.convoca-action-feedback').forEach(btn => {
				btn.addEventListener('click', () => {
					const vote = btn.dataset.vote;
					this.logFeedback(query, id, score, vote);
					btn.textContent = vote === 'up' ? '✅' : '👎✅';
					btn.disabled = true;
					btn.parentElement.querySelectorAll('.convoca-action-feedback').forEach(b => b.disabled = true);
				});
			});

			// Copy
			const copyBtn = div.querySelector('.convoca-action-copy');
			if (copyBtn) {
				copyBtn.addEventListener('click', () => {
					const text = entry.excerpt || entry.content || '';
					navigator.clipboard.writeText(text.substring(0, 1000)).then(() => {
						copyBtn.textContent = '✅';
						setTimeout(() => { copyBtn.textContent = '📋'; }, 2000);
					}).catch(() => {
						// Fallback
						const ta = document.createElement('textarea');
						ta.value = text.substring(0, 1000);
						document.body.appendChild(ta);
						ta.select();
						document.execCommand('copy');
						ta.remove();
						copyBtn.textContent = '✅';
					});
				});
			}
		}

		/* ── Markdown-like renderer ──────────────── */

		renderMarkdown(text) {
			let html = this.escapeHtml(text);

			// Bold **text**
			html = html.replace( /\*\*(.+?)\*\*/g, '<strong>$1</strong>' );

			// Italic *text*
			html = html.replace( /\*(.+?)\*/g, '<em>$1</em>' );

			// Inline code `code`
			html = html.replace( /`([^`]+)`/g, '<code>$1</code>' );

			// Links [text](url) — only allow http/https/mailto
			html = html.replace(
				/\[([^\]]+)\]\(([^)]+)\)/g,
				function ( match, text, url ) {
					url = url.trim();
					if ( /^(https?:\/\/|mailto:|\/|#)/.test( url ) ) {
						return '<a href="' + url + '" target="_blank" rel="noopener noreferrer">' + text + '</a>';
					}
					// Unsafe URL → render as plain text
					return text + ' (' + url + ')';
				}
			);

			// Unordered lists
			html = html.replace(/^[\s]*[-*+]\s+(.+)$/gm, '<li>$1</li>');
			html = html.replace(/(<li>.*<\/li>\n?)+/g, '<ul>$&</ul>');

			// Ordered lists
			html = html.replace(/^[\s]*\d+\.\s+(.+)$/gm, '<li>$1</li>');
			html = html.replace(/(?:^|\n)(<li>.*<\/li>\n?)+(?=\n|$)/g, '<ol>$&</ol>');

			// Blockquotes
			html = html.replace(/^&gt;\s+(.+)$/gm, '<blockquote>$1</blockquote>');

			// Line breaks: double newline = paragraph
			html = html.replace(/\n\n/g, '</p><p>');

			// Single newlines
			html = html.replace(/\n/g, '<br>');

			return `<p>${html}</p>`;
		}

		/* ── Input handling ──────────────────────── */

		onInputKey(e) {
			if (e.key === 'Enter' && !e.shiftKey) {
				e.preventDefault();
				this.send();
			}
		}

		onGlobalKey(e) {
			// Escape to close. En modo embebido el chat no se cierra: sigue visible y aria-hidden
			// dejaría el foco dentro de contenido oculto a las tecnologías de apoyo (assistant#101).
			if (e.key === 'Escape' && this.isOpen && !this.inline) {
				this.close();
				return;
			}
			// Focus trap: Tab cycles within the open dialog (WCAG 2.1.2).
			if (e.key === 'Tab' && this.isOpen) {
				const focusables = this.dom.container.querySelectorAll(
					'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])'
				);
				if (focusables.length === 0) return;
				const first = focusables[0];
				const last = focusables[focusables.length - 1];

				if (e.shiftKey && document.activeElement === first) {
					e.preventDefault();
					last.focus();
				} else if (!e.shiftKey && document.activeElement === last) {
					e.preventDefault();
					first.focus();
				}
			}
		}

		onScroll() {
			const el = this.dom.messages;
			const threshold = el.scrollHeight - el.clientHeight - 60;
			this.userScrolledUp = el.scrollTop < threshold;
		}

		/* ── Scroll trigger for auto-open ────────── */

		initScrollTrigger() {
			let triggered = false;
			const handler = () => {
				if (triggered) return;
				const scrollPercent = window.scrollY / (document.body.scrollHeight - window.innerHeight) * 100;
				const threshold = this.config.settings?.autoOpenScroll || 50;
				if (scrollPercent >= threshold) {
					triggered = true;
					this.open();
					window.removeEventListener('scroll', handler);
				}
			};
			window.addEventListener('scroll', handler, { passive: true });
		}

		/* ── Idle pulse ──────────────────────────── */

		startIdlePulse() {
			if (this.isOpen) return;
			let pulseCount = 0;
			const interval = setInterval(() => {
				if (this.isOpen) { clearInterval(interval); return; }
				pulseCount++;
				this.dom.widget.classList.add('convoca-idle');

				// Stop after 3 pulses (30s total)
				if (pulseCount >= 3) {
					clearInterval(interval);
					setTimeout(() => this.dom.widget.classList.remove('convoca-idle'), 10000);
				}
			}, 10000);
		}

		/* ── Helpers ─────────────────────────────── */

		scrollToBottom() {
			if (this.userScrolledUp) return;
			requestAnimationFrame(() => {
				this.dom.messages.scrollTop = this.dom.messages.scrollHeight;
			});
		}

		escapeHtml(text) {
			const d = document.createElement('div');
			d.textContent = text == null ? '' : String(text);
			return d.innerHTML
				.replace(/"/g, '&quot;')
				.replace(/'/g, '&#039;');
		}

		truncate(text, max) {
			return text && text.length > max ? text.substring(0, max) + '…' : (text || '');
		}

		/* ── Logging ─────────────────────────────── */

		async logInteraction(query, results, timeMs) {
			if (!this.config.restUrl) return;
			const data = {
				query, response_found: results.length > 0,
				response_id: results.length > 0 ? results[0].entry.id : null,
				score: results.length > 0 ? results[0].score : 0,
				clicked: false, time_ms: timeMs, page_url: window.location.href,
			};
			try { await fetch(this.config.restUrl + 'log', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': this.config.nonce },
				body: JSON.stringify(data),
			}); } catch (e) { /* silent */ }
		}

		async logFeedback(query, responseId, score, vote, responseFound = true) {
			if (!this.config.restUrl) return;
			try { await fetch(this.config.restUrl + 'log', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': this.config.nonce },
				body: JSON.stringify({
					query, response_found: responseFound, response_id: responseId,
					score, clicked: vote === 'up', time_ms: 0, page_url: window.location.href,
				}),
			}); } catch (e) { /* silent */ }
		}

		/**
		 * Build widget DOM dynamically when PHP hooks don't render it.
		 */
		buildWidgetDOM() {
			const color = this.config.settings?.primaryColor || '#2563eb';
			const title = this.config.settings?.title || 'Asistente Virtual';
			const greeting = this.config.settings?.greeting ?? '¡Hola! ¿En qué puedo ayudarte?';
			const position = this.config.settings?.position === 'bottom-left' ? 'bottom-left' : 'bottom-right';

			const w = document.createElement('div');
			w.id = 'convoca-assistant-widget';
			w.className = 'convoca-assistant-widget convoca-idle';
			w.style.setProperty('--convoca-primary', color);
			w.dataset.position = position;

			w.innerHTML = `
				<button id="convoca-assistant-toggle" class="convoca-assistant-toggle"
				        aria-label="Abrir asistente virtual" aria-expanded="false"
				        aria-controls="convoca-chat-container">
					<svg width="36" height="36" viewBox="0 0 24 24" fill="none"
					     stroke="currentColor" stroke-width="1.8"
					     stroke-linecap="round" stroke-linejoin="round">
						<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>
						<path d="M8 10h8M8 14h5"/>
					</svg>
				</button>
				<div id="convoca-chat-container" class="convoca-chat-container" role="dialog"
				     aria-label="${this.escapeHtml(title)}" aria-hidden="true" aria-modal="true">
					<div class="convoca-chat-header">
						<span class="convoca-chat-title">${this.escapeHtml(title)}</span>
						<button class="convoca-chat-close" aria-label="Cerrar">&times;</button>
					</div>
					<div class="convoca-chat-messages" role="log" aria-live="polite"
					     aria-relevant="additions" aria-atomic="false">
						<div class="convoca-message convoca-message-bot">
							${this.escapeHtml(greeting)}
						</div>
					</div>
					<div class="convoca-chat-suggestions"></div>
					<div class="convoca-chat-input-area">
						<input type="text" id="convoca-chat-input" class="convoca-chat-input"
						       placeholder="Escribe tu pregunta aquí..." aria-label="Pregunta"
						       autocomplete="off" />
						<button id="convoca-chat-send" class="convoca-chat-send"
						        aria-label="Enviar">&#9654;</button>
					</div>
				</div>
			`;

			document.body.appendChild(w);
			this.dom.widget = w;
		}
	}

	// Auto-init
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', () => new ConvocaWidget().init());
	} else {
		new ConvocaWidget().init();
	}
})();
