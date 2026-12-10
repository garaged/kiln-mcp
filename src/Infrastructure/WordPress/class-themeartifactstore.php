<?php
/**
 * Bounded local metadata store for scanned theme ZIP artifacts.
 *
 * @package KilnMcp
 */

declare(strict_types=1);

namespace KilnMcp\Infrastructure\WordPress;

use KilnMcp\Capability\ThemeManagement\ThemeArchiveScanner;

/**
 * Retains only an opaque ID and digest after a locally uploaded archive passes.
 */
final class ThemeArtifactStore {
	private const OPTION_NAME           = 'kiln_mcp_theme_artifacts';
	private const MAX_ARTIFACTS         = 10;
	private const MAX_AGE               = 3600;
	private const MAX_DIRECTORY_ENTRIES = 64;

	/**
	 * Scans and moves one locally-uploaded ZIP into a controlled uploads location.
	 *
	 * @param string $uploaded_path PHP HTTP upload temporary filename.
	 * @return array{id: string, digest: string}|null Opaque artifact reference or refusal.
	 */
	public function retain( string $uploaded_path ): ?array {
		if ( ! is_uploaded_file( $uploaded_path ) || null !== ThemeArchiveScanner::rejection_reason( $uploaded_path ) ) {
			return null;
		}

		$digest = hash_file( 'sha256', $uploaded_path );
		if ( false === $digest ) {
			return null;
		}

		$directory = $this->private_directory();
		if ( null === $directory ) {
			return null;
		}

		return $this->with_lock( fn(): ?array => $this->retain_locked( $uploaded_path, $digest, $directory ) );
	}

