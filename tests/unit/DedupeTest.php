<?php
namespace Factchecker\Tests;

use Factchecker\Display\Dedupe;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/DedupeWpStubs.php';

final class DedupeTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
		Dedupe::reset();
		$GLOBALS['fc_dedupe_front_page'] = true;
	}

	private function on(): void {
		update_option( Dedupe::OPTION, true );
	}

	/**
	 * A block instance as WordPress hands it to the filters.
	 *
	 * @param string              $name    Block name.
	 * @param array<string,mixed> $attrs   Attributes.
	 * @param array<string,mixed> $context Context.
	 */
	private function block( string $name = 'core/query', array $attrs = array( 'className' => 'fc-dedupe' ), array $context = array() ): object {
		return (object) array(
			'parsed_block' => array(
				'blockName' => $name,
				'attrs'     => $attrs,
			),
			'context'      => $context,
		);
	}

	/**
	 * The post template inside a query block, as render_block_context builds it.
	 *
	 * @param object $query Query block.
	 */
	private function template( object $query ): object {
		return $this->block( 'core/post-template', array(), Dedupe::context( array( 'queryId' => 1 ), array(), $query ) );
	}

	public function test_the_feature_is_off_by_default(): void {
		$this->assertFalse( Dedupe::enabled() );
		$this->assertFalse( Dedupe::participates( $this->block() ), 'a marked block does nothing while the feature is off' );
		$this->assertSame( array( 'posts_per_page' => 5 ), Dedupe::query_vars( array( 'posts_per_page' => 5 ), $this->template( $this->block() ) ) );
	}

	public function test_the_mark_is_the_additional_css_class_of_a_query_block(): void {
		$this->assertTrue( Dedupe::marked( array( 'blockName' => 'core/query', 'attrs' => array( 'className' => 'wide fc-dedupe' ) ) ) );
		$this->assertFalse( Dedupe::marked( array( 'blockName' => 'core/query', 'attrs' => array( 'className' => 'wide' ) ) ) );
		$this->assertFalse( Dedupe::marked( array( 'blockName' => 'core/query' ) ) );
		$this->assertFalse( Dedupe::marked( array( 'blockName' => 'core/group', 'attrs' => array( 'className' => 'fc-dedupe' ) ) ), 'only query blocks take part' );
		$this->assertFalse( Dedupe::marked( array( 'blockName' => 'core/query', 'attrs' => array( 'className' => 'fc-dedupe-wide' ) ) ), 'a longer class name is not the mark' );
	}

	public function test_only_the_start_page_takes_part(): void {
		$this->on();
		$this->assertTrue( Dedupe::participates( $this->block() ) );
		$GLOBALS['fc_dedupe_front_page'] = false;
		$this->assertFalse( Dedupe::participates( $this->block() ), 'archives and the search keep their posts' );
	}

	public function test_the_mark_reaches_the_own_query_of_the_block(): void {
		$this->on();
		$marked   = $this->template( $this->block() );
		$unmarked = $this->template( $this->block( 'core/query', array( 'className' => 'wide' ) ) );
		$this->assertTrue( $marked->context[ Dedupe::CONTEXT ] );
		$this->assertArrayNotHasKey( Dedupe::CONTEXT, $unmarked->context, 'an unmarked query block hands nothing down' );
	}

	public function test_earlier_blocks_keep_their_posts_and_later_blocks_fill_up_again(): void {
		$this->on();
		$lead   = $this->block();
		$latest = $this->block();

		$this->assertArrayNotHasKey( 'post__not_in', Dedupe::query_vars( array( 'posts_per_page' => 3 ), $this->template( $lead ) ), 'the first block keeps every post' );

		Dedupe::collect( '<ul><li class="wp-block-post post-11 post type-post">Lead</li><li class="wp-block-post post-12">Next</li></ul>', $lead->parsed_block );
		$this->assertSame( array( 11, 12 ), Dedupe::shown() );

		$second = Dedupe::query_vars( array( 'posts_per_page' => 3 ), $this->template( $latest ) );
		$this->assertSame( array( 11, 12 ), $second['post__not_in'] );
		$this->assertSame( 3, $second['posts_per_page'], 'the block keeps its own length and fills free places from its own query' );

		Dedupe::collect( '<li class="wp-block-post post-12">again</li><li class="wp-block-post post-13">new</li>', $latest->parsed_block );
		$this->assertSame( array( 11, 12, 13 ), Dedupe::shown(), 'a post stays once in the list' );
	}

	public function test_unmarked_blocks_neither_exclude_nor_collect(): void {
		$this->on();
		$plain = $this->block( 'core/query', array( 'className' => 'wide' ) );
		Dedupe::collect( '<li class="wp-block-post post-11">Lead</li>', $this->block()->parsed_block );

		$this->assertSame( array( 'posts_per_page' => 5 ), Dedupe::query_vars( array( 'posts_per_page' => 5 ), $this->template( $plain ) ), 'an unmarked query block is left alone' );

		Dedupe::collect( '<li class="wp-block-post post-99">other</li>', $plain->parsed_block );
		$this->assertSame( array( 11 ), Dedupe::shown(), 'the output of an unmarked block is not collected' );
	}

	public function test_an_existing_post__not_in_is_kept(): void {
		$this->assertSame(
			array( 'post__not_in' => array( 3, 11, 12 ) ),
			Dedupe::exclude( array( 'post__not_in' => array( '3', 11 ) ), array( 11, 12 ) )
		);
		$this->assertSame( array( 'posts_per_page' => 5 ), Dedupe::exclude( array( 'posts_per_page' => 5 ), array() ) );
	}

	public function test_only_post_ids_are_read_from_the_markup(): void {
		$html = '<div class="wp-block-query"><ul>'
			. '<li class="wp-block-post post-41 post type-post status-publish"><a href="https://site.example/?p=43">one</a></li>'
			. '<li class="wp-block-post post-42 format-standard">two</li>'
			. '</ul><article id="post-44" class="post type-post">three</article>'
			. '<p class="post-4-not-a-mark">note</p><p class="type-post">four</p></div>';
		$this->assertSame( array( 41, 42, 44 ), Dedupe::rendered( $html ) );
	}

	public function test_sanitize_gives_a_boolean(): void {
		$this->assertTrue( Dedupe::sanitize( '1' ) );
		$this->assertFalse( Dedupe::sanitize( '0' ) );
		$this->assertFalse( Dedupe::sanitize( null ) );
	}
}
