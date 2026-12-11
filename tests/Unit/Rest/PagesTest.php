<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Rest;

use Aegis\Ads\Frontend\AdsTxt;
use AegisAds\Tests\Support\CoreState;
use AegisAds\Tests\Support\RestState;
use PHPUnit\Framework\TestCase;

final class PagesTest extends TestCase {

	/**
	 * @param array<string, string> $over Settings to change.
	 * @return array<string, string>
	 */
	private function settings( array $over = array() ): array {
		return $over + array(
			'enabled'     => '1',
			'mode'        => 'content',
			'content'     => 'google.com, pub-1, DIRECT',
			'redirect'    => '',
			'app_enabled' => '1',
			'app_content' => 'app.example, 1, DIRECT',
		);
	}

	public function test_ads_txt_serves_the_written_lines(): void {
		$this->assertSame(
			array(
				'type' => 'text',
				'body' => 'google.com, pub-1, DIRECT',
			),
			AdsTxt::resolve( '/ads.txt', $this->settings() )
		);
	}

	public function test_ads_txt_stays_out_of_the_way_when_off_or_for_other_paths(): void {
		$this->assertNull( AdsTxt::resolve( '/ads.txt', $this->settings( array( 'enabled' => '0' ) ) ) );
		$this->assertNull( AdsTxt::resolve( '/robots.txt', $this->settings() ) );
		$this->assertNull( AdsTxt::resolve( '/app-ads.txt', $this->settings( array( 'app_enabled' => '0' ) ) ) );
	}

	public function test_app_ads_txt_has_its_own_content(): void {
		$this->assertSame( 'app.example, 1, DIRECT', AdsTxt::resolve( '/app-ads.txt', $this->settings() )['body'] );
	}

	public function test_redirect_mode_redirects_to_an_https_network_url(): void {
		$answer = AdsTxt::resolve(
			'/ads.txt',
			$this->settings(
				array(
					'mode'     => 'redirect',
					'redirect' => 'https://adstxt.network.example/site/ads.txt',
				)
			)
		);

		$this->assertSame(
			array(
				'type' => 'redirect',
				'url'  => 'https://adstxt.network.example/site/ads.txt',
			),
			$answer
		);
	}

	public function test_redirect_mode_without_a_usable_target_falls_back_to_the_content(): void {
		foreach ( array( '', 'http://insecure.example/ads.txt', 'ftp://x.example/ads.txt', 'https://example.test/ads.txt', 'https://EXAMPLE.test/ads.txt/' ) as $target ) {
			$answer = AdsTxt::resolve(
				'/ads.txt',
				$this->settings(
					array(
						'mode'     => 'redirect',
						'redirect' => $target,
					)
				)
			);

			$this->assertSame( 'text', $answer['type'], $target );
		}
	}

	public function test_redirect_targets_are_https_and_never_this_sites_own_ads_txt(): void {
		$this->assertSame( 'https://net.example/a.txt', AdsTxt::redirect_target( 'https://net.example/a.txt' ) );
		$this->assertSame( 'https://example.test/other.txt', AdsTxt::redirect_target( 'https://example.test/other.txt' ) );
		$this->assertSame( '', AdsTxt::redirect_target( 'https://example.test/ads.txt' ) );
		$this->assertSame( '', AdsTxt::redirect_target( 'http://net.example/a.txt' ) );
		$this->assertSame( '', AdsTxt::redirect_target( 'javascript:alert(1)' ) );
		$this->assertSame( '', AdsTxt::redirect_target( '' ) );
	}

