/**
 * Convoca Assistant — Chat Engine (KG Evolution)
 *
 * Fuse.js search engine with:
 * - Composite scoring: fuzzy + graph + exact + synonym + stem + coverage + recency + weight
 * - n-gram matching (unigram, bigram, trigram)
 * - Light Spanish lemmatization
 * - Result clustering by theme
 * - Knowledge graph integration (related content)
 * - Hybrid response rendering
 *
 * @module ConvocaAssistant/Chat
 */

(function () {
	'use strict';

	const SCORE_THRESHOLD = 0.10;

	/* ── Lemma dictionary (Spanish, compact) ─────── */

	const LEMMAS = {
		// Verb lemmas
		'inscribir': ['inscribo', 'inscribes', 'inscribe', 'inscribimos', 'inscribís', 'inscriben',
			           'inscribí', 'inscribiste', 'inscribió', 'inscribieron',
			           'inscribía', 'inscribías', 'inscribíamos', 'inscribíais', 'inscribían',
			           'inscribiré', 'inscribirás', 'inscribirá', 'inscribiremos', 'inscribiréis', 'inscribirán',
			           'inscrito', 'inscrita', 'inscritos', 'inscritas',
			           'inscripción', 'inscripciones', 'inscribirse'],
		'registrar': ['registro', 'registras', 'registra', 'registramos', 'registráis', 'registran',
			          'registré', 'registraste', 'registró', 'registraron',
			          'registraba', 'registrabas', 'registrábamos',
			          'registraré', 'registrarás', 'registrará', 'registraremos',
			          'registrado', 'registrada', 'registrados', 'registradas',
			          'registración', 'registraciones', 'registrarse'],
		'pagar': ['pago', 'pagas', 'paga', 'pagamos', 'pagáis', 'pagan',
			      'pagué', 'pagaste', 'pagó', 'pagaron',
			      'pagaba', 'pagabas', 'pagábamos',
			      'pagaré', 'pagarás', 'pagará', 'pagaremos',
			      'pagado', 'pagada', 'pagados', 'pagadas',
			      'pago', 'pagos', 'pagador', 'pagadora'],
		'renovar': ['renuevo', 'renuevas', 'renueva', 'renovamos', 'renováis', 'renuevan',
			        'renové', 'renovaste', 'renovó', 'renovaron',
			        'renovaba', 'renovabas', 'renovábamos',
			        'renovaré', 'renovarás', 'renovará', 'renovaremos',
			        'renovado', 'renovada', 'renovados', 'renovadas',
			        'renovación', 'renovaciones', 'renovable', 'renovables'],
		'solicitar': ['solicito', 'solicitas', 'solicita', 'solicitamos', 'solicitáis', 'solicitan',
			          'solicité', 'solicitaste', 'solicitó', 'solicitaron',
			          'solicitaba', 'solicitabas', 'solicitábamos',
			          'solicitaré', 'solicitarás', 'solicitará', 'solicitaremos',
			          'solicitado', 'solicitada', 'solicitados', 'solicitadas',
			          'solicitud', 'solicitudes', 'solicitante', 'solicitantes'],
		'contactar': ['contacto', 'contactas', 'contacta', 'contactamos', 'contactáis', 'contactan',
			          'contacté', 'contactaste', 'contactó', 'contactaron',
			          'contactaba', 'contactabas', 'contactábamos',
			          'contactaré', 'contactarás', 'contactará', 'contactaremos',
			          'contactado', 'contactada', 'contactados', 'contactadas',
			          'contacto', 'contactos'],
		'participar': ['participo', 'participas', 'participa', 'participamos', 'participáis', 'participan',
			           'participé', 'participaste', 'participó', 'participaron',
			           'participaba', 'participabas', 'participábamos',
			           'participaré', 'participarás', 'participará', 'participaremos',
			           'participado', 'participada', 'participados', 'participadas',
			           'participación', 'participaciones', 'participante', 'participantes'],
		'gestionar': ['gestiono', 'gestionas', 'gestiona', 'gestionamos', 'gestionáis', 'gestionan',
			          'gestioné', 'gestionaste', 'gestionó', 'gestionaron',
			          'gestionaba', 'gestionabas', 'gestionábamos',
			          'gestionaré', 'gestionarás', 'gestionará', 'gestionaremos',
			          'gestionado', 'gestionada', 'gestionados', 'gestionadas',
			          'gestión', 'gestiones', 'gestor', 'gestora'],
		'descargar': ['descargo', 'descargas', 'descarga', 'descargamos', 'descargáis', 'descargan',
			          'descargué', 'descargaste', 'descargó', 'descargaron',
			          'descargaba', 'descargabas', 'descargábamos',
			          'descargaré', 'descargarás', 'descargará', 'descargaremos',
			          'descargado', 'descargada', 'descargados', 'descargadas',
			          'descarga', 'descargas', 'descargable', 'descargables'],
		'organizar': ['organizo', 'organizas', 'organiza', 'organizamos', 'organizáis', 'organizan',
			          'organicé', 'organizaste', 'organizó', 'organizaron',
			          'organizaba', 'organizabas', 'organizábamos',
			          'organizaré', 'organizarás', 'organizará', 'organizaremos',
			          'organizado', 'organizada', 'organizados', 'organizadas',
			          'organización', 'organizaciones', 'organizador', 'organizadora',
			          'organizativo', 'organizativa'],
		'necesitar': ['necesito', 'necesitas', 'necesita', 'necesitamos', 'necesitáis', 'necesitan',
			          'necesité', 'necesitaste', 'necesitó', 'necesitaron',
			          'necesitaba', 'necesitabas', 'necesitábamos',
			          'necesitaré', 'necesitarás', 'necesitará', 'necesitaremos',
			          'necesitado', 'necesitada', 'necesitados', 'necesitadas',
			          'necesidad', 'necesidades', 'necesario', 'necesaria'],
		// Noun lemmas
		'socio': ['socia', 'socios', 'socias', 'asociado', 'asociada', 'asociados', 'asociadas',
			      'asociacion', 'asociaciones', 'asociarse', 'asociar'],
		'documento': ['documentos', 'documental', 'documentación', 'documentado', 'documentada'],
		'cuota': ['cuotas', 'cuotificar', 'cuotificación'],
		'taller': ['talleres', 'tallerista', 'talleristas'],
		'horario': ['horarios', 'horaria', 'horarias', 'horario', 'hora', 'horas'],
		'precio': ['precios', 'preciar', 'preciado', 'coste', 'costes', 'costo', 'costos', 'tarifa', 'tarifas'],
		'curso': ['cursos', 'cursar', 'cursado', 'cursando'],
		'actividad': ['actividades', 'activo', 'activa', 'activos', 'activas', 'activar', 'activado'],
		'formulario': ['formularios', 'formular', 'formulado', 'formación'],
		'voluntario': ['voluntaria', 'voluntarios', 'voluntarias', 'voluntariado'],
		'membresía': ['membresías', 'membresia', 'membresias', 'membersía', 'membersias'],
		'beneficio': ['beneficios', 'beneficiar', 'beneficiado', 'beneficiaria', 'beneficiario'],
		'evento': ['eventos', 'eventual'],
		'proyecto': ['proyectos', 'proyectar', 'proyectado'],
		'certificado': ['certificados', 'certificar', 'certificada', 'certificación', 'certificaciones'],
	};

	/* ── n-gram generator ────────────────────────── */

	/**
	 * Generate n-grams from tokens.
	 * @param {string[]} tokens
	 * @param {number} maxN
	 * @returns {{unigrams: string[], bigrams: string[], trigrams: string[]}}
	 */
	function generateNgrams(tokens, maxN = 3) {
		const result = { unigrams: tokens };

		if (maxN >= 2) {
			result.bigrams = [];
			for (let i = 0; i < tokens.length - 1; i++) {
				result.bigrams.push(tokens[i] + ' ' + tokens[i + 1]);
			}
		}

		if (maxN >= 3) {
			result.trigrams = [];
			for (let i = 0; i < tokens.length - 2; i++) {
				result.trigrams.push(tokens[i] + ' ' + tokens[i + 1] + ' ' + tokens[i + 2]);
			}
		}

		return result;
	}

	/* ── Lemmatizer ──────────────────────────────── */

	/**
	 * Find the lemma (canonical form) of a word.
	 * @param {string} word - Lowercase word
	 * @returns {string} Lemma or word itself if not found
	 */
	function lemmatize(word) {
		if (word.length < 3) return word;

		// Direct lookup in lemma dictionary values → find the key
		for (const [lemma, forms] of Object.entries(LEMMAS)) {
			if (lemma === word) return lemma;
			for (const form of forms) {
				if (form === word) return lemma;
			}
		}

		return word;
	}

	/**
	 * Expand a word with lemmas for more matching.
	 * @param {string} word
	 * @returns {string[]} [original, lemma, ...other forms]
	 */
	function expandWithLemmas(word) {
		const results = [word];
		const lemma = lemmatize(word);
		if (lemma !== word) {
			results.push(lemma);
			// Add a few representative forms
			const forms = LEMMAS[lemma];
			if (forms) {
				// Add first 3 forms as examples
				for (let i = 0; i < Math.min(3, forms.length); i++) {
					if (forms[i] !== word && forms[i] !== lemma) {
						results.push(forms[i]);
					}
				}
			}
		}
		return [...new Set(results)];
	}

	/* ── Clustering ──────────────────────────────── */

	/**
	 * Cluster search results by theme (category).
	 * @param {Array} results - Scored results
	 * @returns {Array} Clusters
	 */
	function clusterResults(results) {
		const clusters = [];
		const seen = new Set();

		for (const result of results) {
			const entry = result.entry;
			const cats = entry.categories || [];

			// Find or create cluster by first category
			let clusterKey = cats.length > 0 ? cats[0] : 'general';
			let cluster = clusters.find(c => c.theme === clusterKey);

			if (!cluster) {
				cluster = { theme: clusterKey, entries: [], scores: [] };
				clusters.push(cluster);
			}

			if (!seen.has(entry.id)) {
				cluster.entries.push(entry);
				cluster.scores.push(result.score);
				seen.add(entry.id);
			}
		}

		// Sort clusters by average score, limit to 3 clusters, 3 entries each
		for (const c of clusters) {
			c.avgScore = c.scores.reduce((a, b) => a + b, 0) / c.scores.length;
			c.entries = c.entries.slice(0, 3);
		}

		return clusters
			.sort((a, b) => b.avgScore - a.avgScore)
			.slice(0, 3);
	}

	/* ── Main engine ─────────────────────────────── */

	class ConvocaChat {
		constructor() {
			this.fuse = null;
			this.index = null;
			this.graph = null;
			this.config = window.convocaAssistant || {};
			this.ready = false;
		}

		/**
		 * Initialize: fetch index + graph.
		 * @returns {Promise<boolean>}
		 */
		async init() {
			try {
				const url = this.config.indexUrl || '/wp-content/uploads/convoca-assistant/index.json';
				const response = await fetch(url);
				if (!response.ok) throw new Error(`HTTP ${response.status}`);
				this.index = await response.json();
				if (!this.index || !this.index.entries) throw new Error('Invalid index');

				// Load knowledge graph
				await this.loadGraph();

				const weights = this.config.settings?.weights || {};
				const threshold = this.config.settings?.threshold || 0.4;
				const distance = this.config.settings?.distance || 100;

				this.fuse = new Fuse(this.index.entries, {
					includeScore: true,
					shouldSort: false,
					threshold,
					distance,
					keys: [
						{ name: 'title',     weight: weights.title     || 4 },
						{ name: 'keywords',  weight: weights.keywords  || 3 },
						{ name: 'categories',weight: weights.categories|| 2 },
						{ name: 'content',   weight: weights.content   || 1 },
						{ name: 'tags',      weight: weights.tags      || 1 },
					],
				});

				this.ready = true;
				return true;
			} catch (err) {
				console.error('[Convoca Assistant] Init error:', err);
				this.ready = false;
				return false;
			}
		}

		/**
		 * Load graph.json for related content.
		 *
		 * Se pide con la misma versión que el índice (`?v=<hash>`): si no, el navegador o la CDN
		 * podían servir el grafo de una reconstrucción anterior (assistant#92).
		 */
		async loadGraph() {
			try {
				const indexUrl = this.config.indexUrl || '';
				const baseUrl = indexUrl.substring(0, indexUrl.lastIndexOf('/'));
				const version = (indexUrl.match(/\?[^#]*/) || [''])[0];
				const graphUrl = this.config.graphUrl || (baseUrl + '/graph.json' + version);
				const res = await fetch(graphUrl);
				if (res.ok) {
					this.graph = await res.json();
				}
			} catch (e) {
				this.graph = null;
			}
		}

		/**
		 * Search with composite scoring + clustering.
		 * @param {string} query
		 * @returns {{results: Array, clusters: Array, related: Array}}
		 */
		search(query) {
			if (!this.ready || !this.fuse || !this.index) {
				return { results: [], clusters: [], related: [] };
			}

			const maxResults = this.config.settings?.maxResults || 10;
			const synonyms = this.index.synonyms || {};
			const stopWords = this.index.stop_words || [];

			// 1. Normalize
			const normalized = this.normalize(query);

			// 2. Tokenize
			const tokens = this.tokenize(normalized, stopWords);
			if (tokens.length === 0) return { results: [], clusters: [], related: [] };

			// 3. Generate n-grams
			const ngrams = generateNgrams(tokens, 3);

			// 4. Expand with synonyms + lemmas
			const expanded = this.expandSemantic(tokens, synonyms);

			// 5. Build search queries — tokens (sin stopwords) primero: en preguntas
			// tipo FAQ la palabra clave distingue más que la frase con relleno.
			const searchQueries = [];

			// Tokens limpios primero (más precisos para títulos FAQ).
			searchQueries.push( tokens.join( ' ' ) );
			// Original tokens (without synonym expansion).
			const originalTokens = this.expandSemantic( tokens, {} );
			searchQueries.push( originalTokens.join( ' ' ) );

			// n-grams as additional queries.
			if ( ngrams.trigrams?.length ) searchQueries.push( ...ngrams.trigrams );
			if ( ngrams.bigrams?.length ) searchQueries.push( ...ngrams.bigrams );

			// Expanded query (with synonyms + lemmas) as final fallback.
			searchQueries.push( expanded.join( ' ' ) );

			// Frase completa normalizada al final (fallback fuzzy amplio).
			searchQueries.push( normalized );

			// 6. Run Fuse.js with each query, collect unique results
			// La consulta se lanza con varias formulaciones (tokens, n-gramas, frase normalizada) y
			// una entrada puede aparecer en varias. Se guardan TODAS las apariciones para puntuar
			// cada una y quedarse con la mejor: antes se guardaba solo la primera y una entrada que
			// Fuse encontraba con distancia 0.018 en un n-grama acababa puntuada con el resultado
			// peor de otra formulación (issue #5, problema 2).
			const candidatos = new Map();

			for (const sq of searchQueries) {
				const fuseResults = this.fuse.search(sq);
				for (const fr of fuseResults) {
					const previos = candidatos.get(fr.item.id);
					if (previos === undefined) {
						candidatos.set(fr.item.id, [fr]);
					} else {
						previos.push(fr);
					}
				}
			}
			/*
			 * Rescate por palabra clave (issue #14). Las consultas que se lanzan son los tokens juntos, los
			 * bigramas y los trigramas: con «¿dónde dejo la bici?» se buscaba «donde dejo bici» y sus
			 * trozos, pero **nunca** «bici», que es justo la palabra de la FAQ del aparcabicis. Lanzar los
			 * tokens sueltos a Fuse lo arreglaba, pero metía tanto candidato que la recall@3 del arnés caía
			 * 3 puntos (90,9 % → 87,9 %): se cambiaba un caso por ensuciar el ranking. Aquí el rescate es
			 * quirúrgico: sólo entran las entradas cuya **palabra clave** contiene el token tal cual.
			 */
			if ( this.index && Array.isArray( this.index.entries ) ) {
				const claves = tokens.filter( tk => tk.length >= 4 );
				for ( const entrada of this.index.entries ) {
					const kw = this.normalize( ( entrada.keywords || [] ).join( ' ' ) );
					if ( '' === kw ) continue;
					if ( ! claves.some( tk => kw.includes( tk ) ) ) continue;
					if ( candidatos.has( entrada.id ) ) continue;
					// Se puntúa con la misma escala que las apariciones de Fuse pero con la mejor
					// coincidencia posible (distancia 0): es una coincidencia literal de palabra clave.
					candidatos.set( entrada.id, [ { item: entrada, score: 0 } ] );
				}
			}

			const rawResults = [];
			for (const lista of candidatos.values()) {
				rawResults.push(...lista);
			}

			// 7. Score with composite
			const priorityTypes = this.config.settings?.priorityTypes || ['convoca_faq', 'convoca_kb'];
			const priorityBoost = parseFloat(this.config.settings?.priorityBoost) || 1.0;
			const scored = rawResults.map(r => {
				const base = this.compositeScore(r.item, normalized, tokens, expanded, 1 - (r.score || 0));
				// Fuentes prioritarias (FAQ/wiki) reciben boost: responden primero cuando hay match.
				let boosted = priorityTypes.includes(r.item.type) ? base * priorityBoost : base;
				// Exact-title priority: si el título normalizado coincide con la consulta
				// (o uno contiene al otro), esta entrada ES la respuesta directa.
				// Evita que la conectividad del grafo opaque un match exacto de título.
				const titleNorm = this.normalize(r.item.title || '');
				let exactTitle = false;
				if (titleNorm && normalized) {
					const contains = normalized.length >= 6 &&
						(titleNorm.includes(normalized) || normalized.includes(titleNorm));
					if (titleNorm === normalized || contains) {
						boosted = Math.max(boosted, 0.90);
					}
					// Coincidencia EXACTA (no «contiene»): desempata y permite que una página o
					// entrada sea respuesta directa (issue #5, problemas 3 y 4).
					exactTitle = titleNorm === normalized;
				}
				return {
					entry: r.item,
					score: Math.min(boosted, 1.0),
					exactTitle,
				};
			});

			// 8. Filter & sort
			// Una entrada, una fila: la de mejor puntuación final (y a igualdad, la de título exacto).
			const porEntrada = new Map();
			for (const sc of scored) {
				const previo = porEntrada.get(sc.entry.id);
				const mejor = previo === undefined
					|| sc.score > previo.score
					|| (sc.score === previo.score && sc.exactTitle && !previo.exactTitle);
				if (mejor) {
					porEntrada.set(sc.entry.id, sc);
				}
			}
			const filtered = Array.from(porEntrada.values()).filter(r => r.score >= SCORE_THRESHOLD);
			// Desempate (issue #5, problema 3): cuando dos entradas empatan en la puntuacion
			// TOPE de coincidencia de titulo (0.90), la coincidencia EXACTA de titulo va primero
			// y, a igualdad, una PAGINA cede ante una FAQ/wiki del mismo tema (la pagina es
			// navegacion; la FAQ es la respuesta). Antes ganaba la que hubiera entrado primero en
			// los resultados, que solia ser la pagina.
			// Solo se mueve el empate pagina<->fuente prioritaria: medido con el arnes de calidad,
			// un desempate general a favor de FAQ/wiki le quitaba el primer puesto a entradas
			// legitimas (p. ej. «taller» respondido por una entrada de blog) y costaba 3 puntos
			// de recall@1 en el cliente (78,8% -> 75,8%).
			filtered.sort((a, b) => {
				if (b.score !== a.score) return b.score - a.score;
				if (a.score >= 0.9) {
					if (a.exactTitle !== b.exactTitle) return a.exactTitle ? -1 : 1;
					const pagA = a.entry.type === 'page';
					const pagB = b.entry.type === 'page';
					if (pagA !== pagB) {
						const otra = pagA ? b : a;
						if (priorityTypes.includes(otra.entry.type)) return pagA ? 1 : -1;
					}
				}
				return 0;
			});
			const topResults = filtered.slice(0, maxResults);

			// 9. Cluster
			const clusters = clusterResults(topResults);

			// 10. Related content from graph
			const related = this.getRelatedContent(topResults);

			return { results: topResults, clusters, related };
		}

		/**
		 * Get related content from graph for top result.
		 * @param {Array} results
		 * @returns {Array}
		 */
		getRelatedContent(results) {
			if (!this.graph || !this.graph.edges || results.length === 0) return [];
			const topId = results[0].entry.id;
			const related = [];
			const seen = new Set();

			for (const edge of this.graph.edges) {
				let relatedId = null;
				if (edge.from === topId) relatedId = edge.to;
				else if (edge.to === topId) relatedId = edge.from;

				if (relatedId && !seen.has(relatedId)) {
					seen.add(relatedId);
					const entry = this.index.entries.find(e => e.id === relatedId);
					if (entry) {
						related.push({ entry, weight: edge.weight, type: edge.type });
					}
				}
			}

			return related
				.sort((a, b) => b.weight - a.weight)
				.slice(0, 4);
		}

		/* ── Composite score ────────────────────── */

		compositeScore(entry, normalized, tokens, expanded, fuzzyScore) {
			// Normalizar (quitar tildes/signos) igual que el query para que
			// exactMatchBonus y el resto de comparaciones funcionen en español.
			const title    = this.normalize(entry.title    || '');
			const content  = this.normalize(entry.content  || '');
			const keywords = this.normalize((entry.keywords || []).join(' '));
			const cats     = this.normalize((entry.categories||[]).join(' '));
			const tags     = this.normalize((entry.tags     || []).join(' '));
			const excerpt  = this.normalize(entry.excerpt  || '');
			const weight   = entry.weight || 1.0;

			// El peso de una entrada solo refuerza coincidencias FUERTES: su titulo o sus
			// palabras clave contienen la consulta entera. Antes era un multiplicador global
			// que tocaba TODAS las coincidencias, de modo que subir el peso de una entrada
			// para que ganase su propia pregunta le robaba consultas flojas a otras (issue #5,
			// problema 5: con peso 8 se arreglaban 7 consultas y se rompian 11).
			// En coincidencia floja se usa el peso NORMAL del tipo (el configurado para ese
			// tipo de contenido), de modo que una entrada con el peso de fabrica no cambia y
			// solo se neutraliza el exceso de peso artificial.
			const matchFuerte =
				normalized.length >= 3 &&
				(title.includes(normalized) || keywords.includes(normalized));
			const pesosTipo = this.config.settings?.weightDefaults || {};
			const pesoNormal = parseFloat(pesosTipo[entry.type]) || weight;
			const pesoEfectivo = matchFuerte ? weight : pesoNormal;

			// Graph score (how connected)
			const graphScore = this.calcGraphScore(entry.id);

			// Pesos configurables del ranking (espejo del Searcher.php del servidor).
			const w = this.config.settings?.rankingWeights || {};
			const wFuzzy      = parseFloat(w.fuzzy)      || 0.45;
			const wGraph      = parseFloat(w.graph)      || 0.10;
			const wExact      = parseFloat(w.exact)      || 0.15;
			const wExactTitle = parseFloat(w.exactTitle) || 0.15;

			const score =
				(fuzzyScore        * wFuzzy) +
				(graphScore        * wGraph) +
				(this.exactMatchBonus(normalized, title, keywords, content, wExactTitle) * wExact) +
				(this.synonymBonus(content + ' ' + title, tokens, expanded) * 0.10) +
				(this.stemBonus(tokens, title, content, keywords)            * 0.05) +
				(this.coverageScore(tokens, title, content, keywords, cats, tags, excerpt) * 0.05) +
				(this.recencyBonus(entry.date || entry.modified || '')       * 0.05) +
				((pesoEfectivo / 10.0) * 0.05);

			return Math.min(score * (0.5 + (pesoEfectivo / 20.0)), 1.0);
		}

		/**
		 * Calculate graph score for an entry.
		 * @param {number} entryId
		 * @returns {number}
		 */
		calcGraphScore(entryId) {
			if (!this.graph || !this.graph.edges || this.graph.edges.length === 0) return 0;
			let count = 0;
			const total = this.graph.edges.length;
			for (const edge of this.graph.edges) {
				if (edge.from === entryId || edge.to === entryId) count++;
			}
			return total > 0 ? Math.min(count / Math.sqrt(total), 1.0) : 0;
		}

		/* ── Score components ───────────────────── */

		exactMatchBonus(query, title, keywords, content, exactTitleWeight = 0.15) {
			if (title.includes(query))    return exactTitleWeight;
			if (keywords.includes(query)) return 0.10;
			if (content.includes(query))  return 0.05;
			return 0;
		}

		synonymBonus(text, tokens, expanded) {
			const extra = expanded.filter(w => !tokens.includes(w));
			if (extra.length === 0) return 0;
			const hits = extra.filter(syn => text.includes(syn)).length;
			return (hits / extra.length) * 0.10;
		}

		stemBonus(tokens, title, content, keywords) {
			const space = title + ' ' + content + ' ' + keywords;
			let hits = 0;
			for (const w of tokens) {
				const forms = expandWithLemmas(w);
				if (forms.some(f => f.length >= 3 && space.includes(f))) hits++;
			}
			return tokens.length > 0 ? (hits / tokens.length) * 0.05 : 0;
		}

		coverageScore(tokens, title, content, keywords, cats, tags, excerpt) {
			const space = `${title} ${content} ${keywords} ${cats} ${tags} ${excerpt}`;
			if (tokens.length === 0) return 0;
			const matches = tokens.filter(w => space.includes(w)).length;
			return matches / tokens.length;
		}

		recencyBonus(dateStr) {
			if (!dateStr) return 0;
			const date = new Date(dateStr);
			if (isNaN(date.getTime())) return 0;
			const days = (Date.now() - date.getTime()) / 86400000;
			if (days < 30)  return 0.05;
			if (days < 90)  return 0.03;
			if (days < 365) return 0.01;
			return 0;
		}

		/* ── Semantic expansion ──────────────────── */

		/**
		 * Expand tokens with synonyms + lemmas.
		 * @param {string[]} tokens
		 * @param {Object} synonyms
		 * @returns {string[]}
		 */
		expandSemantic(tokens, synonyms) {
			const expanded = [...tokens];

			// Synonym expansion
			for (const token of tokens) {
				for (const [term, synList] of Object.entries(synonyms)) {
					const t = term.toLowerCase();
					const s = synList.map(x => x.toLowerCase());
					if (token === t || s.includes(token)) {
						expanded.push(...s, t);
					}
				}

				// Lemma expansion
				const lemmaForms = expandWithLemmas(token);
				expanded.push(...lemmaForms);
			}

			return [...new Set(expanded)];
		}

		/* ── Text processing ─────────────────────── */

		normalize(text) {
			return text
				.toLowerCase()
				.normalize('NFD').replace(/[\u0300-\u036f]/g, '')
				.replace(/[¿?!¡,.;:\-'"«»()\[\]{}]/g, ' ')
				.replace(/\s+/g, ' ')
				.trim();
		}

		tokenize(text, stopWords) {
			return text.split(' ').filter(w => w.length > 1 && !stopWords.includes(w));
		}
	}

	window.ConvocaChat = ConvocaChat;
})();
