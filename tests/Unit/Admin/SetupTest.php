<?php
declare(strict_types=1);

namespace Aegis\Ads\Tests\Unit\Admin;

use Aegis\Ads\Admin\Setup;
use PHPUnit\Framework\TestCase;

final class SetupTest extends TestCase {

	public function test_detects_plugins_by_folder(): void {
		$found = Setup::detect_from(
			array( 'complianz-gdpr/complianz.php', 'woocommerce/woocommerce.php', 'advanced-ads/advanced-ads.php', 'hello/hello.php' ),
			'ca-pub-1'
		);

		$this->assertSame( 'ca-pub-1', $found['adsense'] );
		$this->assertSame( 'complianz', $found['consent'][0]['setting'] );
		$this->assertSame( 'woocommerce', $found['shop'][0]['plugin'] );
		$this->assertSame( 'advanced-ads', $found['ads'][0]['plugin'] );
		$this->assertSame( array(), $found['membership'] );
	}

	public function test_pro_folder_counts_as_the_plugin(): void {
		$found = Setup::detect_from( array( 'advanced-ads-pro/advanced-ads-pro.php' ), '' );

		$this->assertSame( 'advanced-ads', $found['ads'][0]['plugin'] );
	}

	public function test_consent_suggestion(): void {
		$none = Setup::suggest_consent( Setup::detect_from( array(), '' ) );
		$this->assertSame( array( 'mode' => 'off', 'cmp' => 'auto' ), $none );

		$cmp = Setup::suggest_consent( Setup::detect_from( array( 'cookiebot/cookiebot.php' ), '' ) );
		$this->assertSame( array( 'mode' => 'wait', 'cmp' => 'cookiebot' ), $cmp );
	}
}
