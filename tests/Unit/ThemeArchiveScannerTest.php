<?php

declare(strict_types=1);

namespace KilnMcp\Tests\Unit;

use KilnMcp\Capability\ThemeManagement\ThemeArchiveScanner;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class ThemeArchiveScannerTest extends TestCase {
	/** @var array<int, string> */
	private array $archives = array();

	protected function tearDown(): void {
		foreach ( $this->archives as $archive ) {
			if ( is_file( $archive ) ) {
				unlink( $archive );
			}
		}
	}

	public function test_it_allows_a_small_normal_theme_archive(): void {
		$archive = $this->archive(
			array(
				'fixture-theme/style.css' => '/* Theme Name: Fixture */',
				'fixture-theme/functions.php' => '<?php add_action( "after_setup_theme", "fixture_setup" );',
			)
		);

		self::assertNull( ThemeArchiveScanner::rejection_reason( $archive ) );
	}

	public function test_it_accepts_explicit_directory_entries_but_rejects_unsafe_directories(): void {
		$normal = $this->archive( array( 'fixture-theme/' => '', 'fixture-theme/style.css' => '/* Theme Name: Fixture */' ) );
		$unsafe = $this->archive( array( 'fixture-theme/../' => '', 'fixture-theme/style.css' => '/* Theme Name: Fixture */' ) );

		self::assertNull( ThemeArchiveScanner::rejection_reason( $normal ) );
		self::assertSame( 'archive_path', ThemeArchiveScanner::rejection_reason( $unsafe ) );
	}

	public function test_theme_target_requires_one_matching_root_and_style_header(): void {
		$valid = $this->archive( array( 'fixture-theme/' => '', 'fixture-theme/style.css' => '/* Theme Name: Fixture */' ) );
		$other = $this->archive( array( 'fixture-theme/style.css' => '/* Theme Name: Fixture */', 'other/index.php' => '<?php' ) );
		$flat  = $this->archive( array( 'style.css' => '/* Theme Name: Fixture */' ) );

		self::assertTrue( ThemeArchiveScanner::matches_theme_target( $valid, 'fixture-theme' ) );
		self::assertFalse( ThemeArchiveScanner::matches_theme_target( $valid, 'other' ) );
		self::assertFalse( ThemeArchiveScanner::matches_theme_target( $other, 'fixture-theme' ) );
		self::assertFalse( ThemeArchiveScanner::matches_theme_target( $flat, 'fixture-theme' ) );
	}

	public function test_it_refuses_path_traversal_and_unsupported_executables_without_disclosure(): void {
		$traversal = $this->archive( array( '../escape.php' => '<?php echo "x";' ) );
		$binary    = $this->archive( array( 'fixture-theme/run.sh' => '#!/bin/sh' ) );

		self::assertSame( 'archive_path', ThemeArchiveScanner::rejection_reason( $traversal ) );
		self::assertSame( 'archive_file_type', ThemeArchiveScanner::rejection_reason( $binary ) );
	}

	public function test_it_refuses_high_risk_php_with_a_fixed_redacted_reason(): void {
		$archive = $this->archive(
			array(
				'fixture-theme/style.css' => '/* Theme Name: Fixture */',
				'fixture-theme/functions.php' => '<?php eval( $payload );',
			)
		);

		self::assertSame( 'php_high_risk', ThemeArchiveScanner::rejection_reason( $archive ) );
	}

	public function test_it_refuses_a_unix_symlink_member(): void {
		$path = $this->archive(
			array(
				'fixture-theme/style.css' => '/* Theme Name: Fixture */',
				'fixture-theme/link.php' => 'target.php',
			)
		);
		$archive = new ZipArchive();
		self::assertTrue( $archive->open( $path ) );
		self::assertTrue(
			$archive->setExternalAttributesName( 'fixture-theme/link.php', ZipArchive::OPSYS_UNIX, 0120777 << 16 )
		);
		self::assertTrue( $archive->close() );

		self::assertSame( 'archive_link', ThemeArchiveScanner::rejection_reason( $path ) );
	}

	public function test_it_refuses_an_oversized_member(): void {
		$path = $this->archive( array( 'fixture-theme/large.txt' => str_repeat( 'x', 2097153 ) ) );

		self::assertSame( 'archive_limit', ThemeArchiveScanner::rejection_reason( $path ) );
	}

	public function test_it_refuses_excessive_compression_ratio(): void {
		$path = $this->archive( array( 'fixture-theme/repeated.txt' => str_repeat( 'x', 65536 ) ) );

		self::assertSame( 'archive_expansion', ThemeArchiveScanner::rejection_reason( $path ) );
	}

	public function test_it_refuses_more_than_the_maximum_number_of_entries(): void {
		$members = array();
		for ( $i = 0; $i < 2001; ++$i ) {
			$members[ 'fixture-theme/file-' . $i . '.txt' ] = 'x';
		}
		$path = $this->archive( $members );

		self::assertSame( 'archive_limit', ThemeArchiveScanner::rejection_reason( $path ) );
	}

	/**
	 * Creates one disposable ZIP fixture.
	 *
	 * @param array<string, string> $members Member names and contents.
	 * @return string ZIP path.
	 */
	private function archive( array $members ): string {
		if ( ! class_exists( ZipArchive::class ) ) {
			self::markTestSkipped( 'The PHP ZIP extension is required for theme archive scanning.' );
		}

		$path = tempnam( sys_get_temp_dir(), 'kiln-theme-' );
		self::assertNotFalse( $path );
		$this->archives[] = $path;

		$archive = new ZipArchive();
		self::assertTrue( $archive->open( $path, ZipArchive::OVERWRITE ) );
		foreach ( $members as $name => $content ) {
			self::assertTrue( $archive->addFromString( $name, $content ) );
		}
		self::assertTrue( $archive->close() );

		return $path;
	}
}
