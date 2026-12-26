<?php
/**
 * Backend page "Source evaluation": quality, same wording as other sources, and speed per source.
 * Reads only the daily counters (see Stats\Nightly); nothing is calculated while the page is built.
 *
 * @package Factchecker
 */

namespace Factchecker\Admin;

use Factchecker\Check\Rating;
use Factchecker\Stats\Coverage;
use Factchecker\Stats\Distribution;
use Factchecker\Stats\Evaluation;
use Factchecker\Stats\Extra;
use Factchecker\Stats\Nightly;
use Factchecker\Stats\Pictures;
use Factchecker\Stats\Quality;
use Factchecker\Stats\Ratings;
use Factchecker\Stats\Report;
use Factchecker\Stats\SourceQuality;
use Factchecker\Stats\Table;
use Factchecker\Sources\Folders;
use Factchecker\Sources\SourcePostType;

defined( 'ABSPATH' ) || exit;

/**
 * Table, period, filters (section, folder, language, country), 30/90 comparison, one source in detail, CSV export.
 */
final class StatsPage {

	public const SLUG = 'factchecker-stats';

	/**
	 * Default period of the evaluation and the longer period for a comparison (#116, Peter 23.12.2026).
	 */
	public const DAYS_DEFAULT = Evaluation::DEFAULT_DAYS;
	public const DAYS_COMPARE = Evaluation::COMPARE_DAYS;
	public const PERIODS      = Evaluation::PERIODS;

	/**
	 * Registers the menu and the actions.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 21 );
		add_action( 'admin_post_factchecker_stats_csv', array( self::class, 'action_csv' ) );
		add_action( 'admin_post_factchecker_stats_run', array( self::class, 'action_run' ) );
	}

	/**
	 * Adds the page below the Factchecker menu.
	 */
	public static function menu(): void {
		add_submenu_page( EventsPage::SLUG, __( 'Source evaluation', 'cross-source-fact-check' ), __( 'Source evaluation', 'cross-source-fact-check' ), 'manage_options', self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * Period from the request: one of PERIODS, ending yesterday. Anything else uses the default of 30 days.
	 *
	 * @param int $days Days.
	 * @param int $now  Time.
	 * @return array{0:string,1:string,2:int} From, to, days.
	 */
	public static function period( int $days, int $now ): array {
		return Evaluation::period( $days, $now );
	}

	/**
	 * Rows of the table from the request values, narrowed by the filters.
	 *
	 * @param int                  $days    Days.
	 * @param array<string,string> $filters ressort, folder, language, country.
	 * @param string               $sort    Column.
	 * @param bool                 $desc    Descending.
	 * @return array<int,array<string,mixed>>
	 */
	public static function rows( int $days, array $filters, string $sort, bool $desc ): array {
		$stored = Evaluation::stored( $days );
		return Report::sort( Report::by_source( Report::filter( $stored, $filters, self::source_attributes( self::source_ids( $stored ) ) ) ), $sort, $desc );
	}

	/**
	 * One row per domain: the counters of its sources summed, the sources kept for the expandable list.
	 * A source without a domain stays its own row. Shares follow the same minimum as by_source().
	 *
	 * @param array<int,array<string,mixed>> $rows       Counters (see Table::rows()).
	 * @param array<int,array<string,mixed>> $attributes By source id, with domain.
	 * @return array<int,array{domain:string,name:string,row:array<string,mixed>,sources:array<int,array<string,mixed>>}>
	 */
	public static function by_domain( array $rows, array $attributes ): array {
		$groups = array();
		$next   = 0;
		foreach ( Report::by_source( $rows ) as $id => $source ) {
			$domain = (string) ( $attributes[ (int) $id ]['domain'] ?? '' );
			$key    = '' !== $domain ? 'domain:' . $domain : 'source:' . (int) $id;
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'id'      => ++$next,
					'domain'  => $domain,
					'name'    => '' !== $domain ? $domain : (string) $source['name'],
					'sources' => array(),
				);
			}
			$groups[ $key ]['sources'][] = $source;
		}
		$summed = array();
		foreach ( $rows as $row ) {
			$id     = (int) $row['source_id'];
			$domain = (string) ( $attributes[ $id ]['domain'] ?? '' );
			$key    = '' !== $domain ? 'domain:' . $domain : 'source:' . $id;
			if ( ! isset( $groups[ $key ] ) ) {
				continue;
			}
			$row['source_id'] = $groups[ $key ]['id'];
			$row['publisher'] = $groups[ $key ]['name'];
			$summed[]         = $row;
		}
		$totals = Report::by_source( $summed );
		$out    = array();
		foreach ( $groups as $group ) {
			$out[] = array(
				'domain'  => $group['domain'],
				'name'    => $group['name'],
				'row'     => $totals[ $group['id'] ],
				'sources' => $group['sources'],
			);
		}
		return $out;
	}

	/**
	 * Filters of the page from the request: section, folder, language and country.
	 *
	 * @return array{ressort:string,folder:string,language:string,country:string}
	 */
	public static function request_filters(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters, the export checks its nonce separately.
		return array(
			'ressort'  => isset( $_GET['ressort'] ) ? sanitize_text_field( wp_unslash( $_GET['ressort'] ) ) : '',
			'folder'   => isset( $_GET['folder'] ) ? sanitize_title( wp_unslash( $_GET['folder'] ) ) : '',
			'language' => isset( $_GET['language'] ) ? sanitize_text_field( wp_unslash( $_GET['language'] ) ) : '',
			'country'  => isset( $_GET['country'] ) ? sanitize_text_field( wp_unslash( $_GET['country'] ) ) : '',
		);
		// phpcs:enable
	}

	/**
	 * Distinct source ids of the rows.
	 *
	 * @param array<int,array<string,mixed>> $rows Counters.
	 * @return int[]
	 */
	private static function source_ids( array $rows ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			$id = (int) ( $row['source_id'] ?? 0 );
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		return array_values( $ids );
	}

	/**
	 * Folder, language, country, owner, funding, type and domain of the sources, for the filters and the tables.
	 *
	 * @param int[] $source_ids Source ids.
	 * @return array<int,array{folders:string[],language:string,country:string,owner:string,financing:string,genre:string,domain:string}>
	 */
	private static function source_attributes( array $source_ids ): array {
		if ( ! $source_ids ) {
			return array();
		}
		update_meta_cache( 'post', $source_ids );
		$out = array();
		foreach ( $source_ids as $id ) {
			$terms            = wp_get_object_terms( (int) $id, Folders::TAXONOMY, array( 'fields' => 'slugs' ) );
			$out[ (int) $id ] = array(
				'folders'   => is_wp_error( $terms ) ? array() : array_map( 'strval', (array) $terms ),
				'language'  => (string) get_post_meta( (int) $id, 'fc_language', true ),
				'country'   => (string) get_post_meta( (int) $id, 'fc_country', true ),
				'owner'     => (string) get_post_meta( (int) $id, 'fc_owner', true ),
				'financing' => (string) get_post_meta( (int) $id, 'fc_financing', true ),
				'genre'     => (string) get_post_meta( (int) $id, 'fc_genre', true ),
				'domain'    => SourcesAdmin::domain( (int) $id ),
			);
		}
		return $out;
	}

	/**
	 * Distinct values of one attribute across the sources, sorted.
	 *
	 * @param array<int,array<string,mixed>> $attributes By source id (see source_attributes()).
	 * @param string                         $key        folders, language or country.
	 * @return string[]
	 */
	private static function attribute_values( array $attributes, string $key ): array {
		$values = array();
		foreach ( $attributes as $attribute ) {
			foreach ( (array) ( $attribute[ $key ] ?? array() ) as $value ) {
				$value = (string) $value;
				if ( '' !== $value ) {
					$values[ $value ] = $value;
				}
			}
		}
		ksort( $values );
		return array_values( $values );
	}

