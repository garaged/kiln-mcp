<?php

declare(strict_types=1);

namespace KilnMcp\Tests\Unit;

use KilnMcp\Infrastructure\WordPress\InstalledThemeFingerprint;
use PHPUnit\Framework\TestCase;

final class InstalledThemeFingerprintTest extends TestCase {
	private string $directory;

	protected function setUp(): void {
		$this->directory = sys_get_temp_dir() . '/kiln-fingerprint-' . bin2hex( random_bytes( 8 ) );
		self::assertTrue( mkdir( $this->directory ) );
	}

	protected function tearDown(): void {
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $this->directory, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $entry ) {
			if ( ! $entry instanceof \SplFileInfo ) {
				throw new \RuntimeException( 'Unexpected fixture entry.' );
			}
			if ( $entry->isDir() && ! $entry->isLink() ) {
				rmdir( $entry->getPathname() );
			} else {
				unlink( $entry->getPathname() );
			}
		}
		rmdir( $this->directory );
	}

	public function test_identity_tracks_file_bytes_paths_and_empty_directories(): void {
		file_put_contents( $this->directory . '/style.css', 'Version: 1.0' );
		file_put_contents( $this->directory . '/index.php', 'first' );
		$before = InstalledThemeFingerprint::calculate( $this->directory );
		self::assertIsString( $before );
		self::assertSame( $before, InstalledThemeFingerprint::calculate( $this->directory ) );

		file_put_contents( $this->directory . '/index.php', 'other' );
		$changed = InstalledThemeFingerprint::calculate( $this->directory );
		self::assertMatchesRegularExpression( '/\A[a-f0-9]{64}\z/', (string) $changed );
		self::assertNotSame( $before, $changed );

		rename( $this->directory . '/index.php', $this->directory . '/other.php' );
		$renamed = InstalledThemeFingerprint::calculate( $this->directory );
		self::assertNotSame( $changed, $renamed );
		mkdir( $this->directory . '/empty' );
		self::assertNotSame( $renamed, InstalledThemeFingerprint::calculate( $this->directory ) );
	}

	public function test_it_refuses_a_file_larger_than_the_total_limit(): void {
		$handle = fopen( $this->directory . '/large', 'wb' );
		self::assertIsResource( $handle );
		self::assertTrue( ftruncate( $handle, 67108865 ) );
		fclose( $handle );
		self::assertNull( InstalledThemeFingerprint::calculate( $this->directory ) );
	}

	public function test_it_refuses_more_than_the_maximum_number_of_entries(): void {
		for ( $index = 0; $index < 4097; ++$index ) {
			touch( $this->directory . '/file-' . $index );
		}
		self::assertNull( InstalledThemeFingerprint::calculate( $this->directory ) );
	}

	public function test_it_refuses_a_linked_root_directory(): void {
		$link = $this->directory . '-link';
		symlink( $this->directory, $link );
		try {
			self::assertNull( InstalledThemeFingerprint::calculate( $link ) );
		} finally {
			unlink( $link );
		}
	}

	public function test_it_refuses_symbolic_and_hard_links(): void {
		file_put_contents( $this->directory . '/style.css', 'theme' );
		symlink( 'style.css', $this->directory . '/symbolic' );
		self::assertNull( InstalledThemeFingerprint::calculate( $this->directory ) );
		unlink( $this->directory . '/symbolic' );
		link( $this->directory . '/style.css', $this->directory . '/hard' );
		self::assertNull( InstalledThemeFingerprint::calculate( $this->directory ) );
	}
}
