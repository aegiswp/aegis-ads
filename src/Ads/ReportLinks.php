<?php
/**
 * Stored advertiser report links.
 *
 * @package Aegis\Ads\Ads
 */

declare( strict_types=1 );

namespace Aegis\Ads\Ads;

use Aegis\Plugin\Integrations\Secrets;
use Aegis\Ads\Ads\PostType;
use function add_query_arg;
use function apply_filters;
use function current_time;
use function delete_term_meta;
use function get_term_meta;
use function get_terms;
use function home_url;
use function update_term_meta;
use function wp_generate_password;
use function wp_salt;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stored advertiser report links. Free code, so a link can be revoked and sold
 * campaigns can be handled without Aegis Pro; showing the report is the Pro part.
 */
final class ReportLinks {

	/**
	 * Term meta holding a campaign's report token, encrypted.
	 */
	public const META = '_aegis_ads_report_token';

	/**
	 * Term meta holding the keyed hash a link is looked up by.
	 */
	public const HASH_META = '_aegis_ads_report_hash';

	/**
	 * Term meta holding the day the link was made, as Y-m-d.
	 */
	public const ISSUED_META = '_aegis_ads_report_issued';

	/**
	 * Days a link keeps working after its campaign ends.
	 */
	public const GRACE_DAYS = 90;

	/**
	 * Days a link works when its campaign has no end date.
	 */
	public const OPEN_DAYS = 365;

	/**
	 * Public report URL for a token.
	 *
	 * @param string $token Token.
	 */
	public static function url( string $token ): string {
		return add_query_arg( 'aegis_ad_report', rawurlencode( $token ), home_url( '/' ) );
	}

	/**
	 * Make a new link for a campaign, replacing any other.
	 *
	 * @param int $campaign Campaign term ID.
	 * @return string The token, or '' when it could not be stored encrypted.
	 */
	public static function issue( int $campaign ): string {
		$token = wp_generate_password( 32, false );

		if ( ! self::store( $campaign, $token ) ) {
			return '';
		}

		update_term_meta( $campaign, self::ISSUED_META, current_time( 'Y-m-d' ) );

		return $token;
	}

	/**
	 * Remove a campaign's link.
	 *
	 * @param int $campaign Campaign term ID.
	 */
	public static function revoke( int $campaign ): void {
		foreach ( array( self::META, self::HASH_META, self::ISSUED_META ) as $key ) {
			delete_term_meta( $campaign, $key );
		}
	}

	/**
	 * A campaign's working report address, or '' when it has none or it has expired.
	 *
	 * @param int $campaign Campaign term ID.
	 */
	public static function link_for( int $campaign ): string {
		$token = self::token( $campaign );

		return $token === '' ? '' : self::url( $token );
	}

	/**
	 * A campaign's token in plain text, or '' when it has none or the link has expired.
	 *
	 * @param int $campaign Campaign term ID.
	 */
	public static function token( int $campaign ): string {
		$token = self::stored_token( $campaign );

		return $token === '' || self::expired( $campaign ) ? '' : $token;
	}

	/**
	 * Last day a link works.
	 *
	 * @param string $end    Campaign end as Y-m-d, or ''.
	 * @param string $issued Day the link was made as Y-m-d.
	 */
	public static function last_day( string $end, string $issued ): string {
		$from = $issued;
		$days = self::OPEN_DAYS;

		if ( $end !== '' ) {
			// A link made after the campaign ended gets the full grace period from then.
			$from = $end > $issued ? $end : $issued;
			$days = self::GRACE_DAYS;
		}

		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $from );

		return $date ? $date->modify( '+' . $days . ' days' )->format( 'Y-m-d' ) : '';
	}

	/**
	 * Campaign a token opens, or 0.
	 *
	 * @param string $token Cleaned token.
	 */
	public static function campaign_for( string $token ): int {
		if ( $token === '' ) {
			return 0;
		}

		// The second look-up finds links made before tokens were encrypted.
		foreach ( array(
			self::HASH_META => self::hash( $token ),
			self::META      => $token,
		) as $key => $value ) {
			$terms = get_terms(
				array(
					'taxonomy'   => PostType::CAMPAIGN,
					'hide_empty' => false,
					'number'     => 1,
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'   => $key,
							'value' => $value,
						),
					),
				)
			);

			if ( is_wp_error( $terms ) || ! $terms ) {
				continue;
			}

			$id = (int) $terms[0]->term_id;

			if ( ! hash_equals( self::stored_token( $id ), $token ) || self::expired( $id ) ) {
				return 0;
			}

			if ( $key === self::META ) {
				self::store( $id, $token );
			}

			return $id;
		}

		return 0;
	}

	/**
	 * The stored token in plain text, whatever form it is stored in.
	 *
	 * @param int $campaign Campaign term ID.
	 */
	private static function stored_token( int $campaign ): string {
		$stored = (string) get_term_meta( $campaign, self::META, true );

		if ( $stored === '' || ! class_exists( Secrets::class ) ) {
			return '';
		}

		return Secrets::is_encrypted( $stored ) ? Secrets::decrypt( $stored ) : $stored;
	}

	/**
	 * Save a token encrypted, with its look-up hash. A token is never written in plain text.
	 *
	 * @param int    $campaign Campaign term ID.
	 * @param string $token    Plain token.
	 */
	private static function store( int $campaign, string $token ): bool {
		if ( ! class_exists( Secrets::class ) ) {
			return false;
		}

		$sealed = Secrets::encrypt( $token );

		if ( ! Secrets::is_encrypted( $sealed ) ) {
			return false;
		}

		update_term_meta( $campaign, self::META, $sealed );
		update_term_meta( $campaign, self::HASH_META, self::hash( $token ) );

		return true;
	}

	/**
	 * Keyed hash of a token.
	 *
	 * @param string $token Plain token.
	 */
	private static function hash( string $token ): string {
		return hash_hmac( 'sha256', $token, wp_salt( 'auth' ) );
	}

	/**
	 * Whether a campaign's link is past its last day. A link with no recorded day starts counting today.
	 *
	 * @param int $campaign Campaign term ID.
	 */
	private static function expired( int $campaign ): bool {
		$end    = (string) get_term_meta( $campaign, '_aegis_ads_end', true );
		$issued = (string) get_term_meta( $campaign, self::ISSUED_META, true );

		if ( $issued === '' ) {
			// Links made before expiry existed: count from the campaign end when there is one.
			$issued = $end !== '' ? $end : current_time( 'Y-m-d' );
			update_term_meta( $campaign, self::ISSUED_META, $issued );
		}

		/**
		 * Filters the last day an advertiser report link works.
		 *
		 * @param string $last_day Y-m-d, or '' for no limit.
		 * @param int    $campaign Campaign term ID.
		 */
		$last = (string) apply_filters( 'aegis_ads_report_link_last_day', self::last_day( $end, $issued ), $campaign );

		return $last !== '' && current_time( 'Y-m-d' ) > $last;
	}
}
