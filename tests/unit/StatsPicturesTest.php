<?php

namespace Factchecker\Tests;

use Factchecker\Stats\Pictures;
use PHPUnit\Framework\TestCase;

/**
 * W9: image shares and estimated cost per AI image (#116, P19-15).
 */
final class StatsPicturesTest extends TestCase {

	private function image( string $kind, string $provider = '', string $model = '' ): array {
			return array(
				'kind'     => $kind,
				'provider' => $provider,
				'model'    => $model,
			);
	}

	public function test_counts_all_kinds_and_hides_shares_below_the_minimum(): void {
			$figures = Pictures::figures(
				array(
					$this->image( 'source' ),
					$this->image( 'source' ),
					$this->image( 'ai', 'fal', 'm' ),
					$this->image( 'default' ),
				)
			);
			$this->assertSame( 4, $figures['total'] );
			$this->assertSame( 2, $figures['kinds']['source'] );
			$this->assertSame( 1, $figures['kinds']['ai'] );
			$this->assertNull( $figures['shares']['source'] );
	}

	public function test_shares_from_twenty_images(): void {
			$images = array();
		for ( $i = 0; $i < 10; $i++ ) {
				$images[] = $this->image( 'source' );
		}
		for ( $i = 0; $i < 6; $i++ ) {
				$images[] = $this->image( 'ai', 'fal', 'm' );
		}
		for ( $i = 0; $i < 4; $i++ ) {
				$images[] = $this->image( 'default' );
		}
			$figures = Pictures::figures( $images, array( 'fal' => array( 'm' => 0.5 ) ) );
			$this->assertEqualsWithDelta( 0.5, $figures['shares']['source'], 0.0001 );
			$this->assertEqualsWithDelta( 0.3, $figures['shares']['ai'], 0.0001 );
			$this->assertEqualsWithDelta( 0.2, $figures['shares']['default'], 0.0001 );
	}

	public function test_ai_cost_keeps_known_and_unknown_apart(): void {
			$figures = Pictures::figures(
				array(
					$this->image( 'ai', 'fal', 'm' ),
					$this->image( 'ai', 'fal', 'm' ),
					$this->image( 'ai', 'fal', 'other' ),
				),
				array( 'fal' => array( 'm' => 0.5 ) )
			);
			$this->assertSame( 3, $figures['ai']['images'] );
			$this->assertSame( 2, $figures['ai']['known'] );
			$this->assertSame( 1, $figures['ai']['unknown'] );
			$this->assertEqualsWithDelta( 1.0, $figures['ai']['cost'], 1e-9 );
			$this->assertEqualsWithDelta( 0.5, $figures['ai']['per_image'], 1e-9 );
			$this->assertSame( 'fal', $figures['providers'][0]['provider'] );
			$this->assertSame( 2, $figures['providers'][0]['images'] );
			$this->assertSame( 0, $figures['providers'][1]['known'] );
	}

	public function test_provider_fallback_price_is_used(): void {
			$figures = Pictures::figures(
				array( $this->image( 'ai', 'openai-image', 'custom-model' ) ),
				array( 'openai-image' => array( '' => 0.02 ) )
			);
			$this->assertEqualsWithDelta( 0.02, $figures['ai']['cost'], 1e-9 );
	}

	public function test_unknown_price_gives_no_cost(): void {
			$figures = Pictures::figures( array( $this->image( 'ai', 'fal', 'm' ) ) );
			$this->assertNull( $figures['ai']['cost'] );
			$this->assertNull( $figures['ai']['per_image'] );
	}

	public function test_unknown_kind_counts_as_other(): void {
			$figures = Pictures::figures( array( $this->image( 'manual' ) ) );
			$this->assertSame( 1, $figures['kinds']['other'] );
	}
}
