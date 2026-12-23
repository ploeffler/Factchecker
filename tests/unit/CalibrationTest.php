<?php

use Factchecker\Check\Calibration;
use Factchecker\Check\ClaimStatus;
use PHPUnit\Framework\TestCase;

final class CalibrationTest extends TestCase {

	public function test_rates_are_percent_values(): void {
		$this->assertSame( 5.3, round( Calibration::rate( 6, 114 ), 1 ) );
		$this->assertSame( 20.0, Calibration::rate( 1, 5 ) );
		$this->assertSame( 0.0, Calibration::rate( 1, 0 ), 'no division by zero' );
	}

	public function test_short_claim_lists_stay_unchanged(): void {
		$claims = array(
			array( 'text' => 'eins', 'evidence' => array() ),
			array( 'text' => 'zwei', 'evidence' => array( array( 'quote' => 'Beleg' ) ) ),
		);
		$this->assertSame( $claims, Calibration::trim_claims( $claims ) );
	}

	public function test_long_claim_list_keeps_claims_with_evidence_first(): void {
		$claims = array();
		for ( $i = 0; $i <= 7; $i++ ) {
			$claims[] = array(
				'text'     => (string) $i,
				'evidence' => $i < 6 ? array( array( 'quote' => 'Beleg ' . $i ) ) : array(),
			);
		}
		$kept = Calibration::trim_claims( $claims );
		$this->assertSame( array( '0', '1', '2', '3', '4', '5' ), array_column( $kept, 'text' ), 'the two unbacked claims at the end go, the original order stays' );
		$this->assertCount( Calibration::MAX_CLAIMS, $kept );
	}

	public function test_claims_without_evidence_keep_their_order_inside_the_limit(): void {
		$claims = array();
		for ( $i = 0; $i <= 7; $i++ ) {
			$claims[] = array(
				'text'     => (string) $i,
				'evidence' => in_array( $i, array( 0, 1, 3, 5, 6, 7 ), true ) ? array( array( 'quote' => 'Beleg ' . $i ) ) : array(),
			);
		}
		$this->assertSame( array( '0', '1', '3', '5', '6', '7' ), array_column( Calibration::trim_claims( $claims ), 'text' ) );
	}

	public function test_claims_with_evidence_are_recognised(): void {
		$this->assertTrue( Calibration::has_evidence( array( 'evidence' => array( array( 'quote' => 'Beleg' ) ) ) ) );
		$this->assertFalse( Calibration::has_evidence( array( 'evidence' => array( array( 'quote' => '   ' ) ) ) ) );
		$this->assertFalse( Calibration::has_evidence( array() ) );
	}

	public function test_measured_calibration_is_wired(): void {
		$this->assertSame( 6, Calibration::MAX_CLAIMS );
		$this->assertSame( 25, Calibration::SECOND_PASS_SAMPLE );
		$this->assertSame( Calibration::SECOND_PASS_SAMPLE, ClaimStatus::SAMPLE, 'the second pass uses the calibrated share' );
	}
}
