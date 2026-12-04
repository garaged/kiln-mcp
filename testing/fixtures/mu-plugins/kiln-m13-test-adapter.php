<?php
/**
 * Plugin Name: Kiln M13 Test Adapter
 * Description: Disposable integration-only bridge for exercising one theme ability.
 */
add_action( 'admin_post_kiln_test_install', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Denied', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'kiln_mcp_issue_theme_approval' );
	$input = array(
		'target' => 'kiln-upload-fixture',
		'identity' => sanitize_text_field( wp_unslash( $_POST['identity'] ?? '' ) ),
		'expected_active_stylesheet' => wp_get_theme()->get_stylesheet(),
		'approval_token' => sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) ),
		'artifact_id' => sanitize_text_field( wp_unslash( $_POST['artifact'] ?? '' ) ),
	);
	$ability = wp_get_ability( 'kiln/install-uploaded-theme' );
	$result = $ability ? $ability->execute( $input ) : new WP_Error( 'missing', 'Missing ability' );
	if ( is_wp_error( $result ) ) {
		wp_die( 'INSTALL_REFUSED' );
	}

	$store = new \KilnMcp\Infrastructure\WordPress\ThemeApprovalStore();
	if ( $store->consume(
		\KilnMcp\Capability\ThemeManagement\ThemeAction::INSTALL_UPLOADED_ZIP,
		$input['target'],
		$input['identity'],
		$input['expected_active_stylesheet'],
		$input['approval_token']
	) ) {
		wp_die( 'APPROVAL_REPLAY_ACCEPTED' );
	}

	wp_die( 'INSTALL_SUCCEEDED' );
} );

/* Exercise expiration only in the disposable WordPress stack. */
add_action( 'admin_post_kiln_test_expire_artifact', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Denied', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'kiln_mcp_issue_theme_approval' );
	$id = sanitize_text_field( wp_unslash( $_POST['artifact'] ?? '' ) );
	if ( ! preg_match( '/\\A[a-f0-9]{32}\\z/D', $id ) ) {
		wp_die( 'INVALID_ARTIFACT' );
	}
	$path = KILN_MCP_PRIVATE_ARTIFACT_DIR . '/' . $id . '.zip';
	if ( isset( $_POST['check_removed'] ) ) {
		wp_die( is_file( $path ) ? 'ARTIFACT_STILL_PRESENT' : 'ARTIFACT_REMOVED' );
	}
	$records = get_option( 'kiln_mcp_theme_artifacts', array() );
	if ( ! is_array( $records ) || ! is_file( $path ) ) {
		wp_die( 'ARTIFACT_NOT_FOUND' );
	}
	foreach ( $records as &$record ) {
		if ( is_array( $record ) && isset( $record['id'] ) && $record['id'] === $id ) {
			$record['created_at'] = time() - 7200;
			unset( $record );
			wp_die( update_option( 'kiln_mcp_theme_artifacts', $records, false ) ? 'ARTIFACT_EXPIRED' : 'EXPIRY_FAILED' );
		}
	}
	wp_die( 'ARTIFACT_NOT_FOUND' );
} );

/* Private package checks are exercised only in the disposable stack. */
add_action( 'admin_post_kiln_test_artifact_privacy', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Denied', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'kiln_mcp_issue_theme_approval' );
	$id = sanitize_text_field( wp_unslash( $_POST['artifact'] ?? '' ) );
	$digest = sanitize_text_field( wp_unslash( $_POST['identity'] ?? '' ) );
	$store = new \KilnMcp\Infrastructure\WordPress\ThemeArtifactStore();
	$path = $store->path_for( $id, $digest );
	if ( null === $path || 0600 !== ( fileperms( $path ) & 0777 ) ) {
		wp_die( 'ARTIFACT_PRIVACY_FAILED' );
	}
	if ( ! chmod( $path, 0644 ) ) {
		wp_die( 'ARTIFACT_FIXTURE_FAILED' );
	}
	$mode_refused = null === $store->path_for( $id, $digest );
	if ( ! chmod( $path, 0600 ) || ! rename( $path, $path . '.fixture' ) ) {
		wp_die( 'ARTIFACT_FIXTURE_FAILED' );
	}
	$link_refused = false;
	try {
		if ( symlink( $path . '.fixture', $path ) ) {
			$link_refused = null === $store->path_for( $id, $digest );
		}
	} finally {
		if ( is_link( $path ) ) {
			unlink( $path );
		}
		if ( ! rename( $path . '.fixture', $path ) ) {
			wp_die( 'ARTIFACT_FIXTURE_FAILED' );
		}
	}
	$directory = dirname( $path );
	if ( ! chmod( $directory, 0755 ) ) {
		wp_die( 'ARTIFACT_FIXTURE_FAILED' );
	}
	clearstatcache( true, $directory );
	try {
		$directory_refused = null === $store->path_for( $id, $digest );
	} finally {
		if ( ! chmod( $directory, 0700 ) ) {
			wp_die( 'ARTIFACT_FIXTURE_FAILED' );
		}
		clearstatcache( true, $directory );
	}
	wp_die( $mode_refused && $link_refused && $directory_refused && null !== $store->path_for( $id, $digest ) ? 'ARTIFACT_PRIVACY_PASSED' : 'ARTIFACT_PRIVACY_FAILED' );
} );

/* Deterministic contention and exceptional-release checks in disposable WordPress. */
add_action( 'admin_post_kiln_test_artifact_lock', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Denied', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'kiln_mcp_issue_theme_approval' );
	$store = new \KilnMcp\Infrastructure\WordPress\ThemeArtifactStore();
	$entered = false;
	$outer = $store->with_lock( function () use ( $store, &$entered ) {
		return null === $store->with_lock( function () use ( &$entered ) {
			$entered = true;
			return true;
		} );
	} );
	if ( true !== $outer || $entered ) {
		wp_die( 'ARTIFACT_LOCK_FAILED' );
	}
	try {
		$store->with_lock( function () {
			throw new RuntimeException( 'Disposable lock fixture' );
		} );
	} catch ( RuntimeException $exception ) {
		if ( 'Disposable lock fixture' !== $exception->getMessage() ) {
			wp_die( 'ARTIFACT_LOCK_FAILED' );
		}
	}
	wp_die( true === $store->with_lock( static fn() => true ) ? 'ARTIFACT_LOCK_PASSED' : 'ARTIFACT_LOCK_FAILED' );
} );

/* Simulate a broken frontend only for the selected disposable fixture theme. */
add_action( 'template_redirect', static function () {
	if ( get_option( 'kiln_m13_fixture_fail_theme', '' ) === get_stylesheet() ) {
		status_header( 503 );
		exit;
	}
} );
