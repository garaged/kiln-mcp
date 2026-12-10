<?php

declare(strict_types=1);

class wpdb {
	public string $options = 'wp_options';

	public function prepare( string $query, mixed ...$args ): string {
		return $query;
	}

	public function get_var( ?string $query = null, int $x = 0, int $y = 0 ): mixed {
		return null;
	}
}

class WP_Post {
	public int $ID;
	public string $post_title;
	public string $post_status;
	public string $post_type;
	public string $post_password;
	public string $post_content;
	public int $post_author;
	public string $post_modified_gmt;
}

class WP_Term {
	public int $term_id;
	public string $name;
	public string $taxonomy;
	public int $parent;
	public int $count;
}

class WP_Post_Type {
	public string $name;
	public string $label;
	public bool $hierarchical;
}

class WP_Taxonomy {
	public string $name;
	public string $label;
	public bool $hierarchical;
}

class WP_Hook {
	/** @var array<int, array<string, array<string, mixed>>> */
	public array $callbacks = array();
}

class WP_Error {
	public string $code;
	public string $message;

	/**
	 * @param string $code Error code.
	 * @param string $message Error message.
	 */
	public function __construct( string $code = '', string $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
}

/**
 * Static-analysis-only declarations for WordPress runtime APIs.
 *
 * @param callable $callback Callback registered for the hook.
 * @return void
 */
function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$actions = $GLOBALS['kiln_mcp_test_actions'] ?? array();
	if ( ! is_array( $actions ) ) {
		$actions = array();
	}
	$actions[] = array(
		'hook'     => $hook_name,
		'callback' => $callback,
		'priority' => $priority,
		'accepted' => $accepted_args,
	);
	$GLOBALS['kiln_mcp_test_actions'] = $actions;
}

/**
 * @param string $hook_name Action hook name.
 * @return int Number of times the action has fired.
 */
function did_action( string $hook_name ): int {
	$actions = $GLOBALS['kiln_mcp_test_did_actions'] ?? array();
	return is_array( $actions ) && isset( $actions[ $hook_name ] ) && is_int( $actions[ $hook_name ] ) ? $actions[ $hook_name ] : 0;
}

/**
 * @param string               $category Category identifier.
 * @param array<string, mixed> $args     Category configuration.
 * @return void
 */
function wp_register_ability_category( string $category, array $args ): void {
}

/**
 * @param string               $name Ability identifier.
 * @param array<string, mixed> $args Ability configuration.
 * @return void
 */
function wp_register_ability( string $name, array $args ): void {
	$registered = $GLOBALS['kiln_mcp_test_registered_abilities'] ?? array();
	if ( ! is_array( $registered ) ) {
		$registered = array();
	}
	$registered[ $name ] = $args;
	$GLOBALS['kiln_mcp_test_registered_abilities'] = $registered;
}

/**
 * @param callable $callback Page renderer.
 * @return void
 */
function add_management_page( string $page_title, string $menu_title, string $capability, string $menu_slug, callable $callback ): void {
}

/**
 * @return bool
 */
function current_user_can( string $capability, mixed ...$args ): bool {
	return false;
}

/**
 * @return bool
 */
function is_user_logged_in(): bool {
	return false;
}

/**
 * @return array<mixed>
 */
function wp_get_abilities(): array {
	return array();
}

/**
 * @return int
 */
function get_current_user_id(): int {
	return 0;
}

/**
 * @return string
 */
function get_bloginfo( string $show ): string {
	return '';
}

/**
 * @return bool
 */
function is_multisite(): bool {
	return false;
}

/**
 * @return string
 */
function get_stylesheet(): string {
	return '';
}

/**
 * @return string
 */
function __( string $text, string $domain = 'default' ): string {
	return $text;
}

/**
 * @return string
 */
function esc_html__( string $text, string $domain = 'default' ): string {
	return $text;
}

function esc_html_e( string $text, string $domain = 'default' ): void {
}

