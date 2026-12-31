<?php

declare(strict_types=1);

namespace KilnMcp\Tests\Unit;

use InvalidArgumentException;
use KilnMcp\Capability\ThemeManagement\ThemeAction;
use KilnMcp\Capability\ThemeManagement\ThemeApproval;
use KilnMcp\Capability\ThemeManagement\ThemeZipUpdateBinding;
use PHPUnit\Framework\TestCase;

final class ThemeApprovalTest extends TestCase {
	public function test_it_binds_one_approval_to_the_exact_theme_state_and_action(): void {
		$token = str_repeat( 'a', 64 );
		$digest = str_repeat( 'b', 64 );
		$record = ThemeApproval::create( ThemeAction::ACTIVATE, 'candidate-theme', $digest, 'previous-theme', $token, 100 );

		self::assertTrue( ThemeApproval::matches( $record, ThemeAction::ACTIVATE, 'candidate-theme', $digest, 'previous-theme', $token, 101 ) );
		self::assertFalse( ThemeApproval::matches( $record, ThemeAction::UPDATE, 'candidate-theme', $digest, 'previous-theme', $token, 101 ) );
		self::assertFalse( ThemeApproval::matches( $record, ThemeAction::ACTIVATE, 'other-theme', $digest, 'previous-theme', $token, 101 ) );
		self::assertFalse( ThemeApproval::matches( $record, ThemeAction::ACTIVATE, 'candidate-theme', $digest, 'other-theme', $token, 101 ) );
		self::assertFalse( ThemeApproval::matches( $record, ThemeAction::ACTIVATE, 'candidate-theme', $digest, 'previous-theme', $token, 700 ) );
	}

	public function test_uploaded_update_approval_rejects_a_changed_installed_tree_or_archive(): void {
		$token = str_repeat( 'a', 64 );
		$artifact = str_repeat( 'b', 32 );
		$zip = str_repeat( 'c', 64 );
		$installed = str_repeat( 'd', 64 );
		$binding = ThemeZipUpdateBinding::create( 'theme', $artifact, $zip, $installed, 'active' );
		$record = ThemeApproval::create( ThemeAction::UPDATE_UPLOADED_ZIP, 'theme', $binding, 'active', $token, 100 );
		self::assertTrue( ThemeApproval::matches( $record, ThemeAction::UPDATE_UPLOADED_ZIP, 'theme', $binding, 'active', $token, 101 ) );
		$changed_tree = ThemeZipUpdateBinding::create( 'theme', $artifact, $zip, str_repeat( 'e', 64 ), 'active' );
		$changed_zip = ThemeZipUpdateBinding::create( 'theme', $artifact, str_repeat( 'f', 64 ), $installed, 'active' );
		self::assertFalse( ThemeApproval::matches( $record, ThemeAction::UPDATE_UPLOADED_ZIP, 'theme', $changed_tree, 'active', $token, 101 ) );
		self::assertFalse( ThemeApproval::matches( $record, ThemeAction::UPDATE_UPLOADED_ZIP, 'theme', $changed_zip, 'active', $token, 101 ) );
		self::assertFalse( ThemeApproval::matches( $record, ThemeAction::UPDATE, 'theme', $binding, 'active', $token, 101 ) );
	}

	public function test_it_refuses_malformed_or_generic_action_bindings(): void {
		$this->expectException( InvalidArgumentException::class );

		ThemeApproval::create( 'delete', '../theme', 'not-a-digest', 'previous-theme', 'not-a-token', 100 );
	}
}
