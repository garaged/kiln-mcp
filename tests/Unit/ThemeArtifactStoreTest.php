<?php

declare(strict_types=1);

namespace KilnMcp\Tests\Unit;

use KilnMcp\Infrastructure\WordPress\ThemeArtifactStore;
use PHPUnit\Framework\TestCase;

final class ThemeArtifactStoreTest extends TestCase {
	public function test_non_http_upload_is_refused(): void {
		$path = tempnam( sys_get_temp_dir(), 'kiln-upload-' );
		self::assertNotFalse( $path );
		try {
			self::assertNull( ( new ThemeArtifactStore() )->retain( $path ) );
			self::assertFileExists( $path );
		} finally {
			unlink( $path );
		}
	}
}
