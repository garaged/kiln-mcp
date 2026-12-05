<?php
/**
 * Serializes cooperating Kiln theme effects through the WordPress database.
 *
 * @package KilnMcp
 */

declare(strict_types=1);

namespace KilnMcp\Infrastructure\WordPress;

/**
 * Uses a bounded database advisory lock; a disconnected session releases it.
 */
final class ThemeEffectLock {
	/**
	 * Whether this PHP request already holds the effect lock.
	 *
	 * @var bool
	 */
	private static bool $held = false;

	/**
	 * Executes one internal effect while holding the site-specific database lock.
	 *
	 * @template T
	 * @param callable(): T $operation Internal effect, never supplied by a client.
	 * @return T|null Effect result, or null if the lock cannot be acquired or released.
	 */
	public static function run( callable $operation ): mixed {
		global $wpdb;

		$name = self::lock_name();
		if ( null === $name || ! $wpdb instanceof \wpdb || self::$held ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory locks are connection-scoped and cannot be cached or represented by an option.
		$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
		if ( '1' !== $acquired && 1 !== $acquired ) {
			return null;
		}

		self::$held = true;
		try {
			ThemeFrontendHealth::current_stylesheet();
			$result = $operation();
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the same connection-scoped advisory lock, including after exceptions.
			$released   = $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			self::$held = false;
		}

		return '1' === $released || 1 === $released ? $result : null;
	}

	/**
	 * Identifies one WordPress site's effect lock without exposing its database name.
	 *
	 * @return string|null Site-specific bounded lock name, or null if unavailable.
	 */
	public static function lock_name(): ?string {
		global $wpdb;

		$database = defined( 'DB_NAME' ) ? constant( 'DB_NAME' ) : null;
		if ( ! $wpdb instanceof \wpdb || ! is_string( $database ) || '' === $database || '' === $wpdb->options ) {
			return null;
		}

		return 'kiln-theme-' . substr( hash( 'sha256', $database . ':' . $wpdb->options ), 0, 48 );
	}
}
