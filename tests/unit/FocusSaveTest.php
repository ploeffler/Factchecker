<?php
namespace {
	require_once __DIR__ . '/Support/UpdaterWpStubs.php';

	if ( ! function_exists( 'get_term_meta' ) ) {
		function get_term_meta( $id, $key = '', $single = false ) {
			return $GLOBALS['fc_test_term_meta'][ $id ][ $key ] ?? '';
		}
	}
	if ( ! function_exists( 'update_term_meta' ) ) {
		function update_term_meta( $id, $key, $value ) {
			$GLOBALS['fc_test_term_meta'][ $id ][ $key ] = $value;
			return true;
		}
	}
	if ( ! function_exists( 'wp_unslash' ) ) {
		function wp_unslash( $value ) {
			return $value;
		}
	}
	if ( ! function_exists( 'sanitize_textarea_field' ) ) {
		function sanitize_textarea_field( $value ) {
			return trim( strip_tags( (string) $value ) );
		}
	}
	if ( ! function_exists( 'esc_url_raw' ) ) {
		function esc_url_raw( $url ) {
			return (string) $url;
		}
	}
}

namespace Factchecker\Tests {

	use Factchecker\Focus\Focus;
	use PHPUnit\Framework\TestCase;

	final class FocusSaveTest extends TestCase {
		private const META = array(
			'fc_image_url' => 'https://example.org/bild.jpg',
			'fc_from'      => '2026-01-01',
			'fc_to'        => '2026-12-31',
			'fc_status'    => 'closed',
			'fc_rules'     => "Ukraine\nKiew",
			'fc_auto'      => '1',
		);

		protected function setUp(): void {
			factchecker_test_reset();
			$_POST                        = array();
			$GLOBALS['fc_test_term_meta'] = array( 7 => self::META );
			$GLOBALS['fc_wp']['can']         = true;
		}

		protected function tearDown(): void {
			$_POST = array();
		}

		/** REST, WP-CLI, quick edit and code update a term without the fields of the term form. */
		public function test_an_update_without_the_term_form_keeps_all_fields(): void {
			Focus::save( 7 );
			$this->assertSame( self::META, $GLOBALS['fc_test_term_meta'][7] );

			$_POST = array( 'name' => 'Ukraine' );
			Focus::save( 7 );
			$this->assertSame( self::META, $GLOBALS['fc_test_term_meta'][7] );
		}

		public function test_the_term_form_saves_and_clears_fields(): void {
			$_POST = array(
				'fc_image_url' => '',
				'fc_from'      => '',
				'fc_to'        => '',
				'fc_status'    => 'running',
				'fc_rules'     => '',
			);
			Focus::save( 7 );
			$this->assertSame(
				array(
					'fc_image_url' => '',
					'fc_from'      => '',
					'fc_to'        => '',
					'fc_status'    => 'running',
					'fc_rules'     => '',
					'fc_auto'      => '0',
				),
				$GLOBALS['fc_test_term_meta'][7]
			);
		}
	}
}
