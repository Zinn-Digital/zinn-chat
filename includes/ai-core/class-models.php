<?php
/**
 * The model list a site owner picks from.
 *
 * Generated from wp/packages/zinn-ai-core/src/class-models.php by wp/bin/build-ai-core.php.
 * Edit the package, never this copy: `--check` refuses a copy that differs.
 *
 * @package ZinnDigital\ZinnChat\AiCore
 */

declare( strict_types = 1 );

namespace ZinnDigital\ZinnChat\AiCore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Model discovery (ai-2), the catalogue's recommendations (ai-3) and hand-added models (ai-4),
 * merged into one list per provider.
 *
 * ⭐ The live list is cached for twelve hours per provider and key, so opening the settings
 * screen does not cost a provider call each time; "Refresh" clears it. A model released today
 * appears on the next refresh with no plugin update.
 */
final class Models {

	/** Cache lifetime of a discovered list. */
	private const TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * The transient that caches one provider's list.
	 *
	 * @param string $provider Provider id.
	 * @return string
	 */
	public static function transient( string $provider ): string {
		return 'zinn_ai_models_' . sanitize_key( $provider );
	}

	/**
	 * The live list for a provider, cached.
	 *
	 * @param string $provider Provider id.
	 * @param bool   $fresh    Skip the cache.
	 * @return array<int, array<string, mixed>>|Failure
	 */
	public static function discovered( string $provider, bool $fresh = false ) {
		$settings = Store::provider( $provider );
		$stamp    = md5( (string) ( $settings['key'] ?? '' ) . '|' . (string) ( $settings['base_url'] ?? '' ) );
		$cached   = $fresh ? false : get_transient( self::transient( $provider ) );
		if ( is_array( $cached ) && ( $cached['stamp'] ?? '' ) === $stamp && is_array( $cached['models'] ?? null ) ) {
			return $cached['models'];
		}

		$adapter = Registry::adapter( $provider, $settings );
		if ( null === $adapter || ! Store::configured( $provider ) ) {
			return array();
		}
		$models = $adapter->list_models( (string) Store::key( $provider ) );
		if ( $models instanceof Failure ) {
			return $models;
		}
		set_transient(
			self::transient( $provider ),
			array(
				'stamp'  => $stamp,
				'models' => $models,
			),
			self::TTL
		);

		return $models;
	}

	/**
	 * Everything a site owner can pick for a provider, recommended first.
	 *
	 * @param string $provider Provider id.
	 * @return array<int, array{id: string, label: string, source: string}> `source` is `catalogue`, `live` or `added`.
	 */
	public static function choices( string $provider ): array {
		if ( Zinn::ID === $provider ) {
			// One choice, known without asking anyone: Zinn® picks the model for each job.
			return Zinn::available() ? array(
				array(
					'id'     => Zinn::MODEL,
					'label'  => __( 'Chosen by Zinn® for each job', 'zinn-chat' ),
					'source' => 'live',
				),
			) : array();
		}
		$out  = array();
		$seen = array();
		foreach ( Catalogue::models( $provider ) as $row ) {
			$id = (string) ( $row['id'] ?? '' );
			if ( 'retiring' === (string) ( $row['status'] ?? '' ) ) {
				// Retiring (the oldest of its family): never offered for a new choice (AIM1).
				$seen[ $id ] = true;
				continue;
			}
			if ( '' !== $id && ! isset( $seen[ $id ] ) ) {
				$seen[ $id ] = true;
				$out[]       = array(
					'id'     => $id,
					'label'  => (string) ( $row['label'] ?? $id ),
					'source' => 'catalogue',
				);
			}
		}
		foreach ( Store::added_models( $provider ) as $row ) {
			if ( ! isset( $seen[ $row['id'] ] ) ) {
				$seen[ $row['id'] ] = true;
				$out[]              = array(
					'id'     => $row['id'],
					'label'  => $row['label'],
					'source' => 'added',
				);
			}
		}
		$live = get_transient( self::transient( $provider ) );
		foreach ( is_array( $live ) && is_array( $live['models'] ?? null ) ? $live['models'] : array() as $row ) {
			$id = (string) ( $row['id'] ?? '' );
			if ( '' !== $id && ! isset( $seen[ $id ] ) ) {
				$seen[ $id ] = true;
				$out[]       = array(
					'id'     => $id,
					'label'  => (string) ( $row['label'] ?? $id ),
					'source' => 'live',
				);
			}
		}

		return $out;
	}

