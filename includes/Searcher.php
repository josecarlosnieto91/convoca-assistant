<?php
/**
 * Searcher: server-side fallback search engine.
 *
 * Primary search happens client-side via Fuse.js.
 * This class provides an equivalent server-side fallback
 * for JS-disabled browsers, crawlers, and REST API calls.
 *
 * @package Convoca\Assistant
 */

namespace Convoca\Assistant;

/**
 * Server-side search using Levenshtein distance and the same
 * composite scoring algorithm as the client-side Fuse.js engine.
 */
class Searcher {

	private const SCORE_THRESHOLD = 0.10;

	/**
	 * Tope de términos de una consulta.
	 */
	private const MAX_TOKENS = 10;

	/**
	 * Tope de longitud de la consulta, en caracteres.
	 */
	private const MAX_LONGITUD_CONSULTA = 200;

	/**
	 * Índice ya decodificado en esta petición.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $indice_en_memoria = null;

	/**
	 * Huella del fichero del que salió el índice en memoria.
	 *
	 * @var string
	 */
	private static string $indice_huella = '';

	/**
	 * Olvida el índice cacheado (lo usan las pruebas y el regenerador).
	 *
	 * @return void
	 */
	public static function olvidar_indice(): void {
		self::$indice_en_memoria = null;
		self::$indice_huella     = '';
	}

	/**
	 * El umbral de puntuación que tiene configurado el sitio, en un solo sitio.
	 *
	 * El widget, la búsqueda por REST y la pantalla de «Sin respuesta» tienen que usar **el mismo**: si la
	 * pantalla usa el valor por defecto mientras el widget usa el del sitio, una consulta que el widget
	 * descarta por floja (0,10 con umbral 0,15) la da por contestada la pantalla, y el pendiente desaparece de
	 * la lista sin resolverse (convoca-assistant#13).
	 *
	 * @return float
	 */
	public static function umbral_configurado(): float {
		return (float) Settings::get( 'search_threshold', 0.35 );
	}

	/**
	 * Perform a search query against the knowledge index.
	 *
	 * @param string $query       The user's search query.
	 * @param int    $max_results Maximum results to return.
	 * @param float  $threshold   Minimum score threshold override.
	 * @return array<int, array<string, mixed>>
	 */
	public static function search( string $query, int $max_results = 10, float $threshold = 0.35 ): array {
		// La consulta llega de la calle: un texto de miles de caracteres se convierte en cientos de
		// tokens y multiplica el trabajo por entrada (auditoría 2026-12, assistant#59).
		if ( mb_strlen( $query ) > self::MAX_LONGITUD_CONSULTA ) {
			$query = mb_substr( $query, 0, self::MAX_LONGITUD_CONSULTA );
		}

		/**
		 * Fires before a search is executed.
		 *
		 * @param string $query The search query.
		 */
		do_action( 'convoca_assistant/before_search', $query );

		$index_data = self::load_index();
		if ( ! $index_data || empty( $index_data['entries'] ) ) {
			return array();
		}

		$normalized = self::normalize( $query );
		$stop_words = $index_data['stop_words'] ?? Installer::default_stop_words();
		$tokens     = self::tokenize( $normalized, $stop_words );

		if ( empty( $tokens ) ) {
			return array();
		}

		$synonyms       = $index_data['synonyms'] ?? array();
		$expanded       = self::expand_synonyms( $tokens, $synonyms );
		$use_threshold  = max( $threshold, self::SCORE_THRESHOLD );
		$settings       = Settings::get_all();
		$priority_types = ! empty( $settings['priority_types'] ) ? (array) $settings['priority_types'] : array( 'convoca_faq', 'convoca_kb' );
		$priority_boost = (float) ( $settings['priority_boost'] ?? 1.0 );
		$engine         = (string) ( $settings['search_engine'] ?? 'composite' );
		$rerank         = ! empty( $settings['search_rerank'] );

		// Motor de fusión (Fase 1): compuesto + BM25 por posiciones. Apagado por defecto.
		if ( 'fusion' === $engine ) {
			$results = self::search_fusion( $index_data, $normalized, $tokens, $synonyms, $max_results, $settings, $rerank );
		} else {
			$results = self::rank_composite( $index_data['entries'], $normalized, $tokens, $expanded, $priority_types, $priority_boost, $use_threshold );
		}

		/*
		 * Rescate de UNA palabra (assistant#83).
		 *
		 * El factor global de peso `( 0.5 + peso / 20 )` deja el score de una entrada normal (peso 1)
		 * en ~0,26 aunque la palabra esté en el título, por debajo del umbral de 0,35: el servidor
		 * callaba con «senda» mientras el widget —que no aplica ese factor— daba diez fuentes.
		 *
		 * Se hace AQUÍ y no en el ranking a propósito: subir el suelo dentro del compuesto movía el
		 * recall de consultas que ya funcionaban (`SearchQualityTest` bajó de 0,8182 a 0,7576). Solo se
		 * rescata cuando no había NADA, y el orden entre las rescatadas es el suyo.
		 */
		if ( array() === $results && 1 === count( $tokens ) && 'fusion' !== $engine ) {
			$results = self::rescate_de_una_palabra(
				$index_data['entries'],
				(string) $tokens[0],
				$normalized,
				$expanded,
				$priority_types,
				$priority_boost,
				$max_results
			);
		}

		// Reranking heurístico del top-N (Fase 2). Apagado por defecto.
		if ( $rerank ) {
			$results = Reranker::rerank(
				$results,
				$normalized,
				$tokens,
				$settings,
				(int) ( $settings['search_rerank_depth'] ?? Reranker::DEFAULT_DEPTH ),
				(float) ( $settings['search_rerank_weight'] ?? Reranker::DEFAULT_WEIGHT )
			);
		}

		return array_slice( $results, 0, $max_results );
	}

