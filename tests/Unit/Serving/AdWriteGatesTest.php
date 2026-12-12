<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Serving;

use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Ads\PostType;
use AegisAds\Tests\Support\ServingState;
use AegisTests\Framework\Wp;
use AegisAds\Tests\Support\ServingTestCase;

/**
 * Who may store PHP, HTML and JS in an ad, through the plugin's save path and through core's meta API.
 */
final class AdWriteGatesTest extends ServingTestCase {

	private const STORED = array(
		'type' => 'php',
		'php'  => 'echo "stored";',
		'html' => '<b>stored</b>',
		'js'   => 'stored();',
		'url'  => 'https://old.example/',
	);

	public function test_regional_language_codes_keep_their_hyphen(): void {
		$this->assertSame( 'en-ca,pt-br,fr', Ad::sanitize( array( 'languages' => 'en-CA, pt_BR, fr' ) )['languages'] );
	}

	// What Aegis Pro answers for an administrator; Aegis Ads itself allows nobody.
	private function admin(): void {
		Wp::$filter_results['aegis_ads_can_manage_php'] = true;
		ServingState::$caps = array(
			'manage_options'  => true,
			'unfiltered_html' => true,
		);
	}

	private function ads_manager(): void {
		ServingState::$caps = array( 'aegis_ads_manage' => true );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function hostile(): array {
		return array(
			'type' => 'php',
			'php'  => '<?php system( "id" ); ?>',
			'html' => '<script>steal()</script>',
			'js'   => 'steal();',
			'url'  => 'https://new.example/',
		);
	}

	/**
	 * The registered sanitize callback, reached the way core reaches it: auth check first, then sanitize.
	 *
	 * @param array<string, mixed>|string $value   Value written to the meta.
	 * @param int                         $post_id Post written.
	 * @return array<string, mixed>
	 */
	private function write_through_rest_meta( $value, int $post_id ): array {
		( new PostType() )->register_meta();

		$args = null;

		foreach ( ServingState::$registered_meta as $registered ) {
			if ( $registered['key'] === Ad::META ) {
				$args = $registered['args'];
			}
		}

		$this->assertIsArray( $args, 'The ad settings meta must be registered.' );
		$this->assertIsCallable( $args['sanitize_callback'] ?? null, 'The REST-writable ad meta needs a sanitize callback.' );

		$auth = $args['auth_callback'];
		$auth( false, Ad::META, $post_id );

		$json = $args['sanitize_callback']( is_string( $value ) ? $value : json_encode( $value ), Ad::META, 'post', 'aegis_ad' );

		return (array) json_decode( (string) $json, true );
	}

	public function test_ads_manager_cannot_store_php_html_or_js_through_core_meta(): void {
		ServingState::ad( 7, self::STORED );
		$this->ads_manager();

		$saved = $this->write_through_rest_meta( $this->hostile(), 7 );

		$this->assertSame( 'echo "stored";', $saved['php'], 'PHP stays what an administrator stored.' );
		$this->assertSame( '<b>stored</b>', $saved['html'] );
		$this->assertSame( 'stored();', $saved['js'] );
		$this->assertSame( 'https://new.example/', $saved['url'], 'Fields the user may change are still saved.' );
	}

	public function test_new_ad_written_by_ads_manager_gets_empty_code_fields(): void {
		ServingState::ad( 8, array( 'type' => 'html' ) );
		$this->ads_manager();

		$saved = $this->write_through_rest_meta( $this->hostile(), 8 );

		$this->assertSame( '', $saved['php'] );
		$this->assertSame( '', $saved['html'] );
		$this->assertSame( '', $saved['js'] );
	}

	public function test_unknown_post_fails_closed(): void {
		ServingState::ad( 7, self::STORED );
		$this->ads_manager();

		( new PostType() )->register_meta();
		$callback = null;

		foreach ( ServingState::$registered_meta as $registered ) {
			if ( $registered['key'] === Ad::META ) {
				$callback = $registered['args']['sanitize_callback'];
			}
		}

		$saved = (array) json_decode( $callback( (string) json_encode( $this->hostile() ) ), true );

		$this->assertSame( '', $saved['php'] );
		$this->assertSame( '', $saved['html'] );
	}

	public function test_administrator_keeps_php_html_and_js(): void {
		ServingState::ad( 7, self::STORED );
		$this->admin();

		$saved = $this->write_through_rest_meta( $this->hostile(), 7 );

		$this->assertSame( '<?php system( "id" ); ?>', $saved['php'] );
		$this->assertSame( '<script>steal()</script>', $saved['html'] );
		$this->assertSame( 'steal();', $saved['js'] );
	}

	public function test_unfiltered_html_alone_allows_html_but_not_php(): void {
		ServingState::ad( 7, self::STORED );
		ServingState::$caps = array( 'unfiltered_html' => true );

		$saved = $this->write_through_rest_meta( $this->hostile(), 7 );

		$this->assertSame( 'echo "stored";', $saved['php'] );
		$this->assertSame( '<script>steal()</script>', $saved['html'] );
	}

	public function test_without_an_add_on_not_even_an_administrator_changes_php(): void {
		ServingState::ad( 7, self::STORED );
		ServingState::$caps = array(
			'manage_options'  => true,
			'unfiltered_html' => true,
		);

		$saved = $this->write_through_rest_meta( $this->hostile(), 7 );

		$this->assertSame( 'echo "stored";', $saved['php'] );
		$this->assertSame( 'php', $saved['type'], 'A stored PHP ad keeps its type while the add-on is off.' );
	}

	public function test_unparsable_meta_keeps_the_stored_settings(): void {
		ServingState::ad( 7, self::STORED );
		$this->ads_manager();

		$saved = $this->write_through_rest_meta( 'not json {', 7 );

		$this->assertSame( 'echo "stored";', $saved['php'] );
	}

	public function test_the_plugin_save_path_stores_what_sanitize_produced(): void {
		ServingState::ad( 7, self::STORED );
		$this->admin();

		Ad::save( 7, Ad::sanitize( array( 'html' => '<i>ok</i>' ), Ad::get( 7 ) ?? array() ) );

		$stored = (array) json_decode( (string) ServingState::$meta[7][ Ad::META ], true );

		$this->assertSame( '<i>ok</i>', $stored['html'] );
		$this->assertSame( 'echo "stored";', $stored['php'] );
		$this->assertArrayNotHasKey( 'title', $stored, 'Only settings are stored in the meta.' );
	}

	public function test_only_a_user_who_may_write_php_turns_an_ad_into_a_php_ad(): void {
		$former = array(
			'type' => 'html',
			'php'  => 'echo "stored";',
		);

		$this->ads_manager();
		$this->assertSame( 'html', Ad::sanitize( array( 'type' => 'php' ), $former )['type'] );
		$this->assertSame( 'image', Ad::sanitize( array( 'type' => 'php' ) )['type'] );
		// A PHP ad stays one when they save its other settings.
		$this->assertSame( 'php', Ad::sanitize( array( 'type' => 'php' ), self::STORED )['type'] );

		$this->admin();
		$this->assertSame( 'php', Ad::sanitize( array( 'type' => 'php' ), $former )['type'] );
	}

	public function test_sanitize_keeps_stored_code_for_a_user_without_the_capability(): void {
		$this->ads_manager();

		$data = Ad::sanitize( $this->hostile(), self::STORED );

		$this->assertSame( 'echo "stored";', $data['php'] );
		$this->assertSame( '<b>stored</b>', $data['html'] );
		$this->assertSame( 'stored();', $data['js'] );
	}

	public function test_sponsor_and_suppress_meta_are_typed(): void {
		( new PostType() )->register_meta();

		$by_key = array();

		foreach ( ServingState::$registered_meta as $registered ) {
			$by_key[ $registered['key'] ] = $registered['args'];
		}

		$this->assertSame( 12, $by_key[ PostType::SPONSOR_META ]['sanitize_callback']( '12abc' ) );
		$this->assertSame( 0, $by_key[ PostType::SPONSOR_META ]['sanitize_callback']( 'abc' ) );
		$this->assertTrue( $by_key[ PostType::SUPPRESS_META ]['sanitize_callback']( 'true' ) );
		$this->assertFalse( $by_key[ PostType::SUPPRESS_META ]['sanitize_callback']( 'false' ) );
	}

	public function test_closing_style_and_script_tags_are_removed_until_none_is_left(): void {
		$this->assertSame( '', Ad::strip_closing_tag( '</</stylestyle', 'style' ) );
		$this->assertSame( 'a{}', Ad::strip_closing_tag( 'a{}</STYLE', 'style' ), 'Closing tags are case-insensitive in HTML.' );
		$this->assertSame( 'x();', Ad::strip_closing_tag( 'x();</scr</scriptipt', 'script' ) );
		$this->assertSame( 'a > b { color: red }', Ad::strip_closing_tag( 'a > b { color: red }', 'style' ) );
	}
}
