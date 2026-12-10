<?php
/**
 * Bounded local installed-theme content identity.
 *
 * @package KilnMcp
 */

declare(strict_types=1);

namespace KilnMcp\Infrastructure\WordPress;

use KilnMcp\Capability\ThemeManagement\ThemeArchiveScanner;
use ZipArchive;

/**
 * Hashes a local theme tree without exposing filenames or source.
 */
final class InstalledThemeFingerprint {
	private const MAX_ENTRIES = 4096;
	private const MAX_BYTES   = 67108864;
	private const MAX_DEPTH   = 32;

	/**
	 * Resolves one installed theme through WordPress and fingerprints its tree.
	 *
	 * @param string $stylesheet Bounded installed stylesheet.
	 * @return string|null Content identity or refusal.
	 */
	public static function for_stylesheet( string $stylesheet ): ?string {
		$directory = self::directory( $stylesheet );
		return null === $directory ? null : self::calculate( $directory );
	}

	/**
	 * Resolves exactly one immediate child of the WordPress theme root.
	 *
	 * Callers still validate the tree contents before copying or deleting it.
	 *
	 * @param string $stylesheet Validated theme stylesheet.
	 * @return string|null Local theme path or refusal.
	 */
	public static function directory( string $stylesheet ): ?string {
		if ( 1 !== preg_match( '/\\A[a-z0-9][a-z0-9_-]{0,99}\\z/D', $stylesheet ) ) {
			return null;
		}
		$theme = wp_get_theme( $stylesheet );
		$root  = get_theme_root( $stylesheet );
		if ( ! $theme->exists() || is_link( $root ) ) {
			return null;
		}
		$root_path = realpath( $root );
		$directory = $theme->get_stylesheet_directory();
		clearstatcache( true, $directory );
		if ( false === $root_path || is_link( $directory ) ) {
			return null;
		}
		$expected = rtrim( $root_path, '/' ) . '/' . $stylesheet;
		return $expected === realpath( $directory ) ? $expected : null;
	}

	/**
	 * Computes the expected installed content from an admitted, locked theme ZIP.
	 *
	 * Relative member names and implicit directories are canonicalized the same
	 * way as the installed tree. The caller holds the artifact lock.
	 *
	 * @param string $path   Validated private archive path.
	 * @param string $target Expected stylesheet root.
	 * @return string|null Expected fingerprint or refusal.
	 */
	public static function for_archive( string $path, string $target ): ?string {
		if ( ! ThemeArchiveScanner::matches_theme_target( $path, $target ) ) {
			return null;
		}

		$archive = new ZipArchive();
		if ( true !== $archive->open( $path, ZipArchive::RDONLY ) ) {
			return null;
		}

		$files       = array();
		$directories = array();
		$root_length = strlen( $target ) + 1;
		$file_count  = $archive->count();
		try {
			for ( $index = 0; $index < $file_count; ++$index ) {
				$name = $archive->getNameIndex( $index );
				if ( false === $name || ! str_starts_with( $name, $target . '/' ) ) {
					return null;
				}
				$relative = substr( $name, $root_length );
				if ( '' === $relative ) {
					continue;
				}
				$directory = str_ends_with( $relative, '/' );
				$member    = rtrim( $relative, '/' );
				if ( 1024 < strlen( $member ) || self::MAX_DEPTH < substr_count( $member, '/' ) ) {
					return null;
				}
				if ( $directory ) {
					$directories[ $member ] = true;
				} else {
					$bytes = $archive->getFromIndex( $index, 2097153 );
					if ( false === $bytes || 2097152 < strlen( $bytes ) || isset( $files[ $member ] ) ) {
						return null;
					}
					$files[ $member ] = hash( 'sha256', $bytes );
				}
				$parent = dirname( $member );
				while ( '.' !== $parent ) {
					$directories[ $parent ] = true;
					$parent                 = dirname( $parent );
				}
				if ( self::MAX_ENTRIES < count( $directories ) + count( $files ) ) {
					return null;
				}
			}
		} finally {
			$archive->close();
		}

		if ( array_intersect_key( $files, $directories ) ) {
			return null;
		}
		$entries = array();
		foreach ( $files as $member => $digest ) {
			$entries[] = 'f:' . bin2hex( (string) $member ) . ':' . $digest;
		}
		foreach ( array_keys( $directories ) as $member ) {
			$entries[] = 'd:' . bin2hex( (string) $member );
		}

		return self::hash_entries( $entries );
	}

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

		return self::hash_entries( $entries );
	}

	/**
	 * Hashes a canonical list of tree entries independent of enumeration order.
	 *
	 * @param string[] $entries Canonical directory and file entries.
	 * @return string Deterministic content identity.
	 */
	private static function hash_entries( array $entries ): string {
		sort( $entries, SORT_STRING );
		return hash( 'sha256', "kiln-theme-tree-v1\n" . implode( "\n", $entries ) );
	}
}
