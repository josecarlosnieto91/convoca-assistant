<?php
/**
 * Provider Registry: manages all registered knowledge providers.
 *
 * @package Convoca\Assistant
 */

namespace Convoca\Assistant;

/**
 * Central registry for Knowledge_Provider_Interface implementations.
 * Providers register via the 'convoca_assistant/providers' filter.
 */
class Provider_Registry {

	/**
	 * Cached provider instances.
	 *
	 * @var array<string, Knowledge_Provider_Interface>|null
	 */
	private static ?array $providers = null;

	/**
	 * Get all registered providers.
	 *
	 * @return array<string, Knowledge_Provider_Interface>
	 */
	public static function get_all(): array {
		if ( null === self::$providers ) {
			$built_in        = self::built_in_providers();
			self::$providers = array();

			// Register built-in providers first.
			foreach ( $built_in as $provider ) {
				self::$providers[ $provider->get_id() ] = $provider;
			}

			/**
			 * Filter the available knowledge providers.
			 *
			 * @param array<string, Knowledge_Provider_Interface> $providers Registered providers.
			 */
			$filtered = apply_filters( 'convoca_assistant/providers', self::$providers );

			// Ensure all are valid.
			foreach ( $filtered as $id => $provider ) {
				if ( ! $provider instanceof Knowledge_Provider_Interface ) {
					unset( $filtered[ $id ] );
				}
			}

			self::$providers = $filtered;
		}

		return self::$providers ?? array();
	}

	/**
	 * Get a single provider by ID.
	 *
	 * @param string $id Provider identifier.
	 * @return Knowledge_Provider_Interface|null
	 */
	public static function get( string $id ): ?Knowledge_Provider_Interface {
		$providers = self::get_all();
		return $providers[ $id ] ?? null;
	}

	/**
	 * Get all providers that are currently available and active.
	 *
	 * @return array<string, Knowledge_Provider_Interface>
	 */
	public static function get_active(): array {
		$all      = self::get_all();
		$settings = Settings::get_all();
		$active   = array();

		foreach ( $all as $id => $provider ) {
			if ( ! $provider->is_available() ) {
				continue;
			}
			$setting_key = $provider->get_setting_key();
			if ( ! empty( $settings[ $setting_key ] ) ) {
				$active[ $id ] = $provider;
			}
		}

		return $active;
	}

	/**
	 * Collect all entries from all active providers.
	 *
	 * @param int $max_content Max content length.
	 * @return array<int, array<string, mixed>>
	 */
	public static function collect_entries( int $max_content = 5000 ): array {
		$providers = self::get_active();
		$entries   = array();
		$id_seen   = array();

		foreach ( $providers as $provider ) {
			$provider_entries = $provider->get_entries( $max_content );

			foreach ( $provider_entries as $entry ) {
				if ( isset( $id_seen[ $entry['id'] ] ) || ! self::entrada_publica( $entry ) ) {
					continue;
				}
				$id_seen[ $entry['id'] ] = true;
				$entries[]               = $entry;
			}
		}

		return $entries;
	}

	/**
	 * Si la entrada se puede publicar en un índice que se sirve sin autenticación.
	 *
	 * `index.json` vive en `uploads/` y el widget lo descarga sin sesión. Los proveedores piden
	 * `post_status = publish`, pero son ocho clases distintas —y pueden ser de fuera del plugin—:
	 * esta es la puerta única que no se puede olvidar (auditoría 2026-12, assistant#38). Un
	 * proveedor que meta un borrador, una entrada privada o una protegida por contraseña se queda
	 * fuera, y se deja el rastro en el log.
	 *
	 * @param array<string, mixed> $entry Entrada del proveedor.
	 * @return bool
	 */
	private static function entrada_publica( array $entry ): bool {
		$id = isset( $entry['id'] ) ? (int) $entry['id'] : 0;

		if ( $id <= 0 ) {
			return true; // Entradas sintéticas (sin post detrás): las decide su proveedor.
		}

		$post = get_post( $id );

		if ( ! $post ) {
			return true;
		}

		$protegida = '' !== (string) $post->post_password;

		if ( 'publish' !== $post->post_status || $protegida ) {
			\Convoca\Core\Logger::warning(
				sprintf(
					'Entrada #%d fuera del índice público: estado «%s»%s.',
					$id,
					$post->post_status,
					$protegida ? ' y protegida por contraseña' : ''
				),
				'Assistant/Index'
			);

			return false;
		}

		return true;
	}