/**
 * @return string
 */
function esc_html( string $text ): string {
	return $text;
}

/**
 * @return string
 */
function esc_attr( string $text ): string {
	return $text;
}

/**
 * @param array<string, int|string> $args Query arguments.
 * @return array<int, WP_Post>
 */
function get_posts( array $args ): array {
	return array();
}

/**
 * @param WP_Post $post Post returned by query.
 * @return string
 */
function get_post_modified_time( string $format, bool $gmt, WP_Post $post ): string {
	return '';
}

/**
 * @param WP_Post $post Post returned by query.
 * @return string
 */
function get_permalink( WP_Post $post ): string {
	return '';
}

/**
 * @param mixed $default Default value.
 * @return mixed
 */
function get_option( string $option, mixed $default = false ): mixed {
	return $default;
}

/**
 * @param mixed $value Option value.
 * @return bool
 */
function update_option( string $option, mixed $value, bool $autoload = false ): bool {
	return true;
}

/**
 * @param mixed $value Option value.
 * @return bool
 */
function add_option( string $option, mixed $value, string $deprecated = '', bool $autoload = true ): bool {
	return true;
}

/**
 * @return bool
 */
function delete_option( string $option ): bool {
	return true;
}


/**
 * @return WP_Post|null
 */
function get_post( int $post_id ): ?WP_Post {
	if ( 0 === $post_id ) {
		return null;
	}

	return new WP_Post();
}

/**
 * @return string
 */
function strip_shortcodes( string $content ): string {
	return $content;
}

/**
 * @return string
 */
function wp_strip_all_tags( string $content, bool $remove_breaks = false ): string {
	return $content;
}

/**
 * @param array<string, mixed> $postarr Post fields.
 * @return int|WP_Error
 */
function wp_insert_post( array $postarr, bool $wp_error = false ): int|WP_Error {
	return $wp_error ? new WP_Error() : 1;
}

/**
 * @param array<string, mixed> $postarr Post fields.
 * @return int|WP_Error
 */
function wp_update_post( array $postarr, bool $wp_error = false ): int|WP_Error {
	return $wp_error ? new WP_Error() : 1;
}

/**
 * @return WP_Post|false|null
 */
function wp_trash_post( int $post_id = 0 ): WP_Post|false|null {
	if ( 0 === $post_id ) {
		return null;
	}
	if ( 1 === $post_id ) {
		return false;
	}
	return new WP_Post();
}

/**
 * @return WP_Post|false|null
 */
function wp_untrash_post( int $post_id = 0 ): WP_Post|false|null {
	if ( 0 === $post_id ) {
		return null;
	}
	if ( 1 === $post_id ) {
		return false;
	}
	return new WP_Post();
}

/**
 * @return string
 */
function get_date_from_gmt( string $string ): string {
	return $string;
}

/**
 * @param array<string, mixed> $value Data to slash.
 * @return array<string, mixed>
 */
function wp_slash( array $value ): array {
	return $value;
}

/**
 * @phpstan-assert-if-true WP_Error $thing
 */
function is_wp_error( mixed $thing ): bool {
	return $thing instanceof WP_Error;
}

function wp_generate_uuid4(): string {
	return '00000000-0000-4000-8000-000000000000';
}

function update_post_meta( int $post_id, string $meta_key, string $meta_value ): void {
}

function get_post_meta( int $post_id, string $meta_key, bool $single = false ): string {
	return '';
}

function wp_nonce_field( string $action ): void {
}

function check_admin_referer( string $action ): void {
}

function wp_die( string $message ): never {
	throw new RuntimeException( $message );
}

function submit_button( string $text, string $type = 'primary', string $name = 'submit' ): void {
}

function sanitize_key( string $key ): string {
	return $key;
}

function sanitize_file_name( string $filename ): string {
	return $filename;
}

function sanitize_text_field( string $str ): string {
	return $str;
}

