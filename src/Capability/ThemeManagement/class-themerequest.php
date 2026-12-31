<?php
/**
 * Closed input contract for one exact theme effect.
 *
 * @package KilnMcp
 */

declare(strict_types=1);

namespace KilnMcp\Capability\ThemeManagement;

use InvalidArgumentException;

/**
 * Validates action-specific inputs without accepting URLs, paths, or source.
 */
final class ThemeRequest {
	/**
	 * Creates one validated, immutable theme-effect request.
	 *
	 * @param string      $target                    Stylesheet or WordPress.org slug.
	 * @param string      $identity                  SHA-256 artifact/version identity.
	 * @param string      $expected_active_stylesheet Current active stylesheet.
	 * @param string      $approval_token            One-time local approval token.
	 * @param string|null $artifact_id               Opaque local ZIP reference, when relevant.
	 * @param string|null $installed_identity        Exact installed tree digest for ZIP updates.
	 */
	private function __construct(
		public readonly string $target,
		public readonly string $identity,
		public readonly string $expected_active_stylesheet,
		public readonly string $approval_token,
		public readonly ?string $artifact_id,
		public readonly ?string $installed_identity,
	) {
	}

	/**
	 * Creates one exact request for a preselected theme action.
	 *
	 * @param string               $action Fixed action selected by the ability.
	 * @param array<string, mixed> $input  Closed action input.
	 * @return self Validated request.
	 * @throws InvalidArgumentException When input is not exactly admitted.
	 */
	public static function from_input( string $action, array $input ): self {
		$expected_keys = array( 'target', 'identity', 'expected_active_stylesheet', 'approval_token' );
		if ( in_array( $action, array( ThemeAction::INSTALL_UPLOADED_ZIP, ThemeAction::UPDATE_UPLOADED_ZIP ), true ) ) {
			$expected_keys[] = 'artifact_id';
		}
		if ( ThemeAction::UPDATE_UPLOADED_ZIP === $action ) {
			$expected_keys[] = 'installed_identity';
		}

		$actual_keys = array_keys( $input );
		sort( $actual_keys );
		sort( $expected_keys );

		if ( ! ThemeAction::is_supported( $action ) || $actual_keys !== $expected_keys ) {
			throw new InvalidArgumentException( 'Theme request is invalid.' );
		}

		$target             = $input['target'];
		$identity           = $input['identity'];
		$active             = $input['expected_active_stylesheet'];
		$token              = $input['approval_token'];
		$artifact_id        = $input['artifact_id'] ?? null;
		$installed_identity = $input['installed_identity'] ?? null;

		if ( ! is_string( $target )
			|| ! is_string( $identity )
			|| ! is_string( $active )
			|| ! is_string( $token )
			|| ( in_array( $action, array( ThemeAction::INSTALL_UPLOADED_ZIP, ThemeAction::UPDATE_UPLOADED_ZIP ), true ) && ! is_string( $artifact_id ) )
			|| ( ThemeAction::UPDATE_UPLOADED_ZIP === $action && ! is_string( $installed_identity ) )
			|| ( ! is_string( $installed_identity ) && null !== $installed_identity )
			|| ( ! is_string( $artifact_id ) && null !== $artifact_id )
			|| ! self::is_identifier( $target )
			|| ! self::is_identifier( $active )
			|| 1 !== preg_match( '/\\A[a-f0-9]{64}\\z/D', $identity )
			|| 1 !== preg_match( '/\\A[a-f0-9]{64}\\z/D', $token )
			|| ( null !== $artifact_id && 1 !== preg_match( '/\\A[a-f0-9]{32}\\z/D', $artifact_id ) )
			|| ( null !== $installed_identity && 1 !== preg_match( '/\\A[a-f0-9]{64}\\z/D', $installed_identity ) ) ) {
			throw new InvalidArgumentException( 'Theme request is invalid.' );
		}

		return new self( $target, $identity, $active, $token, $artifact_id, $installed_identity );
	}

	/**
	 * Computes the exact ZIP-update approval binding from validated fields.
	 *
	 * @return string|null Binding for ZIP updates, or null for other actions.
	 */
	public function zip_update_binding(): ?string {
		if ( null === $this->artifact_id || null === $this->installed_identity ) {
			return null;
		}
		return ThemeZipUpdateBinding::create(
			$this->target,
			$this->artifact_id,
			$this->identity,
			$this->installed_identity,
			$this->expected_active_stylesheet
		);
	}

	/**
	 * Admits the WordPress stylesheet and WordPress.org slug character subset.
	 *
	 * @param string $identifier Candidate identifier.
	 * @return bool Whether it is a bounded identifier.
	 */
	private static function is_identifier( string $identifier ): bool {
		return 1 === preg_match( '/\\A[a-z0-9][a-z0-9_-]{0,99}\\z/D', $identifier );
	}
}
