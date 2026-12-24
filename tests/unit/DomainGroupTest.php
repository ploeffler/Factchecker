<?php

namespace Factchecker\Tests;

use Factchecker\Admin\SourcesAdmin;
use Factchecker\Admin\StatsPage;
use Factchecker\Stats\Report;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

if ( ! function_exists( 'get_post_meta' ) ) {
        /**
         * Post meta of the other unit tests, in memory.
         *
         * @param int    $post   Post id.
         * @param string $key    Meta key.
         * @param bool   $single Single value.
         */
        function get_post_meta( $post, $key = '', $single = false ) {
                return $GLOBALS['fc_test_meta'][ $post ][ $key ] ?? '';
        }
}
if ( ! function_exists( 'number_format_i18n' ) ) {
        eval( 'function number_format_i18n( $number, $decimals = 0 ) { return number_format( (float) $number, (int) $decimals ); }' );
}

/**
 * Source evaluation groups its rows by domain (#401): one row with the summed figures, the sources expandable.
 */
final class DomainGroupTest extends TestCase {

        protected function setUp(): void {
                factchecker_test_reset();
                $GLOBALS['fc_test_meta'] = array();
        }

        /**
         * Counter row of one source and section.
         *
         * @param int    $source    Source id.
         * @param string $publisher Publisher.
         * @param int    $articles  Articles.
         * @param int    $full      Full texts.
         * @param int    $supports  Statements.
         * @param int    $confirmed Confirmed statements.
         * @param int    $checked   Checked articles.
         * @param int    $derived   Derived articles.
         * @param int    $events    Events.
         * @param int    $firsts    First reports.
         * @param int[]  $lags      Lags in minutes.
         * @return array<string,mixed>
         */
        private function counter( int $source, string $publisher, int $articles, int $full, int $supports, int $confirmed, int $checked, int $derived, int $events, int $firsts, array $lags ): array {
                return array(
                        'source_id'    => $source,
                        'ressort'      => 'Politik',
                        'publisher'    => $publisher,
                        'articles'     => $articles,
                        'full_text'    => $full,
                        'teaser'       => 0,
                        'meta'         => 0,
                        'checked'      => $checked,
                        'templates'    => 0,
                        'derived'      => $derived,
                        'events'       => $events,
                        'firsts'       => $firsts,
                        'lags'         => $lags,
                        'supports'     => $supports,
                        'confirmed'    => $confirmed,
                        'contradicted' => 0,
                        'disputes'     => 0,
                );
        }

        /**
         * Two sources of one domain, one source of another.
         *
         * @return array<int,array<string,mixed>>
         */
        private function rows(): array {
                return array(
                        $this->counter( 1, 'BMI', 14, 10, 12, 10, 10, 4, 12, 2, array( 10, 20 ) ),
                        $this->counter( 2, 'BMI Gesundheit', 10, 5, 10, 8, 10, 2, 10, 1, array( 30 ) ),
                        $this->counter( 3, 'Polizei', 5, 5, 20, 15, 20, 5, 6, 3, array( 40, 50, 60, 70, 80, 90 ) ),
                );
        }

        public function test_domain_sums_its_sources_and_recomputes_the_shares(): void {
                $groups = StatsPage::by_domain(
                        $this->rows(),
                        array(
                                1 => array( 'domain' => 'bmi.gov.at' ),
                                2 => array( 'domain' => 'bmi.gov.at' ),
                                3 => array( 'domain' => 'polizei.brandenburg.de' ),
                        )
                );

                $this->assertCount( 2, $groups );
                $group = $groups[0];
                $this->assertSame( 'bmi.gov.at', $group['name'] );
                $this->assertCount( 2, $group['sources'], 'both feeds stay available for the expandable list' );
                $this->assertSame( 24, $group['row']['articles'] );
                $this->assertSame( 22, $group['row']['supports'], 'statements add up' );
                $this->assertSame( 3, $group['row']['firsts'] );
                $this->assertSame( 22, $group['row']['events'] );
                $this->assertEqualsWithDelta( 15 / 24, $group['row']['full_share'], 0.0001, 'full-text share from the sums, not an average of shares' );
                $this->assertEqualsWithDelta( 18 / 22, $group['row']['hit_rate'], 0.0001, 'confirmed share from the sums' );
                $this->assertEqualsWithDelta( 6 / 20, $group['row']['copy_share'], 0.0001 );
                $this->assertEqualsWithDelta( 3 / 22, $group['row']['first_share'], 0.0001 );
                $this->assertSame( 20.0, $group['row']['median_lag'], 'the median uses the lags of all sources' );
        }