function wp_unslash( mixed $value ): mixed {
	return $value;
}

function absint( mixed $maybeint ): int {
	return 0;
}


/**
 * @param array<string, mixed> $args Query arguments.
 * @return array<string, WP_Post_Type>
 */
function get_post_types( array $args = array(), string $output = 'names' ): array {
	return array();
}

/**
 * @param array<string, mixed> $args Query arguments.
 * @return array<string, WP_Taxonomy>
 */
function get_taxonomies( array $args = array(), string $output = 'names' ): array {
	return array();
}

/**
 * @param array<string, mixed> $args Query arguments.
 * @return array<int, WP_Term>
 */
function wp_get_nav_menus( array $args = array() ): array {
	return array();
}

/**
 * @param array<string, mixed> $args Query arguments.
 * @return array<int, WP_Term>|WP_Error
 */
function get_terms( array $args = array() ): array|WP_Error {
	if ( array() === $args ) {
		return new WP_Error();
	}
	return array();
}

/** @return WP_Term|WP_Error|null */
function get_term( int $term, string $taxonomy = '' ): WP_Term|WP_Error|null {
	if ( 1 === $term ) {
		return new WP_Error();
	}
	if ( 2 === $term ) {
		return new WP_Term();
	}
	return null;
}

/** @return array<string, int|string>|int|string|null */
function term_exists( string $term, string $taxonomy = '', int $parent_term = 0 ): array|int|string|null {
	if ( 'array' === $term ) {
		return array( 'term_id' => 1 );
	}
	if ( 'int' === $term ) {
		return 1;
	}
	if ( 'string' === $term ) {
		return '1';
	}
	return null;
}

/**
 * @param array<string, mixed> $args Insert arguments.
 * @return array<string, int|string>|WP_Error
 */
function wp_insert_term( string $term, string $taxonomy, array $args = array() ): array|WP_Error {
	if ( '' === $term ) {
		return new WP_Error();
	}
	return array( 'term_id' => 1 );
}


class WP_Theme {
	public function exists(): bool {
		return true;
	}

	/**
	 * @return string
	 */
	public function get( string $header ): string {
		return '';
	}

	/**
	 * @return string
	 */
	public function get_stylesheet_directory(): string {
		return '';
	}

	public function get_stylesheet(): string {
		return '';
	}

	/**
	 * @return WP_Theme|false
	 */
	public function parent(): WP_Theme|false {
		return false;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function get_block_patterns(): array {
		return array();
	}
}

/**
 * @return string
 */
function get_theme_root( string $stylesheet_or_template = '' ): string {
	return '';
}

/**
 * @return WP_Theme
 */
function wp_get_theme( string $stylesheet = '' ): WP_Theme {
	return new WP_Theme();
}

/**
 * @return void
 */
function switch_theme( string $stylesheet ): void {
}

/**
 * @return array<string, WP_Theme>
 */
function wp_get_themes(): array {
	return array();
}

/**
 * @return void
 */
function wp_update_themes(): void {
}

/**
 * @return mixed
 */
function get_site_transient( string $transient ): mixed {
	return $GLOBALS['kiln_mcp_test_site_transient'] ?? false;
}

function wp_is_block_theme(): bool {
	return false;
}

/**
 * @param string               $action Theme directory API action.
 * @param array<string, mixed> $args   Theme directory API arguments.
 * @return object Theme information or a refusal object.
 */
function themes_api( string $action, array $args = array() ): object {
	return new WP_Error();
}

/**
 * @return array<string, mixed>|false
 */
function wp_parse_url( string $url, int $component = -1 ): array|false {
	return parse_url( $url );
}

/**
 * @param array<string, mixed> $query Block template query.
 * @return array<int, object>
 */
function get_block_templates( array $query = array(), string $template_type = 'wp_template' ): array {
	return array();
}

function wp_delete_file( string $file ): void {
}


/**
 * @return array<string, string>
 */
function wp_upload_dir( string|null $time = null, bool $create_dir = true, bool $refresh_cache = false ): array {
	return array( 'basedir' => sys_get_temp_dir() );
}

/**
 * @return bool
 */
function wp_mkdir_p( string $target ): bool {
	return true;
}

/**
 * @param array<string, mixed> $file      Uploaded file fields.
 * @param array<string, mixed> $overrides Upload overrides.
 * @return array<string, string>
 */
function wp_handle_upload( array $file, array $overrides = array(), string|null $time = null ): array {
	return array();
}


class Automatic_Upgrader_Skin {
	/** @var array<string, mixed>|string|bool|WP_Error */
	public array|string|bool|WP_Error $result = false;
}

class WP_Upgrader {
	public function maintenance_mode( bool $enable = false ): void {
	}

