<?php
/**
 * Guard for WordPress's direct-filesystem temporary theme backup path.
 *
 * @package KilnMcp
 */

declare(strict_types=1);

namespace KilnMcp\Infrastructure\WordPress;

/**
 * Refuses existing backups and unsafe entries in the native backup path.
 */
final class ThemeNativeBackupGuard {
	/**
	 * Checks one trusted local content directory and bounded stylesheet.
	 *
	 * This check is meaningful only for the direct filesystem transport. It
	 * cannot exclude changes by WordPress or other noncooperating software.
	 *
	 * @param string $content    WordPress content directory, not client input.
	 * @param string $stylesheet Validated installed theme stylesheet.
	 * @return bool Whether an update must be refused.
	 */
	public static function collides( string $content, string $stylesheet ): bool {
		if ( '' === $content || 1 !== preg_match( '/\\A[a-z0-9][a-z0-9_-]{0,99}\\z/D', $stylesheet ) ) {
			return true;
		}
		$path = rtrim( $content, '/' );
		foreach ( array( 'upgrade-temp-backup', 'themes' ) as $part ) {
			$path .= '/' . $part;
			clearstatcache( true, $path );
			if ( is_link( $path ) || ( file_exists( $path ) && ! is_dir( $path ) ) ) {
				return true;
			}
		}
		$path .= '/' . $stylesheet;
		clearstatcache( true, $path );
		return is_link( $path ) || file_exists( $path );
	}
}