	/**
	 * Motor de fusión: rankea con el compuesto de siempre y con BM25, y los fusiona por posición (RRF).
	 *
	 * No aplica `search_threshold`: la puntuación RRF no es una similitud y compararla con un umbral de
	 * similitud no significa nada. Lo que decide qué entra es el propio ranking.
	 *
	 * @param array<string, mixed> $index_data  Índice completo.
	 * @param string               $normalized  Consulta normalizada.
	 * @param array<int, string>   $tokens      Términos de la consulta.
	 * @param array<string, mixed> $synonyms    Sinónimos del índice.
	 * @param int                  $max_results Tope de resultados.
	 * @param array<string, mixed> $settings    Ajustes del plugin.
	 * @param bool                 $rerank      Si el reranker va a entrar después (entonces se fusiona más hondo).
	 * @return array<int, array<string, mixed>>
	 */
	private static function search_fusion(
		array $index_data,
		string $normalized,
		array $tokens,
		array $synonyms,
		int $max_results,
		array $settings,
		bool $rerank = false
	): array {
		$k1 = (float) ( $settings['search_bm25_k1'] ?? 1.2 );
		$b  = (float) ( $settings['search_bm25_b'] ?? 0.75 );
		$k  = (int) ( $settings['search_rrf_k'] ?? Fusion::DEFAULT_K );

		$priority_types = ! empty( $settings['priority_types'] ) ? (array) $settings['priority_types'] : array( 'convoca_faq', 'convoca_kb' );
		$priority_boost = (float) ( $settings['priority_boost'] ?? 1.0 );
		$expanded       = self::expand_synonyms( $tokens, $synonyms );

		// El ranking compuesto entra SIN umbral: para fusionar por posiciones se quiere el orden completo.
		$composite = self::rank_composite( $index_data['entries'], $normalized, $tokens, $expanded, $priority_types, $priority_boost, 0.0 );
		$bm25      = Bm25::rank( $index_data, $tokens, $k1, $b );

		$depth = (int) ( $settings['search_rrf_depth'] ?? Fusion::DEFAULT_DEPTH );

		// Con el reranker delante hay que fusionar más hondo, o no tendría material que reordenar.
		$limit = $rerank ? max( $max_results, (int) ( $settings['search_rerank_depth'] ?? Reranker::DEFAULT_DEPTH ) ) : $max_results;

		return Fusion::rrf( array( $composite, $bm25 ), $k, $limit, $depth );
	}

