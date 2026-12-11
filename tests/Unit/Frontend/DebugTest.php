<?php
declare(strict_types=1);

namespace Aegis\Ads\Tests\Unit\Frontend;

use Aegis\Ads\Frontend\Debug;
use PHPUnit\Framework\TestCase;

final class DebugTest extends TestCase {

	private function facts( array $over = array() ): array {
		return $over + array(
			'allowed'  => true,
			'suppress' => '',
			'mismatch' => '',
			'hook_ok'  => true,
			'hook_ran' => null,
			'ad'       => 'ok',
			'printed'  => true,
		);
	}

	private function placement( array $over = array() ): array {
		return $over + array(
			'enabled' => '1',
			'ad'      => 'ad:5',
			'hook'    => 'wp_footer',
			'type'    => 'hook',
		);
	}

	public function test_shown_when_printed(): void {
		$this->assertSame( 'shown', Debug::decide( $this->placement(), $this->facts() )['status'] );
	}

	public function test_off_and_no_ad(): void {
		$this->assertSame( 'off', Debug::decide( $this->placement( array( 'enabled' => '0' ) ), $this->facts() )['status'] );
		$this->assertSame( 'No ad is chosen.', Debug::decide( $this->placement( array( 'ad' => '' ) ), $this->facts() )['reason'] );
	}

	public function test_page_suppression_wins_over_targeting(): void {
		$r = Debug::decide( $this->placement(), $this->facts( array( 'allowed' => false, 'suppress' => '404', 'mismatch' => 'users' ) ) );

		$this->assertSame( 'skipped', $r['status'] );
		$this->assertStringContainsString( 'error pages', $r['reason'] );
	}

	public function test_targeting_reason(): void {
		$r = Debug::decide( $this->placement(), $this->facts( array( 'mismatch' => 'page_type', 'printed' => false ) ) );

		$this->assertStringContainsString( 'page types', $r['reason'] );
	}

	public function test_ad_states(): void {
		$this->assertStringContainsString( 'no longer exists', Debug::decide( $this->placement(), $this->facts( array( 'ad' => 'missing' ) ) )['reason'] );
		$this->assertStringContainsString( 'paused', Debug::decide( $this->placement(), $this->facts( array( 'ad' => 'blocked' ) ) )['reason'] );
	}

	public function test_hook_that_never_ran_names_the_hook(): void {
		$r = Debug::decide( $this->placement( array( 'hook' => 'my_theme_hook' ) ), $this->facts( array( 'hook_ran' => false, 'printed' => false ) ) );

		$this->assertStringContainsString( 'my_theme_hook', $r['reason'] );
	}

	public function test_not_printed_fallback_and_groups(): void {
		$this->assertStringContainsString( 'Nothing was printed', Debug::decide( $this->placement(), $this->facts( array( 'printed' => false ) ) )['reason'] );
		$this->assertSame( 'group', Debug::decide( $this->placement( array( 'ad' => 'group:a' ) ), $this->facts( array( 'ad' => 'group', 'printed' => false ) ) )['status'] );
		$this->assertStringContainsString( 'RSS', Debug::decide( $this->placement( array( 'type' => 'rss' ) ), $this->facts( array( 'printed' => false ) ) )['reason'] );
	}

	public function test_unknown_code_is_returned_as_is(): void {
		$this->assertSame( 'zzz', Debug::label( 'zzz' ) );
	}
}
