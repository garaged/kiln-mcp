<?php
/**
 * Bounded local preflight for a scanned theme ZIP update.
 *
 * @package KilnMcp
 */

declare(strict_types=1);

namespace KilnMcp\Infrastructure\WordPress;

use KilnMcp\Capability\ThemeManagement\ThemeRequest;
use KilnMcp\Capability\ThemeManagement\ThemeZipUpdateBinding;

/**
 * Inspects one local artifact and installed theme without changing either.
 */
final class ThemeZipUpdatePreflight {
	/**
	 * Creates the local preflight service.
	 *
	 * @param ThemeArtifactStore $artifact_store Validated local artifact store.
	 */
	public function __construct( private readonly ThemeArtifactStore $artifact_store ) {
	}

	/**
	 * Inspects one candidate under the nonblocking artifact lock.
	 *
	 * @param string $target Installed stylesheet.
	 * @param string $id     Opaque artifact identifier.
	 * @param string $digest Expected archive SHA-256.
	 * @return array{binding: string, installed_identity: string, expected_identity: string, active: string}|null Redacted observation or refusal.
	 */
	public function inspect( string $target, string $id, string $digest ): ?array {
		return $this->artifact_store->with_lock( fn(): ?array => $this->inspect_locked( $target, $id, $digest ) );
	}

	/**
	 * Rechecks all state in a closed ZIP-update request under the artifact lock.
	 *
	 * A caller performing an effect must additionally hold the site effect lock,
	 * recheck permissions and establish recovery before consuming approval.
	 *
	 * @param ThemeRequest $request Closed request to revalidate.
	 * @return bool Whether the current observation matches the exact request.
	 */
	public function matches_locked( ThemeRequest $request ): bool {
		if ( null === $request->artifact_id || null === $request->installed_identity ) {
			return false;
		}
		$binding = $request->zip_update_binding();
		if ( null === $binding ) {
			return false;
		}
		$state = $this->inspect_locked( $request->target, $request->artifact_id, $request->identity );
		return null !== $state
			&& hash_equals( $request->installed_identity, $state['installed_identity'] )
			&& hash_equals( $request->expected_active_stylesheet, $state['active'] )
			&& hash_equals( $binding, $state['binding'] );
	}

	/**
	 * Inspects a candidate while the caller holds the artifact lock.
	 *
	 * A caller that intends to mutate must also hold the site effect lock,
	 * recheck capabilities and state, and establish independent recovery.
	 *
	 * @param string $target Installed stylesheet.
	 * @param string $id     Opaque artifact identifier.
	 * @param string $digest Expected archive SHA-256.
	 * @return array{binding: string, installed_identity: string, expected_identity: string, active: string}|null Redacted observation or refusal.
	 */
	public function inspect_locked( string $target, string $id, string $digest ): ?array {
		if ( 1 !== preg_match( '/\\A[a-z0-9][a-z0-9_-]{0,99}\\z/D', $target )
			|| 1 !== preg_match( '/\\A[a-f0-9]{32}\\z/D', $id )
			|| 1 !== preg_match( '/\\A[a-f0-9]{64}\\z/D', $digest ) ) {
			return null;
		}

		$active    = ThemeFrontendHealth::current_stylesheet();
		$path      = $this->artifact_store->path_for( $id, $digest );
		$installed = InstalledThemeFingerprint::for_stylesheet( $target );
		$expected  = null === $path ? null : InstalledThemeFingerprint::for_archive( $path, $target );
		if ( null === $installed || null === $expected
			|| ! hash_equals( $active, ThemeFrontendHealth::current_stylesheet() ) ) {
			return null;
		}
		try {
			$binding = ThemeZipUpdateBinding::create( $target, $id, $digest, $installed, $active );
		} catch ( \InvalidArgumentException ) {
			return null;
		}
		return array(
			'binding'            => $binding,
			'installed_identity' => $installed,
			'expected_identity'  => $expected,
			'active'             => $active,
		);
	}
}
