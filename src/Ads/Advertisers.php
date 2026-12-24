<?php
/**
 * Advertisers and their campaigns.
 *
 * @package Aegis\Ads\Ads
 */

declare( strict_types=1 );

namespace Aegis\Ads\Ads;

use WP_Error;
use WP_Term;
use function absint;
use function esc_url_raw;
use function get_term;
use function get_term_meta;
use function get_terms;
use function is_wp_error;
use function preg_match;
use function sanitize_email;
use function sanitize_text_field;
use function sanitize_textarea_field;
use function update_term_meta;
use function wp_get_attachment_image_url;
use function wp_insert_term;
use function wp_update_term;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Advertisers are terms; campaigns are terms that point at an advertiser.
 */
final class Advertisers {

	/**
	 * Advertiser fields stored as term meta.
	 *
	 * @var array<string, string>
	 */
	private const ADVERTISER_FIELDS = array(
		'url'     => 'url',
		'email'   => 'email',
		'logo_id' => 'int',
		'notes'   => 'textarea',
		// WordPress user ID for the customer who buys packages. 0 means none.
		'user'    => 'int',
	);

	/**
	 * Campaign fields stored as term meta.
	 *
	 * @var array<string, string>
	 */
	private const CAMPAIGN_FIELDS = array(
		'advertiser' => 'int',
		'start'      => 'date',
		'end'        => 'date',
		'goal_type'  => 'goal',
		'goal'       => 'int',
		'budget'     => 'text',
		'notes'      => 'textarea',
	);

	/**
	 * All advertisers.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function advertisers(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => PostType::ADVERTISER,
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);

		return is_wp_error( $terms ) ? array() : array_map( array( self::class, 'advertiser' ), $terms );
	}

	/**
	 * All campaigns.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function campaigns(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => PostType::CAMPAIGN,
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);

		return is_wp_error( $terms ) ? array() : array_map( array( self::class, 'campaign' ), $terms );
	}

	/**
	 * Advertiser shape.
	 *
	 * @param WP_Term $term Term.
	 * @return array<string, mixed>
	 */
	public static function advertiser( WP_Term $term ): array {
		$data = array(
			'id'   => (int) $term->term_id,
			'name' => $term->name,
		);

		foreach ( self::ADVERTISER_FIELDS as $key => $type ) {
			$value        = get_term_meta( $term->term_id, '_aegis_ads_' . $key, true );
			$data[ $key ] = $type === 'int' ? absint( $value ) : (string) $value;
		}

		$data['logo'] = $data['logo_id'] ? (string) wp_get_attachment_image_url( (int) $data['logo_id'], 'medium' ) : '';

		return $data;
	}

	/**
	 * Campaign shape.
	 *
	 * @param WP_Term $term Term.
	 * @return array<string, mixed>
	 */
	public static function campaign( WP_Term $term ): array {
		$data = array(
			'id'   => (int) $term->term_id,
			'name' => $term->name,
		);

		foreach ( self::CAMPAIGN_FIELDS as $key => $type ) {
			$value        = get_term_meta( $term->term_id, '_aegis_ads_' . $key, true );
			$data[ $key ] = $type === 'int' ? absint( $value ) : (string) $value;
		}

		if ( $data['goal_type'] === '' ) {
			$data['goal_type'] = 'none';
		}

		$data['report'] = ReportLinks::token( (int) $term->term_id ) !== '';

		return $data;
	}

	/**
	 * Advertiser by ID.
	 *
	 * @param int $id Term ID.
	 * @return array<string, mixed>|null
	 */
	public static function get_advertiser( int $id ): ?array {
		$term = $id ? get_term( $id, PostType::ADVERTISER ) : null;

		return $term instanceof WP_Term ? self::advertiser( $term ) : null;
	}

	/**
	 * Campaign by ID.
	 *
	 * @param int $id Term ID.
	 * @return array<string, mixed>|null
	 */
	public static function get_campaign( int $id ): ?array {
		$term = $id ? get_term( $id, PostType::CAMPAIGN ) : null;

		return $term instanceof WP_Term ? self::campaign( $term ) : null;
	}

	/**
	 * Create or update an advertiser.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @param int                  $id    Term ID, or 0 to create.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function save_advertiser( array $input, int $id = 0 ) {
		return self::save_term( PostType::ADVERTISER, self::ADVERTISER_FIELDS, $input, $id );
	}

	/**
	 * Create or update a campaign.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @param int                  $id    Term ID, or 0 to create.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function save_campaign( array $input, int $id = 0 ) {
		return self::save_term( PostType::CAMPAIGN, self::CAMPAIGN_FIELDS, $input, $id );
	}

	/**
	 * Save a term and its meta.
	 *
	 * @param string                $taxonomy Taxonomy.
	 * @param array<string, string> $fields   Field types.
	 * @param array<string, mixed>  $input    Fields.
	 * @param int                   $id       Term ID, or 0 to create.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function save_term( string $taxonomy, array $fields, array $input, int $id ) {
		$name = sanitize_text_field( (string) ( $input['name'] ?? '' ) );

		if ( $id ) {
			if ( ! get_term( $id, $taxonomy ) instanceof WP_Term ) {
				return new WP_Error( 'aegis_ads_not_found', __( 'That item no longer exists.', 'aegis-ads' ), array( 'status' => 404 ) );
			}

			$result = $name !== '' ? wp_update_term( $id, $taxonomy, array( 'name' => $name ) ) : array( 'term_id' => $id );
		} else {
			if ( $name === '' ) {
				return new WP_Error( 'aegis_ads_name', __( 'Enter a name.', 'aegis-ads' ), array( 'status' => 400 ) );
			}

			// Term names must be unique: "New advertiser", then "New advertiser 2", and so on.
			$base = $name;

			$n = 2;

			while ( $n < 100 && term_exists( $name, $taxonomy ) ) {
				$name = $base . ' ' . $n;
				++$n;
			}

			$result = wp_insert_term( $name, $taxonomy );
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$term_id = (int) $result['term_id'];

		foreach ( $fields as $key => $type ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}

			$value = $input[ $key ];

			switch ( $type ) {
				case 'int':
					$value = absint( $value );
					break;
				case 'url':
					$value = esc_url_raw( (string) $value );
					break;
				case 'email':
					$value = sanitize_email( (string) $value );
					break;
				case 'date':
					$value = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $value ) ? (string) $value : '';
					break;
				case 'goal':
					$value = in_array( $value, array( 'none', 'impressions', 'clicks' ), true ) ? $value : 'none';
					break;
				case 'textarea':
					$value = sanitize_textarea_field( (string) $value );
					break;
				default:
					$value = sanitize_text_field( (string) $value );
			}

			update_term_meta( $term_id, '_aegis_ads_' . $key, $value );
		}

		$term = get_term( $term_id, $taxonomy );

		return $taxonomy === PostType::ADVERTISER ? self::advertiser( $term ) : self::campaign( $term );
	}

	/**
	 * Whether a campaign runs today (no dates = always).
	 *
	 * @param array<string, mixed> $campaign Campaign.
	 */
	public static function campaign_running( array $campaign ): bool {
		$today = current_time( 'Y-m-d' );

		if ( $campaign['start'] !== '' && $today < $campaign['start'] ) {
			return false;
		}

		return ! ( $campaign['end'] !== '' && $today > $campaign['end'] );
	}
}
