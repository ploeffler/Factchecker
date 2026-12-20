<?php
namespace Factchecker\Tests;

use Factchecker\Publish\Approvals;
use Factchecker\Publish\Rights;
use PHPUnit\Framework\TestCase;

final class ApprovalsTest extends TestCase {
	protected function setUp(): void {
		factchecker_test_reset();
	}

	public function test_mode_is_inherited_from_the_parent_section(): void {
		$config = array(
			'Politik'            => array( 'mode' => 'manual' ),
			'Politik > Inland'   => array( 'mode' => 'auto' ),
			'Chronik'            => array( 'publish' => array( 'editor' ) ),
		);
		$this->assertSame( 'manual', Rights::mode( $config, 'Politik' ) );
		$this->assertSame( 'manual', Rights::mode( $config, 'Politik > Ausland > Wien' ) );
		$this->assertSame( 'auto', Rights::mode( $config, 'Politik > Inland' ) );
		$this->assertSame( 'auto', Rights::mode( $config, 'Chronik' ) );
		$this->assertSame( 'auto', Rights::mode( array(), 'Sport' ), 'default is automatic' );
	}

	public function test_sanitize_keeps_the_mode_only_when_set(): void {
		$paths = array( 'Politik', 'Sport' );
		$clean = Rights::sanitize(
			array(
				array(
					'path' => 'Politik',
					'mode' => 'manual',
				),
				array(
					'path' => 'Sport',
					'mode' => 'bogus',
				),
			),
			$paths,
			array( 'editor' )
		);
		$this->assertSame( 'manual', $clean['Politik']['mode'] );
		$this->assertArrayNotHasKey( 'Sport', $clean, 'an empty entry is dropped' );
	}

	public function test_new_posts_of_a_manual_section_are_pending_except_breaking_news(): void {
		update_option( Rights::OPTION, array( 'Politik' => array( 'mode' => 'manual' ) ) );
		$this->assertSame( 'pending', Approvals::status_for( 'publish', 'Politik > Inland', false ) );
		$this->assertSame( 'publish', Approvals::status_for( 'publish', 'Politik', true ) );
		$this->assertSame( 'publish', Approvals::status_for( 'publish', 'Sport', false ) );
		$this->assertSame( 'draft', Approvals::status_for( 'draft', 'Politik', false ), 'draft mode of the site stays' );
		$this->assertSame( 'publish', Approvals::status_for( 'publish', '', false ) );
	}
}
