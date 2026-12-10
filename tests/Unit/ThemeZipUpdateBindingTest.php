<?php

declare(strict_types=1);

namespace KilnMcp\Tests\Unit;

use InvalidArgumentException;
use KilnMcp\Capability\ThemeManagement\ThemeZipUpdateBinding;
use PHPUnit\Framework\TestCase;

final class ThemeZipUpdateBindingTest extends TestCase {
	public function test_binding_changes_for_every_exact_component(): void {
		$fields = array( 'theme', str_repeat( 'a', 32 ), str_repeat( 'b', 64 ), str_repeat( 'c', 64 ), 'active' );
		$baseline = ThemeZipUpdateBinding::create( ...$fields );
		self::assertSame( $baseline, ThemeZipUpdateBinding::create( ...$fields ) );
		foreach ( array( 'other', str_repeat( 'd', 32 ), str_repeat( 'e', 64 ), str_repeat( 'f', 64 ), 'other-active' ) as $index => $changed ) {
			$variant = $fields;
			$variant[ $index ] = $changed;
			self::assertNotSame( $baseline, ThemeZipUpdateBinding::create( ...$variant ) );
		}
	}

	public function test_binding_rejects_unbounded_components(): void {
		$this->expectException( InvalidArgumentException::class );
		ThemeZipUpdateBinding::create( '../theme', str_repeat( 'a', 32 ), str_repeat( 'b', 64 ), str_repeat( 'c', 64 ), 'active' );
	}
}