	public function test_owner_and_manager_lines_are_added_from_their_fields(): void {
		$body = AdsTxt::resolve(
			'/ads.txt',
			$this->settings(
				array(
					'owner_domain'    => 'owner.example',
					'manager_domain'  => 'agency.example',
					'manager_country' => 'DE',
				)
			)
		)['body'];

		$this->assertSame( "google.com, pub-1, DIRECT
OWNERDOMAIN=owner.example
MANAGERDOMAIN=agency.example, DE
", $body );
		$this->assertSame( '', AdsTxt::validate( $body ) ? 'problems' : '' );
	}

	public function test_a_line_typed_by_hand_is_not_added_twice(): void {
		$body = AdsTxt::compose( "OWNERDOMAIN=mine.example
", array( 'owner_domain' => 'other.example' ) );

		$this->assertSame( "OWNERDOMAIN=mine.example
", $body );
		$this->assertSame( "x.example, 1, DIRECT", AdsTxt::compose( 'x.example, 1, DIRECT', array() ) );
	}

	public function test_domains_and_countries_are_cleaned(): void {
		$this->assertSame( 'example.com', AdsTxt::clean_domain( ' HTTPS://Example.com/path?x=1 ' ) );
		$this->assertSame( 'sub.example.co.uk', AdsTxt::clean_domain( 'sub.example.co.uk:8080' ) );
		$this->assertSame( '', AdsTxt::clean_domain( 'not a domain' ) );
		$this->assertSame( '', AdsTxt::clean_domain( 'localhost' ) );
		$this->assertSame( 'US', AdsTxt::clean_country( ' us ' ) );
		$this->assertSame( '', AdsTxt::clean_country( 'USA' ) );
	}

	public function test_a_manager_country_needs_a_manager_domain(): void {
		RestState::reset();

		$saved = AdsTxt::save( array( 'manager_country' => 'FR' ) );
		$this->assertSame( '', $saved['manager_country'] );

		$saved = AdsTxt::save( array( 'manager_domain' => 'agency.example', 'manager_country' => 'fr' ) );
		$this->assertSame( 'FR', $saved['manager_country'] );
	}

	public function test_the_ownership_lines_are_checked(): void {
		$this->assertSame( array(), AdsTxt::validate( "OWNERDOMAIN=owner.example
MANAGERDOMAIN=agency.example, DE
CONTACT=mailto:a@b.example
" ) );

		$messages = array_column( AdsTxt::validate( "OWNERDOMAIN=owner.example
OWNERDOMAIN=other.example
OWNERDOMAIN=not a domain
MANAGERDOMAIN=a.example, GERMANY
" ), 'line' );
		$this->assertSame( array( 2, 3, 4 ), $messages );
	}

	public function test_each_save_keeps_the_version_it_replaces(): void {
		RestState::reset();
		CoreState::reset();

		AdsTxt::save( array( 'content' => 'first.example, 1, DIRECT' ) );
		$this->assertSame( array(), AdsTxt::history(), 'Nothing to keep before the first real save.' );

		AdsTxt::save( array( 'content' => 'second.example, 2, DIRECT' ) );
		AdsTxt::save( array( 'content' => 'second.example, 2, DIRECT' ) );
		AdsTxt::save( array( 'content' => 'third.example, 3, DIRECT', 'owner_domain' => 'owner.example' ) );

		$history = AdsTxt::history();

		$this->assertCount( 2, $history );
		$this->assertSame( 'second.example, 2, DIRECT', $history[0]['settings']['content'] );
		$this->assertSame( 'first.example, 1, DIRECT', $history[1]['settings']['content'] );
	}

	public function test_history_keeps_only_the_last_ten(): void {
		RestState::reset();
		CoreState::reset();

		for ( $i = 0; $i <= 14; $i++ ) {
			AdsTxt::save( array( 'content' => 'v' . $i . '.example, 1, DIRECT' ) );
		}

		$history = AdsTxt::history();

		$this->assertCount( AdsTxt::HISTORY_LIMIT, $history );
		$this->assertSame( 'v13.example, 1, DIRECT', $history[0]['settings']['content'] );
	}

	public function test_saving_returns_what_was_stored_and_drops_unsafe_redirects(): void {
		RestState::reset();

		$saved = AdsTxt::save(
			array(
				'enabled'  => '1',
				'mode'     => 'redirect',
				'redirect' => 'http://net.example/ads.txt',
				'content'  => 'google.com, pub-1, DIRECT',
			)
		);

		$this->assertSame( '1', $saved['enabled'] );
		$this->assertSame( 'redirect', $saved['mode'] );
		$this->assertSame( '', $saved['redirect'] );
		$this->assertSame( $saved, get_option( AdsTxt::OPTION ) );
		$this->assertSame( 'https://net.example/ads.txt', AdsTxt::save( array( 'redirect' => 'https://net.example/ads.txt' ) )['redirect'] );
	}
}