	/**
	 * URL part with the set filters, empty values left out.
	 *
	 * @param array<string,string> $filters Filters.
	 */
	private static function filter_query( array $filters ): string {
		$parts = array();
		foreach ( array( 'ressort', 'folder', 'language', 'country' ) as $key ) {
			if ( '' !== (string) ( $filters[ $key ] ?? '' ) ) {
				$parts[] = $key . '=' . rawurlencode( (string) $filters[ $key ] );
			}
		}
		return $parts ? '&' . implode( '&', $parts ) : '';
	}

	/**
	 * Share as percent text, "–" with too little data.
	 *
	 * @param float|null $value Share 0..1.
	 */
	public static function pct( ?float $value ): string {
		return null === $value ? '–' : number_format_i18n( $value * 100, 1 ) . ' %';
	}

	/**
	 * CSV download.
	 */
	public static function action_csv(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cross-source-fact-check' ), 403 );
		}
		check_admin_referer( 'factchecker_stats_csv' );
		$days = isset( $_GET['days'] ) ? (int) $_GET['days'] : self::DAYS_DEFAULT;
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="source-evaluation.csv"' );
		echo Report::csv( self::rows( $days, self::request_filters(), 'name', false ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV, cells defused in Report::csv().
		exit;
	}

	/**
	 * "Calculate now": counts the days that are still open.
	 */
	public static function action_run(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cross-source-fact-check' ), 403 );
		}
		check_admin_referer( 'factchecker_stats_run' );
		Nightly::run();
		Evaluation::refresh();
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&done=1' ) );
		exit;
	}

