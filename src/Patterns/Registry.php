<?php
/**
 * Ad section patterns: slots with placeholders, house and sponsor ads, and media kit sections.
 *
 * @package Aegis\Ads\Patterns
 */

declare( strict_types=1 );

namespace Aegis\Ads\Patterns;

use function __;
use function add_action;
use function array_filter;
use function array_map;
use function array_values;
use function explode;
use function get_file_data;
use function glob;
use function register_block_pattern;
use function register_block_pattern_category;
use function trim;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers every file in /patterns while the plugin is active. Section patterns only.
 */
final class Registry {

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'register' ), 9 );
	}

	/**
	 * Pattern categories.
	 *
	 * @return array<string, string>
	 */
	public static function categories(): array {
		return array(
			'aegis-ads-slots'     => __( 'Ads: Ad Slots', 'aegis-ads' ),
			'aegis-ads-creatives' => __( 'Ads: Block Ads', 'aegis-ads' ),
			'aegis-ads-media-kit' => __( 'Ads: Media Kit', 'aegis-ads' ),
		);
	}

	/**
	 * Register categories and patterns.
	 */
	public function register(): void {
		foreach ( self::categories() as $slug => $label ) {
			register_block_pattern_category( $slug, array( 'label' => $label ) );
		}

		$files = glob( \Aegis\Ads\DIR . 'patterns/*.php' );

		foreach ( $files ? $files : array() as $file ) {
			$this->register_file( $file );
		}
	}

	/**
	 * Register one pattern file from its header.
	 *
	 * @param string $file Absolute path.
	 */
	private function register_file( string $file ): void {
		$headers = get_file_data(
			$file,
			array(
				'title'         => 'Title',
				'slug'          => 'Slug',
				'categories'    => 'Categories',
				'description'   => 'Description',
				'keywords'      => 'Keywords',
				'viewportWidth' => 'Viewport Width',
			)
		);

		$title = trim( (string) $headers['title'] );
		$slug  = trim( (string) $headers['slug'] );

		if ( $title === '' || $slug === '' ) {
			return;
		}

		$list = static fn ( string $value ): array => array_values( array_filter( array_map( 'trim', explode( ',', $value ) ) ) );

		$properties = array(
			'title'    => $title,
			'filePath' => $file,
		);

		foreach ( array( 'categories', 'keywords' ) as $key ) {
			if ( trim( (string) $headers[ $key ] ) !== '' ) {
				$properties[ $key ] = $list( (string) $headers[ $key ] );
			}
		}

		if ( trim( (string) $headers['description'] ) !== '' ) {
			$properties['description'] = trim( (string) $headers['description'] );
		}

		if ( trim( (string) $headers['viewportWidth'] ) !== '' ) {
			$properties['viewportWidth'] = (int) $headers['viewportWidth'];
		}

		register_block_pattern( $slug, $properties );
	}
}
