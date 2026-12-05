<?php

declare(strict_types=1);

namespace KilnMcp\Tests\Unit;

use KilnMcp\Infrastructure\WordPress\ThemeEffectLock;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ThemeEffectLockTest extends TestCase {
	private mixed $previous_wpdb;

	protected function setUp(): void {
		if ( ! defined( 'DB_NAME' ) ) {
			define( 'DB_NAME', 'kiln_test' );
		}
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
	}

	public function test_contention_fails_closed_and_does_not_run_the_effect(): void {
		$db = new ThemeEffectLockFakeDb();
		$db->acquire = false;
		$GLOBALS['wpdb'] = $db;
		$called = false;

		$result = ThemeEffectLock::run( static function () use ( &$called ): string {
			$called = true;
			return 'unexpected';
		} );

		self::assertNull( $result );
		self::assertFalse( $called );
		self::assertSame( 0, $db->releases );
	}

	public function test_reentrancy_is_refused_and_exception_releases_the_lock(): void {
		$db = new ThemeEffectLockFakeDb();
		$GLOBALS['wpdb'] = $db;
		$result = ThemeEffectLock::run( static function (): string {
			return null === ThemeEffectLock::run( static fn(): string => 'unexpected' ) ? 'ok' : 'failed';
		} );

		self::assertSame( 'ok', $result );
		self::assertSame( 1, $db->releases );

		try {
			ThemeEffectLock::run( static function (): void {
				throw new RuntimeException( 'fixture' );
			} );
			self::fail( 'Expected fixture exception.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'fixture', $error->getMessage() );
		}

		self::assertSame( 2, $db->releases );
		self::assertSame( 'after', ThemeEffectLock::run( static fn(): string => 'after' ) );
	}

	public function test_unverified_release_is_not_reported_as_success(): void {
		$db = new ThemeEffectLockFakeDb();
		$db->release = false;
		$GLOBALS['wpdb'] = $db;

		self::assertNull( ThemeEffectLock::run( static fn(): string => 'effect-finished' ) );
	}
}

final class ThemeEffectLockFakeDb extends \wpdb {
	public bool $acquire = true;
	public bool $release = true;
	public int $releases = 0;

	public function get_var( ?string $query = null, int $x = 0, int $y = 0 ): mixed {
		if ( is_string( $query ) && str_contains( $query, 'GET_LOCK' ) ) {
			return $this->acquire ? '1' : '0';
		}

		++$this->releases;
		return $this->release ? '1' : '0';
	}
}
