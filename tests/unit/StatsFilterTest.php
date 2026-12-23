<?php

namespace Factchecker\Tests;

use Factchecker\Stats\Compute;
use Factchecker\Stats\Report;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';

/**
 * Filters, data volume and the 30/90 comparison of the source evaluation (P19-05, #116).
 */
final class StatsFilterTest extends TestCase {

        protected function setUp(): void {
                factchecker_test_reset();
        }

        /**
         * One counter row in the shape of Compute::blank().
         */
        private function row( int $source_id, string $ressort, string $publisher, int $articles, int $supports, int $checked, int $events ): array {
                $row             = Compute::blank( $source_id, $ressort, $publisher );
                $row['articles'] = $articles;
                $row['supports'] = $supports;
                $row['checked']  = $checked;
                $row['events']   = $events;
                return $row;
        }

        private function rows(): array {
                return array(
                        $this->row( 1, 'Politik', 'A', 10, 25, 8, 6 ),
                        $this->row( 2, 'Sport', 'B', 5, 4, 2, 3 ),
                        $this->row( 1, 'Sport', 'A', 2, 1, 1, 1 ),
                );
        }

        private function attributes(): array {
                return array(
                        1 => array(
                                'folders'  => array( 'dach' ),
                                'language' => 'de',
                                'country'  => 'AT',
                        ),
                        2 => array(
                                'folders'  => array( 'eu' ),
                                'language' => 'en',
                                'country'  => 'GB',
                        ),
                );
        }

        public function test_no_filter_keeps_every_row(): void {
                $rows = Report::filter( $this->rows(), array(), $this->attributes() );
                $this->assertCount( 3, $rows );
        }

        public function test_filter_by_section(): void {
                $rows = Report::filter( $this->rows(), array( 'ressort' => 'Sport' ), $this->attributes() );
                $this->assertCount( 2, $rows );
                $this->assertSame( 'Sport', $rows[0]['ressort'] );
                $this->assertSame( 'Sport', $rows[1]['ressort'] );
        }

        public function test_filter_by_folder_language_and_country(): void {
                $folder = Report::filter( $this->rows(), array( 'folder' => 'dach' ), $this->attributes() );
                $this->assertCount( 2, $folder, 'two rows of source 1' );

                $language = Report::filter( $this->rows(), array( 'language' => 'en' ), $this->attributes() );
                $this->assertCount( 1, $language );
                $this->assertSame( 2, $language[0]['source_id'] );

                $country = Report::filter( $this->rows(), array( 'country' => 'AT' ), $this->attributes() );
                $this->assertCount( 2, $country );
        }

        public function test_filters_combine_and_drop_sources_without_the_attribute(): void {
                $combined = Report::filter(
                        $this->rows(),
                        array(
                                'ressort' => 'Politik',
                                'folder'  => 'dach',
                        ),
                        $this->attributes()
                );
                $this->assertCount( 1, $combined );
                $this->assertSame( 1, $combined[0]['source_id'] );

                $unknown = Report::filter( $this->rows(), array( 'folder' => 'missing' ), $this->attributes() );
                $this->assertCount( 0, $unknown );
        }

        public function test_volume_counts_sources_articles_and_statements(): void {
                $volume = Report::volume( $this->rows() );
                $this->assertSame( 2, $volume['sources'] );
                $this->assertSame( 17, $volume['articles'] );
                $this->assertSame( 30, $volume['statements'] );
                $this->assertSame( 11, $volume['checked'] );
                $this->assertSame( 10, $volume['events'] );
        }

        public function test_comparison_pairs_current_and_longer_period(): void {
                $current = array(
                        1 => array(
                                'name'        => 'A',
                                'articles'    => 10,
                                'full_share'  => 0.5,
                                'hit_rate'    => 0.8,
                                'copy_share'  => 0.2,
                                'first_share' => 0.4,
                        ),
                        2 => array(
                                'name'        => 'B',
                                'articles'    => 5,
                                'full_share'  => null,
                                'hit_rate'    => null,
                                'copy_share'  => null,
                                'first_share' => null,
                        ),
                );
                $compare = array(
                        1 => array(
                                'name'        => 'A',
                                'articles'    => 30,
                                'full_share'  => 0.6,
                                'hit_rate'    => 0.9,
                                'copy_share'  => 0.1,
                                'first_share' => 0.5,
                        ),
                        3 => array(
                                'name'        => 'C',
                                'articles'    => 40,
                                'full_share'  => 0.7,
                                'hit_rate'    => 0.7,
                                'copy_share'  => 0.3,
                                'first_share' => 0.6,
                        ),
                );
                $rows = Report::comparison( $current, $compare );

                $this->assertSame( array( 1, 2, 3 ), array_column( $rows, 'source_id' ), 'by current articles, sources of the longer period last' );
                $this->assertSame( 10, $rows[0]['articles']['current'] );
                $this->assertSame( 30, $rows[0]['articles']['compare'] );
                $this->assertSame( 0.6, $rows[0]['full_share']['compare'] );
                $this->assertNull( $rows[1]['hit_rate']['current'], 'too little data stays empty' );
                $this->assertSame( 0, $rows[2]['articles']['current'] );
                $this->assertSame( 40, $rows[2]['articles']['compare'] );
        }

        public function test_csv_of_filtered_rows_only_contains_the_chosen_source(): void {
                $by_source = Report::by_source( Report::filter( $this->rows(), array( 'language' => 'en' ), $this->attributes() ) );
                $csv       = Report::csv( $by_source );
                $this->assertStringContainsString( '"B"', $csv );
                $this->assertStringNotContainsString( '"A"', $csv );
        }
}
