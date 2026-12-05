<?php
/**
 * Plugin Name: Kiln hardened TLS probe fixture
 * Description: Disposable integration-only frontend probe; never shipped.
 */

add_action( 'admin_menu', static function () {
	add_management_page(
		'Kiln TLS fixture',
		'Kiln TLS fixture',
		'manage_options',
		'kiln-hardened-tls-fixture',
		static function () {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'kiln_hardened_tls_probe', 'kiln_tls_nonce' );
			echo '<input type="hidden" name="action" value="kiln_hardened_tls_probe" />';
			echo '</form>';
		}
	);
} );

add_action( 'admin_post_kiln_hardened_tls_probe', static function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Denied', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'kiln_hardened_tls_probe', 'kiln_tls_nonce' );
	if ( ! is_ssl() || ! class_exists( '\KilnMcp\Infrastructure\WordPress\ThemeFrontendHealth' ) ) {
		wp_die( 'TLS_FIXTURE_FAILED' );
	}
	// The test CA is trusted, but the nginx service hostname is not in its SAN.
	$bad = wp_remote_get(
		'https://nginx:18443/',
		array( 'timeout' => 5, 'redirection' => 0, 'sslverify' => true )
	);
	if ( ! is_wp_error( $bad ) ) {
		wp_die( 'TLS_HOSTNAME_REFUSAL_FAILED' );
	}
	$health = \KilnMcp\Infrastructure\WordPress\ThemeFrontendHealth::healthy( wp_get_theme()->get_stylesheet() );
	wp_die( $health ? 'TLS_FRONTEND_PROBE_PASSED' : 'TLS_FRONTEND_PROBE_FAILED', '', array( 'response' => $health ? 200 : 500 ) );
} );