	/**
	 * Serializes cooperating local artifact writers and installation readers.
	 *
	 * @template T
	 * @param callable(): T $operation Internal operation, never client-supplied.
	 * @return T|null Operation result, or null when the lock is unavailable.
	 */
	public function with_lock( callable $operation ): mixed {
		$directory = $this->private_directory();
		if ( null === $directory ) {
			return null;
		}

		$lock_path = $directory . '/.kiln-artifacts.lock';
		clearstatcache( true, $lock_path );
		if ( is_link( $lock_path ) || ( file_exists( $lock_path ) && ! is_file( $lock_path ) ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Native local advisory lock; the WordPress filesystem abstraction cannot lock.
		$handle = fopen( $lock_path, 'c+b' );
		if ( false === $handle ) {
			return null;
		}

		try {
			if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
				return null;
			}

			// Refresh potentially cached metadata after acquiring the cross-request lock.
			wp_cache_delete( self::OPTION_NAME, 'options' );
			wp_cache_delete( 'notoptions', 'options' );

			return $operation();
		} finally {
			// Closing releases the lock even if the operation throws.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the native advisory lock handle.
			fclose( $handle );
		}
	}

	/**
	 * Stores a scanned archive while the local writer lock is held.
	 *
	 * @param string $uploaded_path PHP HTTP upload temporary filename.
	 * @param string $digest        Exact SHA-256 digest.
	 * @param string $directory     Validated private directory.
	 * @return array{id: string, digest: string}|null Retained reference or refusal.
	 */
	private function retain_locked( string $uploaded_path, string $digest, string $directory ): ?array {
		if ( ! $this->prune() || ! $this->remove_orphans( $directory ) ) {
			return null;
		}

		$id          = bin2hex( random_bytes( 16 ) );
		$destination = $directory . '/' . $id . '.zip';
		if ( file_exists( $destination ) || is_link( $destination ) ) {
			return null;
		}

		// HTTP uploads must be moved directly from PHP's temporary upload into the configured private directory.
		if ( ! move_uploaded_file( $uploaded_path, $destination ) ) {
			return null;
		}

		// Keep the package private even when the PHP upload temporary mode differs.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Local private HTTP upload; no remote filesystem transport.
		if ( ! chmod( $destination, 0600 ) || ! $this->is_private_package( $destination ) ) {
			wp_delete_file( $destination );
			return null;
		}

		$records   = $this->records();
		$records[] = array(
			'id'         => $id,
			'digest'     => $digest,
			'created_at' => time(),
		);

		if ( ! update_option( self::OPTION_NAME, $records, false ) ) {
			wp_delete_file( $destination );
			return null;
		}

		return array(
			'id'     => $id,
			'digest' => $digest,
		);
	}

	/**
	 * Returns the stored package path only for a matching persisted artifact.
	 *
	 * @param string $id     Opaque artifact identifier.
	 * @param string $digest Expected package digest.
	 * @return string|null Local path or null when no current exact artifact exists.
	 */
	public function path_for( string $id, string $digest ): ?string {
		foreach ( $this->records() as $record ) {
			if ( $record['created_at'] > time() - self::MAX_AGE && hash_equals( $record['id'], $id ) && hash_equals( $record['digest'], $digest ) ) {
				$path = $this->private_directory();
				if ( null === $path ) {
					return null;
				}

				$candidate = $path . '/' . $id . '.zip';
				if ( $this->is_private_package( $candidate ) && hash_equals( $digest, (string) hash_file( 'sha256', $candidate ) ) ) {
					return $candidate;
				}
			}
		}

		return null;
	}

	/**
	 * Refuses linked or non-private local packages before reading their bytes.
	 *
	 * @param string $path Exact retained package path.
	 * @return bool Whether the path is a private regular file.
	 */
	private function is_private_package( string $path ): bool {
		clearstatcache( true, $path );
		if ( is_link( $path ) || ! is_file( $path ) ) {
			return false;
		}

		$permissions = fileperms( $path );
		return false !== $permissions && 0600 === ( $permissions & 0777 );
	}

	/**
	 * Drops expired bounded records and their deterministic local package files.
	 *
	 * @return bool Whether cleanup and metadata persistence succeeded.
	 */
	private function prune(): bool {
		$records   = $this->records();
		$eligible  = array_values(
			array_filter(
				$records,
				static fn( array $record ): bool => $record['created_at'] > time() - self::MAX_AGE
			)
		);
		$kept      = array_slice( $eligible, -self::MAX_ARTIFACTS + 1 );
		$ids       = array_column( $kept, 'id' );
		$directory = $this->private_directory();
		if ( null === $directory ) {
			return false;
		}

		foreach ( $records as $record ) {
			if ( ! in_array( $record['id'], $ids, true ) ) {
				$path = $directory . '/' . $record['id'] . '.zip';
				wp_delete_file( $path );
				clearstatcache( true, $path );
				if ( file_exists( $path ) || is_link( $path ) ) {
					return false;
				}
			}
		}

		return $kept === $records || update_option( self::OPTION_NAME, $kept, false );
	}

	/**
	 * Removes untracked Kiln-shaped archives left by an interrupted write.
	 *
	 * The directory is dedicated to Kiln. Never delete unrelated names or
	 * traverse a directory entry. The caller holds the exclusive local lock.
	 *
	 * @param string $directory Validated private directory.
	 * @return bool Whether the bounded orphan scan completed safely.
	 */
	private function remove_orphans( string $directory ): bool {
		$ids     = array_column( $this->records(), 'id' );
		$entries = 0;
		try {
			foreach ( new \DirectoryIterator( $directory ) as $entry ) {
				if ( $entry->isDot() ) {
					continue;
				}

				++$entries;
				if ( self::MAX_DIRECTORY_ENTRIES < $entries ) {
					return false;
				}

				$name = $entry->getFilename();
				if ( 1 !== preg_match( '/\\A([a-f0-9]{32})\\.zip\\z/D', $name, $matches ) || in_array( $matches[1], $ids, true ) ) {
					continue;
				}

				$path = $directory . '/' . $name;
				wp_delete_file( $path );
				clearstatcache( true, $path );
				if ( file_exists( $path ) || is_link( $path ) ) {
					return false;
				}
			}
		} catch ( \UnexpectedValueException ) {
			return false;
		}

		return true;
	}

	/**
	 * Resolves one controlled artifacts directory without retaining a path in options.
	 *
	 * @return string|null Local controlled directory or null.
	 */
	public function private_directory(): ?string {
		$configured   = defined( 'KILN_MCP_PRIVATE_ARTIFACT_DIR' ) ? constant( 'KILN_MCP_PRIVATE_ARTIFACT_DIR' ) : null;
		$root         = defined( 'ABSPATH' ) ? constant( 'ABSPATH' ) : null;
		$raw_document = filter_input( INPUT_SERVER, 'DOCUMENT_ROOT', FILTER_UNSAFE_RAW );
		$document     = is_string( $raw_document ) ? sanitize_text_field( $raw_document ) : '';
		if ( ! is_string( $configured ) || ! is_string( $root ) || '' === $document || is_link( $configured ) ) {
			return null;
		}

		$directory = realpath( $configured );
		$wp_root   = realpath( $root );
		$web_root  = realpath( $document );
		if ( false === $directory || false === $wp_root || false === $web_root || ! is_dir( $directory ) ) {
			return null;
		}

		foreach ( array( $wp_root, $web_root ) as $public_root ) {
			if ( $directory === $public_root || str_starts_with( $directory . '/', rtrim( $public_root, '/' ) . '/' ) ) {
				return null;
			}
		}

		$permissions = fileperms( $directory );
		if ( false === $permissions || 0700 !== ( $permissions & 0777 ) ) {
			return null;
		}

		return $directory;
	}

	/**
	 * Returns only complete, bounded persisted artifact metadata.
	 *
	 * @return array<int, array{id: string, digest: string, created_at: int}> Artifact records.
	 */
	private function records(): array {
		$stored = get_option( self::OPTION_NAME, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$records = array();
		foreach ( $stored as $record ) {
			if ( ! is_array( $record )
				|| array_keys( $record ) !== array( 'id', 'digest', 'created_at' )
				|| ! is_string( $record['id'] )
				|| ! is_string( $record['digest'] )
				|| ! is_int( $record['created_at'] )
				|| 1 !== preg_match( '/\\A[a-f0-9]{32}\\z/D', $record['id'] )
				|| 1 !== preg_match( '/\\A[a-f0-9]{64}\\z/D', $record['digest'] ) ) {
				continue;
			}

			$records[] = array(
				'id'         => $record['id'],
				'digest'     => $record['digest'],
				'created_at' => $record['created_at'],
			);
		}

		return $records;
	}
}