	/**
	 * Ranking compuesto: el motor de siempre, extraído para poder reutilizarlo y para medirlo.
	 *
	 * @param array<int, array<string, mixed>> $entries        Entradas del índice.
	 * @param string                           $normalized     Consulta normalizada.
	 * @param array<int, string>               $tokens         Términos de la consulta.
	 * @param array<int, string>               $expanded       Términos expandidos con sinónimos.
	 * @param array<int, string>               $priority_types Tipos con boost.
	 * @param float                            $priority_boost Factor del boost.
	 * @param float                            $threshold      Umbral mínimo de puntuación.
	 * @return array<int, array<string, mixed>>
	 */
	/**
	 * Rescata las entradas que llevan la palabra ENTERA cuando la búsqueda normal no devolvió nada.
	 *
	 * Solo se usa con consultas de un término: en esas, el score compuesto no llega al umbral aunque
	 * la coincidencia sea exacta (assistant#83). El orden es el del propio score, así que la entrada
	 * con la palabra en el título queda por delante de la que solo la tiene en el cuerpo.
	 *
	 * @param array<int, array<string, mixed>> $entries        Entradas del índice.
	 * @param string                           $token          Palabra buscada, normalizada.
	 * @param string                           $normalized     Consulta normalizada.
	 * @param array<int, string>               $expanded       Tokens con sinónimos.
	 * @param array<int, string>               $priority_types Tipos prioritarios.
	 * @param float                            $priority_boost Multiplicador de los prioritarios.
	 * @param int                              $max_results    Tope.
	 * @return array<int, array<string, mixed>>
	 */
	private static function rescate_de_una_palabra(
		array $entries,
		string $token,
		string $normalized,
		array $expanded,
		array $priority_types,
		float $priority_boost,
		int $max_results
	): array {
		if ( mb_strlen( $token ) < 3 ) {
			return array();
		}

		$candidatas = array();
		foreach ( $entries as $entry ) {
			$titulo    = self::normalize( (string) ( $entry['title'] ?? '' ) );
			$claves    = self::normalize( implode( ' ', (array) ( $entry['keywords'] ?? array() ) ) );
			$contenido = self::normalize( (string) ( $entry['content'] ?? '' ) );

			$en_titulo = in_array( $token, explode( ' ', $titulo ), true ) || in_array( $token, explode( ' ', $claves ), true );
			$en_cuerpo = in_array( $token, explode( ' ', $contenido ), true );

			if ( $en_titulo || $en_cuerpo ) {
				$candidatas[] = $entry;
			}
		}

		if ( array() === $candidatas ) {
			return array();
		}

		// Se puntúan con el mismo compuesto y umbral 0: aquí ya se ha decidido que la palabra está.
		$resultados = self::rank_composite( $candidatas, $normalized, array( $token ), $expanded, $priority_types, $priority_boost, 0.0 );

		return array_slice( $resultados, 0, max( 1, $max_results ) );
	}

	/**
	 * Puntúa y ordena las entradas del índice compuesto.
	 *
	 * @param array<int, array<string, mixed>> $entries        Entradas.
	 * @param string                           $normalized     Consulta normalizada.
	 * @param array<int, string>               $tokens         Tokens de la consulta.
	 * @param array<int, string>               $expanded       Tokens con sinónimos.
	 * @param array<int, string>               $priority_types Tipos prioritarios.
	 * @param float                            $priority_boost Multiplicador de los prioritarios.
	 * @param float                            $threshold      Umbral mínimo de score.
	 * @return array<int, array<string, mixed>>
	 */
	private static function rank_composite(
		array $entries,
		string $normalized,
		array $tokens,
		array $expanded,
		array $priority_types,
		float $priority_boost,
		float $threshold
	): array {
		$weights         = self::get_weights();
		$results         = array();
		$weight_defaults = self::get_weight_defaults();

		foreach ( $entries as $entry ) {
			$score = self::calculate_score( $entry, $normalized, $tokens, $expanded, $weights, $weight_defaults );

			// Fuentes prioritarias (FAQ/wiki) reciben boost: responden primero cuando hay match.
			if ( in_array( $entry['type'] ?? '', $priority_types, true ) && $priority_boost > 1.0 ) {
				$score = min( $score * $priority_boost, 1.0 );
			}

			// Exact-title priority: si el título normalizado coincide con la consulta
			// (o uno contiene al otro), la entrada ES la respuesta directa.
			// Evita que la conectividad del grafo (graph score) opaque un match exacto.
			$entry_title_norm = self::normalize( $entry['title'] ?? '' );
			if ( '' !== $entry_title_norm && '' !== $normalized ) {
				$contains = ( mb_strlen( $normalized ) >= 6 )
					&& ( false !== mb_strpos( $entry_title_norm, $normalized )
						|| false !== mb_strpos( $normalized, $entry_title_norm ) );
				if ( $entry_title_norm === $normalized || $contains ) {
					$score = max( $score, 0.90 );
				}
			}

			if ( $score >= $threshold ) {
				$results[] = array(
					'entry'       => $entry,
					'score'       => round( $score, 4 ),
					'exact_title' => ( '' !== $entry_title_norm && $entry_title_norm === $normalized ),
				);
			}
		}

		/*
		 * Desempate (issue #5, problema 3): cuando dos entradas empatan en la puntuacion TOPE
		 * de coincidencia de titulo (0.90), la coincidencia EXACTA de titulo va primero y, a
		 * igualdad, una PAGINA cede ante una FAQ/wiki del mismo tema (la pagina es navegacion;
		 * la FAQ es la respuesta). Solo se mueve el empate pagina<->fuente prioritaria: un
		 * desempate general a favor de FAQ/wiki le quitaba el primer puesto a entradas legitimas
		 * (p. ej. «taller» respondido por una entrada de blog).
		 */
		usort(
			$results,
			static function ( $a, $b ) use ( $priority_types ) {
				if ( $a['score'] !== $b['score'] ) {
					return $b['score'] <=> $a['score'];
				}
				if ( $a['score'] >= 0.9 ) {
					if ( $a['exact_title'] !== $b['exact_title'] ) {
						return $a['exact_title'] ? -1 : 1;
					}
					$pag_a = 'page' === ( $a['entry']['type'] ?? '' );
					$pag_b = 'page' === ( $b['entry']['type'] ?? '' );
					if ( $pag_a !== $pag_b ) {
						$otra = $pag_a ? $b : $a;
						if ( in_array( (string) ( $otra['entry']['type'] ?? '' ), $priority_types, true ) ) {
							return $pag_a ? 1 : -1;
						}
					}
				}
				return 0;
			}
		);

		return $results;
	}