	/**
	 * The page.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$days   = isset( $_GET['days'] ) ? (int) $_GET['days'] : self::DAYS_DEFAULT;
		$sort   = isset( $_GET['sort'] ) ? sanitize_key( wp_unslash( $_GET['sort'] ) ) : 'articles';
		$desc   = ! isset( $_GET['dir'] ) || 'asc' !== $_GET['dir'];
		$source = isset( $_GET['source'] ) ? (int) $_GET['source'] : 0;
		// phpcs:enable
		$filters                  = self::request_filters();
		list( $from, $to, $days ) = self::period( $days, time() );
		$all                      = Evaluation::stored( $days );
		$attributes               = self::source_attributes( self::source_ids( $all ) );
		$filtered                 = Report::filter( $all, $filters, $attributes );
		$by_source                = Report::by_source( $filtered );
		$rows                     = Report::sort( $by_source, $sort, $desc );
		$groups                   = self::by_domain( $filtered, $attributes );
		$groups_by_id             = array();
		foreach ( $groups as $group ) {
			$groups_by_id[ (int) $group['row']['source_id'] ] = $group;
		}
		$table_rows = Report::sort( array_map( static fn( array $group ): array => $group['row'], $groups ), $sort, $desc );

		$volume   = Report::volume( $filtered );
		$ressorts = array_values( array_unique( array_filter( array_map( static fn( array $r ): string => (string) $r['ressort'], $all ) ) ) );
		sort( $ressorts );
		$folders      = self::attribute_values( $attributes, 'folders' );
		$languages    = self::attribute_values( $attributes, 'language' );
		$countries    = self::attribute_values( $attributes, 'country' );
		$compare_rows = array();
		if ( self::DAYS_DEFAULT === $days ) {
			$longer       = Evaluation::stored( self::DAYS_COMPARE );
			$longer_rows  = Report::by_source( Report::filter( $longer, $filters, self::source_attributes( self::source_ids( $longer ) ) ) );
			$compare_rows = Report::comparison( $by_source, $longer_rows );
		}
		$state     = (array) get_option( Nightly::STATE, array() );
		$generated = Evaluation::generated( $days );
		echo '<div class="wrap"><h1>' . esc_html__( 'Source evaluation', 'cross-source-fact-check' ) . '</h1>';
		echo '<p class="description">' . esc_html__( 'Key figures, not a judgement of the newsroom. They count how sources appeared in the checks of the period; a share is only shown from at least 20 cases, below that it says "too little data". Calculated at night in the background.', 'cross-source-fact-check' ) . '</p>';
		if ( ! empty( $state['at'] ) ) {
			/* translators: 1: last counted day, 2: date and time */
			echo '<p class="description">' . esc_html( sprintf( __( 'Counted up to %1$s (updated %2$s).', 'cross-source-fact-check' ), (string) ( $state['last'] ?? '' ), wp_date( 'Y-m-d H:i', (int) $state['at'] ) ) ) . '</p>';
		}
		if ( $generated > 0 ) {
			/* translators: %s: date and time */
			echo '<p class="description">' . esc_html( sprintf( __( 'Key figures calculated at %s.', 'cross-source-fact-check' ), wp_date( 'Y-m-d H:i', $generated ) ) ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'The key figures are not calculated at night yet; until then they come straight from the daily counters.', 'cross-source-fact-check' ) . '</p>';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab.
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'sources';
		$tabs = array(
			'sources'        => __( 'Sources', 'cross-source-fact-check' ),
			'source_quality' => __( 'Source reliability (test set)', 'cross-source-fact-check' ),
			'cost'           => __( 'AI cost', 'cross-source-fact-check' ),
			'breaking'       => __( 'Breaking news', 'cross-source-fact-check' ),
			'weak'           => __( 'Weak confirmation', 'cross-source-fact-check' ),
			'runs'           => __( 'Run times and errors', 'cross-source-fact-check' ),
			'quality'        => __( 'AI check quality', 'cross-source-fact-check' ),
			'coverage'       => __( 'Section coverage', 'cross-source-fact-check' ),
			'distribution'   => __( 'Countries and owners', 'cross-source-fact-check' ),
			'ratings'        => __( 'Ratings over time', 'cross-source-fact-check' ),
			'pictures'       => __( 'Images', 'cross-source-fact-check' ),
		);
		echo '<h2 class="nav-tab-wrapper fc-sections">';
		foreach ( $tabs as $key => $label ) {
			echo '<a class="nav-tab' . ( $tab === $key ? ' nav-tab-active' : '' ) . '" href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=' . $key ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</h2>';
		if ( 'cost' === $tab ) {
			self::render_cost();
			echo '</div>';
			return;
		}
		if ( 'source_quality' === $tab ) {
			self::render_source_quality();
			echo '</div>';
			return;
		}
		if ( 'breaking' === $tab ) {
			self::render_breaking( $days );
			echo '</div>';
			return;
		}
		if ( in_array( $tab, array( 'weak', 'runs', 'quality' ), true ) ) {
			self::render_quality_tab( $tab, $days );
			echo '</div>';
			return;
		}
		if ( 'coverage' === $tab ) {
			self::render_coverage( $days );
			echo '</div>';
			return;
		}
		if ( 'distribution' === $tab ) {
			self::render_distribution( $days );
			echo '</div>';
			return;
		}
		if ( 'ratings' === $tab ) {
			self::render_ratings( $days );
			echo '</div>';
			return;
		}
		if ( 'pictures' === $tab ) {
			self::render_pictures( $days );
			echo '</div>';
			return;
		}
		$base = admin_url( 'admin.php?page=' . self::SLUG . '&days=' . $days . self::filter_query( $filters ) );
		if ( $source > 0 ) {
			self::render_source( $source, $from, $to, $rows, $all, $base );
			echo '</div>';
			return;
		}
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><select name="days" aria-label="' . esc_attr__( 'Period', 'cross-source-fact-check' ) . '">';
		foreach ( self::PERIODS as $d ) {
			/* translators: %d: days */
			echo '<option value="' . (int) $d . '"' . selected( $days, $d, false ) . '>' . esc_html( sprintf( __( 'Last %d days', 'cross-source-fact-check' ), $d ) ) . '</option>';
		}
		echo '</select> <select name="ressort" aria-label="' . esc_attr__( 'Section', 'cross-source-fact-check' ) . '"><option value="">' . esc_html__( 'All sections', 'cross-source-fact-check' ) . '</option>';
		foreach ( $ressorts as $r ) {
			echo '<option value="' . esc_attr( $r ) . '"' . selected( $filters['ressort'], $r, false ) . '>' . esc_html( $r ) . '</option>';
		}
		echo '</select> <select name="folder" aria-label="' . esc_attr__( 'Folder', 'cross-source-fact-check' ) . '"><option value="">' . esc_html__( 'All folders', 'cross-source-fact-check' ) . '</option>';
		foreach ( $folders as $f ) {
			echo '<option value="' . esc_attr( $f ) . '"' . selected( $filters['folder'], $f, false ) . '>' . esc_html( $f ) . '</option>';
		}
		echo '</select> <select name="language" aria-label="' . esc_attr__( 'Language', 'cross-source-fact-check' ) . '"><option value="">' . esc_html__( 'All languages', 'cross-source-fact-check' ) . '</option>';
		foreach ( $languages as $l ) {
			echo '<option value="' . esc_attr( $l ) . '"' . selected( $filters['language'], $l, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select> <select name="country" aria-label="' . esc_attr__( 'Country', 'cross-source-fact-check' ) . '"><option value="">' . esc_html__( 'All countries', 'cross-source-fact-check' ) . '</option>';
		foreach ( $countries as $c ) {
			echo '<option value="' . esc_attr( $c ) . '"' . selected( $filters['country'], $c, false ) . '>' . esc_html( $c ) . '</option>';
		}
		echo '</select> <button class="button">' . esc_html__( 'Show', 'cross-source-fact-check' ) . '</button> ';
		echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=factchecker_stats_csv&days=' . $days . self::filter_query( $filters ) ), 'factchecker_stats_csv' ) ) . '">' . esc_html__( 'Export CSV', 'cross-source-fact-check' ) . '</a></form>';
		/* translators: 1: number of sources, 2: number of articles, 3: number of statements, 4: from date, 5: to date, 6: days */
		echo '<p class="description">' . esc_html( sprintf( __( 'Data volume: %1$d sources, %2$d articles, %3$d statements from %4$s to %5$s (%6$d days). A share is only shown from 20 statements per source; below that it says "too little data".', 'cross-source-fact-check' ), $volume['sources'], $volume['articles'], $volume['statements'], $from, $to, $days ) ) . '</p>';
		$heads = array(
			'name'        => __( 'Domain', 'cross-source-fact-check' ),
			'articles'    => __( 'Articles', 'cross-source-fact-check' ),
			'full_share'  => __( 'Full text', 'cross-source-fact-check' ),
			'hit_rate'    => __( 'Statements confirmed', 'cross-source-fact-check' ),
			'copy_share'  => __( 'Same wording as another source', 'cross-source-fact-check' ),
			'firsts'      => __( 'First', 'cross-source-fact-check' ),
			'first_share' => __( 'Share of first', 'cross-source-fact-check' ),
			'median_lag'  => __( 'Median lag (minutes)', 'cross-source-fact-check' ),
		);
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( $heads as $key => $label ) {
			$dir = $sort === $key && $desc ? 'asc' : 'desc';
			echo '<th scope="col"><a href="' . esc_url( $base . '&sort=' . $key . '&dir=' . $dir ) . '">' . esc_html( $label ) . '</a></th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $table_rows ) {
			echo '<tr><td colspan="8">' . esc_html__( 'No data yet. The counters are calculated at night; the button below starts the calculation now.', 'cross-source-fact-check' ) . '</td></tr>';
		}
		foreach ( $table_rows as $r ) {
			self::render_domain_row( $groups_by_id[ (int) $r['source_id'] ], $base, $heads );
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Speed uses the time in the feed when it is plausible and otherwise the time of the first retrieval; both depend on the source and on how often it is fetched. Only events with at least two sources count.', 'cross-source-fact-check' ) . '</p>';
		self::render_comparison( $compare_rows );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="factchecker_stats_run">';
		wp_nonce_field( 'factchecker_stats_run' );
		echo '<button class="button">' . esc_html__( 'Calculate now', 'cross-source-fact-check' ) . '</button></form></div>';
	}

	/**
	 * One domain row with the summed figures, followed by the expandable list of its sources.
	 *
	 * @param array{domain:string,name:string,row:array<string,mixed>,sources:array<int,array<string,mixed>>} $group Group from by_domain().
	 * @param string                                                                                          $base  URL to the table with period and filters.
	 * @param array<string,string>                                                                             $heads Column labels.
	 */
	private static function render_domain_row( array $group, string $base, array $heads ): void {
		$row   = $group['row'];
		$count = count( $group['sources'] );
		echo '<tr><td>';
		if ( 1 === $count ) {
			$source = $group['sources'][0];
			echo '<a href="' . esc_url( $base . '&source=' . (int) $source['source_id'] ) . '">' . esc_html( $group['name'] ) . '</a>';
			if ( (string) $source['name'] !== $group['name'] ) {
				echo ' <small>' . esc_html( (string) $source['name'] ) . '</small>';
			}
		} else {
			echo '<strong>' . esc_html( $group['name'] ) . '</strong> <small>(' . (int) $count . ')</small>';
		}
		echo '</td>';
		self::figures( $row );
		echo '</tr>';
		if ( $count > 1 ) {
			echo '<tr><td colspan="8"><details><summary>' . esc_html__( 'Sources', 'cross-source-fact-check' ) . ' (' . (int) $count . ')</summary><table class="widefat striped"><thead><tr>';
			$labels    = array_values( $heads );
			$labels[0] = __( 'Source', 'cross-source-fact-check' );
			foreach ( $labels as $label ) {
				echo '<th scope="col">' . esc_html( $label ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $group['sources'] as $source ) {
				self::render_source_row( $source, $base );
			}
			echo '</tbody></table></details></td></tr>';
		}
	}

	/**
	 * One source row with its figures, used in the expandable list of a domain.
	 *
	 * @param array<string,mixed> $row  Row from Report::by_source().
	 * @param string              $base URL to the table with period and filters.
	 */
	private static function render_source_row( array $row, string $base ): void {
		echo '<tr><td><a href="' . esc_url( $base . '&source=' . (int) $row['source_id'] ) . '">' . esc_html( (string) $row['name'] ) . '</a></td>';
		self::figures( $row );
		echo '</tr>';
	}

	/**
	 * The seven figure cells after the name.
	 *
	 * @param array<string,mixed> $row Row from Report::by_source().
	 */
	private static function figures( array $row ): void {
		echo '<td>' . (int) $row['articles'] . '</td><td>' . esc_html( self::pct( $row['full_share'] ) ) . '</td><td>' . esc_html( self::pct( $row['hit_rate'] ) ) . ' <small>(' . (int) $row['supports'] . ')</small></td><td>' . esc_html( self::pct( $row['copy_share'] ) ) . '</td><td>' . (int) $row['firsts'] . '</td><td>' . esc_html( self::pct( $row['first_share'] ) ) . '</td><td>' . ( null === $row['median_lag'] ? '–' : esc_html( number_format_i18n( (float) $row['median_lag'], 0 ) ) ) . '</td>';
	}

	/**
	 * Standard period next to the longer comparison period, per source (#116, Peter 23.12.2026).
	 *
	 * @param array<int,array<string,mixed>> $rows Rows from Report::comparison().
	 */
	private static function render_comparison( array $rows ): void {
		if ( ! $rows ) {
			return;
		}
		/* translators: 1: standard period in days, 2: comparison period in days */
		$title = sprintf( __( 'Comparison: last %1$d days against %2$d days', 'cross-source-fact-check' ), self::DAYS_DEFAULT, self::DAYS_COMPARE );
		echo '<h2>' . esc_html( $title ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'The standard period next to the longer period. Figures follow the same minimum of 20 statements per source, so a cell can say "too little data".', 'cross-source-fact-check' ) . '</p>';
		$metrics = array(
			'articles'    => __( 'Articles', 'cross-source-fact-check' ),
			'full_share'  => __( 'Full text', 'cross-source-fact-check' ),
			'hit_rate'    => __( 'Statements confirmed', 'cross-source-fact-check' ),
			'copy_share'  => __( 'Same wording', 'cross-source-fact-check' ),
			'first_share' => __( 'Share of first', 'cross-source-fact-check' ),
		);
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Source', 'cross-source-fact-check' ) . '</th>';
		foreach ( $metrics as $label ) {
			/* translators: 1: metric, 2: standard period in days */
			echo '<th scope="col">' . esc_html( sprintf( __( '%1$s (%2$d d)', 'cross-source-fact-check' ), $label, self::DAYS_DEFAULT ) ) . '</th>';
			/* translators: 1: metric, 2: comparison period in days */
			echo '<th scope="col">' . esc_html( sprintf( __( '%1$s (%2$d d)', 'cross-source-fact-check' ), $label, self::DAYS_COMPARE ) ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td>' . esc_html( (string) $row['name'] ) . '</td>';
			foreach ( array_keys( $metrics ) as $key ) {
				if ( 'articles' === $key ) {
					echo '<td>' . (int) $row['articles']['current'] . '</td><td>' . (int) $row['articles']['compare'] . '</td>';
				} else {
					echo '<td>' . esc_html( self::pct( $row[ $key ]['current'] ) ) . '</td><td>' . esc_html( self::pct( $row[ $key ]['compare'] ) ) . '</td>';
				}
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Detail view of one source: period figures, day-by-day history, word-equality pairs and the events the source
	 * reported first (#116, P19-06). Reads only stored counters and the durable cluster rows, nothing is counted here.
	 *
	 * @param int                            $source Source id.
	 * @param string                         $from   From date.
	 * @param string                         $to     To date.
	 * @param array<int,array<string,mixed>> $rows   Filtered table rows (period figures and names).
	 * @param array<int,array<string,mixed>> $all    All rows of the period (names of the pair partners).
	 * @param string                         $base   URL back to the table with the chosen period and filters.
	 */
	private static function render_source( int $source, string $from, string $to, array $rows, array $all, string $base ): void {
		$names = array();
		foreach ( $all as $r ) {
			$id           = (int) $r['source_id'];
			$names[ $id ] = '' !== (string) ( $r['publisher'] ?? '' ) ? (string) $r['publisher'] : '#' . $id;
		}
		$current = null;
		foreach ( $rows as $r ) {
			$names[ (int) $r['source_id'] ] = (string) $r['name'];
			if ( (int) $r['source_id'] === $source ) {
				$current = $r;
			}
		}
		echo '<h2>' . esc_html( (string) ( $current['name'] ?? $names[ $source ] ?? '#' . $source ) ) . '</h2>';
		echo '<p><a href="' . esc_url( $base ) . '">' . esc_html__( 'Back to all sources', 'cross-source-fact-check' ) . '</a></p>';
		echo '<p class="description">' . esc_html__( 'Key figures, not a judgement of the newsroom. A share is only shown from at least 20 cases; below that it says "too little data". Speed uses the time in the feed when it is plausible and otherwise the time of the first retrieval.', 'cross-source-fact-check' ) . '</p>';
		if ( ! $current ) {
			echo '<p>' . esc_html__( 'This source has no counted articles in the chosen period and filters.', 'cross-source-fact-check' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><tbody>';
		$summary = array(
			__( 'Articles', 'cross-source-fact-check' )  => (string) (int) $current['articles'],
			__( 'Full text', 'cross-source-fact-check' ) => self::pct( $current['full_share'] ),
			__( 'Statements confirmed', 'cross-source-fact-check' ) => self::pct( $current['hit_rate'] ) . ' (' . (int) $current['supports'] . ')',
			__( 'Same wording as another source', 'cross-source-fact-check' ) => self::pct( $current['copy_share'] ),
			__( 'First', 'cross-source-fact-check' )     => (int) $current['firsts'] . ' / ' . (int) $current['events'] . ' (' . self::pct( $current['first_share'] ) . ')',
			__( 'Median lag (minutes)', 'cross-source-fact-check' ) => null === $current['median_lag'] ? '–' : number_format_i18n( (float) $current['median_lag'], 0 ),
		);
		foreach ( $summary as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( (string) $value ) . '</td></tr>';
		}
		echo '</tbody></table>';
		self::render_history( $source, $from, $to );
		self::render_pairs( $source, $from, $to, $names, $current['enough_statements'] ? (int) $current['derived'] : 0 );
		self::render_firsts( $source, $from, $to );
	}

	/**
	 * Day-by-day counters of the source.
	 *
	 * @param int    $source Source id.
	 * @param string $from   From date.
	 * @param string $to     To date.
	 */
	private static function render_history( int $source, string $from, string $to ): void {
		$history = Report::history( Table::source_rows( $source, $from, $to ), $source );
		echo '<h3>' . esc_html__( 'History', 'cross-source-fact-check' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Counters per day. The median lag stays empty on days without an event that has a second source.', 'cross-source-fact-check' ) . '</p>';
		if ( ! $history ) {
			echo '<p>' . esc_html__( 'No day counted in this period.', 'cross-source-fact-check' ) . '</p>';
			return;
		}
		$heads = array(
			__( 'Day', 'cross-source-fact-check' ),
			__( 'Articles', 'cross-source-fact-check' ),
			__( 'Full text', 'cross-source-fact-check' ),
			__( 'Statements', 'cross-source-fact-check' ),
			__( 'First', 'cross-source-fact-check' ),
			__( 'Events', 'cross-source-fact-check' ),
			__( 'Median lag (minutes)', 'cross-source-fact-check' ),
		);
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( $heads as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $history as $day ) {
			echo '<tr><td>' . esc_html( (string) $day['day'] ) . '</td><td>' . (int) $day['articles'] . '</td><td>' . (int) $day['full_text'] . '</td><td>' . (int) $day['supports'] . '</td><td>' . (int) $day['firsts'] . '</td><td>' . (int) $day['events'] . '</td><td>' . ( null === $day['median_lag'] ? '–' : esc_html( number_format_i18n( (float) $day['median_lag'], 0 ) ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Word-equality pairs of the source: from whom it takes over and to whom it passes on.
	 *
	 * @param int                $source  Source id.
	 * @param string             $from    From date.
	 * @param string             $to      To date.
	 * @param array<int,string>  $names   Source id => name.
	 * @param int                $derived Derived articles of the source in the period.
	 */
	private static function render_pairs( int $source, string $from, string $to, array $names, int $derived ): void {
		$pairs = Report::pair_rows( Table::source_pairs( $source, $from, $to ), $source, $names, $derived );
		echo '<h3>' . esc_html__( 'Same wording: pairs', 'cross-source-fact-check' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Articles in the same cluster: the oldest is the template, the others are derived. Pairs count which source took over from which; the share rests on the derived articles of this source and is only shown from 20 statements and 20 checked cases. A high share is a measurement, not a downgrade of the source.', 'cross-source-fact-check' ) . '</p>';
		echo '<h4>' . esc_html__( 'Takes over most often from', 'cross-source-fact-check' ) . '</h4>';
		self::render_pair_table( $pairs['takes'], true );
		echo '<h4>' . esc_html__( 'Passes on most often to', 'cross-source-fact-check' ) . '</h4>';
		self::render_pair_table( $pairs['gives'], false );
	}

	/**
	 * One pair table, most frequent partner first.
	 *
	 * @param array<int,array<string,mixed>> $partners   Pair rows of Report::pair_rows().
	 * @param bool                           $with_share Show the share column.
	 */
	private static function render_pair_table( array $partners, bool $with_share ): void {
		if ( ! $partners ) {
			echo '<p>' . esc_html__( 'No pairs in this period.', 'cross-source-fact-check' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Source', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Articles', 'cross-source-fact-check' ) . '</th>';
		if ( $with_share ) {
			echo '<th scope="col">' . esc_html__( 'Share of derived', 'cross-source-fact-check' ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( array_slice( $partners, 0, 10 ) as $pair ) {
			echo '<tr><td>' . esc_html( (string) $pair['name'] ) . '</td><td>' . (int) $pair['n'] . '</td>';
			if ( $with_share ) {
				echo '<td>' . esc_html( self::pct( $pair['share'] ?? null ) ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Events in which the source reported first.
	 *
	 * @param int    $source Source id.
	 * @param string $from   From date.
	 * @param string $to     To date.
	 */
	private static function render_firsts( int $source, string $from, string $to ): void {
		$events = Report::first_events( Table::source_event_members( $source, $from, $to ), $source, 20 );
		echo '<h3>' . esc_html__( 'Events this source reported first', 'cross-source-fact-check' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Only events with at least two sources count. "Behind" is the median of the other sources after the first one, in minutes. The time comes from the feed when it is plausible and otherwise from the first retrieval.', 'cross-source-fact-check' ) . '</p>';
		if ( ! $events ) {
			echo '<p>' . esc_html__( 'No such event in this period.', 'cross-source-fact-check' ) . '</p>';
			return;
		}
		$heads = array(
			__( 'Date', 'cross-source-fact-check' ),
			__( 'Headline', 'cross-source-fact-check' ),
			__( 'Section', 'cross-source-fact-check' ),
			__( 'Sources', 'cross-source-fact-check' ),
			__( 'Behind (minutes)', 'cross-source-fact-check' ),
		);
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( $heads as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $events as $event ) {
			$headline = (string) $event['headline'];
			echo '<tr><td>' . esc_html( wp_date( 'Y-m-d H:i', (int) $event['at'] ) ) . '</td><td>';
			if ( (int) $event['post_id'] > 0 && '' !== $headline ) {
				echo '<a href="' . esc_url( (string) get_permalink( (int) $event['post_id'] ) ) . '">' . esc_html( $headline ) . '</a>';
			} else {
				echo esc_html( '' === $headline ? '–' : $headline );
			}
			echo '</td><td>' . esc_html( '' === (string) $event['ressort'] ? '–' : (string) $event['ressort'] ) . '</td><td>' . (int) $event['sources'] . '</td><td>' . ( null === $event['lag'] ? '–' : esc_html( number_format_i18n( (float) $event['lag'], 0 ) ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Tab "Source reliability (test set)": per source the confirmed labels of the test set.
	 *
	 * The measurement is stored by the command "wp factchecker sources-quality"; the page only reads it.
	 */
	private static function render_source_quality(): void {
		$stored = SourceQuality::stored();
		$rows   = isset( $stored['rows'] ) && is_array( $stored['rows'] ) ? array_values( array_filter( $stored['rows'], 'is_array' ) ) : array();
		echo '<p class="description">' . esc_html__( 'Measured on the hand-confirmed test set: how often a source carried a claim and how that claim was confirmed. The hit rate is the share of covered claims among all confirmed claims that name the source. A share is only shown from the stated number of confirmed claims.', 'cross-source-fact-check' ) . '</p>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No measurement stored yet. Run the command with a confirmed test set, then reload this page.', 'cross-source-fact-check' ) . '</p>';
			echo '<p><code>wp factchecker sources-quality tests/faktencheck/ergebnis.json</code></p>';
			return;
		}
		$min   = isset( $stored['min'] ) ? max( 1, (int) $stored['min'] ) : SourceQuality::MIN;
		$parts = array();
		if ( ! empty( $stored['at'] ) ) {
			/* translators: %s: date and time */
			$parts[] = sprintf( __( 'Measured at %s.', 'cross-source-fact-check' ), wp_date( 'Y-m-d H:i', (int) $stored['at'] ) );
		}
		/* translators: 1: number of confirmed posts, 2: number of skipped posts */
		$parts[] = sprintf( __( 'Confirmed posts: %1$d, skipped: %2$d.', 'cross-source-fact-check' ), (int) ( $stored['confirmed'] ?? 0 ), (int) ( $stored['skipped'] ?? 0 ) );
		/* translators: %d: minimum number of confirmed claims */
		$parts[] = sprintf( __( 'Minimum per source: %d confirmed claims.', 'cross-source-fact-check' ), $min );
		if ( ! empty( $stored['sha256'] ) ) {
			$parts[] = 'SHA-256 ' . substr( (string) $stored['sha256'], 0, 12 );
		}
		echo '<p>' . esc_html( implode( ' ', $parts ) ) . '</p>';
		$labels = SourcePostType::reliability_options();
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Source', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Reliability (set by hand)', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Confirmed claims', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Covered', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Partly', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Not verifiable', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Hit rate', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$reliability = (string) ( $row['reliability'] ?? 'normal' );
			echo '<tr><td>' . esc_html( (string) ( $row['source'] ?? '' ) ) . '</td><td>' . esc_html( (string) ( $labels[ $reliability ] ?? $reliability ) ) . '</td><td>' . (int) ( $row['claims'] ?? 0 ) . '</td><td>' . (int) ( $row['gedeckt'] ?? 0 ) . '</td><td>' . (int) ( $row['teilweise'] ?? 0 ) . '</td><td>' . (int) ( $row['nicht belegbar'] ?? 0 ) . '</td><td>' . esc_html( self::pct( isset( $row['hit_rate'] ) ? ( null === $row['hit_rate'] ? null : (float) $row['hit_rate'] ) : null ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<h3>' . esc_html__( 'By reliability', 'cross-source-fact-check' ) . '</h3><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Reliability (set by hand)', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Sources', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Confirmed claims', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Covered', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Partly', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Not verifiable', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Hit rate', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
		foreach ( SourceQuality::by_reliability( $rows, $min ) as $sum ) {
			$reliability = (string) ( $sum['reliability'] ?? 'normal' );
			echo '<tr><td>' . esc_html( (string) ( $labels[ $reliability ] ?? $reliability ) ) . '</td><td>' . (int) ( $sum['sources'] ?? 0 ) . '</td><td>' . (int) ( $sum['claims'] ?? 0 ) . '</td><td>' . (int) ( $sum['gedeckt'] ?? 0 ) . '</td><td>' . (int) ( $sum['teilweise'] ?? 0 ) . '</td><td>' . (int) ( $sum['nicht belegbar'] ?? 0 ) . '</td><td>' . esc_html( self::pct( isset( $sum['hit_rate'] ) ? ( null === $sum['hit_rate'] ? null : (float) $sum['hit_rate'] ) : null ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Claims confirmed as "not verifiable" name no source in the test set, so that column only fills when a correction keeps the source. The reliability is set by hand and is not checked by the measurement itself.', 'cross-source-fact-check' ) . '</p>';
	}

	/**
	 * Tab "AI cost": measured token use and cost per connection and model, and per finished check.
	 */
	private static function render_cost(): void {
		$rows = Extra::cost_report();
		echo '<p class="description">' . esc_html__( 'Measured from the real calls since the token count began, priced with the approximate price list. Per check = cost divided by the finished checks with this model since then; a check with a retry on a stronger model counts for both.', 'cross-source-fact-check' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Connection', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Model', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Calls', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Tokens', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Cost (USD)', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Checks', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Per check (USD)', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="7">' . esc_html__( 'No token use measured yet.', 'cross-source-fact-check' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			echo '<tr><td>' . esc_html( (string) $r['connection'] ) . '</td><td>' . esc_html( (string) $r['model'] ) . '</td><td>' . (int) $r['calls'] . '</td><td>' . esc_html( number_format_i18n( (int) $r['tokens'] ) ) . '</td><td>' . ( null === $r['usd'] ? '–' : esc_html( number_format_i18n( (float) $r['usd'], 2 ) ) ) . '</td><td>' . (int) $r['checks'] . '</td><td>' . ( null === $r['per_check'] ? '–' : esc_html( number_format_i18n( (float) $r['per_check'], 3 ) ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Tab "Breaking news": how many, by reason, and how many were not confirmed by the check.
	 *
	 * @param int $days Days.
	 */
	private static function render_breaking( int $days ): void {
		list( $from, $to ) = self::period( $days, time() );
		$events            = Extra::breaking_events( (int) strtotime( $from . ' 00:00:00 UTC' ), (int) strtotime( $to . ' 00:00:00 UTC' ) + DAY_IN_SECONDS );
		$sum               = Extra::breaking( $events );
		echo '<p class="description">' . esc_html__( 'A breaking event counts as not confirmed when its check ended contradictory, not verifiable or held. A share is only shown from at least 20 checked events.', 'cross-source-fact-check' ) . '</p>';
		/* translators: 1: number of breaking events, 2: checked, 3: not confirmed, 4: share */
		echo '<p>' . esc_html( sprintf( __( 'Breaking events: %1$d, checked: %2$d, not confirmed: %3$d (%4$s).', 'cross-source-fact-check' ), $sum['total'], $sum['checked'], $sum['not_confirmed'], self::pct( $sum['share'] ) ) ) . '</p>';
		$reasons = \Factchecker\Breaking\Detector::reasons();
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Reason', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Events', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Not confirmed', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
		foreach ( $sum['reasons'] as $reason => $n ) {
			echo '<tr><td>' . esc_html( $reasons[ $reason ] ?? ( '' === $reason ? '–' : $reason ) ) . '</td><td>' . (int) $n['total'] . '</td><td>' . (int) $n['not_confirmed'] . '</td></tr>';
		}
		echo '</tbody></table><h3>' . esc_html__( 'Events', 'cross-source-fact-check' ) . '</h3><table class="widefat striped"><tbody>';
		foreach ( $events as $e ) {
			echo '<tr><td>' . esc_html( wp_date( 'Y-m-d H:i', (int) $e['at'] ) ) . '</td><td>' . esc_html( (string) $e['headline'] ) . '</td><td>' . esc_html( '' === $e['rating'] ? '–' : Rating::label( (string) $e['rating'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Tabs W3 (weak confirmation), W4 (run times and errors) and W7 (quality of the AI check): read-only figures, no judgement.
	 *
	 * @param string $tab  weak, runs or quality.
	 * @param int    $days Days.
	 */
	private static function render_quality_tab( string $tab, int $days ): void {
		list( $from, $to ) = self::period( $days, time() );
		$start             = (int) strtotime( $from . ' 00:00:00 UTC' );
		$end               = (int) strtotime( $to . ' 00:00:00 UTC' ) + DAY_IN_SECONDS;
		if ( 'weak' === $tab ) {
			$sum = Quality::weak_events( Quality::weak_event_rows( $start, $end ) );
			echo '<p class="description">' . esc_html__( 'Checked events that ended as "Single source" or rest on teasers only. A list to follow up, not a judgement of the sources.', 'cross-source-fact-check' ) . '</p>';
			/* translators: %d: number of events */
			echo '<p>' . esc_html( sprintf( __( 'Events: %d', 'cross-source-fact-check' ), $sum['total'] ) ) . '</p>';
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Section', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Events', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
			foreach ( $sum['by_ressort'] as $ressort => $n ) {
				echo '<tr><td>' . esc_html( '' === $ressort ? '–' : $ressort ) . '</td><td>' . (int) $n . '</td></tr>';
			}
			echo '</tbody></table><h3>' . esc_html__( 'Events', 'cross-source-fact-check' ) . '</h3><table class="widefat striped"><tbody>';
			foreach ( $sum['list'] as $e ) {
				echo '<tr><td>' . esc_html( wp_date( 'Y-m-d H:i', (int) $e['at'] ) ) . '</td><td>' . esc_html( (string) $e['headline'] ) . '</td><td>' . esc_html( (string) $e['ressort'] ) . '</td><td>' . ( $e['teaser'] ? esc_html__( 'Teaser only', 'cross-source-fact-check' ) : esc_html__( 'Single source', 'cross-source-fact-check' ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
			return;
		}
		$rows = Quality::by_provider( Quality::checks( $start, $end ) );
		if ( 'runs' === $tab ) {
			echo '<p class="description">' . esc_html__( 'Duration and failures of the AI checks per provider and model. Shares are only shown from at least 20 checks.', 'cross-source-fact-check' ) . '</p>';
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Provider', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Model', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Checks', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Median (s)', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( '90th percentile (s)', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Errors', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Kinds of error', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
			if ( ! $rows ) {
				echo '<tr><td colspan="7">' . esc_html__( 'No checks in this period.', 'cross-source-fact-check' ) . '</td></tr>';
			}
			foreach ( $rows as $r ) {
				$kinds = array();
				foreach ( $r['error_kinds'] as $kind => $n ) {
					$kinds[] = $kind . ' ' . $n;
				}
				echo '<tr><td>' . esc_html( (string) $r['provider'] ) . '</td><td>' . esc_html( (string) $r['model'] ) . '</td><td>' . (int) $r['checks'] . '</td><td>' . ( null === $r['median_s'] ? '–' : esc_html( number_format_i18n( (float) $r['median_s'], 1 ) ) ) . '</td><td>' . ( null === $r['p90_s'] ? '–' : esc_html( number_format_i18n( (float) $r['p90_s'], 1 ) ) ) . '</td><td>' . (int) $r['errors'] . ' (' . esc_html( self::pct( $r['share_errors'] ) ) . ')</td><td>' . esc_html( implode( ', ', $kinds ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
			return;
		}
		echo '<p class="description">' . esc_html__( 'How often a check needed a second round, was held because quotes were not found, or returned no valid JSON, per provider and model. Shares are only shown from at least 20 checks.', 'cross-source-fact-check' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Provider', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Model', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Checks', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Second round', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Held (quotes not found)', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'No valid JSON', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No checks in this period.', 'cross-source-fact-check' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			echo '<tr><td>' . esc_html( (string) $r['provider'] ) . '</td><td>' . esc_html( (string) $r['model'] ) . '</td><td>' . (int) $r['checks'] . '</td><td>' . (int) $r['corrected'] . ' (' . esc_html( self::pct( $r['share_corrected'] ) ) . ')</td><td>' . (int) $r['held'] . ' (' . esc_html( self::pct( $r['share_held'] ) ) . ')</td><td>' . (int) $r['no_json'] . ' (' . esc_html( self::pct( $r['share_no_json'] ) ) . ')</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Period selector of one tab (30 days standard, 90 days comparison, 7 days).
	 *
	 * @param int $days Selected period.
	 */
	private static function period_select( int $days ): void {
		echo '<select name="days" aria-label="' . esc_attr__( 'Period', 'cross-source-fact-check' ) . '">';
		foreach ( self::PERIODS as $d ) {
			/* translators: %d: days */
			echo '<option value="' . (int) $d . '"' . selected( $days, $d, false ) . '>' . esc_html( sprintf( __( 'Last %d days', 'cross-source-fact-check' ), $d ) ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * W5: articles per source and section, and the sections that rest on one source only.
	 *
	 * @param int $days Days.
	 */
	private static function render_coverage( int $days ): void {
		list( $from, $to, $days ) = self::period( $days, time() );
		$table                    = Coverage::table( Evaluation::stored( $days ) );
		echo '<form method="get" style="margin:1em 0"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="coverage">';
		self::period_select( $days );
		echo ' <button class="button">' . esc_html__( 'Show', 'cross-source-fact-check' ) . '</button></form>';
		/* translators: 1: from date, 2: to date */
		echo '<p class="description">' . esc_html( sprintf( __( 'Articles per source and section from %1$s to %2$s, counted from the daily counters. A section with only one source is a gap: it rests on one outlet alone.', 'cross-source-fact-check' ), $from, $to ) ) . '</p>';
		if ( ! $table['sources'] ) {
			echo '<p>' . esc_html__( 'No articles in this period.', 'cross-source-fact-check' ) . '</p>';
			return;
		}
		$sections = array_slice( $table['sections'], 0, 12 );
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Source', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Articles', 'cross-source-fact-check' ) . '</th>';
		foreach ( $sections as $section ) {
			echo '<th scope="col">' . esc_html( '' === $section ? __( '(no section)', 'cross-source-fact-check' ) : $section ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $table['sources'] as $source ) {
			echo '<tr><td>' . esc_html( (string) $source['name'] ) . '</td><td>' . (int) $source['total'] . '</td>';
			foreach ( $sections as $section ) {
				$n = (int) ( $source['counts'][ $section ] ?? 0 );
				echo '<td>' . ( $n > 0 ? (int) $n : '–' ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
		if ( count( $table['sections'] ) > count( $sections ) ) {
			/* translators: %d: number of sections not shown */
			echo '<p class="description">' . esc_html( sprintf( __( '%d further sections are not shown in the table.', 'cross-source-fact-check' ), count( $table['sections'] ) - count( $sections ) ) ) . '</p>';
		}
		echo '<h3>' . esc_html__( 'Sections with one source', 'cross-source-fact-check' ) . '</h3>';
		if ( ! $table['gaps'] ) {
			echo '<p>' . esc_html__( 'Every section has at least two sources in this period.', 'cross-source-fact-check' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Section', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Only source', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
		foreach ( $table['gaps'] as $section => $names ) {
			echo '<tr><td>' . esc_html( '' === $section ? __( '(no section)', 'cross-source-fact-check' ) : $section ) . '</td><td>' . esc_html( implode( ', ', $names ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
	/**
	 * W6: distribution of the articles by country, owner, funding and type, for the period, per section and per week.
	 *
	 * @param int $days Days.
	 */
	private static function render_distribution( int $days ): void {
		list( $from, $to, $days ) = self::period( $days, time() );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only selection.
		$attr = isset( $_GET['attr'] ) ? sanitize_key( wp_unslash( $_GET['attr'] ) ) : 'country';
		// phpcs:enable
		if ( ! in_array( $attr, Distribution::KEYS, true ) ) {
			$attr = 'country';
		}
		$labels     = array(
			'country'   => __( 'Country', 'cross-source-fact-check' ),
			'owner'     => __( 'Owner', 'cross-source-fact-check' ),
			'financing' => __( 'Funding', 'cross-source-fact-check' ),
			'genre'     => __( 'Type', 'cross-source-fact-check' ),
		);
		$rows       = Evaluation::stored( $days );
		$daily      = Table::rows( $from, $to );
		$attributes = self::source_attributes( array_values( array_unique( array_merge( self::source_ids( $rows ), self::source_ids( $daily ) ) ) ) );
		$label      = static fn( string $value ): string => '' === $value ? __( '(not set)', 'cross-source-fact-check' ) : $value;

		echo '<form method="get" style="margin:1em 0"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="distribution">';
		self::period_select( $days );
		echo ' <select name="attr" aria-label="' . esc_attr__( 'Countries and owners', 'cross-source-fact-check' ) . '">';
		foreach ( $labels as $key => $text ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $attr, $key, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select> <button class="button">' . esc_html__( 'Show', 'cross-source-fact-check' ) . '</button></form>';
		/* translators: 1: attribute, 2: from date, 3: to date */
		echo '<p class="description">' . esc_html( sprintf( __( 'Distribution of the articles by %1$s from %2$s to %3$s. Sources without the attribute count as "not set". A share is only shown from 20 articles; the weekly figures come from the daily counters.', 'cross-source-fact-check' ), strtolower( $labels[ $attr ] ), $from, $to ) ) . '</p>';
		$values = Distribution::by_value( $rows, $attributes, $attr );
		if ( ! $values ) {
			echo '<p>' . esc_html__( 'No articles in this period.', 'cross-source-fact-check' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html( $labels[ $attr ] ) . '</th><th scope="col">' . esc_html__( 'Articles', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Events', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Sources', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Share', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
		foreach ( $values as $value ) {
			echo '<tr><td>' . esc_html( $label( (string) $value['value'] ) ) . '</td><td>' . (int) $value['articles'] . '</td><td>' . (int) $value['events'] . '</td><td>' . (int) $value['sources'] . '</td><td>' . esc_html( self::pct( $value['share'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h3>' . esc_html__( 'By section', 'cross-source-fact-check' ) . '</h3>';
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Section', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html( $labels[ $attr ] ) . '</th><th scope="col">' . esc_html__( 'Articles', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Events', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
		foreach ( Distribution::by_section( $rows, $attributes, $attr ) as $group ) {
			$shown = array_slice( $group['values'], 0, 6 );
			foreach ( $shown as $value ) {
				echo '<tr><td>' . esc_html( '' === $group['ressort'] ? __( '(no section)', 'cross-source-fact-check' ) : $group['ressort'] ) . '</td><td>' . esc_html( $label( (string) $value['value'] ) ) . '</td><td>' . (int) $value['articles'] . '</td><td>' . (int) $value['events'] . '</td></tr>';
			}
			if ( count( $group['values'] ) > count( $shown ) ) {
				/* translators: 1: number of values, 2: section */
				echo '<tr><td>' . esc_html( '' === $group['ressort'] ? __( '(no section)', 'cross-source-fact-check' ) : $group['ressort'] ) . '</td><td colspan="3"><em>' . esc_html( sprintf( __( '%1$d further values in %2$s are not shown.', 'cross-source-fact-check' ), count( $group['values'] ) - count( $shown ), '' === $group['ressort'] ? __( '(no section)', 'cross-source-fact-check' ) : $group['ressort'] ) ) . '</em></td></tr>';
			}
		}
		echo '</tbody></table>';

		echo '<h3>' . esc_html__( 'By week', 'cross-source-fact-check' ) . '</h3>';
		$weeks = Distribution::by_week( $daily, $attributes, $attr );
		if ( ! $weeks ) {
			echo '<p>' . esc_html__( 'No daily counters in this period.', 'cross-source-fact-check' ) . '</p>';
			return;
		}
		$columns = array();
		foreach ( $weeks as $week ) {
			foreach ( $week['values'] as $value => $n ) {
				$columns[ $value ] = (int) ( $columns[ $value ] ?? 0 ) + (int) $n;
			}
		}
		arsort( $columns );
		$all_columns = count( $columns );
		$columns     = array_slice( $columns, 0, 10, true );
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Week', 'cross-source-fact-check' ) . '</th>';
		foreach ( $columns as $value => $n ) {
			echo '<th scope="col">' . esc_html( $label( (string) $value ) ) . '</th>';
		}
		echo '<th scope="col">' . esc_html__( 'Articles', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
		foreach ( $weeks as $week ) {
			echo '<tr><td>' . esc_html( (string) $week['week'] ) . '</td>';
			foreach ( $columns as $value => $n ) {
				$count = (int) ( $week['values'][ $value ] ?? 0 );
				echo '<td>' . ( $count > 0 ? (int) $count : '–' ) . '</td>';
			}
			echo '<td>' . (int) $week['total'] . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( $all_columns > count( $columns ) ) {
			/* translators: %d: number of values not shown */
			echo '<p class="description">' . esc_html( sprintf( __( '%d further values are not shown in the weekly table.', 'cross-source-fact-check' ), $all_columns - count( $columns ) ) ) . '</p>';
		}
	}
	/**
	 * One rating cell: count and share, "–" for none. Shares stay hidden below the minimum.
	 *
	 * @param int        $count Count.
	 * @param float|null $share Share 0..1.
	 */
	private static function rating_cell( int $count, ?float $share ): string {
		if ( $count <= 0 ) {
			return '–';
		}
		return null === $share ? (string) $count : $count . ' (' . self::pct( $share ) . ')';
	}

	/**
	 * W8: overall ratings of the checked events per week and section.
	 *
	 * @param int $days Days.
	 */
	private static function render_ratings( int $days ): void {
		list( $from, $to, $days ) = self::period( $days, time() );
		$start                    = (int) strtotime( $from . ' 00:00:00 UTC' );
		$end                      = (int) strtotime( $to . ' 00:00:00 UTC' ) + DAY_IN_SECONDS;
		$events                   = Ratings::rows( $start, $end );
		echo '<form method="get" style="margin:1em 0"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="ratings">';
		self::period_select( $days );
		echo ' <button class="button">' . esc_html__( 'Show', 'cross-source-fact-check' ) . '</button></form>';
		/* translators: 1: from date, 2: to date */
		echo '<p class="description">' . esc_html( sprintf( __( 'Overall rating of the checked events from %1$s to %2$s, per week and section. A share is only shown from 20 checked events; below that the table names the count only.', 'cross-source-fact-check' ), $from, $to ) ) . '</p>';
		if ( ! $events ) {
			echo '<p>' . esc_html__( 'No checked events in this period.', 'cross-source-fact-check' ) . '</p>';
			return;
		}
		$weeks    = Ratings::by_week( $events );
		$sections = Ratings::by_section( $events );
		$keys     = Ratings::keys( array_merge( $weeks, $sections ) );

		echo '<h3>' . esc_html__( 'By week', 'cross-source-fact-check' ) . '</h3>';
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Week', 'cross-source-fact-check' ) . '</th>';
		foreach ( $keys as $key ) {
			echo '<th scope="col">' . esc_html( Rating::label( $key ) ) . '</th>';
		}
		echo '<th scope="col">' . esc_html__( 'Checked events', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
		foreach ( $weeks as $week ) {
			echo '<tr><td>' . esc_html( (string) $week['week'] ) . '</td>';
			foreach ( $keys as $key ) {
				echo '<td>' . esc_html( self::rating_cell( (int) ( $week['counts'][ $key ] ?? 0 ), $week['shares'][ $key ] ?? null ) ) . '</td>';
			}
			echo '<td>' . (int) $week['total'] . '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h3>' . esc_html__( 'By section', 'cross-source-fact-check' ) . '</h3>';
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Section', 'cross-source-fact-check' ) . '</th>';
		foreach ( $keys as $key ) {
			echo '<th scope="col">' . esc_html( Rating::label( $key ) ) . '</th>';
		}
		echo '<th scope="col">' . esc_html__( 'Checked events', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
		foreach ( $sections as $section ) {
			echo '<tr><td>' . esc_html( '' === $section['ressort'] ? __( '(no section)', 'cross-source-fact-check' ) : $section['ressort'] ) . '</td>';
			foreach ( $keys as $key ) {
				echo '<td>' . esc_html( self::rating_cell( (int) ( $section['counts'][ $key ] ?? 0 ), $section['shares'][ $key ] ?? null ) ) . '</td>';
			}
			echo '<td>' . (int) $section['total'] . '</td></tr>';
		}
		echo '</tbody></table>';
	}
	/**
	 * W9: where the featured images of the published posts come from, with the estimated cost per AI image.
	 *
	 * @param int $days Days.
	 */
	private static function render_pictures( int $days ): void {
		list( $from, $to, $days ) = self::period( $days, time() );
		$start                    = (int) strtotime( $from . ' 00:00:00 UTC' );
		$end                      = (int) strtotime( $to . ' 00:00:00 UTC' ) + DAY_IN_SECONDS;
		$figures                  = Pictures::figures( Pictures::rows( $start, $end ), Pictures::prices() );
		echo '<form method="get" style="margin:1em 0"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="pictures">';
		self::period_select( $days );
		echo ' <button class="button">' . esc_html__( 'Show', 'cross-source-fact-check' ) . '</button></form>';
		/* translators: 1: from date, 2: to date */
		echo '<p class="description">' . esc_html( sprintf( __( 'Featured images of the posts published from %1$s to %2$s. A share is only shown from 20 posts. The cost is an estimate from the remembered price list; no request is made for it.', 'cross-source-fact-check' ), $from, $to ) ) . '</p>';
		if ( 0 === $figures['total'] ) {
			echo '<p>' . esc_html__( 'No published posts in this period.', 'cross-source-fact-check' ) . '</p>';
			return;
		}
		$labels = array(
			'source'  => __( 'Image of a source', 'cross-source-fact-check' ),
			'commons' => __( 'Wikimedia Commons', 'cross-source-fact-check' ),
			'ai'      => __( 'AI image', 'cross-source-fact-check' ),
			'focus'   => __( 'Focus topic image', 'cross-source-fact-check' ),
			'default' => __( 'Default image', 'cross-source-fact-check' ),
			'other'   => __( 'Set by hand', 'cross-source-fact-check' ),
			'none'    => __( 'No image', 'cross-source-fact-check' ),
		);
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Kind', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Posts', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Share', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
		foreach ( Pictures::KINDS as $kind ) {
			echo '<tr><td>' . esc_html( $labels[ $kind ] ) . '</td><td>' . (int) $figures['kinds'][ $kind ] . '</td><td>' . esc_html( self::pct( $figures['shares'][ $kind ] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h3>' . esc_html__( 'AI images', 'cross-source-fact-check' ) . '</h3>';
		/* translators: 1: number of AI images, 2: number with a known price, 3: number without a known price, 4: estimated cost, 5: cost per image */
		echo '<p>' . esc_html( sprintf( __( 'AI images: %1$d, with a known price: %2$d, without a known price: %3$d, estimated cost: %4$s USD, per image: %5$s USD.', 'cross-source-fact-check' ), (int) $figures['ai']['images'], (int) $figures['ai']['known'], (int) $figures['ai']['unknown'], null === $figures['ai']['cost'] ? '–' : number_format_i18n( (float) $figures['ai']['cost'], 2 ), null === $figures['ai']['per_image'] ? '–' : number_format_i18n( (float) $figures['ai']['per_image'], 3 ) ) ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Provider', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Model', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Images', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'With a known price', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Cost (USD)', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Per image (USD)', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
		if ( ! $figures['providers'] ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No AI images in this period.', 'cross-source-fact-check' ) . '</td></tr>';
		}
		foreach ( $figures['providers'] as $provider ) {
			$known = (int) $provider['known'];
			echo '<tr><td>' . esc_html( (string) $provider['provider'] ) . '</td><td>' . esc_html( (string) $provider['model'] ) . '</td><td>' . (int) $provider['images'] . '</td><td>' . (int) $known . '</td><td>' . ( $known > 0 ? esc_html( number_format_i18n( (float) $provider['cost'], 2 ) ) : '–' ) . '</td><td>' . ( $known > 0 ? esc_html( number_format_i18n( (float) $provider['cost'] / $known, 3 ) ) : '–' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'The default image and "no image" are the visible trace of excluded topics and failed steps; the reason is not stored per post. The figures are key figures, not a judgement of the sources.', 'cross-source-fact-check' ) . '</p>';
	}
}
