<?php
/**
 * Bounded same-site frontend health probe for approved theme changes.
 *
 * @package KilnMcp
 */

declare(strict_types=1);

namespace KilnMcp\Infrastructure\WordPress;

/**
 * Verifies that an independent frontend request boots the expected theme.
 */
final class ThemeFrontendHealth {
	private const QUERY  = 'kiln_theme_probe';
	private const HEADER = 'X-Kiln-Theme-Health';

	/**
	 * Signed completion value for an authenticated probe request.
	 *
	 * @var string|null
	 */
	private static ?string $completion_marker = null;

	/**
	 * Probes only the configured home URL without forwarding credentials or redirects.
	 *
	 * @param string $stylesheet Expected active theme.
	 * @return bool Whether the independent frontend response is healthy.
	 */
	public static function healthy( string $stylesheet ): bool {
		$home  = home_url( '/' );
		$parts = wp_parse_url( $home );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] )
			|| ! in_array( $parts['scheme'], array( 'http', 'https' ), true )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}

		$challenge = bin2hex( random_bytes( 16 ) );
		$proof     = self::sign( 'probe:' . $challenge );
		$url       = add_query_arg( self::QUERY, $challenge . '.' . $proof, $home );

		// The site operator configures home_url; MCP cannot supply a URL or redirect target.
		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => 5,
				'redirection'         => 0,
				'sslverify'           => true,
				'limit_response_size' => 2097152,
				'headers'             => array( 'Cache-Control' => 'no-cache, no-store' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}

		$marker = wp_remote_retrieve_header( $response, self::HEADER );
		return is_string( $marker )
			&& hash_equals( self::sign( 'result:' . $challenge . ':' . $stylesheet ), $marker )
			&& str_contains( wp_remote_retrieve_body( $response ), '<!-- kiln-theme-health:' . self::sign( 'complete:' . $challenge . ':' . $stylesheet ) . ' -->' );
	}

	/**
	 * Emits a challenge-bound, opaque marker only for a valid local probe.
	 *
	 * @return void
	 */
	public static function send_probe_header(): void {
		$raw = filter_input( INPUT_GET, self::QUERY, FILTER_UNSAFE_RAW );
		if ( ! is_string( $raw ) || 1 !== preg_match( '/\\A([a-f0-9]{32})\\.([a-f0-9]{64})\\z/D', $raw, $matches )
			|| ! hash_equals( self::sign( 'probe:' . $matches[1] ), $matches[2] ) || headers_sent() ) {
			return;
		}

		$stylesheet              = wp_get_theme()->get_stylesheet();
		self::$completion_marker = self::sign( 'complete:' . $matches[1] . ':' . $stylesheet );
		nocache_headers();
		header( self::HEADER . ': ' . self::sign( 'result:' . $matches[1] . ':' . $stylesheet ) );
	}

	/**
	 * Emits a signed completion marker only after the frontend footer and no fatal error.
	 *
	 * @return void
	 */
	public static function send_probe_completion(): void {
		if ( null === self::$completion_marker || 0 === did_action( 'wp_footer' ) ) {
			return;
		}

		$error = error_get_last();
		if ( is_array( $error ) && in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ), true ) ) {
			return;
		}

		echo '<!-- kiln-theme-health:' . esc_html( self::$completion_marker ) . ' -->';
	}

	/**
	 * Restores one known prior installed theme and verifies its frontend.
	 *
	 * @param string $stylesheet       Previous active theme.
	 * @param string $expected_current Theme Kiln attempted to activate.
	 * @return bool Whether recovery was verified.
	 */
	public static function restore( string $stylesheet, string $expected_current ): bool {
		$current = self::current_stylesheet();
		if ( ! hash_equals( $current, $stylesheet ) && ! hash_equals( $current, $expected_current ) ) {
			return false;
		}

		if ( ! wp_get_theme( $stylesheet )->exists() ) {
			return false;
		}

		if ( ! hash_equals( wp_get_theme()->get_stylesheet(), $stylesheet ) ) {
			switch_theme( $stylesheet );
		}

		return hash_equals( wp_get_theme()->get_stylesheet(), $stylesheet ) && self::healthy( $stylesheet );
	}

	/**
	 * Reloads active theme options before checking for outside changes.
	 *
	 * @return string Current active stylesheet.
	 */
	public static function current_stylesheet(): string {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'stylesheet', 'options' );
		wp_cache_delete( 'template', 'options' );

		return wp_get_theme()->get_stylesheet();
	}

	/**
	 * Signs only fixed local probe messages; no credentials leave the site.
	 *
	 * @param string $message Challenge-bound message.
	 * @return string Opaque authentication marker.
	 */
	private static function sign( string $message ): string {
		return hash_hmac( 'sha256', $message, wp_salt( 'auth' ) );
	}
}