	/** @param array<int, array{slug: string, src: string, dir: string}> $temp_backups Core backup metadata. */
	public function delete_temp_backup( array $temp_backups = array() ): bool|WP_Error {
		return true;
	}

	/** @param array<int, array{slug: string, src: string, dir: string}> $temp_backups Core backup metadata. */
	public function restore_temp_backup( array $temp_backups = array() ): bool|WP_Error {
		return true;
	}
}

class Theme_Upgrader extends WP_Upgrader {
	public object $skin;

	/**
	 * @param object $skin Upgrader skin.
	 */
	public function __construct( object $skin ) {
		$this->skin = $skin;
	}

	/**
	 * @param string               $package Local package path.
	 * @param array<string, mixed> $args    Installation arguments.
	 * @return bool|WP_Error
	 */
	public function install( string $package, array $args = array() ): bool|WP_Error {
		return true;
	}

	/**
	 * @param string               $stylesheet Theme stylesheet.
	 * @param array<string, mixed> $args       Update arguments.
	 * @return bool|WP_Error|null
	 */
	public function upgrade( string $stylesheet, array $args = array() ): bool|WP_Error|null {
		return true;
	}

	public function check_package( string $source ): string|WP_Error {
		return $source;
	}

	/** @param array<string, mixed> $hook_extra Native update context. */
	public function current_before( bool|WP_Error $response, array $hook_extra ): bool|WP_Error {
		return $response;
	}

	/** @param array<string, mixed> $hook_extra Native update context. */
	public function current_after( bool|WP_Error $response, array $hook_extra ): bool|WP_Error {
		return $response;
	}

	/** @param array<string, mixed> $hook_extra Native update context. */
	public function delete_old_theme( bool|WP_Error $removed, string $local_destination, string $remote_destination, array $hook_extra ): bool|WP_Error {
		return $removed;
	}
}

class WP_Filesystem_Direct {
	public function is_writable( string $path ): bool {
		return true;
	}

	public function mkdir( string $path, int|false $chmod = false, string|false $chown = false, string|false $chgrp = false ): bool {
		return true;
	}

	public function put_contents( string $file, string $contents, int|false $mode = false ): bool {
		return true;
	}

	public function delete( string $file, bool $recursive = false, string|false $type = false ): bool {
		return true;
	}
}

/** @param array<string, mixed>|false $args Filesystem credentials. */
function WP_Filesystem( array|false $args = false, string|false $context = false, bool $allow_relaxed_file_ownership = false ): ?bool {
	if ( '' === $context ) {
		return null;
	}
	$GLOBALS['wp_filesystem'] = new WP_Filesystem_Direct();
	return true;
}

/** @param string[] $skip_list Excluded files. */
function copy_dir( string $from, string $to, array $skip_list = array() ): true|WP_Error {
	return '' === $from || '' === $to ? new WP_Error( 'invalid_directory' ) : true;
}

function wp_clean_themes_cache( bool $clear_update_cache = true ): void {
}

/** @param callable $callback Action callback. */
function remove_action( string $hook_name, callable $callback, int $priority = 10 ): bool {
	$actions = $GLOBALS['kiln_mcp_test_actions'] ?? array();
	if ( ! is_array( $actions ) ) {
		return false;
	}
	foreach ( $actions as $key => $action ) {
		if ( is_array( $action ) && ( $action['hook'] ?? null ) === $hook_name
			&& ( $action['callback'] ?? null ) === $callback && ( $action['priority'] ?? null ) === $priority ) {
			unset( $actions[ $key ] );
			$GLOBALS['kiln_mcp_test_actions'] = $actions;
			return true;
		}
	}
	return false;
}

/** @param int<1, max> $depth Maximum nesting depth. */
function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $value, $flags, $depth );
}