	/**
	 * Collect all relations from all active providers.
	 *
	 * @return array<int, array{from: int, to: int, type: string, weight: float}>
	 */
	public static function collect_relations(): array {
		$providers = self::get_active();
		$edges     = array();
		$seen      = array();

		foreach ( $providers as $provider ) {
			$entries = $provider->get_entries( 100 ); // Solo hacen falta los ids.

			// Un proveedor que sabe resolver varias entradas de una vez ahorra una consulta por
			// entrada: cien entradas y cinco proveedores eran mil consultas (assistant#47).
			$en_lote = method_exists( $provider, 'get_relations_bulk' )
				? $provider->get_relations_bulk( array_column( $entries, 'id' ) )
				: array();

			foreach ( $entries as $entry ) {
				$relations = array_key_exists( $entry['id'], $en_lote )
					? $en_lote[ $entry['id'] ]
					: $provider->get_relations( $entry['id'] );

				foreach ( $relations as $rel ) {
					// **Una relación mal formada no es una relación.** `get_relations()` promete
					// `['to' => int, 'type' => string, 'weight' => float]`, pero lo implementa cada proveedor —
					// también los de fuera del plugin—, y leer las claves a pelo convertía un proveedor flojo en
					// un `Undefined array key "weight"` por cada relación, en cada construcción del grafo
					// (assistant#18, medido desde `GrafoDelConocimientoTest`).
					if ( ! isset( $rel['to'], $rel['type'] ) ) {
						continue;
					}

					$key = "{$entry['id']}-{$rel['to']}-{$rel['type']}";
					if ( isset( $seen[ $key ] ) ) {
						continue;
					}
					$seen[ $key ] = true;
					$edges[]      = array(
						'from'   => $entry['id'],
						'to'     => $rel['to'],
						'type'   => $rel['type'],
						// 0,3 es el peso del ejemplo del contrato: un enlace declarado sin peso no es ni fuerte
						// ni desdeñable.
						'weight' => (float) ( $rel['weight'] ?? 0.3 ),
					);
				}
			}
		}

		// Una relación puede apuntar a una entrada **excluida** (assistant#78): no está en el índice, nadie
		// la encuentra buscando y el grafo la devolvía como «relacionada», con lo que el buscador ofrecía un
		// enlace a contenido que el admin quiso fuera.
		//
		// No se puede filtrar por «está en `$entries`»: `get_entries(100)` trae cien, no el índice entero,
		// y se perderían aristas legítimas. Se mira la meta de exclusión, con **una** lectura en bloque.
		return self::quitar_destinos_excluidos( $edges );
	}

	/**
	 * Quita las aristas cuyo destino está excluido del índice.
	 *
	 * @param array<int, array{from: int, to: int, type: string, weight: float}> $edges Aristas.
	 * @return array<int, array{from: int, to: int, type: string, weight: float}>
	 */
	private static function quitar_destinos_excluidos( array $edges ): array {
		if ( empty( $edges ) ) {
			return $edges;
		}

		$destinos = array();

		foreach ( $edges as $edge ) {
			$destinos[ (int) $edge['to'] ] = true;
		}

		$destinos = array_keys( $destinos );

		// Una consulta de metas para todos los destinos, no una por arista.
		\update_meta_cache( 'post', $destinos );

		$limpio = array();

		foreach ( $edges as $edge ) {
			$excluida = '1' === (string) get_post_meta( (int) $edge['to'], '_convoca_assistant_exclude', true );

			if ( ! $excluida ) {
				$limpio[] = $edge;
			}
		}

		return $limpio;
	}

	/**
	 * Register default built-in providers.
	 *
	 * @return Knowledge_Provider_Interface[]
	 */
	private static function built_in_providers(): array {
		$providers = array();

		$classes = array(
			'Convoca\\Assistant\\Providers\\Posts_Provider',
			'Convoca\\Assistant\\Providers\\Pages_Provider',
			'Convoca\\Assistant\\Providers\\FAQ_Provider',
			'Convoca\\Assistant\\Providers\\KB_Provider',
			'Convoca\\Assistant\\Providers\\WooCommerce_Provider',
		);

		foreach ( $classes as $class ) {
			if ( class_exists( $class ) ) {
				$instance                         = new $class();
				$providers[ $instance->get_id() ] = $instance;
			}
		}

		return $providers;
	}
}
