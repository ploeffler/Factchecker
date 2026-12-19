<?php
namespace Factchecker\Tests;

use Factchecker\Display\EventList;
use Factchecker\Publish\Categories;
use PHPUnit\Framework\TestCase;

final class DisplayTest extends TestCase {

	public function test_backed_counts_claims_with_support(): void {
		$claims = array( (object) array( 'rating' => 'official' ), (object) array( 'rating' => 'contradictory' ), (object) array( 'rating' => 'multiple' ) );
		$this->assertSame( '2/3', EventList::backed( $claims ) );
		$this->assertSame( '', EventList::backed( array() ) );
	}

	public function test_query_args_use_the_filters(): void {
		$args = EventList::query_args( 500, array( 'ressort' => 'politik', 'rating' => 'official', 'country' => 'at' ) );
		$this->assertSame( 50, $args['posts_per_page'] );
		$this->assertSame( 'politik', $args['category_name'] );
		$this->assertSame( Categories::RATING_TAX, $args['tax_query'][0]['taxonomy'] );
		$this->assertSame( 'at', $args['tax_query'][1]['terms'] );
		$plain = EventList::query_args( 5, array( 'ressort' => '', 'rating' => '', 'country' => '' ) );
		$this->assertArrayNotHasKey( 'tax_query', $plain );
		$this->assertArrayNotHasKey( 'category_name', $plain );
	}
}