function wp_cache_delete( string $key, string $group = '' ): bool {
	$cache = $GLOBALS['kiln_mcp_test_cache'] ?? array();
	if ( ! is_array( $cache ) || ! isset( $cache[ $group ] ) || ! is_array( $cache[ $group ] ) ) {
		return false;
	}
	unset( $cache[ $group ][ $key ] );
	$GLOBALS['kiln_mcp_test_cache'] = $cache;
	return true;
}

function home_url( string $path = '' ): string {
	return 'https://example.test' . $path;
}

function wp_salt( string $scheme = 'auth' ): string {
	return 'disposable-test-salt';
}

function add_query_arg( string $key, string $value, string $url ): string {
	return $url . '?' . rawurlencode( $key ) . '=' . rawurlencode( $value );
}

/**
 * @param array<string, mixed> $args HTTP options.
 * @return array<string, mixed>|WP_Error
 */
function wp_remote_get( string $url, array $args = array() ): array|WP_Error {
	$fixture = $GLOBALS['kiln_mcp_test_http_fixture'] ?? null;
	if ( is_callable( $fixture ) ) {
		$response = $fixture( $url, $args );
		if ( is_array( $response ) ) {
			/** @var array<string, mixed> $response */
			return $response;
		}
	}
	return new WP_Error();
}

/** @param array<string, mixed> $response HTTP response. */
function wp_remote_retrieve_response_code( array $response ): int|string {
	$status = $response['response'] ?? null;
	$code = is_array( $status ) ? ( $status['code'] ?? null ) : null;
	return is_int( $code ) || is_string( $code ) ? $code : 0;
}

/**
 * @param array<string, mixed> $response HTTP response.
 * @return string|list<string>
 */
function wp_remote_retrieve_header( array $response, string $header ): string|array {
	$headers = $response['headers'] ?? null;
	$value = is_array( $headers ) ? ( $headers[ $header ] ?? null ) : null;
	if ( is_array( $value ) ) {
		return array_values( array_filter( $value, 'is_string' ) );
	}
	return is_string( $value ) ? $value : '';
}

/** @param array<string, mixed> $response HTTP response. */
function wp_remote_retrieve_body( array $response ): string {
	$body = $response['body'] ?? null;
	return is_string( $body ) ? $body : '';
}

function nocache_headers(): void {
}

/** @param callable $callback Filter callback. */
function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['kiln_mcp_test_filter'] = $callback;
	return true;
}

/** @param callable $callback Filter callback. */
function remove_filter( string $hook, callable $callback, int $priority = 10 ): bool {
	unset( $GLOBALS['kiln_mcp_test_filter'] );
	return true;
}

/**
 * @param string $context The file modification context.
 * @return bool Whether modifications are allowed.
 */
function wp_is_file_mod_allowed( string $context ): bool {
	return true;
}

/**
 * @param array<string, mixed> $args Connection details.
 * @param string $context Directory to check.
 * @param bool $allow_relaxed_file_ownership Whether to relax ownership.
 * @return string Selected filesystem method.
 */
function get_filesystem_method( array $args = array(), string $context = '', bool $allow_relaxed_file_ownership = false ): string {
	return 'direct';
}

if ( ! defined( 'FS_CHMOD_DIR' ) ) {
	define( 'FS_CHMOD_DIR', 0755 );
}