	/**
	 * Normalización de texto, expuesta para el ranking BM25.
	 *
	 * @param string $text Texto a normalizar.
	 * @return string
	 */
	public static function normalize_text( string $text ): string {
		return self::normalize( $text );
	}

	/* ── Composite Score ────────────────────────── */

	/**
	 * Calculate the composite score for a single entry.
	 *
	 * Formula: same as client-side JS engine. Ranking weights are configurable
	 * via the convoca_assistant settings (weights_*).
	 *
	 * @param array<string, mixed>      $entry Knowledge entry.
	 * @param string                    $query     Normalized query string.
	 * @param array<int, string>        $tokens Tokenized query words.
	 * @param array<int, string>        $expanded Query words expanded with synonyms.
	 * @param array<string, float>|null $weights Ranking weights (defaults to get_weights()).
	 * @param array<string, float>|null $weight_defaults Pesos normales por tipo (defaults to get_weight_defaults()).
	 * @return float Score 0-1.
	 */
	private static function calculate_score(
		array $entry,
		string $query,
		array $tokens,
		array $expanded,
		?array $weights = null,
		?array $weight_defaults = null
	): float {
		$weights         = $weights ?? self::get_weights();
		$weight_defaults = $weight_defaults ?? self::get_weight_defaults();

		// Normalizar (quitar tildes/signos) igual que el query para que el
		// exact bonus y el resto de comparaciones funcionen en español.
		$title_lower    = self::normalize( $entry['title'] ?? '' );
		$content_lower  = self::normalize( $entry['content'] ?? '' );
		$keywords_str   = self::normalize( implode( ' ', $entry['keywords'] ?? array() ) );
		$categories_str = self::normalize( implode( ' ', $entry['categories'] ?? array() ) );
		$tags_str       = self::normalize( implode( ' ', $entry['tags'] ?? array() ) );
		$excerpt_lower  = self::normalize( $entry['excerpt'] ?? '' );

		// 1) Fuzzy score via Levenshtein on title.
		$fuzzy_score = self::fuzzy_match( $title_lower, $tokens );

		// 2) Exact match bonus.
		$exact_bonus = 0.0;
		if ( false !== mb_strpos( $title_lower, $query ) ) {
			$exact_bonus = $weights['exact_title'];
		} elseif ( false !== mb_strpos( $keywords_str, $query ) ) {
			$exact_bonus = 0.10;
		} elseif ( false !== mb_strpos( $content_lower, $query ) ) {
			$exact_bonus = 0.05;
		}

		/*
		 * **Una pregunta natural nunca es un match exacto.** Quien escribe «¿cuánto cuesta la cuota?» no escribe
		 * «cuota», así que `mb_strpos()` de la consulta entera contra el título falla siempre y la entrada se queda
		 * sin el bonus que sí cobra con la consulta corta: medido, la misma entrada daba 0,5569 con «cuota» y
		 * 0,3939 con la pregunta, justo por debajo del umbral de 0,40, y el buscador callaba teniendo la respuesta
		 * (assistant#16). Cuando la consulta es una frase, se busca también el **token de contenido** —cuatro
		 * letras o más— como palabra del título, y se aplica el mismo bonus.
		 *
		 * Se hace aquí y **no** en `$match_fuerte`: ese interruptor decide qué peso se aplica a la entrada, y
		 * tocarlo hizo que el peso volviera a desempatar en coincidencias flojas —el defecto que cerró el issue
		 * #5, medido con `BusquedaRankingTest::test_el_peso_no_desempata_en_coincidencia_floja`. El bonus suma y
		 * no toca el peso. El umbral tampoco se toca.
		 */
		if ( 0.0 === $exact_bonus && ! empty( $tokens ) ) {
			$palabras_titulo = explode( ' ', $title_lower );
			foreach ( $tokens as $token ) {
				$token = (string) $token;
				if ( mb_strlen( $token ) >= 4 && in_array( $token, $palabras_titulo, true ) ) {
					$exact_bonus = $weights['exact_title'];
					break;
				}
			}
		}

		// 3) Synonym bonus.
		$synonym_bonus = self::synonym_bonus( $content_lower . ' ' . $title_lower, $tokens, $expanded );

		// 4) Stem bonus.
		$stem_bonus = self::stem_bonus( $tokens, $title_lower, $content_lower, $keywords_str );

		// 5) Coverage score.
		$coverage = self::coverage_score( $tokens, $title_lower, $content_lower, $keywords_str, $categories_str, $tags_str, $excerpt_lower );

		// 6) Recency bonus.
		$recency = self::recency_bonus( $entry['date'] ?? $entry['modified'] ?? '' );

		// 7) Graph score (how connected this entry is in the knowledge graph).
		$graph_score = self::graph_score( $entry['id'] ?? 0 );

		// 8) Weight factor.
		$weight = (float) ( $entry['weight'] ?? 1.0 );

		/*
		 * El peso de una entrada solo refuerza coincidencias FUERTES: su titulo o sus palabras
		 * clave contienen la consulta entera. Antes era un multiplicador global que tocaba TODAS
		 * las coincidencias, de modo que subir el peso de una entrada para que ganase su propia
		 * pregunta le robaba consultas flojas a otras (issue #5, problema 5). En coincidencia
		 * floja se usa el peso NORMAL del tipo (el configurado), asi que una entrada con el peso
		 * de fabrica no cambia y solo se neutraliza el exceso de peso artificial.
		 */
		$match_fuerte = mb_strlen( $query ) >= 3
			&& ( false !== mb_strpos( $title_lower, $query ) || false !== mb_strpos( $keywords_str, $query ) );
		$peso_normal  = $match_fuerte
			? $weight
			: ( self::get_weight_defaults()[ (string) ( $entry['type'] ?? '' ) ] ?? $weight );

		// Composite: la conectividad (graph) no debe dominar sobre el contenido.
		$score = ( $fuzzy_score * $weights['fuzzy'] )
				+ ( $graph_score * $weights['graph'] )
				+ ( $exact_bonus * $weights['exact'] )
				+ ( $synonym_bonus * 0.10 )
				+ ( $stem_bonus * 0.05 )
				+ ( $coverage * 0.05 )
				+ ( $recency * 0.05 )
				+ ( ( $peso_normal / 10.0 ) * 0.05 );

		// Boost from weight multiplier (solo actua si la coincidencia es fuerte).
		$score = $score * ( 0.5 + ( $peso_normal / 20.0 ) );

		return min( $score, 1.0 );
	}

