<?php
/**
 * Backend page "Source evaluation": quality, same wording as other sources, and speed per source.
 * Reads only the daily counters (see Stats\Nightly); nothing is calculated while the page is built.
 *
 * @package Factchecker
 */

namespace Factchecker\Admin;

use Factchecker\Stats\Nightly;
use Factchecker\Stats\Report;
use Factchecker\Stats\Table;

defined( 'ABSPATH' ) || exit;

/**
 * Table, period, section filter, one source in detail, CSV export.
 */
final class StatsPage {

	public const SLUG = 'factchecker-stats';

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
	 * Period from the request: 7, 30 or 90 days ending yesterday.
	 *
	 * @param int $days Days.
	 * @param int $now  Time.
	 * @return array{0:string,1:string,2:int} From, to, days.
	 */
	public static function period( int $days, int $now ): array {
		$days = in_array( $days, array( 7, 30, 90 ), true ) ? $days : 30;
		return array( gmdate( 'Y-m-d', $now - $days * DAY_IN_SECONDS ), gmdate( 'Y-m-d', $now - DAY_IN_SECONDS ), $days );
	}

	/**
	 * Rows of the table from the request values.
	 *
	 * @param int    $days    Days.
	 * @param string $ressort Section.
	 * @param string $sort    Column.
	 * @param bool   $desc    Descending.
	 * @return array<int,array<string,mixed>>
	 */
	public static function rows( int $days, string $ressort, string $sort, bool $desc ): array {
		list( $from, $to ) = self::period( $days, time() );
		return Report::sort( Report::by_source( Table::rows( $from, $to ), $ressort ), $sort, $desc );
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
		$days    = isset( $_GET['days'] ) ? (int) $_GET['days'] : 30;
		$ressort = isset( $_GET['ressort'] ) ? sanitize_text_field( wp_unslash( $_GET['ressort'] ) ) : '';
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="source-evaluation.csv"' );
		echo Report::csv( self::rows( $days, $ressort, 'name', false ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV, cells defused in Report::csv().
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
		$days    = isset( $_GET['days'] ) ? (int) $_GET['days'] : 30;
		$ressort = isset( $_GET['ressort'] ) ? sanitize_text_field( wp_unslash( $_GET['ressort'] ) ) : '';
		$sort    = isset( $_GET['sort'] ) ? sanitize_key( wp_unslash( $_GET['sort'] ) ) : 'articles';
		$desc    = ! isset( $_GET['dir'] ) || 'asc' !== $_GET['dir'];
		$source  = isset( $_GET['source'] ) ? (int) $_GET['source'] : 0;
		// phpcs:enable
		list( $from, $to, $days ) = self::period( $days, time() );
		$all                      = Table::rows( $from, $to );
		$rows                     = Report::sort( Report::by_source( $all, $ressort ), $sort, $desc );
		$ressorts                 = array_values( array_unique( array_filter( array_map( static fn( array $r ): string => (string) $r['ressort'], $all ) ) ) );
		sort( $ressorts );
		$state = (array) get_option( Nightly::STATE, array() );
		echo '<div class="wrap"><h1>' . esc_html__( 'Source evaluation', 'cross-source-fact-check' ) . '</h1>';
		echo '<p class="description">' . esc_html__( 'Key figures, not a judgement of the newsroom. They count how sources appeared in the checks of the period; a share is only shown from at least 20 cases, below that it says "too little data". Calculated at night in the background.', 'cross-source-fact-check' ) . '</p>';
		if ( ! empty( $state['at'] ) ) {
			/* translators: 1: last counted day, 2: date and time */
			echo '<p class="description">' . esc_html( sprintf( __( 'Counted up to %1$s (updated %2$s).', 'cross-source-fact-check' ), (string) ( $state['last'] ?? '' ), wp_date( 'Y-m-d H:i', (int) $state['at'] ) ) ) . '</p>';
		}
		if ( $source > 0 ) {
			self::render_source( $source, $from, $to, $rows );
		}
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><select name="days">';
		foreach ( array( 7, 30, 90 ) as $d ) {
			/* translators: %d: days */
			echo '<option value="' . (int) $d . '"' . selected( $days, $d, false ) . '>' . esc_html( sprintf( __( 'Last %d days', 'cross-source-fact-check' ), $d ) ) . '</option>';
		}
		echo '</select> <select name="ressort"><option value="">' . esc_html__( 'All sections', 'cross-source-fact-check' ) . '</option>';
		foreach ( $ressorts as $r ) {
			echo '<option value="' . esc_attr( $r ) . '"' . selected( $ressort, $r, false ) . '>' . esc_html( $r ) . '</option>';
		}
		echo '</select> <button class="button">' . esc_html__( 'Show', 'cross-source-fact-check' ) . '</button> ';
		echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=factchecker_stats_csv&days=' . $days . '&ressort=' . rawurlencode( $ressort ) ), 'factchecker_stats_csv' ) ) . '">' . esc_html__( 'Export CSV', 'cross-source-fact-check' ) . '</a></form>';
		$base  = admin_url( 'admin.php?page=' . self::SLUG . '&days=' . $days . '&ressort=' . rawurlencode( $ressort ) );
		$heads = array(
			'name'        => __( 'Source', 'cross-source-fact-check' ),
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
		if ( ! $rows ) {
			echo '<tr><td colspan="8">' . esc_html__( 'No data yet. The counters are calculated at night; the button below starts the calculation now.', 'cross-source-fact-check' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			echo '<tr><td><a href="' . esc_url( $base . '&source=' . (int) $r['source_id'] ) . '">' . esc_html( (string) $r['name'] ) . '</a></td><td>' . (int) $r['articles'] . '</td><td>' . esc_html( self::pct( $r['full_share'] ) ) . '</td><td>' . esc_html( self::pct( $r['hit_rate'] ) ) . ' <small>(' . (int) $r['supports'] . ')</small></td><td>' . esc_html( self::pct( $r['copy_share'] ) ) . '</td><td>' . (int) $r['firsts'] . '</td><td>' . esc_html( self::pct( $r['first_share'] ) ) . '</td><td>' . ( null === $r['median_lag'] ? '–' : esc_html( number_format_i18n( (float) $r['median_lag'], 0 ) ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Speed uses the time in the feed when it is plausible and otherwise the time of the first retrieval; both depend on the source and on how often it is fetched. Only events with at least two sources count.', 'cross-source-fact-check' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="factchecker_stats_run">';
		wp_nonce_field( 'factchecker_stats_run' );
		echo '<button class="button">' . esc_html__( 'Calculate now', 'cross-source-fact-check' ) . '</button></form></div>';
	}

	/**
	 * Detail block of one source: who it takes over from and who takes over from it.
	 *
	 * @param int                            $source Source id.
	 * @param string                         $from   From date.
	 * @param string                         $to     To date.
	 * @param array<int,array<string,mixed>> $rows   Table rows (for names).
	 */
	private static function render_source( int $source, string $from, string $to, array $rows ): void {
		$names = array();
		foreach ( $rows as $r ) {
			$names[ (int) $r['source_id'] ] = (string) $r['name'];
		}
		$takes = array();
		$gives = array();
		foreach ( Table::pairs( $from, $to ) as $p ) {
			if ( $p['source_id'] === $source ) {
				$takes[ $p['from_id'] ] = $p['n'];
			}
			if ( $p['from_id'] === $source ) {
				$gives[ $p['source_id'] ] = $p['n'];
			}
		}
		arsort( $takes );
		arsort( $gives );
		echo '<h2>' . esc_html( $names[ $source ] ?? '#' . $source ) . '</h2>';
		foreach ( array(
			__( 'Takes over most often from', 'cross-source-fact-check' ) => $takes,
			__( 'Passes on most often to', 'cross-source-fact-check' )     => $gives,
		) as $label => $list ) {
			echo '<p><strong>' . esc_html( $label ) . ':</strong> ';
			$parts = array();
			foreach ( array_slice( $list, 0, 5, true ) as $id => $n ) {
				$parts[] = esc_html( ( $names[ $id ] ?? '#' . $id ) . ' (' . $n . ')' );
			}
			echo $parts ? implode( ', ', $parts ) : '–'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			echo '</p>';
		}
	}
}