	/**
	 * A list of choices that always holds the model the site owner chose earlier (1.5.2).
	 *
	 * ⛔ A model can drop out of the lists (a newer catalogue no longer names it, the provider's live
	 * list is not cached) while it is still the stored choice and still answers. Without its own line
	 * the settings screen showed "Recommended", and saving that screen for any other reason replaced
	 * the choice. It is added last, so nothing recommends it.
	 *
	 * @param array<int, array<string, mixed>>         $choices  What the screen offers for this provider.
	 * @param string                                   $provider Provider id.
	 * @param array{provider?: string, model?: string} $chosen   The stored choice.
	 * @return array<int, array<string, mixed>>
	 */
	public static function with_chosen( array $choices, string $provider, array $chosen ): array {
		$model = (string) ( $chosen['model'] ?? '' );
		if ( '' === $model || ( $chosen['provider'] ?? '' ) !== $provider || in_array( $model, array_map( 'strval', array_column( $choices, 'id' ) ), true ) ) {
			return $choices;
		}
		$label = $model;
		foreach ( array_merge( Catalogue::models( $provider ), Catalogue::image_models( $provider ) ) as $row ) {
			if ( ( $row['id'] ?? '' ) === $model ) {
				$label = (string) ( $row['label'] ?? $model );
			}
		}
		$choices[] = array(
			'id'     => $model,
			'label'  => $label,
			'source' => 'chosen',
		);

		return $choices;
	}

	/**
	 * Image models a provider's key can use, newest first, cached like the text list (1.1.0).
	 *
	 * @param string $provider Provider id.
	 * @param bool   $fresh    Skip the cache.
	 * @return array<int, array{id: string, label: string}>
	 */
	public static function image_choices( string $provider, bool $fresh = false ): array {
		$settings = Store::provider( $provider );
		$stamp    = md5( 'img|' . (string) ( $settings['key'] ?? '' ) . '|' . (string) ( $settings['base_url'] ?? '' ) );
		$cached   = $fresh ? false : get_transient( self::transient( $provider ) . '_img' );
		if ( is_array( $cached ) && ( $cached['stamp'] ?? '' ) === $stamp && is_array( $cached['models'] ?? null ) ) {
			return $cached['models'];
		}
		$adapter = Registry::adapter( $provider, $settings );
		if ( null === $adapter || ! $adapter->supports_images() || ! Store::configured( $provider ) ) {
			return array();
		}
		$models = $adapter->image_models( (string) Store::key( $provider ) );
		if ( $models instanceof Failure ) {
			return array();
		}
		set_transient(
			self::transient( $provider ) . '_img',
			array(
				'stamp'  => $stamp,
				'models' => $models,
			),
			self::TTL
		);

		return $models;
	}

	/**
	 * Embedding models for a provider, newest first (1.2.0). Read live from the provider's own
	 * model list and cached like the other lists, so a new model appears without a plugin update.
	 *
	 * @param string $provider Provider id.
	 * @param bool   $fresh    Skip the cache.
	 * @return array<int, array{id: string, label: string}>
	 */
	public static function embedding_choices( string $provider, bool $fresh = false ): array {
		$settings = Store::provider( $provider );
		$stamp    = md5( 'emb|' . (string) ( $settings['key'] ?? '' ) . '|' . (string) ( $settings['base_url'] ?? '' ) );
		$cached   = $fresh ? false : get_transient( self::transient( $provider ) . '_emb' );
		if ( is_array( $cached ) && ( $cached['stamp'] ?? '' ) === $stamp && is_array( $cached['models'] ?? null ) ) {
			return $cached['models'];
		}
		$adapter = Registry::adapter( $provider, $settings );
		if ( null === $adapter || ! $adapter->supports_embeddings() || ! Store::configured( $provider ) ) {
			return array();
		}
		$models = $adapter->embedding_models( (string) Store::key( $provider ) );
		if ( $models instanceof Failure ) {
			return array();
		}
		set_transient(
			self::transient( $provider ) . '_emb',
			array(
				'stamp'  => $stamp,
				'models' => $models,
			),
			self::TTL
		);

		return $models;
	}
}
