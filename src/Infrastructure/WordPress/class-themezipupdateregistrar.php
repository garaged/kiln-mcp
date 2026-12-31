<?php
/**
 * WordPress Abilities API adapter for one approved custom theme ZIP update.
 *
 * @package KilnMcp
 */

declare(strict_types=1);

namespace KilnMcp\Infrastructure\WordPress;

use InvalidArgumentException;
use KilnMcp\Capability\PostDiscovery\AuditReceipt;
use KilnMcp\Capability\ThemeManagement\ThemeAction;
use KilnMcp\Capability\ThemeManagement\ThemeRequest;
use Throwable;
use WP_Error;

/**
 * Updates one installed theme through WordPress with verified local recovery.
 */
final class ThemeZipUpdateRegistrar {
	private const ABILITY = AuditReceipt::UPDATE_UPLOADED_THEME_ABILITY_NAME;

	/**
	 * Creates the ZIP update adapter.
	 *
	 * @param AuditReceiptStore  $audit_store    Redacted audit receipts.
	 * @param ThemeApprovalStore $approval_store Exact one-time approvals.
	 * @param ThemeArtifactStore $artifact_store Private scanned archives.
	 */
	public function __construct(
		private readonly AuditReceiptStore $audit_store,
		private readonly ThemeApprovalStore $approval_store,
		private readonly ThemeArtifactStore $artifact_store,
	) {
	}

