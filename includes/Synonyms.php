<?php
/**
 * Synonyms: manages synonyms, stop words, and admin-post handlers.
 *
 * @package Convoca\Assistant
 */

namespace Convoca\Assistant;

/**
 * Handles the synonym dictionary and stop words list used
 * during search indexing and query expansion.
 */
class Synonyms {

	/**
	 * Tope de términos por mapa.
	 */
	private const MAX_TERMINOS = 200;

	/**
	 * Tope de sinónimos por término.
	 */
	private const MAX_SINONIMOS = 20;

	/**
	 * Tope de longitud de cada texto.
	 */
	private const MAX_LONGITUD = 60;

	private const SYNONYM_OPTION    = 'convoca_assistant_synonyms';
	private const STOP_WORDS_OPTION = 'convoca_assistant_stop_words';

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		// Mark dirty when synonyms or stop words change.
		add_action( 'update_option_' . self::SYNONYM_OPTION, array( __CLASS__, 'on_change' ) );
		add_action( 'update_option_' . self::STOP_WORDS_OPTION, array( __CLASS__, 'on_change' ) );

		// Admin-post handlers.
		add_action( 'admin_post_convoca_assistant_synonym_add', array( __CLASS__, 'handle_add' ) );
		add_action( 'admin_post_convoca_assistant_synonym_remove', array( __CLASS__, 'handle_remove' ) );
		add_action( 'admin_post_convoca_assistant_stop_words_save', array( __CLASS__, 'handle_stop_words_save' ) );
	}

	/* ── CRUD ──────────────────────────────────── */

	/**
	 * Get all synonyms.
	 *
	 * @return array<string, string[]>
	 */
	public static function get_all(): array {
		return get_option( self::SYNONYM_OPTION, array() );
	}

	/**
	 * Add or update a synonym entry.
	 *
	 * @param string   $term     Canonical term.
	 * @param string[] $synonyms List of synonyms.
	 * @return bool
	 */
	public static function set( string $term, array $synonyms ): bool {
		$all          = self::get_all();
		$synonyms     = array_map( 'trim', $synonyms );
		$synonyms     = array_filter(
			$synonyms,
			function ( $s ) use ( $term ) {
				return ! empty( $s ) && $s !== $term;
			}
		);
		$all[ $term ] = array_unique( $synonyms );
		return update_option( self::SYNONYM_OPTION, $all );
	}

	/**
	 * Normaliza un mapa de sinónimos venido de fuera (formulario o importación).
	 *
	 * La importación escribía la estructura del fichero tal cual en una opción que acaba en el
	 * índice público y en el JS del widget: anidada, enorme o con HTML (assistant#36). Aquí se
	 * limpia igual que lo que entra por el formulario, con topes para que un fichero no hinche la
	 * opción.
	 *
	 * @param array<mixed> $mapa Términos y sus sinónimos.
	 * @return array<string, string[]> Mapa limpio.
	 */
	public static function normalizar( array $mapa ): array {
		$limpio = array();
		$pares  = 0;
		foreach ( $mapa as $termino => $sinonimos ) {
			if ( $pares >= self::MAX_TERMINOS ) {
				break;
			}

			$termino = self::limpiar_texto( $termino );

			if ( '' === $termino || ! is_array( $sinonimos ) ) {
				continue;
			}

			$lista = array();
			foreach ( $sinonimos as $sinonimo ) {
				if ( count( $lista ) >= self::MAX_SINONIMOS ) {
					break;
				}

				$sinonimo = self::limpiar_texto( $sinonimo );

				if ( '' !== $sinonimo && $sinonimo !== $termino ) {
					$lista[] = $sinonimo;
				}
			}

			if ( array() !== $lista ) {
				$limpio[ $termino ] = array_values( array_unique( $lista ) );
				++$pares;
			}
		}

		return $limpio;
	}

	/**
	 * Limpia un texto de fuera: a cadena, sin etiquetas y con tope de longitud.
	 *
	 * @param mixed $valor Valor de fuera.
	 * @return string
	 */
	private static function limpiar_texto( $valor ): string {
		if ( ! is_string( $valor ) && ! is_int( $valor ) && ! is_float( $valor ) ) {
			return '';
		}

		// Las etiquetas se quitan siempre, sin depender de qué traiga el entorno: el texto acaba en
		// el JS del widget y no puede llevar HTML.
		$texto = trim( (string) preg_replace( '/<[^>]*>/', '', (string) $valor ) );

		if ( function_exists( 'sanitize_text_field' ) ) {
			$texto = (string) sanitize_text_field( $texto );
		}

		return mb_substr( $texto, 0, self::MAX_LONGITUD );
	}

	/**
	 * Remove a synonym entry.
	 *
	 * @param string $term The term to remove.
	 * @return bool
	 */
	public static function remove( string $term ): bool {
		$all = self::get_all();
		if ( isset( $all[ $term ] ) ) {
			unset( $all[ $term ] );
			return update_option( self::SYNONYM_OPTION, $all );
		}
		return false;
	}

	/* ── Stop words ────────────────────────────── */

	/**
	 * Get stop words.
	 *
	 * @return string[]
	 */
	public static function get_stop_words(): array {
		return get_option( self::STOP_WORDS_OPTION, Installer::default_stop_words() );
	}

	/**
	 * Set stop words.
	 *
	 * @param string[] $words List of stop words.
	 * @return bool
	 */
	public static function set_stop_words( array $words ): bool {
		$words = array_map( 'trim', $words );
		$words = array_filter(
			$words,
			function ( $w ) {
				return ! empty( $w );
			}
		);
		return update_option( self::STOP_WORDS_OPTION, array_unique( $words ) );
	}

	/**
	 * Reset stop words to defaults.
	 *
	 * @return bool
	 */
	public static function reset_stop_words(): bool {
		return update_option( self::STOP_WORDS_OPTION, Installer::default_stop_words() );
	}

	/* ── Query expansion ───────────────────────── */

	/**
	 * Expand query tokens with synonyms.
	 *
	 * @param string[] $tokens Tokenized query words.
	 * @return string[]
	 */
	public static function expand_query( array $tokens ): array {
		$synonyms = self::get_all();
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

	/* ── Admin-post handlers ───────────────────── */

	/**
	 * Handle synonym add via admin-post.
	 *
	 * @return void
	 */
	public static function handle_add(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'No tienes permisos.', 'convoca-assistant' ) );
		}
		check_admin_referer( 'convoca_assistant_synonym_add' );

		$term = sanitize_text_field( wp_unslash( $_POST['term'] ?? '' ) );
		$syns = sanitize_textarea_field( wp_unslash( $_POST['synonyms'] ?? '' ) );

		if ( '' === $term ) {
			// Antes redirigía sin decir nada: el formulario no se había guardado y parecía que sí.
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'  => 'convoca-assistant-synonyms',
						'error' => 'empty_term',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		$existente = array_key_exists( $term, self::get_all() );
		$list      = array_filter( array_map( 'trim', explode( "\n", $syns ) ) );
		self::set( $term, $list );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'                           => 'convoca-assistant-synonyms',
					// Un término repetido sobrescribía en silencio; ahora se dice «actualizado».
					$existente ? 'updated' : 'saved' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handle synonym remove via admin-post.
	 *
	 * @return void
	 */
	public static function handle_remove(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'No tienes permisos.', 'convoca-assistant' ) );
		}
		check_admin_referer( 'convoca_assistant_synonym_remove' );

		$term = sanitize_text_field( wp_unslash( $_POST['term'] ?? '' ) );
		self::remove( $term );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => 'convoca-assistant-synonyms',
					'removed' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handle stop words save via admin-post.
	 *
	 * @return void
	 */
	public static function handle_stop_words_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'No tienes permisos.', 'convoca-assistant' ) );
		}
		check_admin_referer( 'convoca_assistant_stop_words_save' );

		$raw  = sanitize_textarea_field( wp_unslash( $_POST['stop_words'] ?? '' ) );
		$list = array_filter( array_map( 'trim', explode( "\n", $raw ) ) );
		self::set_stop_words( $list );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'  => 'convoca-assistant-synonyms',
					'saved' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Mark index as dirty when synonyms or stop words change.
	 *
	 * @return void
	 */
	public static function on_change(): void {
		Indexer::mark_dirty();
	}
}
