<?php
/**
 * Loads WordPress theme-upgrader dependencies in non-admin requests.
 *
 * @package KilnMcp
 */

declare(strict_types=1);

namespace KilnMcp\Infrastructure\WordPress;

/**
 * Makes the native theme upgrader available to HTTP and CLI ability calls.
 */
final class ThemeUpgraderLoader {
	/**
	 * Loads core filesystem helpers even when upgrader classes already exist.
	 *
	 * @return bool Whether the native upgrader and filesystem helpers are available.
	 */
	public static function load(): bool {
		$wordpress_root = defined( 'ABSPATH' ) ? constant( 'ABSPATH' ) : null;
		if ( ! is_string( $wordpress_root ) || '' === $wordpress_root ) {
			return false;
		}

		require_once $wordpress_root . 'wp-admin/includes/file.php';
		require_once $wordpress_root . 'wp-admin/includes/class-wp-upgrader.php';

		return function_exists( 'request_filesystem_credentials' )
			&& function_exists( 'WP_Filesystem' )
			&& class_exists( '\\Theme_Upgrader' )
			&& class_exists( '\\Automatic_Upgrader_Skin' );
	}
}
