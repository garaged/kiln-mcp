<?php
/**
 * Bounded local installed-theme content identity.
 *
 * @package KilnMcp
 */

declare(strict_types=1);

namespace KilnMcp\Infrastructure\WordPress;

/**
 * Hashes a local theme tree without exposing filenames or source.
 */
final class InstalledThemeFingerprint {
	private const MAX_ENTRIES = 4096;
	private const MAX_BYTES   = 67108864;
	private const MAX_DEPTH   = 32;

	/**
	 * Calculates a deterministic file-tree identity or refuses an unsafe tree.
	 *
	 * The caller supplies a trusted WordPress-resolved theme directory. This
	 * function is not an MCP filesystem interface.
	 *
	 * @param string $directory WordPress-resolved local theme directory.
	 * @return string|null SHA-256 identity, or null if the tree cannot be read safely.
	 */
	public static function calculate( string $directory ): ?string {
		if ( is_link( $directory ) || ! is_dir( $directory ) ) {
			return null;
		}
		$root = realpath( $directory );
		if ( false === $root || ! is_readable( $root ) ) {
			return null;
		}

		$entries = array();
		$total   = 0;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Convert filesystem warnings to a redacted failure during this scoped scan.
		set_error_handler(
			static function (): never {
				throw new \RuntimeException( 'Theme inspection failed.' );
			}
		);
		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::SELF_FIRST
			);
			foreach ( $iterator as $entry ) {
				if ( ! $entry instanceof \SplFileInfo ) {
					return null;
				}
				if ( self::MAX_ENTRIES <= count( $entries ) || self::MAX_DEPTH < $iterator->getDepth() ) {
					return null;
				}
				$path = $entry->getPathname();
				$name = substr( $path, strlen( $root ) + 1 );
				if ( '' === $name || 1024 < strlen( $name ) || is_link( $path ) ) {
					return null;
				}
				if ( $entry->isDir() ) {
					$entries[] = 'd:' . bin2hex( $name );
					continue;
				}
				if ( ! $entry->isFile() || ! is_readable( $path ) ) {
					return null;
				}
				$before = lstat( $path );
				if ( false === $before || 1 !== $before['nlink'] || 0 > $before['size'] ) {
					return null;
				}
				$total += $before['size'];
				if ( self::MAX_BYTES < $total ) {
					return null;
				}
				$digest = hash_file( 'sha256', $path );
				clearstatcache( true, $path );
				$after = lstat( $path );
				if ( false === $digest || false === $after || is_link( $path )
					|| $before['dev'] !== $after['dev'] || $before['ino'] !== $after['ino']
					|| $before['size'] !== $after['size'] || $before['mtime'] !== $after['mtime']
					|| $before['ctime'] !== $after['ctime'] || 1 !== $after['nlink'] ) {
					return null;
				}
				$entries[] = 'f:' . bin2hex( $name ) . ':' . $digest;
			}
		} catch ( \Throwable ) {
			return null;
		} finally {
			restore_error_handler();
		}

		sort( $entries, SORT_STRING );
		return hash( 'sha256', "kiln-theme-tree-v1\n" . implode( "\n", $entries ) );
	}
}
