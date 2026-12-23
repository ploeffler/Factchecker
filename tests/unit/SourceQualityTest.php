<?php

namespace Factchecker\Tests;

use Factchecker\Stats\SourceQuality;
use PHPUnit\Framework\TestCase;

final class SourceQualityTest extends TestCase {

        protected function setUp(): void {
                factchecker_test_reset();
        }

        public function test_source_name_normalises_urls_and_case(): void {
                $this->assertSame( 'orf.at', SourceQuality::source_name( 'https://www.ORF.at/news/x' ) );
                $this->assertSame( 'sn.at', SourceQuality::source_name( ' WWW.SN.at ' ) );
                $this->assertSame( '', SourceQuality::source_name( '  ' ) );
        }

        public function test_measure_counts_each_source_once_per_claim(): void {
                $rows = SourceQuality::measure(
                        array(
                                array(
                                        'status'  => 'gedeckt',
                                        'quellen' => array( 'orf.at', 'www.ORF.at' ),
                                ),
                                array(
                                        'status'  => 'teilweise',
                                        'quellen' => array( 'orf.at' ),
                                ),
                                array(
                                        'status'  => 'nicht belegbar',
                                        'quellen' => array(),
                                ),
                                array(
                                        'status'  => 'gedeckt',
                                        'quellen' => array( 'https://www.sn.at/politik' ),
                                ),
                        ),
                        array(),
                        1
                );
                $this->assertSame( array( 'orf.at', 'sn.at' ), array_column( $rows, 'source' ) );
                $this->assertSame( 2, $rows[0]['claims'] );
                $this->assertSame( 1, $rows[0]['gedeckt'] );
                $this->assertSame( 1, $rows[0]['teilweise'] );
                $this->assertSame( 0, $rows[0]['nicht belegbar'] );
                $this->assertSame( 0.5, $rows[0]['hit_rate'] );
                $this->assertSame( 1, $rows[1]['claims'] );
                $this->assertSame( 1.0, $rows[1]['hit_rate'] );
        }

        public function test_rate_is_hidden_below_the_minimum(): void {
                $rows = SourceQuality::measure(
                        array(
                                array(
                                        'status'  => 'gedeckt',
                                        'quellen' => array( 'orf.at' ),
                                ),
                                array(
                                        'status'  => 'teilweise',
                                        'quellen' => array( 'orf.at' ),
                                ),
                        ),
                        array(),
                        3
                );
                $this->assertSame( 2, $rows[0]['claims'] );
                $this->assertNull( $rows[0]['hit_rate'] );
                $this->assertFalse( $rows[0]['enough'] );
        }

        public function test_unknown_label_throws(): void {
                $this->expectException( \InvalidArgumentException::class );
                SourceQuality::measure(
                        array(
                                array(
                                        'status'  => 'widersprochen',
                                        'quellen' => array( 'orf.at' ),
                                ),
                        )
                );
        }

        public function test_from_results_counts_only_confirmed_posts(): void {
                $out = SourceQuality::from_results(
                        array(
                                array(
                                        'bestaetigt' => true,
                                        'aussagen'   => array(
                                                array(
                                                        'status'  => 'gedeckt',
                                                        'quellen' => array( 'orf.at' ),
                                                ),
                                                array(
                                                        'status'  => 'nicht belegbar',
                                                        'quellen' => array(),
                                                ),
                                        ),
                                ),
                                array(
                                        'bestaetigt' => false,
                                        'aussagen'   => array(
                                                array(
                                                        'status'  => 'gedeckt',
                                                        'quellen' => array( 'sn.at' ),
                                                ),
                                        ),
                                ),
                                'kein Eintrag',
                        ),
                        array(),
                        1
                );
                $this->assertSame( 1, $out['confirmed'] );
                $this->assertSame( 2, $out['skipped'] );
                $this->assertSame( 2, $out['claims'] );
                $this->assertSame( array( 'orf.at' ), array_column( $out['rows'], 'source' ) );
        }

        public function test_by_reliability_compares_normal_and_secured(): void {
                $rows = SourceQuality::measure(
                        array(
                                array(
                                        'status'  => 'gedeckt',
                                        'quellen' => array( 'orf.at' ),
                                ),
                                array(
                                        'status'  => 'teilweise',
                                        'quellen' => array( 'orf.at', 'sn.at' ),
                                ),
                        ),
                        array( 'sn.at' => 'secured' ),
                        1
                );
                $sum = SourceQuality::by_reliability( $rows, 1 );
                $this->assertSame( array( 'normal', 'secured' ), array_column( $sum, 'reliability' ) );
                $this->assertSame( 2, $sum[0]['claims'] );
                $this->assertSame( 1, $sum[0]['gedeckt'] );
                $this->assertSame( 0.5, $sum[0]['hit_rate'] );
                $this->assertSame( 1, $sum[1]['claims'] );
                $this->assertSame( 0.0, $sum[1]['hit_rate'] );
        }

        public function test_reliability_map_uses_hosts_and_prefers_secured(): void {
                $map = SourceQuality::reliability_map(
                        array(
                                array(
                                        'url'         => 'https://www.orf.at/',
                                        'reliability' => 'secured',
                                ),
                                array(
                                        'feed_url'    => 'https://orf.at/rss',
                                        'reliability' => 'normal',
                                ),
                                array(
                                        'site_url'    => 'https://www.sn.at/',
                                        'reliability' => 'normal',
                                ),
                        )
                );
                $this->assertSame( 'secured', $map['orf.at'] );
                $this->assertSame( 'normal', $map['sn.at'] );
        }

        public function test_stored_measurement_is_read_back(): void {
                $rows = array(
                        array(
                                'source'         => 'orf.at',
                                'reliability'    => 'normal',
                                'claims'         => 2,
                                'gedeckt'        => 1,
                                'teilweise'      => 1,
                                'nicht belegbar' => 0,
                                'hit_rate'       => 0.5,
                                'enough'         => true,
                        ),
                );
                SourceQuality::save( $rows, array( 'min' => 2 ) );
                $stored = SourceQuality::stored();
                $this->assertSame( 2, $stored['min'] );
                $this->assertSame( $rows, $stored['rows'] );
                $this->assertArrayHasKey( 'at', $stored );
        }
}