	/**
	 * Pesos normales por tipo de contenido (los de fabrica).
	 *
	 * El peso de una entrada solo actua sobre coincidencias fuertes; en las flojas se usa
	 * este valor, de modo que una entrada con el peso de fabrica nunca cambia y solo se
	 * neutraliza el exceso de peso artificial (issue #5, problema 5).
	 *
	 * @return array<string, float>
	 */
	private static function get_weight_defaults(): array {
		$settings = Settings::get_all();

		return array(
			'convoca_faq' => (float) ( $settings['weight_convoca_faq'] ?? 2.0 ),
			'convoca_kb'  => (float) ( $settings['weight_convoca_kb'] ?? 1.5 ),
			'post'        => (float) ( $settings['weight_post'] ?? 1.0 ),
			'page'        => (float) ( $settings['weight_page'] ?? 1.0 ),
			'product'     => (float) ( $settings['weight_product'] ?? 1.0 ),
		);
	}

	/**
	 * Get the ranking weights for the composite score.
	 *
	 * Reads the convoca_assistant settings (weights_*) and falls back to the
	 * Ejemplo-ranking defaults (fuzzy 0.45 / graph 0.10 / exact 0.15 / exact-title 0.15).
	 *
	 * @return array<string, float>
	 */
	private static function get_weights(): array {
		$settings = Settings::get_all();

		return array(
			'fuzzy'       => (float) ( $settings['weights_fuzzy'] ?? 0.45 ),
			'graph'       => (float) ( $settings['weights_graph'] ?? 0.10 ),
			'exact'       => (float) ( $settings['weights_exact'] ?? 0.15 ),
			'exact_title' => (float) ( $settings['weights_exact_title'] ?? 0.15 ),
		);
	}

