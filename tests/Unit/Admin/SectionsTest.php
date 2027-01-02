<?php
declare(strict_types=1);

namespace Aegis\Ads\Tests\Unit\Admin;

use Aegis\Ads\Admin\App;
use Aegis\Ads\Admin\SettingsPage;
use PHPUnit\Framework\TestCase;

final class SectionsTest extends TestCase {

	public function test_ids_are_unique_and_overview_comes_first(): void {
		$ids = array_column( App::sections(), 'id' );

		$this->assertSame( 'overview', $ids[0] );
		$this->assertSame( $ids, array_values( array_unique( $ids ) ) );
	}

	public function test_every_settings_section_is_listed(): void {
		$ids = array_column( App::sections(), 'id' );

		foreach ( array_keys( SettingsPage::sections() ) as $key ) {
			$this->assertContains( 'settings-' . $key, $ids );
		}
	}

	public function test_every_section_has_a_label_and_a_group_except_overview(): void {
		foreach ( App::sections() as $section ) {
			$this->assertNotSame( '', $section['label'] );
			$this->assertSame( 'overview' === $section['id'], '' === $section['group'] );
		}
	}

	public function test_the_screen_uses_the_dash_frame(): void {
		$screens = ( new App() )->shell_screens( array() );

		$this->assertSame( 'dash', $screens[ App::PAGE ]['frame'] );
		$this->assertSame( App::sections(), $screens[ App::PAGE ]['sections'] );
	}
}
