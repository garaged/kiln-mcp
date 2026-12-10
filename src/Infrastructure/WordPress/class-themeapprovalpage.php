<?php
/**
 * Local administrator issuer for exact theme effect approvals.
 *
 * @package KilnMcp
 */

declare(strict_types=1);

namespace KilnMcp\Infrastructure\WordPress;

use KilnMcp\Capability\ThemeManagement\ThemeAction;

/**
 * Keeps M13 approval issuance outside the MCP transport.
 */
final class ThemeApprovalPage {
	private const PAGE_SLUG    = 'kiln-mcp-theme-approvals';
	private const NONCE_ACTION = 'kiln_mcp_issue_theme_approval';

	/**
	 * Creates the local theme approval issuer.
	 *
	 * @param ThemeApprovalStore $approval_store Local hash-only approval store.
	 * @param ThemeArtifactStore $artifact_store Local scanned artifact store.
	 */
	public function __construct(
		private readonly ThemeApprovalStore $approval_store,
		private readonly ThemeArtifactStore $artifact_store,
	) {
	}

	/**
	 * Registers a local administrator-only Tools page.
	 *
	 * @return void
	 */
	public function register_page(): void {
		add_management_page(
			__( 'Kiln theme approvals', 'kiln-mcp' ),
			__( 'Kiln theme approvals', 'kiln-mcp' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Renders the one-time local approval form.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_theme_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to issue Kiln theme approvals.', 'kiln-mcp' ) );
		}

		$notice = $this->handle_issue_request();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Kiln theme approval', 'kiln-mcp' ); ?></h1>
			<p><?php esc_html_e( 'Issue a one-time, ten-minute approval for one exact theme effect. Copy the token now; it is never stored or shown again.', 'kiln-mcp' ); ?></p>
			<?php if ( null !== $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?>">
					<p><?php echo esc_html( $notice['message'] ); ?></p>
				</div>
			<?php endif; ?>
			<form method="post">
				<?php wp_nonce_field( self::NONCE_ACTION ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="kiln-mcp-wordpress-org-slug"><?php esc_html_e( 'WordPress.org theme slug', 'kiln-mcp' ); ?></label></th>
						<td><input id="kiln-mcp-wordpress-org-slug" name="kiln_mcp_wordpress_org_slug" required type="text" /></td>
					</tr>
				</table>
				<?php submit_button( __( 'Issue one-time WordPress.org installation approval', 'kiln-mcp' ), 'secondary', 'kiln_mcp_issue_wordpress_org_install_approval' ); ?>
			</form>
			<form method="post">
				<?php wp_nonce_field( self::NONCE_ACTION ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="kiln-mcp-theme-update-stylesheet"><?php esc_html_e( 'Installed theme stylesheet', 'kiln-mcp' ); ?></label></th>
						<td><input id="kiln-mcp-theme-update-stylesheet" name="kiln_mcp_theme_update_stylesheet" required type="text" /></td>
					</tr>
				</table>
				<?php submit_button( __( 'Issue one-time theme update approval', 'kiln-mcp' ), 'secondary', 'kiln_mcp_issue_theme_update_approval' ); ?>
			</form>
			<form method="post">
				<?php wp_nonce_field( self::NONCE_ACTION ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="kiln-mcp-fingerprint-stylesheet"><?php esc_html_e( 'Installed theme stylesheet', 'kiln-mcp' ); ?></label></th>
						<td><input id="kiln-mcp-fingerprint-stylesheet" name="kiln_mcp_fingerprint_stylesheet" required type="text" /></td>
					</tr>
				</table>
				<?php submit_button( __( 'Inspect installed theme identity', 'kiln-mcp' ), 'secondary', 'kiln_mcp_inspect_theme_identity' ); ?>
			</form>
			<form method="post">
				<?php wp_nonce_field( self::NONCE_ACTION ); ?>
				<p><?php esc_html_e( 'Preview a scanned ZIP update. This does not issue an approval or change the theme.', 'kiln-mcp' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="kiln-mcp-preview-target"><?php esc_html_e( 'Installed theme stylesheet', 'kiln-mcp' ); ?></label></th>
						<td><input id="kiln-mcp-preview-target" name="kiln_mcp_preview_target" required type="text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="kiln-mcp-preview-artifact"><?php esc_html_e( 'Artifact ID', 'kiln-mcp' ); ?></label></th>
						<td><input id="kiln-mcp-preview-artifact" name="kiln_mcp_preview_artifact" required type="text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="kiln-mcp-preview-digest"><?php esc_html_e( 'Artifact digest', 'kiln-mcp' ); ?></label></th>
						<td><input id="kiln-mcp-preview-digest" name="kiln_mcp_preview_digest" required type="text" /></td>
					</tr>
				</table>
				<p>
					<label for="kiln-mcp-confirm-binding"><?php esc_html_e( 'Preview binding to approve', 'kiln-mcp' ); ?></label>
					<input id="kiln-mcp-confirm-binding" name="kiln_mcp_confirm_binding" type="text" maxlength="64" />
				</p>
				<?php submit_button( __( 'Preview ZIP update binding', 'kiln-mcp' ), 'secondary', 'kiln_mcp_preview_zip_update' ); ?>
				<?php submit_button( __( 'Issue ZIP update approval', 'kiln-mcp' ), 'secondary', 'kiln_mcp_issue_zip_update' ); ?>
			</form>
			<form method="post" enctype="multipart/form-data">
				<?php wp_nonce_field( self::NONCE_ACTION ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="kiln-mcp-theme-archive"><?php esc_html_e( 'Theme ZIP', 'kiln-mcp' ); ?></label></th>
						<td><input accept=".zip,application/zip" id="kiln-mcp-theme-archive" name="kiln_mcp_theme_archive" type="file" /></td>
					</tr>
				</table>
				<?php submit_button( __( 'Scan and retain ZIP', 'kiln-mcp' ), 'secondary', 'kiln_mcp_retain_theme_archive' ); ?>
			</form>
			<form method="post">
				<?php wp_nonce_field( self::NONCE_ACTION ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="kiln-mcp-install-stylesheet"><?php esc_html_e( 'Expected stylesheet', 'kiln-mcp' ); ?></label></th>
						<td><input id="kiln-mcp-install-stylesheet" name="kiln_mcp_install_stylesheet" required type="text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="kiln-mcp-artifact-id"><?php esc_html_e( 'Artifact ID', 'kiln-mcp' ); ?></label></th>
						<td><input id="kiln-mcp-artifact-id" name="kiln_mcp_artifact_id" required type="text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="kiln-mcp-artifact-digest"><?php esc_html_e( 'Artifact digest', 'kiln-mcp' ); ?></label></th>
						<td><input id="kiln-mcp-artifact-digest" name="kiln_mcp_artifact_digest" required type="text" /></td>
					</tr>
				</table>
				<?php submit_button( __( 'Issue one-time ZIP installation approval', 'kiln-mcp' ), 'secondary', 'kiln_mcp_issue_theme_install_approval' ); ?>
			</form>
			<form method="post">
				<?php wp_nonce_field( self::NONCE_ACTION ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="kiln-mcp-theme-stylesheet"><?php esc_html_e( 'Theme stylesheet', 'kiln-mcp' ); ?></label></th>
						<td><input id="kiln-mcp-theme-stylesheet" name="kiln_mcp_theme_stylesheet" required type="text" /></td>
					</tr>
				</table>
				<?php submit_button( __( 'Issue one-time activation approval', 'kiln-mcp' ), 'primary', 'kiln_mcp_issue_theme_approval' ); ?>
			</form>
			<form method="post">
				<?php wp_nonce_field( self::NONCE_ACTION ); ?>
				<p><?php esc_html_e( 'Rollback approval restores only the immediate prior theme recorded by Kiln after a successful activation.', 'kiln-mcp' ); ?></p>
				<?php submit_button( __( 'Issue one-time rollback approval', 'kiln-mcp' ), 'secondary', 'kiln_mcp_issue_theme_rollback' ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Issues a token after local nonce, authority, and installed-theme checks.
	 *
	 * @return array{type: string, message: string}|null Renderable page notice.
	 */
	private function handle_issue_request(): ?array {
		if ( isset( $_POST['kiln_mcp_issue_zip_update'] ) ) {
			return $this->issue_zip_update_approval();
		}

		if ( isset( $_POST['kiln_mcp_preview_zip_update'] ) ) {
			return $this->preview_zip_update();
		}

		if ( isset( $_POST['kiln_mcp_inspect_theme_identity'] ) ) {
			return $this->inspect_theme_identity();
		}

		if ( isset( $_POST['kiln_mcp_issue_theme_update_approval'] ) ) {
			return $this->issue_theme_update_approval();
		}

		if ( isset( $_POST['kiln_mcp_issue_wordpress_org_install_approval'] ) ) {
			return $this->issue_wordpress_org_install_approval();
		}

		if ( isset( $_POST['kiln_mcp_issue_theme_install_approval'] ) ) {
			return $this->issue_uploaded_install_approval();
		}

		if ( isset( $_POST['kiln_mcp_retain_theme_archive'] ) ) {
			return $this->retain_uploaded_archive();
		}

		if ( isset( $_POST['kiln_mcp_issue_theme_rollback'] ) ) {
			return $this->issue_rollback_approval();
		}

		if ( ! isset( $_POST['kiln_mcp_issue_theme_approval'] ) ) {
			return null;
		}

		check_admin_referer( self::NONCE_ACTION );

		$raw_stylesheet = filter_input( INPUT_POST, 'kiln_mcp_theme_stylesheet', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$stylesheet     = is_string( $raw_stylesheet ) ? sanitize_key( $raw_stylesheet ) : '';
		$theme          = wp_get_theme( $stylesheet );

		if ( '' === $stylesheet || ! $theme->exists() ) {
			return array(
				'type'    => 'error',
				'message' => __( 'That installed theme is not available for approval.', 'kiln-mcp' ),
			);
		}

		$token = $this->approval_store->issue(
			ThemeAction::ACTIVATE,
			$stylesheet,
			hash( 'sha256', (string) $theme->get( 'Version' ) ),
			wp_get_theme()->get_stylesheet()
		);

		return array(
			'type'    => 'success',
			'message' => sprintf(
				/* translators: %s: one-time theme approval token. */
				__( 'One-time approval token (copy now): %s', 'kiln-mcp' ),
				$token
			),
		);
	}



	/**
	 * Computes a bounded identity for one WordPress-resolved installed theme.
	 *
	 * @return array{type: string, message: string} Redacted renderable notice.
	 */
	private function inspect_theme_identity(): array {
		check_admin_referer( self::NONCE_ACTION );
		$raw = filter_input( INPUT_POST, 'kiln_mcp_fingerprint_stylesheet', FILTER_UNSAFE_RAW );
		if ( ! is_string( $raw ) || 1 !== preg_match( '/\\A[a-z0-9][a-z0-9_-]{0,99}\\z/D', $raw ) ) {
			return array(
				'type'    => 'error',
				'message' => __( 'That installed theme cannot be inspected.', 'kiln-mcp' ),
			);
		}
		$identity = InstalledThemeFingerprint::for_stylesheet( $raw );
		if ( null === $identity ) {
			return array(
				'type'    => 'error',
				'message' => __( 'That installed theme cannot be inspected.', 'kiln-mcp' ),
			);
		}
		return array(
			'type'    => 'success',
			/* translators: %s: bounded installed theme identity. */
			'message' => sprintf( __( 'Installed theme content identity: %s', 'kiln-mcp' ), $identity ),
		);
	}

	/**
	 * Previews an exact local ZIP and installed-state binding without an effect.
	 *
	 * @return array{type: string, message: string} Redacted renderable notice.
	 */
	private function preview_zip_update(): array {
		check_admin_referer( self::NONCE_ACTION );
		$target = filter_input( INPUT_POST, 'kiln_mcp_preview_target', FILTER_UNSAFE_RAW );
		$id     = filter_input( INPUT_POST, 'kiln_mcp_preview_artifact', FILTER_UNSAFE_RAW );
		$digest = filter_input( INPUT_POST, 'kiln_mcp_preview_digest', FILTER_UNSAFE_RAW );
		$result = null;
		if ( is_string( $target ) && is_string( $id ) && is_string( $digest ) ) {
			$result = ( new ThemeZipUpdatePreflight( $this->artifact_store ) )->inspect( $target, $id, $digest );
		}
		if ( null === $result ) {
			return array(
				'type'    => 'error',
				'message' => __( 'That ZIP update cannot be previewed.', 'kiln-mcp' ),
			);
		}
		return array(
			'type'    => 'success',
			/* translators: %s: exact preview binding digest, not an approval token. */
			'message' => sprintf( __( 'ZIP update preview binding (not an approval): %s', 'kiln-mcp' ), $result['binding'] ),
		);
	}

	/**
	 * Issues a one-time approval for the exact preview confirmed by the administrator.
	 *
	 * @return array{type: string, message: string} Redacted renderable notice.
	 */
	private function issue_zip_update_approval(): array {
		check_admin_referer( self::NONCE_ACTION );
		$target    = filter_input( INPUT_POST, 'kiln_mcp_preview_target', FILTER_UNSAFE_RAW );
		$id        = filter_input( INPUT_POST, 'kiln_mcp_preview_artifact', FILTER_UNSAFE_RAW );
		$digest    = filter_input( INPUT_POST, 'kiln_mcp_preview_digest', FILTER_UNSAFE_RAW );
		$confirmed = filter_input( INPUT_POST, 'kiln_mcp_confirm_binding', FILTER_UNSAFE_RAW );
		$notice    = null;
		if ( current_user_can( 'update_themes' ) && ThemeZipUpdateRegistrar::file_modifications_allowed() && ! is_multisite()
			&& is_string( $target ) && is_string( $id ) && is_string( $digest )
			&& is_string( $confirmed ) && 1 === preg_match( '/\\A[a-f0-9]{64}\\z/D', $confirmed ) ) {
			try {
				$notice = ThemeEffectLock::run(
					fn(): ?array => $this->artifact_store->with_lock(
						fn(): ?array => $this->issue_zip_update_locked( $target, $id, $digest, $confirmed )
					)
				);
			} catch ( \Throwable ) {
				$notice = null;
			}
		}
		return $notice ?? array(
			'type'    => 'error',
			'message' => __( 'ZIP update approval is unavailable. Check theme update permissions and obtain a fresh preview.', 'kiln-mcp' ),
		);
	}

	/**
	 * Revalidates the confirmed preview and issues an approval under both locks.
	 *
	 * @param string $target    Installed stylesheet.
	 * @param string $id        Opaque artifact identifier.
	 * @param string $digest    Expected ZIP digest.
	 * @param string $confirmed Confirmed preview digest.
	 * @return array{type: string, message: string}|null Token notice or refusal.
	 */
	private function issue_zip_update_locked( string $target, string $id, string $digest, string $confirmed ): ?array {
		$state = ( new ThemeZipUpdatePreflight( $this->artifact_store ) )->inspect_locked( $target, $id, $digest );
		if ( null === $state || ! hash_equals( $state['binding'], $confirmed )
			|| ! current_user_can( 'update_themes' ) || ! current_user_can( 'edit_theme_options' )
			|| ! ThemeZipUpdateRegistrar::file_modifications_allowed() || is_multisite() ) {
			return null;
		}

		$token = $this->approval_store->issue_zip_update( $target, $id, $digest, $state['installed_identity'], $state['active'] );
		return array(
			'type'    => 'success',
			/* translators: 1: one-time approval token. 2: installed tree digest. 3: active stylesheet. */
			'message' => sprintf( __( 'ZIP update approval token: %1$s. Installed identity: %2$s. Active stylesheet: %3$s.', 'kiln-mcp' ), $token, $state['installed_identity'], $state['active'] ),
		);
	}

	/**
	 * Issues an exact installed-theme update approval for its current release.
	 *
	 * @return array{type: string, message: string} Renderable page notice.
	 */
	private function issue_theme_update_approval(): array {
		check_admin_referer( self::NONCE_ACTION );

		$raw_stylesheet = filter_input( INPUT_POST, 'kiln_mcp_theme_update_stylesheet', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$stylesheet     = is_string( $raw_stylesheet ) ? sanitize_key( $raw_stylesheet ) : '';
		$theme          = '' === $stylesheet ? null : wp_get_theme( $stylesheet );
		$update         = null === $theme || ! $theme->exists() ? null : ThemeUpdateRegistrar::available_update( $stylesheet );
		if ( null === $update ) {
			return array(
				'type'    => 'error',
				'message' => __( 'That installed theme has no approved update available.', 'kiln-mcp' ),
			);
		}

		$token = $this->approval_store->issue( ThemeAction::UPDATE, $stylesheet, $update['identity'], wp_get_theme()->get_stylesheet() );

		return array(
			'type'    => 'success',
			'message' => sprintf(
				/* translators: %s: one-time theme approval token. */
				__( 'One-time approval token (copy now): %s', 'kiln-mcp' ),
				$token
			),
		);
	}

	/**
	 * Issues an exact WordPress.org installation approval for the current release.
	 *
	 * @return array{type: string, message: string} Renderable page notice.
	 */
	private function issue_wordpress_org_install_approval(): array {
		check_admin_referer( self::NONCE_ACTION );

		$raw_slug = filter_input( INPUT_POST, 'kiln_mcp_wordpress_org_slug', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$slug     = is_string( $raw_slug ) ? sanitize_key( $raw_slug ) : '';
		$theme    = '' === $slug ? null : ThemeWordPressOrgRegistrar::wordpress_org_theme( $slug );
		if ( null === $theme ) {
			return array(
				'type'    => 'error',
				'message' => __( 'That WordPress.org theme is not available for approval.', 'kiln-mcp' ),
			);
		}

		$token = $this->approval_store->issue(
			ThemeAction::INSTALL_WORDPRESS_ORG,
			$slug,
			$theme['identity'],
			wp_get_theme()->get_stylesheet()
		);

		return array(
			'type'    => 'success',
			'message' => sprintf(
				/* translators: %s: one-time theme approval token. */
				__( 'One-time approval token (copy now): %s', 'kiln-mcp' ),
				$token
			),
		);
	}

	/**
	 * Issues an exact installation approval only for a currently retained artifact.
	 *
	 * @return array{type: string, message: string} Renderable page notice.
	 */
	private function issue_uploaded_install_approval(): array {
		check_admin_referer( self::NONCE_ACTION );

		$raw_target  = filter_input( INPUT_POST, 'kiln_mcp_install_stylesheet', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$raw_id      = filter_input( INPUT_POST, 'kiln_mcp_artifact_id', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$raw_digest  = filter_input( INPUT_POST, 'kiln_mcp_artifact_digest', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$target      = is_string( $raw_target ) ? sanitize_key( $raw_target ) : '';
		$artifact_id = is_string( $raw_id ) ? strtolower( $raw_id ) : '';
		$digest      = is_string( $raw_digest ) ? strtolower( $raw_digest ) : '';

		if ( '' === $target
			|| 1 !== preg_match( '/\\A[a-f0-9]{32}\\z/D', $artifact_id )
			|| 1 !== preg_match( '/\\A[a-f0-9]{64}\\z/D', $digest )
			|| null === $this->artifact_store->path_for( $artifact_id, $digest ) ) {
			return array(
				'type'    => 'error',
				'message' => __( 'That scanned theme ZIP is not available for approval.', 'kiln-mcp' ),
			);
		}

		$token = $this->approval_store->issue(
			ThemeAction::INSTALL_UPLOADED_ZIP,
			$target,
			$digest,
			wp_get_theme()->get_stylesheet()
		);

		return array(
			'type'    => 'success',
			'message' => sprintf(
				/* translators: %s: one-time theme approval token. */
				__( 'One-time approval token (copy now): %s', 'kiln-mcp' ),
				$token
			),
		);
	}

	/**
	 * Accepts one local administrator ZIP and retains it only after fail-closed scanning.
	 *
	 * @return array{type: string, message: string} Renderable page notice.
	 */
	private function retain_uploaded_archive(): array {
		check_admin_referer( self::NONCE_ACTION );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The PHP upload metadata is validated before its temporary file is passed to the artifact store.
		$uploaded_file = isset( $_FILES['kiln_mcp_theme_archive'] ) ? wp_unslash( $_FILES['kiln_mcp_theme_archive'] ) : null;
		$name          = is_array( $uploaded_file ) && isset( $uploaded_file['name'] ) && is_string( $uploaded_file['name'] ) ? sanitize_file_name( $uploaded_file['name'] ) : '';
		$tmp_name      = is_array( $uploaded_file ) && isset( $uploaded_file['tmp_name'] ) && is_string( $uploaded_file['tmp_name'] ) ? sanitize_text_field( $uploaded_file['tmp_name'] ) : '';
		$size          = is_array( $uploaded_file ) && isset( $uploaded_file['size'] ) ? absint( $uploaded_file['size'] ) : 0;
		$error         = is_array( $uploaded_file ) && isset( $uploaded_file['error'] ) ? absint( $uploaded_file['error'] ) : 1;
		if ( '' === $name
			|| '' === $tmp_name
			|| 0 !== $error
			|| 0 >= $size
			|| 10485760 < $size
			|| 'zip' !== strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
			return array(
				'type'    => 'error',
				'message' => __( 'The local theme ZIP could not be accepted.', 'kiln-mcp' ),
			);
		}

		$artifact = $this->artifact_store->retain( $tmp_name );
		if ( null === $artifact ) {
			return array(
				'type'    => 'error',
				'message' => __( 'The local theme ZIP was refused by Kiln safety checks.', 'kiln-mcp' ),
			);
		}

		return array(
			'type'    => 'success',
			'message' => sprintf(
				/* translators: 1: opaque artifact ID, 2: artifact SHA-256 digest. */
				__( 'Scanned ZIP retained. Artifact ID: %1$s Digest: %2$s', 'kiln-mcp' ),
				$artifact['id'],
				$artifact['digest']
			),
		);
	}

	/**
	 * Issues a rollback approval only for the exact immediate prior-theme record.
	 *
	 * @return array{type: string, message: string} Renderable page notice.
	 */
	private function issue_rollback_approval(): array {
		check_admin_referer( self::NONCE_ACTION );

		$record = get_option( ThemeActivationRegistrar::ROLLBACK_OPTION, array() );
		if ( ! is_array( $record )
			|| array_keys( $record ) !== array( 'previous', 'active' )
			|| ! is_string( $record['previous'] )
			|| ! is_string( $record['active'] )
			|| $record['previous'] === $record['active']
			|| ! hash_equals( wp_get_theme()->get_stylesheet(), $record['active'] ) ) {
			return array(
				'type'    => 'error',
				'message' => __( 'No current Kiln rollback is available for approval.', 'kiln-mcp' ),
			);
		}

		$theme = wp_get_theme( $record['previous'] );
		if ( ! $theme->exists() ) {
			return array(
				'type'    => 'error',
				'message' => __( 'The recorded prior theme is no longer available.', 'kiln-mcp' ),
			);
		}

		$token = $this->approval_store->issue(
			ThemeAction::ROLLBACK,
			$record['previous'],
			hash( 'sha256', (string) $theme->get( 'Version' ) ),
			$record['active']
		);

		return array(
			'type'    => 'success',
			'message' => sprintf(
				/* translators: %s: one-time theme approval token. */
				__( 'One-time approval token (copy now): %s', 'kiln-mcp' ),
				$token
			),
		);
	}
}
