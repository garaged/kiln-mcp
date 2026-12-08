<?php
/**
 * WordPress Abilities API adapter for one approved native theme update.
 *
 * @package KilnMcp
 */

declare(strict_types=1);

namespace KilnMcp\Infrastructure\WordPress;

use InvalidArgumentException;
use KilnMcp\Capability\PostDiscovery\AuditReceipt;
use KilnMcp\Capability\ThemeManagement\ThemeAction;
use KilnMcp\Capability\ThemeManagement\ThemeRequest;
use WP_Error;

/**
 * Updates only an installed theme with a current official update package.
 */
final class ThemeUpdateRegistrar {
	private const CATEGORY = 'kiln-theme-management';

	/**
	 * Creates the native theme-update adapter.
	 *
	 * @param AuditReceiptStore  $audit_store    Local redacted receipt store.
	 * @param ThemeApprovalStore $approval_store Local hash-only approval store.
	 */
	public function __construct(
		private readonly AuditReceiptStore $audit_store,
		private readonly ThemeApprovalStore $approval_store,
	) {
	}

	/**
	 * Registers the exact native update ability.
	 *
	 * @return void
	 */
	public function register_ability(): void {
		wp_register_ability(
			AuditReceipt::UPDATE_THEME_ABILITY_NAME,
			array(
				'label'               => __( 'Update one approved theme', 'kiln-mcp' ),
				'description'         => __( 'Updates one exact installed theme after local administrator approval.', 'kiln-mcp' ),
				'category'            => self::CATEGORY,
				'input_schema'        => self::input_schema(),
				'output_schema'       => self::output_schema(),
				'execute_callback'    => array( $this, 'update_theme' ),
				'permission_callback' => array( $this, 'can_update_theme' ),
				'meta'                => array(
					'annotations'  => array(
						'readonly'   => false,
						'idempotent' => false,
					),
					'public'       => true,
					'show_in_rest' => false,
				),
			)
		);
	}

	/**
	 * Validates authority, installed state, and the exact current update.
	 *
	 * @param array<string, mixed> $input Closed ability input.
	 * @return bool|WP_Error Whether the request is admissible.
	 */
	public function can_update_theme( array $input ): bool|WP_Error {
		if ( ! current_user_can( 'update_themes' ) || ! current_user_can( 'edit_theme_options' ) ) {
			return $this->deny( 'not_update_themes', 'kiln_theme_denied' );
		}

		try {
			$request = ThemeRequest::from_input( ThemeAction::UPDATE, $input );
		} catch ( InvalidArgumentException ) {
			return $this->deny( 'invalid_input', 'kiln_theme_invalid_input' );
		}

		$theme  = wp_get_theme( $request->target );
		$update = $theme->exists() ? self::available_update( $request->target ) : null;
		if ( null === $update
			|| ! hash_equals( $update['identity'], $request->identity )
			|| ! hash_equals( wp_get_theme()->get_stylesheet(), $request->expected_active_stylesheet ) ) {
			return $this->deny( 'update_or_state_unavailable', 'kiln_theme_not_admitted' );
		}

		return true;
	}

	/**
	 * Rechecks and invokes WordPress' native single-theme update API.
	 *
	 * @param array<string, mixed> $input Closed ability input.
	 * @return array<string, string>|WP_Error Fixed result or refusal.
	 */
	public function update_theme( array $input ): array|WP_Error {
		$result = ThemeEffectLock::run( fn(): array|WP_Error => $this->update_theme_effect_locked( $input ) );

		return $result ?? $this->deny( 'theme_effect_lock_unavailable', 'kiln_theme_effect_failed' );
	}

