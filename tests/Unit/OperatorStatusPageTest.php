<?php

declare(strict_types=1);

namespace KilnMcp\Tests\Unit;

use KilnMcp\Infrastructure\WordPress\OperatorStatusPage;
use PHPUnit\Framework\TestCase;

final class OperatorStatusPageTest extends TestCase {
	public function test_it_reports_only_the_fixed_supported_compatibility_contract(): void {
		$statuses = OperatorStatusPage::statuses( '0.1.0-dev', '8.2.24', true, true, '0.7.1' );

		self::assertSame(
			array(
				array(
					'label' => 'Kiln MCP',
					'state' => 'ready',
					'value' => '0.1.0-dev',
				),
				array(
					'label' => 'PHP runtime',
					'state' => 'ready',
					'value' => '8.2.24',
				),
				array(
					'label' => 'WordPress Abilities API',
					'state' => 'ready',
					'value' => 'available',
				),
				array(
					'label' => 'Official MCP Adapter',
					'state' => 'ready',
					'value' => '0.7.1',
				),
			),
			$statuses,
		);
	}

	public function test_it_fails_closed_for_an_absent_or_incompatible_dependency_without_sensitive_diagnostics(): void {
		$statuses = OperatorStatusPage::statuses( '0.1.0-dev', '8.1.27', false, false, null );
		$encoded  = serialize( $statuses );

		self::assertSame( 'blocked', $statuses[1]['state'] );
		self::assertSame( 'blocked', $statuses[2]['state'] );
		self::assertSame( 'blocked', $statuses[3]['state'] );
		self::assertSame( 'not detected', $statuses[3]['value'] );
		self::assertStringNotContainsString( 'password', strtolower( $encoded ) );
		self::assertStringNotContainsString( 'http://', strtolower( $encoded ) );
		self::assertStringNotContainsString( 'https://', strtolower( $encoded ) );
		self::assertStringNotContainsString( '/var/', strtolower( $encoded ) );
	}
	public function test_theme_file_status_reports_policy_and_permission_without_claiming_write_access(): void {
		self::assertSame( 'Kiln is in read-only mode; theme file changes are disabled.', OperatorStatusPage::theme_file_status( true, false, false, null )['value'] );
		self::assertSame( 'WordPress policy disables file modifications.', OperatorStatusPage::theme_file_status( false, false, false, null )['value'] );
		self::assertSame( 'Your WordPress account cannot update themes.', OperatorStatusPage::theme_file_status( false, true, false, null )['value'] );

		$direct = OperatorStatusPage::theme_file_status( false, true, true, 'direct' );
		self::assertSame( 'check', $direct['state'] );
		self::assertStringContainsString( 'still depends', $direct['value'] );

		$other = OperatorStatusPage::theme_file_status( false, true, true, 'ssh2:secret@host.example/path' );
		self::assertSame( 'blocked', $other['state'] );
		self::assertSame( 'blocked', OperatorStatusPage::theme_file_status( false, true, true, 'direct', true )['state'] );
		self::assertStringNotContainsString( 'secret', serialize( $other ) );
		self::assertStringNotContainsString( 'host.example', serialize( $other ) );
		self::assertSame( $other, OperatorStatusPage::theme_file_status( false, true, true, null ) );
	}

}
