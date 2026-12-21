<?php
namespace Factchecker\Tests;

use Factchecker\Focus\Menu;
use PHPUnit\Framework\TestCase;

final class FocusMenuTest extends TestCase {

	private function item( int $id, string $url, string $type = 'custom', int $order = 1 ): object {
		return (object) array(
			'ID'               => $id,
			'db_id'            => $id,
			'menu_item_parent' => '0',
			'title'            => 'Item ' . $id,
			'url'              => $url,
			'type'             => $type,
			'menu_order'       => $order,
			'classes'          => array(),
		);
	}

	private function entries(): array {
		return array(
			array( 'id' => 5, 'name' => 'Wahl', 'url' => 'https://example.com/schwerpunkt/wahl/' ),
			array( 'id' => 9, 'name' => 'Krieg', 'url' => 'https://example.com/schwerpunkt/krieg/' ),
			array( 'id' => 2, 'name' => 'Klima', 'url' => 'https://example.com/schwerpunkt/klima/' ),
		);
	}

	public function test_menu_without_marker_is_unchanged(): void {
		$items = array( $this->item( 1, 'https://example.com/' ), $this->item( 2, '#', 'custom' ) );
		$this->assertSame( $items, Menu::expand( $items, $this->entries() ) );
	}

	public function test_marker_gets_the_topics_as_sub_entries_in_the_given_order(): void {
		$items = array( $this->item( 1, 'https://example.com/' ), $this->item( 7, Menu::MARKER, 'custom', 2 ), $this->item( 3, 'https://example.com/ueber/', 'custom', 3 ) );
		$out   = Menu::expand( $items, $this->entries() );
		$this->assertCount( 6, $out );
		$this->assertSame( array( 1, 7 ), array( $out[0]->ID, $out[1]->ID ) );
		$this->assertSame( '#', $out[1]->url, 'The parent is no longer the marker.' );
		$this->assertSame( array( 'Wahl', 'Krieg', 'Klima' ), array( $out[2]->title, $out[3]->title, $out[4]->title ) );
		foreach ( array( 2, 3, 4 ) as $i ) {
			$this->assertSame( '7', $out[ $i ]->menu_item_parent );
			$this->assertSame( 'fc_focus', $out[ $i ]->object );
		}
		$this->assertSame( 'https://example.com/schwerpunkt/wahl/', $out[2]->url );
		$this->assertSame( 3, $out[5]->ID );
		$this->assertCount( 3, array_unique( array( $out[2]->ID, $out[3]->ID, $out[4]->ID ) ), 'Unique ids.' );
		$this->assertSame( Menu::MARKER, $items[1]->url, 'The cached item is not changed.' );
	}

	public function test_marker_without_running_topics_is_hidden(): void {
		$items = array( $this->item( 1, 'https://example.com/' ), $this->item( 7, Menu::MARKER ) );
		$out   = Menu::expand( $items, array() );
		$this->assertCount( 1, $out );
		$this->assertSame( 1, $out[0]->ID );
	}

	public function test_only_custom_links_with_the_marker_count(): void {
		$this->assertFalse( Menu::is_marker( $this->item( 1, Menu::MARKER, 'post_type' ) ) );
		$this->assertTrue( Menu::is_marker( $this->item( 1, ' ' . Menu::MARKER . ' ' ) ) );
	}

	public function test_limit(): void {
		$this->assertCount( 2, Menu::limit( $this->entries(), 2 ) );
		$this->assertCount( 3, Menu::limit( $this->entries(), 0 ) );
		$this->assertCount( 3, Menu::limit( $this->entries(), 10 ) );
	}

	public function test_two_markers_get_distinct_ids(): void {
		$items = array( $this->item( 7, Menu::MARKER ), $this->item( 8, Menu::MARKER ) );
		$ids   = array_map( static fn( $i ) => $i->ID, Menu::expand( $items, $this->entries() ) );
		$this->assertSame( count( $ids ), count( array_unique( $ids ) ) );
	}
}
