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
		if ( 'no_footer' === get_option( 'kiln_m13_fixture_fail_mode', '' ) ) {
			echo 'Incomplete frontend fixture';
			exit;
		}
		if ( 'oversized' === get_option( 'kiln_m13_fixture_fail_mode', '' ) ) {
			echo str_repeat( 'x', 2097152 );
			return;
		}
		if ( 'footer_fatal' === get_option( 'kiln_m13_fixture_fail_mode', '' ) ) {
			return;
		}
		if ( 'fatal' === get_option( 'kiln_m13_fixture_fail_mode', '' ) ) {
			echo str_repeat( 'fixture output ', 1024 );
			flush();
			kiln_m13_missing_fixture_function();
		}
		status_header( 503 );
		exit;
	}
} );

/* Exercise a fatal after the footer hook itself has already started. */
add_action( 'wp_footer', static function () {
	if ( 'footer_fatal' === get_option( 'kiln_m13_fixture_fail_mode', '' )
		&& get_option( 'kiln_m13_fixture_fail_theme', '' ) === get_stylesheet() ) {
		flush();
		kiln_m13_missing_footer_fixture_function();
	}
}, PHP_INT_MAX );

/* Real native install and update with deterministic local package transport. */
add_action( 'admin_post_kiln_test_catalog', static function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Denied', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'kiln_mcp_issue_theme_approval' );

	$slug = 'kiln-catalog-fixture';
	$version = '1.0.0';
	$active = wp_get_theme()->get_stylesheet();
	$store = new \KilnMcp\Infrastructure\WordPress\ThemeApprovalStore();
	$install = wp_get_ability( 'kiln/install-wordpress-org-theme' );
	$update = wp_get_ability( 'kiln/update-theme' );
	if ( ! $install || ! $update || wp_get_theme( $slug )->exists() ) {
		wp_die( 'CATALOG_FIXTURE_FAILED' );
	}

	/* The official URL is still checked by production code; only fixture transport is intercepted. */
	$package_url = static fn( $v ) => 'https://downloads.wordpress.org/theme/' . $slug . '.' . $v . '.zip';
	add_filter( 'themes_api', static function ( $result, $action, $args ) use ( $slug, &$version, $package_url ) {
		return 'theme_information' === $action && $slug === ( $args->slug ?? '' )
			? (object) array( 'slug' => $slug, 'version' => $version, 'download_link' => $package_url( $version ) )
			: $result;
	}, 10, 3 );
	add_filter( 'upgrader_pre_download', static function ( $reply, $package ) use ( $slug, &$version, $package_url ) {
		if ( $package !== $package_url( $version ) ) {
			return $reply;
		}
		$path = tempnam( sys_get_temp_dir(), 'kiln-catalog-' );
		$zip = new ZipArchive();
		if ( false === $path || true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'fixture', 'Fixture package unavailable' );
		}
		$zip->addFromString( $slug . '/style.css', "/*\nTheme Name: Kiln Catalog Fixture\nVersion: " . $version . "\n*/\n" );
		$zip->addFromString( $slug . '/index.php', '<?php // disposable fixture' );
		$zip->close();
		return $path;
	}, 10, 2 );

	$identity = hash( 'sha256', $version );
	$token = $store->issue( \KilnMcp\Capability\ThemeManagement\ThemeAction::INSTALL_WORDPRESS_ORG, $slug, $identity, $active );
	$input = array( 'target' => $slug, 'identity' => $identity, 'expected_active_stylesheet' => $active, 'approval_token' => $token );
	$wrong = $input;
	$wrong['identity'] = str_repeat( '0', 64 );
	if ( ! is_wp_error( $install->execute( $wrong ) ) || wp_get_theme( $slug )->exists() ) {
		wp_die( 'CATALOG_WRONG_IDENTITY_ACCEPTED' );
	}
	$result = $install->execute( $input );
	if ( is_wp_error( $result ) || $version !== wp_get_theme( $slug )->get( 'Version' ) || ! is_wp_error( $install->execute( $input ) ) ) {
		wp_die( 'CATALOG_INSTALL_FAILED' );
	}

	$input['approval_token'] = $store->issue( \KilnMcp\Capability\ThemeManagement\ThemeAction::INSTALL_WORDPRESS_ORG, $slug, $identity, $active );
	if ( ! is_wp_error( $install->execute( $input ) ) || '1.0.0' !== wp_get_theme( $slug )->get( 'Version' ) ) {
		wp_die( 'CATALOG_EXISTING_INSTALL_ACCEPTED' );
	}

	$version = '2.0.0';
	$offer_update = true;
	add_filter( 'pre_site_transient_update_themes', static function () use ( $slug, &$version, &$offer_update, $package_url ) {
		$checked = array();
		foreach ( wp_get_themes() as $name => $theme ) {
			$checked[ $name ] = $theme->get( 'Version' );
		}
		return (object) array(
			'last_checked' => time(),
			'checked' => $checked,
			'response' => $offer_update ? array( $slug => array( 'theme' => $slug, 'new_version' => $version, 'package' => $package_url( $version ), 'url' => 'https://wordpress.org/themes/' . $slug . '/' ) ) : array(),
			'no_update' => array(),
			'translations' => array(),
		);
	} );
	$identity = hash( 'sha256', $version );
	$token = $store->issue( 'update', $slug, $identity, $active );
	$input = array( 'target' => $slug, 'identity' => $identity, 'expected_active_stylesheet' => $active, 'approval_token' => $token );
	$wrong = $input;
	$wrong['identity'] = str_repeat( '0', 64 );
	if ( ! is_wp_error( $update->execute( $wrong ) ) || '1.0.0' !== wp_get_theme( $slug )->get( 'Version' ) ) {
		wp_die( 'CATALOG_WRONG_UPDATE_ACCEPTED' );
	}
	/* The native upgrader package changes after Kiln has validated the transient. */
	$change_package = static function ( $options ) use ( $package_url ) {
		$options['package'] = $package_url( '9.9.9' );
		return $options;
	};
	add_filter( 'upgrader_package_options', $change_package );
	try {
		$result = $update->execute( $input );
	} finally {
		remove_filter( 'upgrader_package_options', $change_package );
	}
	if ( ! is_wp_error( $result ) || '1.0.0' !== wp_get_theme( $slug )->get( 'Version' )
		|| ! is_wp_error( $update->execute( $input ) ) ) {
		wp_die( 'CATALOG_CHANGED_PACKAGE_ACCEPTED' );
	}
	$input['approval_token'] = $store->issue( 'update', $slug, $identity, $active );
	$result = $update->execute( $input );
	$offer_update = false;
	if ( is_wp_error( $result ) || $version !== wp_get_theme( $slug )->get( 'Version' ) || ! is_wp_error( $update->execute( $input ) )
		|| $active !== wp_get_theme()->get_stylesheet() ) {
		wp_die( 'CATALOG_UPDATE_FAILED' );
	}
	wp_die( 'CATALOG_EFFECTS_PASSED' );
} );

