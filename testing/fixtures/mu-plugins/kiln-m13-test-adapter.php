<?php
/**
 * Plugin Name: Kiln M13 Test Adapter
 * Description: Disposable integration-only fixtures for theme security checks.
 */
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
	/* An unrelated native backup must survive a refused direct update. */
	$backup = WP_CONTENT_DIR . '/upgrade-temp-backup/themes/' . $slug;
	if ( file_exists( $backup ) || is_link( $backup ) || ! wp_mkdir_p( $backup )
		|| false === file_put_contents( $backup . '/unrelated-marker.txt', 'keep this backup' ) ) {
		wp_die( 'CATALOG_BACKUP_FIXTURE_FAILED' );
	}
	try {
		$blocked = $update->execute( $input );
		$receipts = get_option( 'kiln_mcp_audit_receipts', array() );
		$receipt = is_array( $receipts ) ? end( $receipts ) : false;
		if ( ! is_array( $receipt ) || 'kiln/update-theme' !== ( $receipt['ability'] ?? null )
			|| 'existing_theme_backup' !== ( $receipt['caller_capability_class'] ?? null ) ) {
			wp_die( 'CATALOG_BACKUP_GUARD_NOT_REACHED' );
		}
		$records = get_option( 'kiln_mcp_theme_approvals', array() );
		$approval_preserved = false;
		foreach ( is_array( $records ) ? $records : array() as $record ) {
			if ( is_array( $record ) && hash( 'sha256', $token ) === ( $record['token_hash'] ?? null )
				&& null === ( $record['consumed_at'] ?? null ) ) {
				$approval_preserved = true;
			}
		}
		if ( ! is_wp_error( $blocked ) || ! $approval_preserved
			|| 'keep this backup' !== file_get_contents( $backup . '/unrelated-marker.txt' )
			|| '1.0.0' !== wp_get_theme( $slug )->get( 'Version' )
			|| str_contains( wp_json_encode( $blocked ), $backup ) ) {
			wp_die( 'CATALOG_BACKUP_COLLISION_ACCEPTED' );
		}
	} finally {
		unlink( $backup . '/unrelated-marker.txt' );
		rmdir( $backup );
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

/* Validate an exact request under the artifact lock without claiming approval. */
add_action( 'admin_post_kiln_test_zip_preflight_request', static function () {
	if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_theme_options' ) ) {
		wp_die( 'Denied', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'kiln_mcp_issue_theme_approval' );
	$id = sanitize_text_field( wp_unslash( $_POST['artifact'] ?? '' ) );
	$digest = sanitize_text_field( wp_unslash( $_POST['digest'] ?? '' ) );
	$store = new \KilnMcp\Infrastructure\WordPress\ThemeArtifactStore();
	$service = new \KilnMcp\Infrastructure\WordPress\ThemeZipUpdatePreflight( $store );
	$passed = $store->with_lock( static function () use ( $id, $digest, $service ) {
		$state = $service->inspect_locked( 'kiln-upload-fixture', $id, $digest );
		if ( ! is_array( $state ) || ! hash_equals( $state['expected_identity'], $state['installed_identity'] )
			|| null !== $service->inspect( 'kiln-upload-fixture', $id, $digest ) ) {
			return false;
		}
		$input = array(
			'target' => 'kiln-upload-fixture', 'identity' => $digest,
			'artifact_id' => $id, 'installed_identity' => $state['installed_identity'],
			'expected_active_stylesheet' => $state['active'], 'approval_token' => str_repeat( 'a', 64 ),
		);
		$action = \KilnMcp\Capability\ThemeManagement\ThemeAction::UPDATE_UPLOADED_ZIP;
		$request = \KilnMcp\Capability\ThemeManagement\ThemeRequest::from_input( $action, $input );
		if ( ! $service->matches_locked( $request ) ) {
			return false;
		}
		foreach ( array( 'artifact_id' => str_repeat( 'b', 32 ), 'identity' => str_repeat( 'c', 64 ),
			'installed_identity' => str_repeat( 'd', 64 ), 'expected_active_stylesheet' => 'other-active' ) as $field => $value ) {
			$changed = $input;
			$changed[ $field ] = $value;
			if ( $service->matches_locked( \KilnMcp\Capability\ThemeManagement\ThemeRequest::from_input( $action, $changed ) ) ) {
				return false;
			}
		}
		return true;
	} );
	wp_die( true === $passed ? 'ZIP_PREFLIGHT_REQUEST_PASSED' : 'ZIP_PREFLIGHT_REQUEST_FAILED' );
} );

/* The active-theme observation must not silently change during ZIP preflight. */
add_action( 'admin_post_kiln_test_zip_preflight_active_change', static function () {
	if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_theme_options' ) ) {
		wp_die( 'Denied', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'kiln_mcp_issue_theme_approval' );
	$id = sanitize_text_field( wp_unslash( $_POST['artifact'] ?? '' ) );
	$digest = sanitize_text_field( wp_unslash( $_POST['digest'] ?? '' ) );
	$before = get_option( 'stylesheet' );
	$reads = 0;
	$filter = static function ( $value ) use ( &$reads ) {
		++$reads;
		return 1 === $reads ? $value : 'kiln-simulated-external-change';
	};
	add_filter( 'stylesheet', $filter, PHP_INT_MAX );
	try {
		$service = new \KilnMcp\Infrastructure\WordPress\ThemeZipUpdatePreflight(
			new \KilnMcp\Infrastructure\WordPress\ThemeArtifactStore()
		);
		$result = $service->inspect( 'kiln-upload-fixture', $id, $digest );
	} finally {
		remove_filter( 'stylesheet', $filter, PHP_INT_MAX );
	}
	if ( null !== $result || 2 > $reads || $before !== get_option( 'stylesheet' ) ) {
		wp_die( 'PREFLIGHT_ACTIVE_CHANGE_FAILED' );
	}
	wp_die( 'PREFLIGHT_ACTIVE_CHANGE_REJECTED' );
} );

/* Characterize WordPress's local ZIP update and temporary backup lifecycle. */
add_action( 'admin_post_kiln_test_native_zip_recovery', static function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Denied', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'kiln_mcp_issue_theme_approval' );
	require_once ABSPATH . 'wp-admin/includes/admin.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	$slug = 'kiln-m14-native-fixture';
	$root = get_theme_root();
	$target = $root . '/' . $slug;
	$backup = WP_CONTENT_DIR . '/upgrade-temp-backup/themes/' . $slug;
	$package = wp_tempnam( 'kiln-m14-native-fixture.zip' );
	if ( ! is_string( $package ) || file_exists( $target ) || file_exists( $backup ) ) {
		wp_die( 'NATIVE_ZIP_FIXTURE_FAILED' );
	}
	$old_style = "/* Theme Name: Kiln Native Fixture\nVersion: 1.0 */\n";
	$new_style = "/* Theme Name: Kiln Native Fixture\nVersion: 2.0 */\n";
	$index = "<?php // Disposable test fixture.\n";
	$active = wp_get_theme()->get_stylesheet();
	$upgrader = null;
	$offer = static function () use ( $slug, $package ) {
		return (object) array( 'response' => array( $slug => array( 'package' => $package ) ) );
	};
	$status = 'NATIVE_ZIP_FIXTURE_FAILED';
	try {
		if ( ! wp_mkdir_p( $target )
			|| false === file_put_contents( $target . '/style.css', $old_style )
			|| false === file_put_contents( $target . '/index.php', $index ) ) {
			throw new RuntimeException();
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $package, ZipArchive::CREATE | ZipArchive::OVERWRITE )
			|| ! $zip->addFromString( $slug . '/style.css', $new_style )
			|| ! $zip->addFromString( $slug . '/index.php', $index )
			|| ! $zip->close() ) {
			throw new RuntimeException();
		}
		// A native update can replace an unrelated same-target temporary backup.
		// This sentinel is synthetic; M14 must refuse such a collision instead.
		if ( ! wp_mkdir_p( $backup )
			|| false === file_put_contents( $backup . '/unrelated-marker.txt', 'preserve me' ) ) {
			throw new RuntimeException();
		}
		wp_clean_themes_cache();
		$upgrader = new Theme_Upgrader( new Automatic_Upgrader_Skin() );
		add_filter( 'pre_site_transient_update_themes', $offer, PHP_INT_MAX, 0 );
		$updated = $upgrader->upgrade( $slug );
		remove_filter( 'pre_site_transient_update_themes', $offer, PHP_INT_MAX );
		if ( true !== $updated || ! is_file( $backup . '/style.css' )
			|| file_exists( $backup . '/unrelated-marker.txt' )
			|| $old_style !== file_get_contents( $backup . '/style.css' )
			|| $new_style !== file_get_contents( $target . '/style.css' ) ) {
			$status = 'NATIVE_ZIP_UPDATE_FAILED';
		} else {
			remove_action( 'shutdown', array( $upgrader, 'delete_temp_backup' ), 100 );
			$restored = $upgrader->restore_temp_backup(
				array( array( 'slug' => $slug, 'src' => $root, 'dir' => 'themes' ) )
			);
			wp_clean_themes_cache();
			$status = true === $restored && ! file_exists( $backup )
				&& $old_style === file_get_contents( $target . '/style.css' )
				&& $index === file_get_contents( $target . '/index.php' )
				&& $active === wp_get_theme()->get_stylesheet()
				? 'NATIVE_ZIP_RECOVERY_PASSED' : 'NATIVE_ZIP_RESTORE_FAILED';

			// Core may return true when the requested backup is missing. Prove
			// that this return value alone does not restore the original bytes.
			if ( 'NATIVE_ZIP_RECOVERY_PASSED' === $status ) {
				if ( false === file_put_contents( $target . '/style.css', $new_style ) ) {
					throw new RuntimeException();
				}
				$missing_restore = $upgrader->restore_temp_backup(
					array( array( 'slug' => $slug, 'src' => $root, 'dir' => 'themes' ) )
				);
				if ( true !== $missing_restore || file_exists( $backup )
					|| $new_style !== file_get_contents( $target . '/style.css' ) ) {
					$status = 'NATIVE_ZIP_MISSING_BACKUP_CHARACTERIZATION_FAILED';
				}
			}
		}
	} catch ( Throwable $error ) {
		error_log( 'Disposable native ZIP fixture exception: ' . $error->getMessage() );
		$status = 'NATIVE_ZIP_EXCEPTION';
	} finally {
		remove_filter( 'pre_site_transient_update_themes', $offer, PHP_INT_MAX );
		if ( $upgrader instanceof Theme_Upgrader ) {
			remove_action( 'shutdown', array( $upgrader, 'delete_temp_backup' ), 100 );
			remove_action( 'shutdown', array( $upgrader, 'restore_temp_backup' ), 10 );
		}
		global $wp_filesystem;
		if ( WP_Filesystem() && $wp_filesystem ) {
			$wp_filesystem->delete( $target, true );
			$wp_filesystem->delete( $backup, true );
		}
		wp_delete_file( $package );
		wp_clean_themes_cache();
	}
	wp_die( $status );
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

/* Only the disposable test stack can enable this failure injection. */
add_filter( 'upgrader_pre_install', static function ( $response ) {
	if ( get_option( 'kiln_m13_fixture_throw_upgrader', false ) ) {
		throw new RuntimeException( 'sensitive-upgrader-fixture' );
	}
	return $response;
} );