	/**
	 * Registers the ability and its closed schemas.
	 *
	 * @return void
	 */
	public function register_ability(): void {
		wp_register_ability(
			self::ABILITY,
			array(
				'label'               => __( 'Update one theme from a scanned ZIP', 'kiln-mcp' ),
				'description'         => __( 'Updates one exact installed theme after local administrator approval.', 'kiln-mcp' ),
				'category'            => 'kiln-theme-management',
				'input_schema'        => self::schema( array( 'target', 'artifact_id', 'identity', 'installed_identity', 'expected_active_stylesheet', 'approval_token' ) ),
				'output_schema'       => self::schema( array( 'stylesheet', 'identity', 'installed_identity' ) ),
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
	 * Checks authority and host file policy without claiming approval.
	 *
	 * @param array<string, mixed> $input Closed request.
	 * @return bool|WP_Error Admission decision.
	 */
	public function can_update_theme( array $input ): bool|WP_Error {
		if ( ! self::file_modifications_allowed() ) {
			return $this->deny( 'theme_file_policy', 'kiln_theme_denied' );
		}
		if ( is_multisite() ) {
			return $this->deny( 'shared_theme_network', 'kiln_theme_multisite_unavailable' );
		}
		if ( ! current_user_can( 'update_themes' ) || ! current_user_can( 'edit_theme_options' ) ) {
			return $this->deny( 'not_update_themes', 'kiln_theme_denied' );
		}
		try {
			ThemeRequest::from_input( ThemeAction::UPDATE_UPLOADED_ZIP, $input );
		} catch ( InvalidArgumentException ) {
			return $this->deny( 'invalid_input', 'kiln_theme_invalid_input' );
		}
		return true;
	}

	/**
	 * Reports whether this profile and WordPress permit theme file changes.
	 *
	 * @return bool Whether the configured policies admit file modifications.
	 */
	public static function file_modifications_allowed(): bool {
		return ( ! defined( 'KILN_MCP_READ_ONLY' ) || true !== constant( 'KILN_MCP_READ_ONLY' ) )
			&& ( ! defined( 'DISALLOW_FILE_MODS' ) || ! constant( 'DISALLOW_FILE_MODS' ) )
			&& wp_is_file_mod_allowed( 'capability_update_themes' );
	}

	/**
	 * Performs the update under the site and artifact locks, in that order.
	 *
	 * @param array<string, mixed> $input Closed ability input.
	 * @return array<string, string>|WP_Error Redacted outcome.
	 */
	public function update_theme( array $input ): array|WP_Error {
		$permission = $this->can_update_theme( $input );
		if ( $permission instanceof WP_Error ) {
			return $permission;
		}

		$request = ThemeRequest::from_input( ThemeAction::UPDATE_UPLOADED_ZIP, $input );
		try {
			$result = ThemeEffectLock::run(
				fn(): array|WP_Error|null => $this->artifact_store->with_lock( fn(): array|WP_Error => $this->update_locked( $request ) )
			);
		} catch ( Throwable ) {
			return $this->deny( 'update_interrupted', 'kiln_theme_recovery_failed' );
		}

		return $result ?? $this->deny( 'theme_or_artifact_lock_unavailable', 'kiln_theme_effect_failed' );
	}

	/**
	 * Verifies the request and prepares recovery before claiming approval.
	 *
	 * @param ThemeRequest $request Validated closed request.
	 * @return array<string, string>|WP_Error Redacted outcome.
	 */
	private function update_locked( ThemeRequest $request ): array|WP_Error {
		global $wp_filesystem;

		$content   = defined( 'WP_CONTENT_DIR' ) ? constant( 'WP_CONTENT_DIR' ) : null;
		$root      = defined( 'ABSPATH' ) ? constant( 'ABSPATH' ) : null;
		$directory = InstalledThemeFingerprint::directory( $request->target );
		$private   = $this->artifact_store->private_directory();
		if ( ! is_string( $content ) || is_link( $content ) || ! is_string( $root ) || '' === $root || null === $private || null === $directory
			|| null === $request->artifact_id || null === $request->installed_identity ) {
			return $this->deny( 'artifact_or_state_unavailable', 'kiln_theme_not_admitted' );
		}
		if ( ThemeZipUpdateRecovery::pending( $private ) ) {
			return $this->deny( 'pending_recovery', 'kiln_theme_recovery_pending' );
		}
		$backup      = ThemeNativeBackupGuard::path( $content, $request->target );
		$maintenance = $root . '.maintenance';
		if ( null === $backup || file_exists( $backup ) || is_link( $backup )
			|| self::has_maintenance_marker( $maintenance ) ) {
			return $this->deny( 'existing_theme_backup_or_maintenance', 'kiln_theme_effect_failed' );
		}
		if ( ! ThemeUpgraderLoader::load() || 'direct' !== get_filesystem_method( array(), $content )
			|| ! WP_Filesystem( false, $content ) || ! $wp_filesystem instanceof \WP_Filesystem_Direct
			|| ! $wp_filesystem->is_writable( dirname( $directory ) ) ) {
			return $this->deny( 'direct_filesystem_unavailable', 'kiln_theme_filesystem_unavailable' );
		}

		$preflight = new ThemeZipUpdatePreflight( $this->artifact_store );
		$state     = $preflight->inspect_locked( $request->target, $request->artifact_id, $request->identity );
		$package   = $this->artifact_store->path_for( $request->artifact_id, $request->identity );
		$binding   = $request->zip_update_binding();
		if ( null === $state || null === $package || null === $binding || ! hash_equals( $binding, $state['binding'] ) ) {
			return $this->deny( 'artifact_or_state_unavailable', 'kiln_theme_not_admitted' );
		}
		$expected         = $state['expected_identity'];
		$active           = $request->expected_active_stylesheet;
		$parent           = wp_get_theme()->parent();
		$affects_frontend = $active === $request->target || ( false !== $parent && $request->target === $parent->get_stylesheet() );
		$recovery         = ThemeZipUpdateRecovery::prepare(
			$wp_filesystem,
			$private,
			$directory,
			$request->installed_identity,
			array(
				'stylesheet'         => $request->target,
				'active_stylesheet'  => $active,
				'original_identity'  => $request->installed_identity,
				'candidate_identity' => $expected,
			)
		);
		if ( null === $recovery ) {
			return $this->deny( 'snapshot_unavailable', 'kiln_theme_effect_failed' );
		}

		$skin     = new \Automatic_Upgrader_Skin();
		$upgrader = new \Theme_Upgrader( $skin );
		if ( ! self::file_modifications_allowed() || ! current_user_can( 'update_themes' ) || ! current_user_can( 'edit_theme_options' )
			|| ! $preflight->matches_locked( $request ) || ThemeNativeBackupGuard::collides( $content, $request->target )
			|| self::has_maintenance_marker( $maintenance )
			|| ! $this->approval_store->consume_zip_update( $request ) ) {
			return $recovery->discard()
				? $this->deny( 'approval_or_state_unavailable', 'kiln_theme_approval_unavailable' )
				: $this->deny( 'snapshot_cleanup_failed', 'kiln_theme_recovery_pending' );
		}

		// A post-install filter can set the skin result to an error after core records success.
		$updated = self::native_update( $upgrader, $request, $package, $expected, $content ) && is_array( $skin->result );
		clearstatcache( true, $maintenance );
		if ( $affects_frontend && is_file( $maintenance ) && ! is_link( $maintenance ) ) {
			$upgrader->maintenance_mode( false );
		}
		wp_clean_themes_cache( false );

		if ( $updated && InstalledThemeFingerprint::calculate( $backup ) === $request->installed_identity
			&& $recovery->verified() && self::verified_state( $request->target, $expected, $active, $affects_frontend ) ) {
			if ( ! self::discard_native_backup( $upgrader, $request->target, $content, $request->installed_identity )
				|| ! $recovery->discard() ) {
				return $this->deny( 'update_verified_cleanup_failed', 'kiln_theme_recovery_pending' );
			}
			$this->audit_store->append( AuditReceipt::create( self::ABILITY, 'allowed', 'update_themes', 1, gmdate( 'c' ) ) );

			return array(
				'stylesheet'         => $request->target,
				'identity'           => $request->identity,
				'installed_identity' => $expected,
			);
		}

		// Never replay or switch an active stylesheet set outside this operation.
		if ( ! hash_equals( $active, ThemeFrontendHealth::current_stylesheet() ) ) {
			return $this->deny( 'active_stylesheet_changed', 'kiln_theme_recovery_failed' );
		}
		if ( InstalledThemeFingerprint::for_stylesheet( $request->target ) !== $request->installed_identity ) {
			if ( ThemeFrontendHealth::current_stylesheet() !== $active || ! $recovery->restore() ) {
				return $this->deny( 'snapshot_restore_failed', 'kiln_theme_recovery_failed' );
			}
			wp_clean_themes_cache( false );
		}
		if ( ! self::verified_state( $request->target, $request->installed_identity, $active, $affects_frontend ) ) {
			return $this->deny( 'restored_state_unverified', 'kiln_theme_recovery_failed' );
		}
		if ( ! self::discard_native_backup( $upgrader, $request->target, $content, $request->installed_identity )
			|| ! $recovery->discard() ) {
			return $this->deny( 'restored_cleanup_failed', 'kiln_theme_recovery_pending' );
		}

		return $this->deny( 'update_failed_original_verified', 'kiln_theme_update_restored' );
	}

	/**
	 * Checks for a maintenance marker, including a dangling link.
	 *
	 * @param string $path WordPress maintenance marker.
	 * @return bool Whether another operation may already be using the marker.
	 * @phpstan-impure
	 */
	private static function has_maintenance_marker( string $path ): bool {
		clearstatcache( true, $path );
		return file_exists( $path ) || is_link( $path );
	}

	/**
	 * Runs the WordPress updater with one in-memory, local package offer.
	 *
	 * @param \Theme_Upgrader $upgrader Native update instance.
	 * @param ThemeRequest    $request  Exact, claimed update.
	 * @param string          $package  Rescanned local archive.
	 * @param string          $expected Expected extracted tree digest.
	 * @param string          $content  WordPress content directory.
	 * @return bool Whether core completed the update.
	 */
	private static function native_update( \Theme_Upgrader $upgrader, ThemeRequest $request, string $package, string $expected, string $content ): bool {
		$offer             = static fn(): object => (object) array( 'response' => array( $request->target => array( 'package' => $package ) ) );
		$download          = static function ( mixed $reply, string $candidate, object $instance ) use ( $upgrader, $request, $package ): mixed {
			if ( $upgrader !== $instance ) {
				return $reply;
			}
			return $package === $candidate && ! is_link( $package ) && is_file( $package ) && hash_file( 'sha256', $package ) === $request->identity
				? $package : new WP_Error( 'kiln_theme_package_changed' );
		};
		$source            = static function ( string|WP_Error $path, string $working, object $instance ) use ( $upgrader, $request, $expected, $content ): string|WP_Error {
			if ( $upgrader !== $instance || $path instanceof WP_Error ) {
				return $path;
			}

			global $wp_filesystem;
			if ( ! $wp_filesystem instanceof \WP_Filesystem_Direct
				|| ! self::file_modifications_allowed()
				|| ! current_user_can( 'update_themes' ) || ! current_user_can( 'edit_theme_options' )
				|| ThemeFrontendHealth::current_stylesheet() !== $request->expected_active_stylesheet
				|| InstalledThemeFingerprint::for_stylesheet( $request->target ) !== $request->installed_identity
				|| ThemeNativeBackupGuard::collides( $content, $request->target )
				|| rtrim( $path, '/' ) !== rtrim( $working, '/' ) . '/' . $request->target
				|| InstalledThemeFingerprint::calculate( rtrim( $path, '/' ) ) !== $expected ) {
				return new WP_Error( 'kiln_theme_source_unavailable' );
			}

			return $upgrader->check_package( $path );
		};
		$skip_translations = static fn(): bool => false;

		add_filter( 'pre_site_transient_update_themes', $offer, PHP_INT_MAX, 0 );
		add_filter( 'upgrader_pre_download', $download, PHP_INT_MAX, 3 );
		add_filter( 'upgrader_source_selection', $source, PHP_INT_MAX, 3 );
		add_filter( 'async_update_translation', $skip_translations, PHP_INT_MAX, 0 );
		try {
			return true === $upgrader->upgrade( $request->target, array( 'clear_update_cache' => false ) );
		} catch ( Throwable ) {
			return false;
		} finally {
			remove_filter( 'pre_site_transient_update_themes', $offer, PHP_INT_MAX );
			remove_filter( 'upgrader_pre_download', $download, PHP_INT_MAX );
			remove_filter( 'upgrader_source_selection', $source, PHP_INT_MAX );
			remove_filter( 'async_update_translation', $skip_translations, PHP_INT_MAX );
			remove_filter( 'upgrader_pre_install', array( $upgrader, 'current_before' ) );
			remove_filter( 'upgrader_post_install', array( $upgrader, 'current_after' ) );
			remove_filter( 'upgrader_clear_destination', array( $upgrader, 'delete_old_theme' ) );
			// Core schedules async cleanup or restoration. Kiln owns that ordering under the locks.
			remove_action( 'shutdown', array( $upgrader, 'restore_temp_backup' ), 10 );
			remove_action( 'shutdown', array( $upgrader, 'delete_temp_backup' ), 100 );
		}
	}

	/**
	 * Cleans only a native backup that still matches the approved original.
	 *
	 * @param \Theme_Upgrader $upgrader Native update instance.
	 * @param string          $target   Exact theme stylesheet.
	 * @param string          $content  WordPress content directory.
	 * @param string          $original Approved original tree digest.
	 * @return bool Whether there is no remaining native backup for this attempt.
	 */
	private static function discard_native_backup( \Theme_Upgrader $upgrader, string $target, string $content, string $original ): bool {
		$backup = ThemeNativeBackupGuard::path( $content, $target );
		if ( null === $backup || is_link( $backup ) ) {
			return false;
		}
		if ( ! file_exists( $backup ) ) {
			return true;
		}
		$backup_info = array(
			'slug' => $target,
			'src'  => get_theme_root( $target ),
			'dir'  => 'themes',
		);
		return InstalledThemeFingerprint::calculate( $backup ) === $original
			&& true === $upgrader->delete_temp_backup( array( $backup_info ) )
			&& ! ThemeNativeBackupGuard::collides( $content, $target );
	}

	/**
	 * Checks file bytes and, for active code, independently checks the frontend.
	 *
	 * @param string $target           Exact theme stylesheet.
	 * @param string $identity         Expected installed tree digest.
	 * @param string $active           Expected active stylesheet.
	 * @param bool   $affects_frontend Whether the active theme uses the target.
	 * @return bool Whether the expected state is verified.
	 */
	private static function verified_state( string $target, string $identity, string $active, bool $affects_frontend ): bool {
		return InstalledThemeFingerprint::for_stylesheet( $target ) === $identity
			&& ThemeFrontendHealth::current_stylesheet() === $active
			&& ( ! $affects_frontend || ThemeFrontendHealth::healthy( $active ) )
			&& ThemeFrontendHealth::current_stylesheet() === $active;
	}

	/**
	 * Emits a fixed error and a redacted local audit decision.
	 *
	 * @param string $reason Fixed internal audit category.
	 * @param string $code   Fixed public category.
	 * @return WP_Error Redacted outcome.
	 */
	private function deny( string $reason, string $code ): WP_Error {
		$this->audit_store->append( AuditReceipt::create( self::ABILITY, 'denied', $reason, 0, gmdate( 'c' ) ) );
		$message = match ( $code ) {
			'kiln_theme_update_restored'        => __( 'The ZIP update failed. Kiln verified the original theme.', 'kiln-mcp' ),
			'kiln_theme_recovery_failed'        => __( 'Kiln could not verify theme recovery. Inspect the site and private recovery data.', 'kiln-mcp' ),
			'kiln_theme_recovery_pending'       => __( 'Theme update recovery data needs operator attention.', 'kiln-mcp' ),
			'kiln_theme_multisite_unavailable'  => __( 'ZIP updates require a single WordPress site for frontend verification.', 'kiln-mcp' ),
			'kiln_theme_filesystem_unavailable' => __( 'ZIP updates require WordPress direct file access and a writable theme root.', 'kiln-mcp' ),
			default                            => __( 'The requested ZIP theme update is unavailable.', 'kiln-mcp' ),
		};

		return new WP_Error( $code, $message );
	}

	/**
	 * Builds a closed object schema for the fixed string fields.
	 *
	 * @param string[] $fields Public field names.
	 * @return array<string, mixed> JSON Schema.
	 */
	private static function schema( array $fields ): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array_fill_keys( $fields, array( 'type' => 'string' ) ),
			'required'             => $fields,
		);
	}
}