	/**
	 * Rechecks and executes the operation under the site-wide Kiln effect lock.
	 *
	 * @param array<string, mixed> $input Closed ability input.
	 * @return array<string, string>|WP_Error Fixed result or refusal.
	 */
	private function update_theme_effect_locked( array $input ): array|WP_Error {
		$permission = $this->can_update_theme( $input );
		if ( $permission instanceof WP_Error ) {
			return $permission;
		}

		try {
			if ( ! ThemeUpgraderLoader::load() ) {
				return $this->deny( 'upgrader_unavailable', 'kiln_theme_effect_failed' );
			}
		} catch ( \Throwable ) {
			return $this->deny( 'upgrader_exception', 'kiln_theme_effect_failed' );
		}

		$request = ThemeRequest::from_input( ThemeAction::UPDATE, $input );
		$before  = wp_get_theme()->get_stylesheet();
		$update  = wp_get_theme( $request->target )->exists() ? self::available_update( $request->target ) : null;
		if ( null === $update
			|| ! hash_equals( $update['identity'], $request->identity )
			|| ! hash_equals( $before, $request->expected_active_stylesheet ) ) {
			return $this->deny( 'approval_or_state_unavailable', 'kiln_theme_approval_unavailable' );
		}
		if ( 'direct' === get_filesystem_method() && self::local_backup_collides( $request->target ) ) {
			return $this->deny( 'existing_theme_backup', 'kiln_theme_effect_failed' );
		}
		if ( ! $this->approval_store->consume(
			ThemeAction::UPDATE,
			$request->target,
			$request->identity,
			$before,
			$request->approval_token
		) ) {
			return $this->deny( 'approval_or_state_unavailable', 'kiln_theme_approval_unavailable' );
		}

		$guard = static function ( mixed $reply, string $package ) use ( $update ): mixed {
			return hash_equals( $update['package'], $package ) ? $reply : new WP_Error( 'kiln_theme_package_changed', __( 'The approved theme package changed.', 'kiln-mcp' ) );
		};

		// The native upgrader rereads the update transient; bind its download to the approved URL.
		add_filter( 'upgrader_pre_download', $guard, PHP_INT_MAX, 2 );
		try {
			$upgrader = new \Theme_Upgrader( new \Automatic_Upgrader_Skin() );
			$result   = $upgrader->upgrade( $request->target, array( 'clear_update_cache' => true ) );
		} catch ( \Throwable ) {
			return $this->deny( 'upgrader_exception', 'kiln_theme_effect_failed' );
		} finally {
			remove_filter( 'upgrader_pre_download', $guard, PHP_INT_MAX );
		}

		$theme = wp_get_theme( $request->target );
		if ( true !== $result || ! $theme->exists() || ! hash_equals( $request->identity, hash( 'sha256', (string) $theme->get( 'Version' ) ) ) ) {
			return $this->deny( 'update_failed', 'kiln_theme_effect_failed' );
		}

		$this->audit_store->append( AuditReceipt::create( AuditReceipt::UPDATE_THEME_ABILITY_NAME, 'allowed', 'update_themes', 1, gmdate( 'c' ) ) );

		return array(
			'stylesheet' => $request->target,
			'identity'   => $request->identity,
		);
	}

	/**
	 * Refuses an existing local native backup or unsafe backup directory entry.
	 *
	 * The caller has already validated the stylesheet and holds Kiln's effect
	 * lock. WordPress or other plugins do not participate in that lock.
	 *
	 * @param string $stylesheet Validated installed theme stylesheet.
	 * @return bool Whether direct filesystem update must be refused.
	 */
	private static function local_backup_collides( string $stylesheet ): bool {
		$content = defined( 'WP_CONTENT_DIR' ) ? constant( 'WP_CONTENT_DIR' ) : null;
		if ( ! is_string( $content ) || '' === $content ) {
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

	/**
	 * Resolves one installed theme's current official update package.
	 *
	 * @param string $stylesheet Installed theme stylesheet.
	 * @return array{identity: string, package: string}|null Exact trusted update metadata.
	 */
	public static function available_update( string $stylesheet ): ?array {
		wp_update_themes();
		$updates = get_site_transient( 'update_themes' );
		if ( ! is_object( $updates ) || ! isset( $updates->response ) || ! is_array( $updates->response )
			|| ! isset( $updates->response[ $stylesheet ] ) || ! is_array( $updates->response[ $stylesheet ] ) ) {
			return null;
		}

		$update = $updates->response[ $stylesheet ];
		if ( ! isset( $update['new_version'], $update['package'] )
			|| ! is_string( $update['new_version'] ) || '' === $update['new_version']
			|| ! is_string( $update['package'] )
			|| ! ThemeWordPressOrgRegistrar::matches_catalog_package( $update['package'], $stylesheet, $update['new_version'] ) ) {
			return null;
		}

		return array(
			'identity' => hash( 'sha256', $update['new_version'] ),
			'package'  => $update['package'],
		);
	}

	/**
	 * Appends a fixed redacted receipt and returns a stable refusal.
	 *
	 * @param string $capability_class Redacted denial classification.
	 * @param string $error_code       Public stable error code.
	 * @return WP_Error Stable refusal.
	 */
	private function deny( string $capability_class, string $error_code ): WP_Error {
		$this->audit_store->append( AuditReceipt::create( AuditReceipt::UPDATE_THEME_ABILITY_NAME, 'denied', $capability_class, 0, gmdate( 'c' ) ) );

		return new WP_Error( $error_code, __( 'The requested theme update is unavailable.', 'kiln-mcp' ) );
	}

	/**
	 * Returns the closed update input schema.
	 *
	 * @return array<string, mixed> JSON Schema.
	 */
	private static function input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'target'                     => array( 'type' => 'string' ),
				'identity'                   => array( 'type' => 'string' ),
				'expected_active_stylesheet' => array( 'type' => 'string' ),
				'approval_token'             => array( 'type' => 'string' ),
			),
			'required'             => array(
				'target',
				'identity',
				'expected_active_stylesheet',
				'approval_token',
			),
		);
	}

	/**
	 * Returns fixed update result metadata.
	 *
	 * @return array<string, mixed> JSON Schema.
	 */
	private static function output_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'stylesheet' => array( 'type' => 'string' ),
				'identity'   => array( 'type' => 'string' ),
			),
			'required'             => array(
				'stylesheet',
				'identity',
			),
		);
	}
}