	/**
	 * Levenshtein fuzzy matching on title.
	 *
	 * @param string             $title  Title text (lowercase).
	 * @param array<int, string> $tokens Tokenized query words.
	 * @return float Score 0-1.
	 */
	private static function fuzzy_match( string $title, array $tokens ): float {
		if ( empty( $title ) || empty( $tokens ) ) {
			return 0.0;
		}

		$max_score   = 0.0;
		$title_words = explode( ' ', $title );

		foreach ( $tokens as $query_word ) {
			foreach ( $title_words as $title_word ) {
				$len = max( strlen( $query_word ), strlen( $title_word ) );
				if ( 0 === $len ) {
					continue;
				}
				$lev        = levenshtein( $query_word, $title_word );
				$word_score = 1.0 - ( $lev / $len );
				if ( $word_score > $max_score ) {
					$max_score = $word_score;
				}
			}
		}

		return $max_score;
	}

	/**
	 * Bonus when synonyms appear in content.
	 *
	 * @param string             $text     Combined text.
	 * @param array<int, string> $tokens Original words.
	 * @param array<int, string> $expanded Expanded words.
	 * @return float
	 */
	private static function synonym_bonus( string $text, array $tokens, array $expanded ): float {
		$extra = array_diff( $expanded, $tokens );
		if ( empty( $extra ) ) {
			return 0.0;
		}

		$hits = 0;
		foreach ( $extra as $syn ) {
			if ( false !== mb_strpos( $text, $syn ) ) {
				++$hits;
			}
		}

		return ( $hits / count( $extra ) ) * 0.10;
	}

	/**
	 * Stem matching bonus.
	 *
	 * @param array<int, string> $tokens Query words.
	 * @param string             $title         Lowercase title.
	 * @param string             $content       Lowercase content.
	 * @param string             $keywords      Lowercase keywords.
	 * @return float
	 */
	private static function stem_bonus( array $tokens, string $title, string $content, string $keywords ): float {
		$search_space = $title . ' ' . $content . ' ' . $keywords;
		$hits         = 0;

		foreach ( $tokens as $word ) {
			$stem = self::stem_spanish( $word );
			if ( strlen( $stem ) < 3 ) {
				continue;
			}
			if ( false !== mb_strpos( $search_space, $stem ) ) {
				++$hits;
			}
		}

		return count( $tokens ) > 0 ? ( $hits / count( $tokens ) ) * 0.05 : 0.0;
	}

	/**
	 * Coverage: how many query words appear in the entry.
	 *
	 * @param array<int, string> $tokens Query words.
	 * @param string             $title    Title.
	 * @param string             $content  Content.
	 * @param string             $keywords Keywords.
	 * @param string             $cats     Categories.
	 * @param string             $tags     Tags.
	 * @param string             $excerpt  Excerpt.
	 * @return float
	 */
	private static function coverage_score(
		array $tokens,
		string $title,
		string $content,
		string $keywords,
		string $cats,
		string $tags,
		string $excerpt
	): float {
		if ( empty( $tokens ) ) {
			return 0.0;
		}

		$search_space = "{$title} {$content} {$keywords} {$cats} {$tags} {$excerpt}";
		$matches      = 0;

		foreach ( $tokens as $word ) {
			if ( false !== mb_strpos( $search_space, $word ) ) {
				++$matches;
			}
		}

		return $matches / count( $tokens );
	}

