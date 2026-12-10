<?php
/**
 * Private recovery snapshot for a native theme ZIP update.
 *
 * @package KilnMcp
 */

declare(strict_types=1);

namespace KilnMcp\Infrastructure\WordPress;

/**
 * Keeps one independent verified local copy until the outcome is known.
 *
 * Callers hold the site and artifact locks for the lifetime of this object.
 */
final class ThemeZipUpdateRecovery {
	private const SLOT = 'theme-update-recovery';

	/**
	 * Identifies the recovery slot and pre-update state.
	 *
	 * @param \WP_Filesystem_Direct $filesystem Confirmed native direct filesystem.
	 * @param string                $slot       Dedicated directory under the private artifact root.
	 * @param string                $directory  Validated installed theme directory.
	 * @param string                $original   Approved original tree digest.
	 */
	private function __construct(
		private readonly \WP_Filesystem_Direct $filesystem,
		private readonly string $slot,
		private readonly string $directory,
		private readonly string $original,
	) {
	}

	/**
	 * Checks whether an earlier update left recovery data in the private store.
	 *
	 * @param string $private_directory Validated private artifact root.
	 * @return bool Whether the private slot is occupied, including unsafe entries.
	 */
	public static function pending( string $private_directory ): bool {
		$slot = $private_directory . '/' . self::SLOT;
		clearstatcache( true, $slot );
		return file_exists( $slot ) || is_link( $slot );
	}

	/**
	 * Copies and verifies the approved original before the native effect runs.
	 *
	 * @param \WP_Filesystem_Direct $filesystem        Confirmed native direct filesystem.
	 * @param string                $private_directory Validated private artifact root.
	 * @param string                $directory         Validated installed theme directory.
	 * @param string                $original          Approved original tree digest.
	 * @param array<string, string> $record            Bounded transaction details without tokens or paths.
	 * @return self|null Verified recovery copy or refusal.
	 */
	public static function prepare( \WP_Filesystem_Direct $filesystem, string $private_directory, string $directory, string $original, array $record ): ?self {
		$slot     = $private_directory . '/' . self::SLOT;
		$manifest = wp_json_encode( $record );

		if ( self::pending( $private_directory ) || false === $manifest
			|| $original !== InstalledThemeFingerprint::calculate( $directory )
			|| ! $filesystem->mkdir( $slot, 0700 ) ) {
			return null;
		}

		$recovery = new self( $filesystem, $slot, $directory, $original );
		$mode     = fileperms( $slot );
		if ( false === $mode || 0700 !== ( $mode & 0777 )
			|| ! $filesystem->put_contents( $slot . '/update.json', $manifest, 0600 )
			|| ! $filesystem->mkdir( $slot . '/original', 0700 )
			|| true !== copy_dir( $directory, $slot . '/original' )
			|| ! $recovery->verified()
			|| $original !== InstalledThemeFingerprint::calculate( $directory ) ) {
			$recovery->discard();
			return null;
		}

		return $recovery;
	}

	/**
	 * Verifies the original tree in the private slot.
	 *
	 * @return bool Whether the snapshot still has the approved bytes.
	 */
	public function verified(): bool {
		clearstatcache( true, $this->slot );
		return ! is_link( $this->slot ) && $this->original === InstalledThemeFingerprint::calculate( $this->slot . '/original' );
	}

	/**
	 * Recovers the original from the private copy if core cannot do so.
	 *
	 * @return bool Whether the installed tree matches before returning.
	 */
	public function restore(): bool {
		clearstatcache( true, $this->directory );
		if ( ! $this->verified() || is_link( $this->directory ) ) {
			return false;
		}
		if ( file_exists( $this->directory ) ) {
			$current = InstalledThemeFingerprint::calculate( $this->directory );
			if ( null === $current || ! $this->filesystem->delete( $this->directory, true ) ) {
				return false;
			}
		}

		return $this->filesystem->mkdir( $this->directory, FS_CHMOD_DIR )
			&& true === copy_dir( $this->slot . '/original', $this->directory )
			&& $this->original === InstalledThemeFingerprint::calculate( $this->directory );
	}

	/**
	 * Removes only this operation's private slot after it is safe to do so.
	 *
	 * @return bool Whether cleanup completed.
	 */
	public function discard(): bool {
		clearstatcache( true, $this->slot );
		return ! is_link( $this->slot ) && $this->filesystem->delete( $this->slot, true );
	}
}
