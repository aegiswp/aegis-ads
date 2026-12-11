<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Core;

use Aegis\Ads\Settings;
use AegisAds\Tests\Support\CoreState;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * What Settings::save() stores: list fields, decimals, minimums, and the Looker token.
 */
final class SettingsTest extends TestCase {

	protected function setUp(): void {
		CoreState::reset();
		$this->forget_cache();
		Settings::take_new_token();
	}

	protected function tearDown(): void {
		$this->forget_cache();
		CoreState::reset();
	}

	private function forget_cache(): void {
		( new ReflectionProperty( Settings::class, 'cache' ) )->setValue( null, null );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function stored(): array {
		return CoreState::$options[ Settings::OPTION ];
	}

	public function test_list_fields_accept_the_comma_joined_string_the_screen_posts(): void {
		Settings::save(
			array(
				'hide_roles'          => 'editor, Author,,',
				'suppress_post_types' => 'page',
				'suppress_categories' => '3,0,7,x',
				'suppress_tags'       => '',
			)
		);

		$this->assertSame( array( 'editor', 'author' ), $this->stored()['hide_roles'] );
		$this->assertSame( array( 'page' ), $this->stored()['suppress_post_types'] );
		$this->assertSame( array( 3, 7 ), $this->stored()['suppress_categories'], 'Category IDs are integers; zero and junk are dropped.' );
		$this->assertSame( array(), $this->stored()['suppress_tags'], 'An empty list clears the setting.' );
	}

	public function test_list_fields_accept_arrays(): void {
		Settings::save( array( 'hide_roles' => array( 'editor', 'shop_manager' ) ) );

		$this->assertSame( array( 'editor', 'shop_manager' ), $this->stored()['hide_roles'] );
	}

	/**
	 * @dataProvider scaling_values
	 */
	public function test_mobile_scaling_keeps_its_decimals( $posted, float $expected ): void {
		Settings::save( array( 'mobile_scaling' => $posted ) );

		$this->assertSame( $expected, $this->stored()['mobile_scaling'] );
	}

	/**
	 * @return array<string, array{0: mixed, 1: float}>
	 */
	public static function scaling_values(): array {
		return array(
			'one and a half' => array( '1.5', 1.5 ),
			'half'           => array( '0.5', 0.5 ),
			'whole number'   => array( '3', 3.0 ),
			'negative'       => array( '-2', 0.0 ),
			'not a number'   => array( 'abc', 0.0 ),
			'rounded'        => array( '1.2345', 1.23 ),
		);
	}

	public function test_mobile_scaling_default_is_still_two(): void {
		$this->assertSame( 2, Settings::defaults()['mobile_scaling'] );
	}

	public function test_retention_and_max_height_minimums_are_enforced_on_the_server(): void {
		Settings::save(
			array(
				'retention'        => '5',
				'max_height_value' => '10',
			)
		);

		$this->assertSame( 30, $this->stored()['retention'] );
		$this->assertSame( 50, $this->stored()['max_height_value'] );

		Settings::save(
			array(
				'retention'        => '90',
				'max_height_value' => '800',
			)
		);

		$this->assertSame( 90, $this->stored()['retention'] );
		$this->assertSame( 800, $this->stored()['max_height_value'] );
	}

	public function test_looker_token_is_created_encrypted_and_shown_once(): void {
		Settings::save( array( 'looker' => '1' ) );

		$new = Settings::take_new_token();

		$this->assertNotSame( '', $new );
		$this->assertStringStartsWith( 'aegis-enc:v1:', CoreState::$options[ Settings::TOKEN_OPTION ] );
		$this->assertStringNotContainsString( $new, CoreState::$options[ Settings::TOKEN_OPTION ] );
		$this->assertSame( $new, Settings::looker_token() );
		$this->assertSame( '', Settings::take_new_token(), 'The plain token is handed out once.' );
		$this->assertStringNotContainsString( $new, Settings::looker_token_mask() );
	}

	public function test_a_later_save_keeps_the_same_token(): void {
		Settings::save( array( 'looker' => '1' ) );
		$first = Settings::take_new_token();

		Settings::save( array( 'label' => '0' ) );

		$this->assertSame( $first, Settings::looker_token() );
		$this->assertSame( '', Settings::take_new_token() );
	}

	public function test_a_posted_token_cannot_replace_the_stored_one(): void {
		Settings::save( array( 'looker' => '1' ) );
		$first = Settings::take_new_token();

		Settings::save(
			array(
				'looker'       => '1',
				'looker_token' => 'weak',
			)
		);
		Settings::save( array( 'looker_token' => Settings::looker_token_mask() ) );

		$this->assertSame( $first, Settings::looker_token() );
	}

	public function test_rotating_replaces_the_token(): void {
		Settings::save( array( 'looker' => '1' ) );
		$first = Settings::take_new_token();

		Settings::save( array( 'looker' => '1' ), true );
		$second = Settings::take_new_token();

		$this->assertNotSame( '', $second );
		$this->assertNotSame( $first, $second );
		$this->assertSame( $second, Settings::looker_token() );
	}

	public function test_a_plain_text_token_from_an_earlier_version_still_works_and_is_encrypted_on_the_next_save(): void {
		CoreState::$options[ Settings::OPTION ] = array(
			'looker'       => '1',
			'looker_token' => 'legacyplaintexttoken',
		);

		$this->assertSame( 'legacyplaintexttoken', Settings::looker_token() );

		Settings::save( array( 'label' => '1' ) );

		$this->assertStringStartsWith( 'aegis-enc:v1:', CoreState::$options[ Settings::TOKEN_OPTION ] );
		$this->assertSame( 'legacyplaintexttoken', Settings::looker_token() );
		$this->assertSame( '', Settings::take_new_token(), 'Re-encrypting is not a new token.' );
		$this->assertSame( '', $this->stored()['looker_token'], 'The token leaves the autoloaded settings.' );
	}

	public function test_a_token_is_never_stored_in_plain_text_when_encryption_is_unavailable(): void {
		CoreState::$encrypt_works = false;

		Settings::save( array( 'looker' => '1' ) );

		$this->assertSame( '', CoreState::$options[ Settings::TOKEN_OPTION ] );
		$this->assertSame( '', Settings::take_new_token(), 'A token that was not stored is not shown.' );
		$this->assertSame( '', Settings::looker_token() );
	}
}