	/**
	 * Recency bonus based on post date.
	 *
	 * @param string $date MySQL date string.
	 * @return float
	 */
	private static function recency_bonus( string $date ): float {
		if ( empty( $date ) ) {
			return 0.0;
		}

		$timestamp = strtotime( $date );
		if ( false === $timestamp ) {
			return 0.0;
		}

		$days_ago = ( time() - $timestamp ) / DAY_IN_SECONDS;

		if ( $days_ago < 30 ) {
			return 0.05;
		}
		if ( $days_ago < 90 ) {
			return 0.03;
		}
		if ( $days_ago < 365 ) {
			return 0.01;
		}
		return 0.0;
	}

	/**
	 * Graph score: how well-connected an entry is in the knowledge graph.
	 *
	 * @param int $entry_id Entry post ID.
	 * @return float Score 0-1.
	 */
	private static function graph_score( int $entry_id ): float {
		static $graph = null;
		if ( null === $graph ) {
			$graph = Graph_Builder::load();
		}
		if ( ! $graph ) {
			return 0.0;
		}
		return Graph_Builder::get_node_score( $entry_id, $graph );
	}

	/* ── Text processing ────────────────────────── */

	/**
	 * Light Spanish stemmer.
	 *
	 * @param string $word Word to stem.
	 * @return string
	 */
	private static function stem_spanish( string $word ): string {
		if ( strlen( $word ) < 4 ) {
			return mb_strtolower( $word );
		}

		$patterns = array(
			'/ando$|iendo$|ando[ns]?$/i',
			'/aba$|abas$|abamos$|abais$|aban$/i',
			'/ia$|ias$|iamos$|iais$|ian$/i',
			'/e$|aste$|o$|amos$|asteis$|aron$/i',
			'/ere$|eras$|era$|eremos$|ereis$|eran$/i',
			'/ire$|iras$|ira$|iremos$|ireis$|iran$/i',
			'/ado$|ido$|ada$|ida$/i',
			'/ar$|er$|ir$/i',
			'/cion$|ciones$/i',
			'/miento$|mientos$/i',
			'/mente$/i',
			'/dor$|dora$|dores$|doras$/i',
			'/ero$|era$|eros$|eras$/i',
			'/ista$|istas$/i',
			'/azo$|aza$|azos$|azas$/i',
			'/ito$|ita$|itos$|itas$/i',
			'/on$|ona$|ones$/i',
			'/ble$|bles$/i',
			'/eza$|ezas$/i',
			'/ivo$|iva$|ivos$|ivas$/i',
		);

		$stemmed = mb_strtolower( $word );
		foreach ( $patterns as $pattern ) {
			$candidate = (string) preg_replace( $pattern, '', $stemmed );
			if ( $candidate !== $stemmed && strlen( $candidate ) >= 3 ) {
				$stemmed = $candidate;
				break;
			}
		}

		return $stemmed;
	}

	/**
	 * Normalize text: lowercase, remove accents, strip punctuation.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	private static function normalize( string $text ): string {
		$text = mb_strtolower( trim( $text ) );
		$text = remove_accents( $text );
		$text = (string) preg_replace( '/[¿?!¡,.;:\-\'"«»()\[\]{}]/u', ' ', $text );
		$text = (string) preg_replace( '/\s+/u', ' ', $text );
		return trim( $text );
	}

	/**
	 * Tokenize and remove stop words.
	 *
	 * @param string   $text      Normalized text.
	 * @param string[] $stop_words Words to exclude.
	 * @return string[]
	 */
	private static function tokenize( string $text, array $stop_words ): array {
		$words = explode( ' ', $text );
		$words = array_filter(
			$words,
			function ( $w ) use ( $stop_words ) {
				return strlen( $w ) > 1 && ! in_array( $w, $stop_words, true );
			}
		);
		// Tope de términos: el coste del ranking es entradas × tokens, y por encima de diez el
		// resultado ya no mejora (assistant#59). Se corta después de quitar las vacías, que si no
		// ocuparían sitio sin aportar.
		return array_slice( array_values( $words ), 0, self::MAX_TOKENS );
	}