        public function test_group_totals_match_the_previous_sum_over_all_sources(): void {
                $rows    = $this->rows();
                $groups  = StatsPage::by_domain( $rows, array( 1 => array( 'domain' => 'bmi.gov.at' ), 2 => array( 'domain' => 'bmi.gov.at' ), 3 => array( 'domain' => 'polizei.brandenburg.de' ) ) );
                $single  = Report::by_source( $rows );
                $this->assertSame( array_sum( array_column( $single, 'articles' ) ), array_sum( array_map( static fn( array $group ): int => (int) $group['row']['articles'], $groups ) ) );
                $this->assertSame( array_sum( array_column( $single, 'supports' ) ), array_sum( array_map( static fn( array $group ): int => (int) $group['row']['supports'], $groups ) ) );
                $this->assertSame( array_sum( array_column( $single, 'firsts' ) ), array_sum( array_map( static fn( array $group ): int => (int) $group['row']['firsts'], $groups ) ) );
                $this->assertSame( array_sum( array_column( $single, 'events' ) ), array_sum( array_map( static fn( array $group ): int => (int) $group['row']['events'], $groups ) ) );
        }

        public function test_a_source_without_a_domain_stays_its_own_row(): void {
                $groups = StatsPage::by_domain( $this->rows(), array() );

                $this->assertCount( 3, $groups );
                $this->assertSame( array( 'BMI', 'BMI Gesundheit', 'Polizei' ), array_column( $groups, 'name' ) );
                foreach ( $groups as $group ) {
                        $this->assertCount( 1, $group['sources'] );
                        $this->assertSame( '', $group['domain'] );
                }
        }

        public function test_the_domain_comes_from_the_feed_and_falls_back_to_the_website(): void {
                $GLOBALS['fc_test_meta'] = array(
                        7 => array( 'fc_feed_url' => 'https://www.bmi.gov.at/rss/feed.xml' ),
                        8 => array( 'fc_site_url' => 'https://Polizei.Brandenburg.de/' ),
                        9 => array(),
                );

                $this->assertSame( 'bmi.gov.at', SourcesAdmin::domain( 7 ) );
                $this->assertSame( 'polizei.brandenburg.de', SourcesAdmin::domain( 8 ) );
                $this->assertSame( '', SourcesAdmin::domain( 9 ) );
        }

        public function test_the_group_row_opens_the_sources_with_their_figures(): void {
                $groups = StatsPage::by_domain(
                        $this->rows(),
                        array(
                                1 => array( 'domain' => 'bmi.gov.at' ),
                                2 => array( 'domain' => 'bmi.gov.at' ),
                                3 => array( 'domain' => 'polizei.brandenburg.de' ),
                        )
                );
                $method = new ReflectionMethod( StatsPage::class, 'render_domain_row' );
                ob_start();
                $method->invoke( null, $groups[0], 'https://example.test/admin.php?page=fc', array( 'name' => 'Domain', 'articles' => 'Articles' ) );
                $html = (string) ob_get_clean();

                $this->assertStringContainsString( 'bmi.gov.at', $html );
                $this->assertStringContainsString( '<details>', $html );
                $this->assertStringContainsString( 'BMI Gesundheit', $html, 'the feeds of the domain are listed when expanded' );
                $this->assertStringContainsString( 'source=1', $html );
        }
}
