<?php
/**
 * Plugin Name: Kiln M14 Test Adapter
 * Description: Local integration fixtures for disposable custom theme ZIP updates.
 */

use KilnMcp\Capability\PostDiscovery\AuditReceipt;
use KilnMcp\Capability\ThemeManagement\ThemeApproval;
use KilnMcp\Infrastructure\WordPress\InstalledThemeFingerprint;
use KilnMcp\Infrastructure\WordPress\ThemeApprovalStore;
use KilnMcp\Infrastructure\WordPress\ThemeArtifactStore;
use KilnMcp\Infrastructure\WordPress\ThemeEffectLock;
use KilnMcp\Infrastructure\WordPress\ThemeZipUpdatePreflight;

add_action( 'admin_post_kiln_test_zip_update', static function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Denied', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'kiln_mcp_issue_theme_approval' );
	$mode = sanitize_key( wp_unslash( $_POST['mode'] ?? '' ) );
	$id = sanitize_text_field( wp_unslash( $_POST['artifact'] ?? '' ) );
	$digest = sanitize_text_field( wp_unslash( $_POST['digest'] ?? '' ) );
	$target = 'kiln-upload-fixture';
	$previous = get_stylesheet();
	$path = get_theme_root( $target ) . '/' . $target;
	$child = dirname( $path ) . '/kiln-m14-child';
	$backup = WP_CONTENT_DIR . '/upgrade-temp-backup/themes/' . $target;
	$slot = KILN_MCP_PRIVATE_ARTIFACT_DIR . '/theme-update-recovery';
	$artifacts = new ThemeArtifactStore();
	$preflight = new ThemeZipUpdatePreflight( $artifacts );
	$approvals = new ThemeApprovalStore();
	$ability = wp_get_ability( AuditReceipt::UPDATE_UPLOADED_THEME_ABILITY_NAME );
	$checks = 0;
	$status = 'M14_UPDATE_FIXTURE_FAILED';
	$parent_mode = 'active-parent' === $mode;
	$active_mode = $parent_mode || in_array( $mode, array( 'active', 'broken-frontend', 'recovery-unverified', 'external-active-change' ), true );
	$probe = static function ( $pre, $args, $url ) use ( &$checks, $mode ) {
		if ( ! str_starts_with( $url, home_url( '/' ) . '?kiln_theme_probe=' ) ) {
			return $pre;
		}
		++$checks;
		if ( 'recovery-unverified' === $mode ) {
			return new WP_Error( 'fixture_frontend_unavailable' );
		}
		if ( 'external-active-change' === $mode ) {
			switch_theme( 'kiln-mcp-theme-third' );
			return new WP_Error( 'fixture_frontend_unavailable' );
		}
		$parts = wp_parse_url( $url );
		$args['headers']['Host'] = $parts['host'] . ':' . $parts['port'];
		return wp_remote_get( 'http://wordpress/?' . $parts['query'], $args );
	};

	try {
		if ( ! $ability ) {
			throw new RuntimeException( 'ability-missing' );
		}
		if ( $parent_mode ) {
			if ( ! wp_mkdir_p( $child ) || false === file_put_contents( $child . '/style.css',
				"/*\nTheme Name: Kiln M14 Child\nTemplate: kiln-upload-fixture\n*/\n" ) ) {
				throw new RuntimeException( 'child-creation' );
			}
			wp_clean_themes_cache( false );
			switch_theme( 'kiln-m14-child' );
		} elseif ( $active_mode ) {
			switch_theme( $target );
		}
		$observed = $preflight->inspect( $target, $id, $digest );
		$original_style = file_get_contents( $path . '/style.css' );
		$original_nested = file_get_contents( $path . '/assets/theme.css' );
		if ( null === $observed || false === $original_style || false === $original_nested
			|| $observed['installed_identity'] === $observed['expected_identity'] ) {
			throw new RuntimeException( 'fixture-preflight' );
		}
		$token = $approvals->issue_zip_update( $target, $id, $digest, $observed['installed_identity'], $observed['active'] );
		$input = array(
			'target' => $target,
			'artifact_id' => $id,
			'identity' => $digest,
			'installed_identity' => $observed['installed_identity'],
			'expected_active_stylesheet' => $observed['active'],
			'approval_token' => $token,
		);
		$approval_available = static function () use ( $target, $observed, $token ) {
			wp_cache_delete( 'kiln_mcp_theme_approvals', 'options' );
			foreach ( get_option( 'kiln_mcp_theme_approvals', array() ) as $record ) {
				if ( ThemeApproval::matches( $record, 'update_uploaded_zip', $target, $observed['binding'], $observed['active'], $token, time() ) ) {
					return true;
				}
			}
			return false;
		};
		$expect_error = static function ( $result, $code ) use ( $token ) {
			if ( ! is_wp_error( $result ) || $code !== $result->get_error_code()
				|| str_contains( wp_json_encode( $result ), $token )
				|| str_contains( wp_json_encode( $result ), 'sensitive-m14-fixture' )
				|| str_contains( wp_json_encode( $result ), '/var/www/html' )
				|| str_contains( wp_json_encode( $result ), KILN_MCP_PRIVATE_ARTIFACT_DIR ) ) {
				throw new RuntimeException( 'unexpected-result-' . ( is_wp_error( $result ) ? $result->get_error_code() : 'success' ) );
			}
		};
		$expect_original = static function () use ( $path, $target, $observed, $original_style, $original_nested ) {
			if ( InstalledThemeFingerprint::for_stylesheet( $target ) !== $observed['installed_identity']
				|| file_get_contents( $path . '/style.css' ) !== $original_style
				|| file_get_contents( $path . '/assets/theme.css' ) !== $original_nested ) {
				throw new RuntimeException( 'original-bytes-changed' );
			}
		};
		add_filter( 'pre_http_request', $probe, 10, 3 );

		if ( 'refusals' === $mode ) {
			foreach ( array(
				'target' => $previous,
				'artifact_id' => str_repeat( '0', 32 ),
				'identity' => str_repeat( '0', 64 ),
				'installed_identity' => str_repeat( '0', 64 ),
				'expected_active_stylesheet' => 'kiln-unexpected-active',
			) as $field => $value ) {
				$expect_error( $ability->execute( array_replace( $input, array( $field => $value ) ) ), 'kiln_theme_not_admitted' );
			}
			// A same-version edit after approval must leave the edited bytes and token intact.
			$nested_path = $path . '/assets/theme.css';
			$edited_nested = $original_nested . "\n/* changed after approval */";
			try {
				if ( strlen( $edited_nested ) !== file_put_contents( $nested_path, $edited_nested ) ) {
					throw new RuntimeException( 'same-version-edit-fixture' );
				}
				$expect_error( $ability->execute( $input ), 'kiln_theme_not_admitted' );
				if ( $edited_nested !== file_get_contents( $nested_path )
					|| $original_style !== file_get_contents( $path . '/style.css' )
					|| ! $approval_available() ) {
					throw new RuntimeException( 'same-version-edit-or-approval-lost' );
				}
			} finally {
				if ( strlen( $original_nested ) !== file_put_contents( $nested_path, $original_nested ) ) {
					throw new RuntimeException( 'same-version-edit-fixture-cleanup' );
				}
			}
			$expect_error( ThemeEffectLock::run( static fn() => $ability->execute( $input ) ), 'kiln_theme_effect_failed' );
			$expect_error( $artifacts->with_lock( static fn() => $ability->execute( $input ) ), 'kiln_theme_effect_failed' );

			if ( ! wp_mkdir_p( $backup ) || false === file_put_contents( $backup . '/sentinel.txt', 'keep this backup' ) ) {
				throw new RuntimeException( 'collision-fixture' );
			}
			$expect_error( $ability->execute( $input ), 'kiln_theme_effect_failed' );
			if ( 'keep this backup' !== file_get_contents( $backup . '/sentinel.txt' ) ) {
				throw new RuntimeException( 'collision-overwritten' );
			}

			$operator = get_current_user_id();
			wp_set_current_user( get_user_by( 'login', 'kiln-editor' )->ID );
			try {
				$expect_error( $ability->execute( $input ), 'ability_invalid_permissions' );
			} finally {
				wp_set_current_user( $operator );
			}
			$transport = static fn() => 'ssh2';
			add_filter( 'filesystem_method', $transport, PHP_INT_MAX );
			wp_delete_file( $backup . '/sentinel.txt' );
			rmdir( $backup );
			try {
				$expect_error( $ability->execute( $input ), 'kiln_theme_filesystem_unavailable' );
			} finally {
				remove_filter( 'filesystem_method', $transport, PHP_INT_MAX );
			}
			$policy = static fn() => false;
			add_filter( 'file_mod_allowed', $policy, PHP_INT_MAX );
			try {
				$expect_error( $ability->execute( $input ), 'ability_invalid_permissions' );
			} finally {
				remove_filter( 'file_mod_allowed', $policy, PHP_INT_MAX );
			}

			// A retained artifact whose bytes change must be refused before any native work.
			$package = $artifacts->path_for( $id, $digest );
			$bytes = file_get_contents( $package );
			file_put_contents( $package, $bytes . 'changed' );
			try {
				$expect_error( $ability->execute( $input ), 'kiln_theme_not_admitted' );
			} finally {
				file_put_contents( $package, $bytes );
			}
			$expect_original();
			if ( ! $approval_available() || 0 !== $checks || file_exists( $slot ) ) {
				throw new RuntimeException( 'precondition-consumed-approval' );
			}
		} elseif ( 'interrupted' === $mode ) {
			$expect_error( $ability->execute( $input ), 'kiln_theme_recovery_pending' );
			$expect_original();
			if ( ! $approval_available() || ! is_file( $slot . '/update.json' ) || 0 !== $checks ) {
				throw new RuntimeException( 'interrupted-recovery-evidence-lost' );
			}
		} else {
			$fault = static function ( $result ) use ( $mode, $path ) {
				if ( 'native-failure' === $mode && ! is_wp_error( $result ) ) {
					return new WP_Error( 'fixture_native_failure', 'sensitive-m14-fixture' );
				}
				if ( 'byte-mismatch' === $mode && ! is_wp_error( $result ) ) {
					file_put_contents( $path . '/assets/theme.css', 'unexpected bytes' );
				}
				if ( 'restore-refused' === $mode && ! is_wp_error( $result )
					&& ! chmod( $path . '/assets/theme.css', 0000 ) ) {
					throw new RuntimeException( 'restore-refusal-fixture' );
				}
				return $result;
			};
			add_filter( 'upgrader_install_package_result', $fault, PHP_INT_MAX );
			try {
				$result = $ability->execute( $input );
			} finally {
				remove_filter( 'upgrader_install_package_result', $fault, PHP_INT_MAX );
			}
			if ( $approval_available() ) {
				throw new RuntimeException( 'approval-not-consumed' );
			}

			if ( in_array( $mode, array( 'active', 'active-parent' ), true ) ) {
				if ( ! is_array( $result ) || $observed['expected_identity'] !== ( $result['installed_identity'] ?? null )
					|| $observed['expected_identity'] !== InstalledThemeFingerprint::for_stylesheet( $target )
					|| $original_nested === file_get_contents( $path . '/assets/theme.css' ) || 1 !== $checks
					|| file_exists( $backup ) || file_exists( $slot ) || $observed['active'] !== get_stylesheet() ) {
					throw new RuntimeException( 'verified-update-failed-' . ( is_wp_error( $result ) ? $result->get_error_code() : 'result' ) );
				}
			} elseif ( in_array( $mode, array( 'recovery-unverified', 'external-active-change', 'restore-refused' ), true ) ) {
				$expect_error( $result, 'kiln_theme_recovery_failed' );
				if ( ! is_file( $slot . '/update.json' )
					|| $observed['installed_identity'] !== InstalledThemeFingerprint::calculate( $slot . '/original' )
					|| $original_nested !== file_get_contents( $slot . '/original/assets/theme.css' )
					|| 0700 !== ( fileperms( $slot ) & 0777 )
					|| ! is_file( $backup . '/assets/theme.css' ) ) {
					throw new RuntimeException( 'private-recovery-not-preserved' );
				}
				$expect_error( $ability->execute( $input ), 'kiln_theme_recovery_pending' );
				if ( 'restore-refused' === $mode ) {
					clearstatcache( true, $path . '/assets/theme.css' );
					if ( is_readable( $path . '/assets/theme.css' ) || 0 !== $checks ) {
						throw new RuntimeException( 'unsafe-tree-overwritten' );
					}
				} elseif ( 'external-active-change' === $mode ) {
					if ( 'kiln-mcp-theme-third' !== get_stylesheet() || $observed['expected_identity'] !== InstalledThemeFingerprint::for_stylesheet( $target ) ) {
						throw new RuntimeException( 'outside-active-state-overwritten' );
					}
				} else {
					$expect_original();
					if ( 2 !== $checks ) {
						throw new RuntimeException( 'recovery-probe-missing' );
					}
				}
			} else {
				$expect_error( $result, 'kiln_theme_update_restored' );
				$expect_original();
				if ( file_exists( $slot ) || file_exists( $backup ) || $observed['active'] !== get_stylesheet()
					|| ( 'broken-frontend' === $mode && 2 !== $checks ) ) {
					throw new RuntimeException( 'recovery-cleanup-or-probe-failed' );
				}
				$expect_error( $ability->execute( $input ), 'kiln_theme_approval_unavailable' );
			}
		}
		$status = 'M14_UPDATE_FIXTURE_PASSED';
	} catch ( Throwable $error ) {
		$status = 'M14_UPDATE_FIXTURE_FAILED-' . $error->getMessage();
	} finally {
		remove_filter( 'pre_http_request', $probe, 10 );
		if ( 'restore-refused' === $mode && is_file( $path . '/assets/theme.css' ) ) {
			chmod( $path . '/assets/theme.css', 0644 );
		}
		if ( $active_mode ) {
			switch_theme( $previous );
		}
		// Leave recovery data across the response for the separate interruption test.
		if ( $parent_mode && is_file( $child . '/style.css' ) ) {
			wp_delete_file( $child . '/style.css' );
			rmdir( $child );
			wp_clean_themes_cache( false );
		}
	}
	wp_die( esc_html( $status ) );
} );

// Model an operator resolving the disposable interrupted or unverified transaction.
add_action( 'admin_post_kiln_test_zip_recovery_cleanup', static function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Denied', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'kiln_mcp_issue_theme_approval' );
	require_once ABSPATH . 'wp-admin/includes/file.php';
	global $wp_filesystem;
	$slot = KILN_MCP_PRIVATE_ARTIFACT_DIR . '/theme-update-recovery';
	$backup = WP_CONTENT_DIR . '/upgrade-temp-backup/themes/kiln-upload-fixture';
	$original = InstalledThemeFingerprint::calculate( $slot . '/original' );
	wp_die( null !== $original && WP_Filesystem() && $wp_filesystem->delete( $slot, true )
		&& $wp_filesystem->delete( $backup, true ) ? 'M14_RECOVERY_EVIDENCE_CLEARED' : 'M14_RECOVERY_CLEANUP_FAILED' );
} );