	/**
	 * Expand query words with synonyms.
	 *
	 * @param string[]                $tokens   Tokenized words.
	 * @param array<string, string[]> $synonyms Synonym dictionary.
	 * @return string[]
	 */
	private static function expand_synonyms( array $tokens, array $synonyms ): array {
		$expanded = $tokens;

		foreach ( $tokens as $token ) {
			foreach ( $synonyms as $term => $syn_list ) {
				$term_lower = mb_strtolower( $term );
				$syn_lower  = array_map( 'mb_strtolower', $syn_list );

				if ( $token === $term_lower || in_array( $token, $syn_lower, true ) ) {
					$expanded = array_merge( $expanded, $syn_lower, array( $term_lower ) );
				}
			}
		}

		return array_unique( $expanded );
	}

	/* ── Index loading ──────────────────────────── */

	/**
	 * Decodifica el índice y comprueba que es un objeto JSON.
	 *
	 * `json_decode( '42', true )` devuelve `42`, y con el tipo de retorno `?array` eso es un `TypeError`,
	 * no un `null` (assistant#70). Un fichero corrupto tiene que dejar la búsqueda vacía **con un aviso en
	 * el registro**, no tumbar la petición ni pasar desapercibido.
	 *
	 * @param string $json     Contenido.
	 * @param string $fichero  Nombre del fichero, para el registro.
	 * @return array<string, mixed>|null
	 */
	private static function decodificar( string $json, string $fichero ): ?array {
		$datos = json_decode( $json, true );

		if ( JSON_ERROR_NONE !== json_last_error() ) {
			\Convoca\Core\Logger::warning(
				'El índice no es JSON válido (' . $fichero . '): ' . json_last_error_msg(),
				'Assistant/Searcher'
			);

			return null;
		}

		if ( ! is_array( $datos ) ) {
			\Convoca\Core\Logger::warning(
				'El índice no es un objeto JSON, es ' . gettype( $datos ) . ' (' . $fichero . ').',
				'Assistant/Searcher'
			);

			return null;
		}

		return $datos;
	}

	/**
	 * Load the knowledge index from disk.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function load_index(): ?array {
		// Una lectura por petición: el widget puede pedir varias búsquedas seguidas y decodificar
		// el índice entero en cada una era el coste que se podía provocar desde fuera (assistant#59).
		$dir  = CONVOCA_ASSISTANT_INDEX_DIR;
		$file = $dir . 'index.json';

		// Se cachea con la huella del fichero: si el índice se regenera a mitad de petición, manda
		// el nuevo. Si el fichero desaparece, vale el que ya está en memoria.
		$existe = file_exists( $file );
		$huella = $existe ? $file . '|' . (string) filemtime( $file ) . '|' . (string) filesize( $file ) : '';

		if ( null !== self::$indice_en_memoria ) {
			if ( ! $existe || self::$indice_huella === $huella ) {
				return self::$indice_en_memoria;
			}
		}

		if ( file_exists( $file ) ) {
			$data = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

			if ( false === $data || '' === $data ) {
				// Antes se caía al GZIP sin decir nada (assistant#70): un `index.json` vacío o ilegible
				// dejaba la búsqueda respondiendo en vacío y nadie se enteraba.
				\Convoca\Core\Logger::warning( 'No se pudo leer index.json; se intenta el GZIP.', 'Assistant/Searcher' );
			} else {
				$decodificado = self::decodificar( $data, 'index.json' );

				if ( null !== $decodificado ) {
					self::$indice_en_memoria = $decodificado;
					self::$indice_huella     = $huella;

					return self::$indice_en_memoria;
				}
			}
		}

		// Try GZIP fallback.
		$gz_file = $dir . 'index.json.gz';
		if ( file_exists( $gz_file ) ) {
			$data = file_get_contents( $gz_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

			if ( false === $data || '' === $data ) {
				\Convoca\Core\Logger::warning( 'No se pudo leer index.json.gz.', 'Assistant/Searcher' );
			} else {
				$decompressed = gzdecode( $data );

				if ( false === $decompressed ) {
					\Convoca\Core\Logger::warning( 'index.json.gz no se pudo descomprimir.', 'Assistant/Searcher' );
				} else {
					$decodificado = self::decodificar( $decompressed, 'index.json.gz' );

					if ( null !== $decodificado ) {
						self::$indice_en_memoria = $decodificado;
						self::$indice_huella     = $huella;

						return self::$indice_en_memoria;
					}
				}
			}
		}

		return null;
	}
}