/* Storage recovery and capacity checks never run outside the disposable stack. */
add_action( 'admin_post_kiln_test_artifact_recovery', static function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Denied', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'kiln_mcp_issue_theme_approval' );
	$phase = sanitize_text_field( wp_unslash( $_POST['phase'] ?? '' ) );
	$id = sanitize_text_field( wp_unslash( $_POST['artifact'] ?? '' ) );
	if ( ! preg_match( '/\\A[a-f0-9]{32}\\z/D', $id ) ) {
		wp_die( 'RECOVERY_FIXTURE_FAILED' );
	}
	$path = KILN_MCP_PRIVATE_ARTIFACT_DIR . '/' . $id . '.zip';
	$orphan = KILN_MCP_PRIVATE_ARTIFACT_DIR . '/' . str_repeat( 'a', 32 ) . '.zip';
	$unrelated = KILN_MCP_PRIVATE_ARTIFACT_DIR . '/unrelated.fixture';
	if ( 'block' === $phase ) {
		if ( ! is_file( $path ) || ! rename( $path, $path . '.fixture' ) || ! mkdir( $path, 0700 ) ) {
			wp_die( 'RECOVERY_FIXTURE_FAILED' );
		}
		wp_die( 'CLEANUP_BLOCKED' );
	}
	if ( 'restore' === $phase ) {
		if ( ! rmdir( $path ) || ! rename( $path . '.fixture', $path ) || file_exists( $orphan ) || file_exists( $unrelated )
			|| false === file_put_contents( $orphan, 'interrupted disposable write' )
			|| false === file_put_contents( $unrelated, 'unrelated disposable file' ) ) {
			wp_die( 'RECOVERY_FIXTURE_FAILED' );
		}
		wp_die( 'CLEANUP_RESTORED' );
	}
	if ( 'check' === $phase ) {
		wp_die( ! file_exists( $orphan ) && is_file( $unrelated ) && ! file_exists( $path ) ? 'ORPHAN_REMOVED' : 'RECOVERY_FIXTURE_FAILED' );
	}
	if ( 'capacity' === $phase ) {
		$records = get_option( 'kiln_mcp_theme_artifacts', array() );
		$files = glob( KILN_MCP_PRIVATE_ARTIFACT_DIR . '/*.zip' );
		$ids = is_array( $records ) ? array_column( $records, 'id' ) : array();
		wp_die( count( $ids ) === 10 && is_array( $files ) && count( $files ) === 10
			&& ! in_array( $id, $ids, true ) && ! file_exists( $path ) ? 'CAPACITY_PASSED' : 'CAPACITY_FAILED' );
	}
	wp_die( 'RECOVERY_FIXTURE_FAILED' );
} );
