<?php

declare(strict_types=1);

namespace KilnMcp\Tests\Unit;

use KilnMcp\Infrastructure\WordPress\ThemeNativeBackupGuard;
use PHPUnit\Framework\TestCase;

final class ThemeNativeBackupGuardTest extends TestCase {
	public function test_it_refuses_backup_collisions_and_unsafe_entries(): void {
		$root = sys_get_temp_dir() . '/kiln-backup-guard-' . bin2hex( random_bytes( 8 ) );
		self::assertTrue( mkdir( $root ) );
		$parent = $root . '/upgrade-temp-backup';
		$themes = $parent . '/themes';
		$target = $themes . '/example';
		try {
			self::assertFalse( ThemeNativeBackupGuard::collides( $root, 'example' ) );
			self::assertTrue( ThemeNativeBackupGuard::collides( $root, '../example' ) );
			self::assertTrue( mkdir( $parent ) );
			self::assertTrue( mkdir( $themes ) );
			self::assertTrue( mkdir( $target ) );
			self::assertTrue( ThemeNativeBackupGuard::collides( $root, 'example' ) );
			self::assertTrue( rmdir( $target ) );
			self::assertTrue( symlink( 'missing', $target ) );
			self::assertTrue( ThemeNativeBackupGuard::collides( $root, 'example' ) );
			self::assertTrue( unlink( $target ) );
			self::assertTrue( rmdir( $themes ) );
			file_put_contents( $themes, 'not a directory' );
			self::assertTrue( ThemeNativeBackupGuard::collides( $root, 'example' ) );
		} finally {
			if ( is_link( $target ) || is_file( $target ) ) {
				unlink( $target );
			} elseif ( is_dir( $target ) ) {
				rmdir( $target );
			}
			if ( is_link( $themes ) || is_file( $themes ) ) {
				unlink( $themes );
			} elseif ( is_dir( $themes ) ) {
				rmdir( $themes );
			}
			if ( is_dir( $parent ) ) {
				rmdir( $parent );
			}
			rmdir( $root );
		}
	}
}
