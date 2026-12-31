<?php
/**
 * Exact identity binding for a locally uploaded theme update.
 *
 * @package KilnMcp
 */

declare(strict_types=1);

namespace KilnMcp\Capability\ThemeManagement;

use InvalidArgumentException;

/**
 * Creates a deterministic binding without persisting an approval or source.
 */
final class ThemeZipUpdateBinding {
	/**
	 * Binds one exact theme, retained artifact, installed tree and active theme.
	 *
	 * @param string $target Installed stylesheet.
	 * @param string $artifact_id Opaque retained artifact identifier.
	 * @param string $artifact_digest Artifact SHA-256 digest.
	 * @param string $installed_digest Installed content SHA-256 identity.
	 * @param string $active Active stylesheet.
	 * @return string Domain-separated SHA-256 binding.
	 * @throws InvalidArgumentException When a binding component is malformed.
	 */
	public static function create( string $target, string $artifact_id, string $artifact_digest, string $installed_digest, string $active ): string {
		if ( 1 !== preg_match( '/\\A[a-z0-9][a-z0-9_-]{0,99}\\z/D', $target )
			|| 1 !== preg_match( '/\\A[a-z0-9][a-z0-9_-]{0,99}\\z/D', $active )
			|| 1 !== preg_match( '/\\A[a-f0-9]{32}\\z/D', $artifact_id )
			|| 1 !== preg_match( '/\\A[a-f0-9]{64}\\z/D', $artifact_digest )
			|| 1 !== preg_match( '/\\A[a-f0-9]{64}\\z/D', $installed_digest ) ) {
			throw new InvalidArgumentException( 'Invalid ZIP update binding.' );
		}

		return hash( 'sha256', implode( "\n", array( 'kiln-zip-update-v1', $target, $artifact_id, $artifact_digest, $installed_digest, $active ) ) );
	}
}
