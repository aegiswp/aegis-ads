<?php
/**
 * First-run setup: finds what the site already uses and applies the first choices.
 *
 * @package Aegis\Ads
 */

declare(strict_types=1);

namespace Aegis\Ads\Admin;

use Aegis\Ads\Content\Transfer;
use Aegis\Ads\Frontend\AdsTxt;
use Aegis\Ads\Networks\Networks;
use Aegis\Ads\Settings;

use function array_column;
use function array_map;
use function array_merge;
use function count;
use function is_wp_error;
use function trim;
use function get_option;
use function implode;
use function in_array;
use function is_array;
use function str_starts_with;
use function update_option;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The guided setup behind the Ads Manager's first screen.
 */
final class Setup {

	public const OPTION = 'aegis_ads_setup';

	/**
	 * Plugin folders to look for, by group. The value of each is the setting it suggests, where there is one.
	 *
	 * @var array<string, array<string, string>>
	 */
	private const KNOWN = array(
		'consent'    => array(
			'complianz-gdpr'     => 'complianz',
			'cookie-law-info'    => 'cookieyes',
			'cookiebot'          => 'cookiebot',
			'real-cookie-banner' => 'rcb',
			'wp-consent-api'     => 'wpconsent',
		),
		'membership' => array(
			'paid-memberships-pro' => '',
			'memberpress'          => '',
			'restrict-content'     => '',
			'ultimate-member'      => '',
		),
		'shop'       => array(
			'woocommerce' => '',
		),
		'ads'        => array(
			'advanced-ads'           => '',
			'ad-inserter'            => '',
			'quick-adsense-reloaded' => '',
			'wp-quads'               => '',
		),
	);

	/**
	 * Saved state.
	 *
	 * @return array{done: string, profile: string}
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'done'    => ( $stored['done'] ?? '0' ) === '1' ? '1' : '0',
			'profile' => in_array( $stored['profile'] ?? '', array( 'network', 'direct', 'both' ), true ) ? (string) $stored['profile'] : '',
		);
	}

	/**
	 * What the site already has, from its active plugins.
	 *
	 * @param list<string> $plugins    Active plugin files, such as complianz-gdpr/complianz-gpl.php.
	 * @param string       $adsense_id AdSense publisher ID known to this site, or ''.
	 * @return array<string, mixed>
	 */
	public static function detect_from( array $plugins, string $adsense_id ): array {
		$found = array(
			'adsense' => $adsense_id,
		);

		foreach ( self::KNOWN as $group => $folders ) {
			$found[ $group ] = array();

			foreach ( $folders as $folder => $setting ) {
				foreach ( $plugins as $file ) {
					if ( str_starts_with( $file, $folder . '/' ) || str_starts_with( $file, $folder . '-pro/' ) ) {
						$found[ $group ][] = array(
							'plugin'  => $folder,
							'setting' => $setting,
						);
						break;
					}
				}
			}
		}

		return $found;
	}

	/**
	 * What this site has.
	 *
	 * @return array<string, mixed>
	 */
	public static function detect(): array {
		$plugins = array_map( 'strval', (array) get_option( 'active_plugins', array() ) );
		$kit     = get_option( 'googlesitekit_adsense_settings', array() );
		$adsense = (string) Networks::get( 'adsense' )['publisher_id'];

		if ( $adsense === '' && is_array( $kit ) ) {
			$adsense = (string) ( $kit['accountID'] ?? '' );
		}

		return self::detect_from( $plugins, $adsense );
	}

	/**
	 * The consent mode and source to suggest.
	 *
	 * @param array<string, mixed> $found Result of detect().
	 * @return array{mode: string, cmp: string}
	 */
	public static function suggest_consent( array $found ): array {
		$tool = (array) ( $found['consent'][0] ?? array() );

		if ( empty( $tool ) ) {
			return array(
				'mode' => 'off',
				'cmp'  => 'auto',
			);
		}

		return array(
			'mode' => 'wait',
			'cmp'  => (string) ( $tool['setting'] ?: 'auto' ),
		);
	}

	/**
	 * Apply the answers. Returns what was done, for the screen to show.
	 *
	 * @param array<string, mixed> $answers profile, consent, ads_txt, first.
	 * @return array<string, mixed>
	 */
	public static function apply( array $answers ): array {
		$done    = array();
		$profile = in_array( $answers['profile'] ?? '', array( 'network', 'direct', 'both' ), true ) ? (string) $answers['profile'] : 'network';
		$mode    = in_array( $answers['consent'] ?? '', array( 'off', 'wait', 'npa' ), true ) ? (string) $answers['consent'] : 'off';
		$found   = self::detect();
		$suggest = self::suggest_consent( $found );

		// A re-run that keeps the mode leaves the consent tool the site owner picked in Settings.
		if ( $mode !== (string) Settings::get( 'consent' ) ) {
			Settings::save(
				array(
					'consent'     => $mode,
					'consent_cmp' => $mode === 'off' ? 'auto' : $suggest['cmp'],
				)
			);
		}
		$done['consent'] = $mode;

		if ( ! empty( $answers['ads_txt'] ) ) {
			$lines = array_column( Networks::ads_txt_hints()['lines'], 'line' );
			$txt   = AdsTxt::get();

			if ( $lines && $txt['enabled'] !== '1' && trim( $txt['content'] ) === '' ) {
				AdsTxt::save(
					array_merge(
						$txt,
						array(
							'enabled' => '1',
							'content' => implode( "\n", $lines ),
						)
					)
				);
				$done['ads_txt'] = count( $lines );
			}
		}

		if ( ( $answers['first'] ?? '' ) === 'sample' ) {
			$result = Transfer::sample();

			if ( ! is_wp_error( $result ) ) {
				$done['sample'] = $result;
			}
		}

		update_option(
			self::OPTION,
			array(
				'done'    => '1',
				'profile' => $profile,
			),
			false
		);

		return $done;
	}

	/**
	 * Close the wizard without changing anything else.
	 */
	public static function skip(): void {
		update_option(
			self::OPTION,
			array(
				'done'    => '1',
				'profile' => self::get()['profile'],
			),
			false
		);
	}

	/**
	 * What the app needs to draw the wizard.
	 *
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		$found = self::detect();

		return self::get() + array(
			'found'      => $found,
			'suggest'    => self::suggest_consent( $found ),
			'consent'    => (string) Settings::get( 'consent' ),
			'consentCmp' => (string) Settings::get( 'consent_cmp' ),
			'lines'      => array_column( Networks::ads_txt_hints()['lines'], 'line' ),
		);
	}
}
