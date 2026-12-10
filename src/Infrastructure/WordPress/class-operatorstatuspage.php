<?php
/**
 * Bounded operator compatibility diagnostics.
 *
 * @package KilnMcp
 */

declare(strict_types=1);

namespace KilnMcp\Infrastructure\WordPress;

/**
 * Renders a local administrator-only, read-only compatibility view.
 */
final class OperatorStatusPage {
	private const PAGE_SLUG = 'kiln-mcp-status';

	/**
	 * Creates the bounded status page.
	 *
	 * @param string $version Kiln plugin version.
	 */
	public function __construct(
		private readonly string $version,
	) {
	}

	/**
	 * Registers the local Tools-page entry.
	 *
	 * @return void
	 */
	public function register_page(): void {
		add_management_page(
			__( 'Kiln MCP status', 'kiln-mcp' ),
			__( 'Kiln MCP status', 'kiln-mcp' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Renders only the fixed, non-sensitive compatibility contract.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to view Kiln MCP status.', 'kiln-mcp' ) );
		}

		$adapter_version = defined( 'WP_MCP_VERSION' ) && is_string( WP_MCP_VERSION ) ? WP_MCP_VERSION : null;
		$statuses        = self::statuses(
			$this->version,
			PHP_VERSION,
			function_exists( 'wp_register_ability' ),
			class_exists( 'WP\\MCP\\Core\\McpAdapter' ),
			$adapter_version,
		);
		$read_only       = defined( 'KILN_MCP_READ_ONLY' ) && true === constant( 'KILN_MCP_READ_ONLY' );
		$file_mods       = ( ! defined( 'DISALLOW_FILE_MODS' ) || ! constant( 'DISALLOW_FILE_MODS' ) )
			&& wp_is_file_mod_allowed( 'capability_update_themes' );
		$can_update      = current_user_can( 'update_themes' ) && current_user_can( 'edit_theme_options' );
		$method          = null;
		if ( ! $read_only && $file_mods && $can_update && function_exists( 'get_filesystem_method' ) ) {
			try {
				$method = get_filesystem_method();
			} catch ( \Throwable ) {
				$method = null;
			}
		}
		$statuses[] = self::theme_file_status( $read_only, $file_mods, $can_update, $method, is_multisite() );
		$private    = ( new ThemeArtifactStore() )->private_directory();
		if ( null !== $private && ThemeZipUpdateRecovery::pending( $private ) ) {
			$statuses[] = array(
				'label' => __( 'Theme update recovery', 'kiln-mcp' ),
				'state' => 'blocked',
				'value' => __( 'A private theme update recovery record needs operator attention.', 'kiln-mcp' ),
			);
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Kiln MCP status', 'kiln-mcp' ); ?></h1>
			<p><?php esc_html_e( 'This read-only view reports dependency compatibility. It never configures transport, credentials, or permissions.', 'kiln-mcp' ); ?></p>
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Check', 'kiln-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'State', 'kiln-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Value', 'kiln-mcp' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $statuses as $status ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html( $status['label'] ); ?></th>
							<td><?php echo esc_html( $status['state'] ); ?></td>
							<td><?php echo esc_html( $status['value'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p><?php esc_html_e( 'Use the operator guide for installation, release verification, and secure STDIO or HTTPS HTTP setup.', 'kiln-mcp' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Builds the allow-listed diagnostic contract without reading WordPress state.
	 *
	 * @param string      $kiln_version            Kiln version.
	 * @param string      $php_version             Active PHP version.
	 * @param bool        $abilities_api_available Whether ability registration exists.
	 * @param bool        $adapter_class_available Whether the official adapter class is loaded.
	 * @param string|null $adapter_version         Official adapter version.
	 * @return array<int, array{label: string, state: string, value: string}> Fixed safe statuses.
	 */
	public static function statuses(
		string $kiln_version,
		string $php_version,
		bool $abilities_api_available,
		bool $adapter_class_available,
		?string $adapter_version,
	): array {
		$php_compatible     = version_compare( $php_version, '8.2.0', '>=' );
		$adapter_compatible = AdapterDependency::is_available(
			$adapter_class_available,
			$abilities_api_available,
			$adapter_version,
		);

		return array(
			array(
				'label' => __( 'Kiln MCP', 'kiln-mcp' ),
				'state' => 'ready',
				'value' => $kiln_version,
			),
			array(
				'label' => __( 'PHP runtime', 'kiln-mcp' ),
				'state' => $php_compatible ? 'ready' : 'blocked',
				'value' => $php_version,
			),
			array(
				'label' => __( 'WordPress Abilities API', 'kiln-mcp' ),
				'state' => $abilities_api_available ? 'ready' : 'blocked',
				'value' => $abilities_api_available ? __( 'available', 'kiln-mcp' ) : __( 'unavailable', 'kiln-mcp' ),
			),
			array(
				'label' => __( 'Official MCP Adapter', 'kiln-mcp' ),
				'state' => $adapter_compatible ? 'ready' : 'blocked',
				'value' => null === $adapter_version ? __( 'not detected', 'kiln-mcp' ) : $adapter_version,
			),
		);
	}

	/**
	 * Reports a fixed, redacted indication of theme-file compatibility.
	 *
	 * The selected method is a preliminary check, not proof of write access.
	 *
	 * @param bool        $read_only Kiln's read-only profile is enabled.
	 * @param bool        $file_mods WordPress permits file modifications.
	 * @param bool        $can_update Current administrator may update themes.
	 * @param string|null $method WordPress filesystem method, if available.
	 * @param bool        $multisite Whether this site shares themes across a network.
	 * @return array{label: string, state: string, value: string} Safe status.
	 */
	public static function theme_file_status( bool $read_only, bool $file_mods, bool $can_update, ?string $method, bool $multisite = false ): array {
		$state = 'blocked';
		if ( $read_only ) {
			$value = __( 'Kiln is in read-only mode; theme file changes are disabled.', 'kiln-mcp' );
		} elseif ( ! $file_mods ) {
			$value = __( 'WordPress policy disables file modifications.', 'kiln-mcp' );
		} elseif ( ! $can_update ) {
			$value = __( 'Your WordPress account cannot update themes.', 'kiln-mcp' );
		} elseif ( $multisite ) {
			$value = __( 'ZIP updates require a single WordPress site for frontend verification.', 'kiln-mcp' );
		} elseif ( 'direct' === $method ) {
			$state = 'check';
			$value = __( 'WordPress selected direct file access; update readiness still depends on permissions and recovery checks.', 'kiln-mcp' );
		} else {
			$value = __( 'WordPress direct file access is unavailable for Kiln ZIP updates.', 'kiln-mcp' );
		}

		return array(
			'label' => __( 'Theme file access', 'kiln-mcp' ),
			'state' => $state,
			'value' => $value,
		);
	}
}
