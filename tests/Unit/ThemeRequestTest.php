<?php

declare(strict_types=1);

namespace KilnMcp\Tests\Unit;

use InvalidArgumentException;
use KilnMcp\Capability\ThemeManagement\ThemeAction;
use KilnMcp\Capability\ThemeManagement\ThemeRequest;
use KilnMcp\Capability\ThemeManagement\ThemeZipUpdateBinding;
use PHPUnit\Framework\TestCase;

final class ThemeRequestTest extends TestCase {
	public function test_it_accepts_one_closed_uploaded_theme_request(): void {
		$request = ThemeRequest::from_input(
			ThemeAction::INSTALL_UPLOADED_ZIP,
			array(
				'target'                    => 'candidate-theme',
				'identity'                  => str_repeat( 'a', 64 ),
				'expected_active_stylesheet' => 'previous-theme',
				'approval_token'            => str_repeat( 'b', 64 ),
				'artifact_id'               => str_repeat( 'c', 32 ),
			)
		);

		self::assertSame( 'candidate-theme', $request->target );
		self::assertSame( str_repeat( 'c', 32 ), $request->artifact_id );
	}

	public function test_uploaded_update_request_binds_the_archive_and_installed_tree(): void {
		$input = array(
			'target' => 'candidate-theme',
			'identity' => str_repeat( 'a', 64 ),
			'artifact_id' => str_repeat( 'b', 32 ),
			'installed_identity' => str_repeat( 'c', 64 ),
			'expected_active_stylesheet' => 'previous-theme',
			'approval_token' => str_repeat( 'd', 64 ),
		);
		$request = ThemeRequest::from_input( ThemeAction::UPDATE_UPLOADED_ZIP, array_reverse( $input, true ) );
		self::assertSame( $input['installed_identity'], $request->installed_identity );
		self::assertSame(
			ThemeZipUpdateBinding::create( $input['target'], $input['artifact_id'], $input['identity'], $input['installed_identity'], $input['expected_active_stylesheet'] ),
			$request->zip_update_binding()
		);
	}

	/**
	 * @dataProvider reordered_input_provider
	 *
	 * @param string               $action Action selected by the ability.
	 * @param array<string, mixed> $input Valid input with reordered fields.
	 * @param string|null          $artifact_id Expected artifact reference.
	 */
	public function test_it_accepts_reordered_request_fields( string $action, array $input, ?string $artifact_id ): void {
		$request = ThemeRequest::from_input( $action, $input );

		self::assertSame( 'candidate-theme', $request->target );
		self::assertSame( 'previous-theme', $request->expected_active_stylesheet );
		self::assertSame( $artifact_id, $request->artifact_id );
	}

	/**
	 * @return array<string, array{0: string, 1: array<string, mixed>, 2: string|null}>
	 */
	public static function reordered_input_provider(): array {
		$input = array(
			'approval_token'             => str_repeat( 'b', 64 ),
			'expected_active_stylesheet' => 'previous-theme',
			'identity'                   => str_repeat( 'a', 64 ),
			'target'                     => 'candidate-theme',
		);
		$artifact_id = str_repeat( 'c', 32 );
		$uploaded = array( 'artifact_id' => $artifact_id ) + $input;

		return array(
			'catalog install' => array( ThemeAction::INSTALL_WORDPRESS_ORG, $input, null ),
			'ZIP install' => array( ThemeAction::INSTALL_UPLOADED_ZIP, $uploaded, $artifact_id ),
			'update' => array( ThemeAction::UPDATE, $input, null ),
			'activate' => array( ThemeAction::ACTIVATE, $input, null ),
			'rollback' => array( ThemeAction::ROLLBACK, $input, null ),
		);
	}

	/**
	 * @dataProvider invalid_input_provider
	 *
	 * @param string               $action Action selected by the ability.
	 * @param array<string, mixed> $input Invalid input.
	 */
	public function test_it_refuses_urls_paths_and_unknown_fields( string $action, array $input ): void {
		$this->expectException( InvalidArgumentException::class );

		ThemeRequest::from_input( $action, $input );
	}

	/**
	 * @return array<string, array{0: string, 1: array<string, mixed>}>
	 */
	public static function invalid_input_provider(): array {
		$valid = array(
			'target'                    => 'candidate-theme',
			'identity'                  => str_repeat( 'a', 64 ),
			'expected_active_stylesheet' => 'previous-theme',
			'approval_token'            => str_repeat( 'b', 64 ),
		);

		return array(
			'remote URL' => array( ThemeAction::ACTIVATE, array_merge( $valid, array( 'source' => 'https://example.invalid/theme.zip' ) ) ),
			'filesystem path' => array( ThemeAction::ACTIVATE, array_merge( $valid, array( 'target' => '../theme' ) ) ),
			'raw archive field' => array( ThemeAction::INSTALL_UPLOADED_ZIP, array_merge( $valid, array( 'archive' => 'base64' ) ) ),
			'update missing artifact' => array( ThemeAction::UPDATE_UPLOADED_ZIP, array_merge( $valid, array( 'installed_identity' => str_repeat( 'c', 64 ) ) ) ),
			'update missing installed state' => array( ThemeAction::UPDATE_UPLOADED_ZIP, array_merge( $valid, array( 'artifact_id' => str_repeat( 'c', 32 ) ) ) ),
			'update null installed state' => array( ThemeAction::UPDATE_UPLOADED_ZIP, array_merge( $valid, array( 'artifact_id' => str_repeat( 'c', 32 ), 'installed_identity' => null ) ) ),
			'update bad installed state' => array( ThemeAction::UPDATE_UPLOADED_ZIP, array_merge( $valid, array( 'artifact_id' => str_repeat( 'c', 32 ), 'installed_identity' => 'bad' ) ) ),
			'update extra URL' => array( ThemeAction::UPDATE_UPLOADED_ZIP, array_merge( $valid, array( 'artifact_id' => str_repeat( 'c', 32 ), 'installed_identity' => str_repeat( 'd', 64 ), 'url' => 'https://example.invalid' ) ) ),
			'missing local artifact' => array( ThemeAction::INSTALL_UPLOADED_ZIP, $valid ),
			'null local artifact' => array( ThemeAction::INSTALL_UPLOADED_ZIP, array_merge( $valid, array( 'artifact_id' => null ) ) ),
			'integer local artifact' => array( ThemeAction::INSTALL_UPLOADED_ZIP, array_merge( $valid, array( 'artifact_id' => 123 ) ) ),
			'malformed local artifact' => array( ThemeAction::INSTALL_UPLOADED_ZIP, array_merge( $valid, array( 'artifact_id' => 'not-an-artifact' ) ) ),
			'extra field with reversed keys' => array( ThemeAction::ACTIVATE, array_reverse( array_merge( $valid, array( 'source' => 'https://example.invalid/' ) ), true ) ),
			'missing field with reversed keys' => array( ThemeAction::ACTIVATE, array_reverse( array_diff_key( $valid, array( 'target' => true ) ), true ) ),
		);
	}
}
