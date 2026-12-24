<?php
declare( strict_types=1 );

namespace {
	if ( ! class_exists( 'WP_Widget' ) ) {
		/** Minimal stand-in for the WordPress widget base class. */
		class WP_Widget { // phpcs:ignore
			public function __construct( public string $id_base = '', public string $name = '', public array $widget_options = array() ) {}

			public function get_field_id( string $field ): string {
				return 'widget-' . $field;
			}

			public function get_field_name( string $field ): string {
				return 'widget[' . $field . ']';
			}
		}
	}

	if ( ! function_exists( 'register_widget' ) ) {
		function register_widget( $widget ) { // phpcs:ignore
			$GLOBALS['aegis_ads_test_widgets'][] = $widget;
		}
	}
}

namespace AegisAds\Tests\Unit\Serving {

	use Aegis\Ads\Widgets\AdWidget;
	use AegisAds\Tests\Support\ServingState;
	use AegisAds\Tests\Support\ServingTestCase;

	/**
	 * The legacy widget prints what the shortcode prints.
	 */
	final class AdWidgetTest extends ServingTestCase {

		private function show( array $instance, array $args = array( 'before_widget' => '<aside>', 'after_widget' => '</aside>' ) ): string {
			ob_start();
			( new AdWidget() )->widget( $args, $instance );

			return (string) ob_get_clean();
		}

		public function test_it_prints_the_same_markup_as_the_shortcode(): void {
			ServingState::ad( 7, array( 'type' => 'html', 'html' => '<b>AD7</b>' ) );

			$html = $this->show( array( 'ad' => 7, 'group' => '' ) );

			$this->assertStringStartsWith( '<aside><div class="aegis-ad', $html );
			$this->assertStringContainsString( '<b>AD7</b>', $html );
			$this->assertStringEndsWith( '</aside>', $html );
			$this->assertStringContainsString( 'data-placement="manual"', $html, 'The same placement name the shortcode uses.' );
		}

		public function test_an_empty_choice_prints_nothing_not_even_the_widget_area(): void {
			$this->assertSame( '', $this->show( array( 'ad' => 0, 'group' => '' ) ) );
			$this->assertSame( '', $this->show( array() ) );
		}

		public function test_saving_keeps_one_choice(): void {
			$widget = new AdWidget();

			$this->assertSame( array( 'ad' => 12, 'group' => '' ), $widget->update( array( 'choice' => '12' ), array() ) );
			$this->assertSame( array( 'ad' => 0, 'group' => 'g_abc' ), $widget->update( array( 'choice' => 'group:g_abc' ), array() ) );
			$this->assertSame( array( 'ad' => 0, 'group' => 'gabc' ), $widget->update( array( 'choice' => 'group:G<abc>' ), array() ), 'A group id is cleaned like the shortcode cleans it.' );
			$this->assertSame( array( 'ad' => 0, 'group' => '' ), $widget->update( array( 'choice' => 'junk' ), array() ) );
		}

		public function test_it_registers_itself_on_widgets_init(): void {
			AdWidget::register();

			$this->assertSame( AdWidget::class, end( $GLOBALS['aegis_ads_test_widgets'] ) );
		}
	}
}
