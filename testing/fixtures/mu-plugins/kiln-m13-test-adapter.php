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
