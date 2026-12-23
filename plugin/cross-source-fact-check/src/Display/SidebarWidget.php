<?php
/**
 * Classic widget for one sidebar building block (see Sidebar).
 *
 * @package Factchecker
 */

namespace Factchecker\Display;

use Factchecker\Check\ClaimStatus;
use Factchecker\Publish\ClaimReview;

defined( 'ABSPATH' ) || exit;

/**
 * One class for all building blocks, set up with the slug.
 *
 * The summary is a building block of its own: a traffic light of the check
 * with the number of claims per status and one line that sums them up. Like
 * the other blocks it shows nothing outside a checked event post.
 */
final class SidebarWidget extends \WP_Widget {

	/** Slug of the summary: traffic light and claim counts of the shown check. */
	public const SUMMARY = 'summary';

	/** @var string Building block. */
	private string $slug;

	/**
	 * Sets up the widget.
	 *
	 * @param string $slug Building block.
	 */
	public function __construct( string $slug ) {
		$this->slug = $slug;
		$part       = self::part( $slug );
		parent::__construct(
			'factchecker_' . $slug,
			/* translators: %s: name of the building block, e.g. Rating */
			sprintf( __( 'Fact check: %s', 'cross-source-fact-check' ), $part['title'] ),
			array(
				'description'                 => $part['description'],
				'customize_selective_refresh' => true,
			)
		);
		self::register_summary();
	}

	/**
	 * Front end. Nothing is printed, not even the frame, outside a checked event.
	 *
	 * @param array<string,mixed> $args     Sidebar arguments.
	 * @param array<string,mixed> $instance Settings.
	 */
	public function widget( $args, $instance ) {
		$body = $this->body( (array) $instance );
		if ( '' === $body ) {
			return;
		}
		$part  = self::part( $this->slug );
		$title = apply_filters( 'widget_title', (string) ( $instance['title'] ?? $part['title'] ), $instance, $this->id_base );
		echo $args['before_widget']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup of the theme.
		if ( '' !== $title ) {
			echo $args['before_title'] . esc_html( $title ) . $args['after_title']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup of the theme.
		}
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Sidebar and in render().
		echo $args['after_widget']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup of the theme.
	}

	/**
	 * Settings form.
	 *
	 * @param array<string,mixed> $instance Settings.
	 */
	public function form( $instance ) {
		$part = self::part( $this->slug );
		printf(
			'<p><label for="%1$s">%2$s</label><input class="widefat" id="%1$s" name="%3$s" type="text" value="%4$s"></p>',
			esc_attr( $this->get_field_id( 'title' ) ),
			esc_html__( 'Title', 'cross-source-fact-check' ),
			esc_attr( $this->get_field_name( 'title' ) ),
			esc_attr( (string) ( $instance['title'] ?? $part['title'] ) )
		);
		if ( $part['count'] > 0 ) {
			printf(
				'<p><label for="%1$s">%2$s</label> <input class="tiny-text" id="%1$s" name="%3$s" type="number" min="1" max="50" value="%4$d"></p>',
				esc_attr( $this->get_field_id( 'count' ) ),
				esc_html__( 'Maximum number of entries', 'cross-source-fact-check' ),
				esc_attr( $this->get_field_name( 'count' ) ),
				(int) ( $instance['count'] ?? $part['count'] )
			);
		}
		printf(
			'<p><input class="checkbox" id="%1$s" name="%2$s" type="checkbox" value="1"%3$s> <label for="%1$s">%4$s</label></p>',
			esc_attr( $this->get_field_id( 'compact' ) ),
			esc_attr( $this->get_field_name( 'compact' ) ),
			checked( ! empty( $instance['compact'] ), true, false ),
			esc_html__( 'Compact (for narrow columns)', 'cross-source-fact-check' )
		);
		return '';
	}

	/**
	 * Saves the settings.
	 *
	 * @param array<string,mixed> $new_instance New settings.
	 * @param array<string,mixed> $old_instance Old settings.
	 * @return array<string,mixed>
	 */
	public function update( $new_instance, $old_instance ) {
		$settings = array(
			'title' => sanitize_text_field( (string) ( $new_instance['title'] ?? '' ) ),
		);
		if ( self::SUMMARY !== $this->slug ) {
			$settings['count'] = max( 1, min( 50, (int) ( $new_instance['count'] ?? self::part( $this->slug )['count'] ) ) );
		}
		$settings['compact'] = ! empty( $new_instance['compact'] );
		return $settings;
	}

	/**
	 * Summary of the check: one line with the counts and the traffic light with
	 * symbol, colour and written label per status. Empty without a check.
	 *
	 * @param array<string,mixed> $settings compact.
	 * @param int                 $post_id  Post id.
	 */
	public static function render( array $settings, int $post_id ): string {
		$inner = $post_id > 0 ? self::inner( $post_id ) : '';
		if ( '' === $inner ) {
			return '';
		}
		Frontend::enqueue();
		return '<div class="fc-side fc-side-summary' . ( ! empty( $settings['compact'] ) ? ' fc-side-compact' : '' ) . '">' . $inner . '</div>';
	}

	/**
	 * Claims per level of a post; empty while the post has no check. Shared
	 * with the header element so both show the same traffic light.
	 *
	 * @param int $post_id Post id.
	 * @return array<string,int>
	 */
	public static function counts_for( int $post_id ): array {
		return $post_id > 0 ? self::counts( ClaimReview::stored( $post_id ) ) : array();
	}

	/**
	 * Counts line and traffic light of a post; empty while the post has no check.
	 *
	 * @param int $post_id Post id.
	 */
	public static function inner( int $post_id ): string {
		$counts = self::counts( ClaimReview::stored( $post_id ) );
		if ( ! $counts ) {
			return '';
		}
		$html = '<p class="fc-side-summary-line">' . esc_html( self::sum_line( $counts ) ) . '</p><ul class="fc-side-list fc-side-ampel">';
		foreach ( self::levels() as $level => $def ) {
			$badge = 'fc-badge' . ( '' !== $def['rating'] ? ' fc-r-' . $def['rating'] : '' );
			$html .= '<li class="fc-side-ampel-' . esc_attr( $level ) . '">'
				. '<span class="' . esc_attr( $badge ) . '"><span aria-hidden="true">' . esc_html( $def['symbol'] ) . '</span> ' . esc_html( $def['label'] ) . '</span>'
				. ' <span class="fc-muted">' . esc_html( (string) $counts[ $level ] ) . '</span></li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Traffic light levels in display order: the statuses behind each level, the
	 * symbol, the badge rating that carries the colour, and the written label.
	 * The label always names the status, so the colour is never the only sign.
	 *
	 * Four levels as in the concept: green tick for covered, yellow half circle
	 * for partially covered, red cross for contradicted (also conflicting) and
	 * grey question mark for not verifiable (also pending).
	 *
	 * @return array<string,array{statuses:string[],symbol:string,rating:string,label:string}>
	 */
	public static function levels(): array {
		return array(
			'covered'      => array(
				'statuses' => array( ClaimStatus::COVERED ),
				'symbol'   => '✓',
				'rating'   => 'official',
				'label'    => __( 'Covered', 'cross-source-fact-check' ),
			),
			'partial'      => array(
				'statuses' => array( ClaimStatus::PARTIAL ),
				'symbol'   => '◐',
				'rating'   => 'single',
				'label'    => __( 'Partially covered', 'cross-source-fact-check' ),
			),
			'contradicted' => array(
				'statuses' => array( ClaimStatus::CONTRADICTED, ClaimStatus::CONFLICTING ),
				'symbol'   => '✕',
				'rating'   => 'contradictory',
				'label'    => __( 'Contradicted', 'cross-source-fact-check' ),
			),
			'unverifiable' => array(
				'statuses' => array( ClaimStatus::UNVERIFIABLE, ClaimStatus::PENDING ),
				'symbol'   => '?',
				'rating'   => '',
				'label'    => __( 'Not verifiable', 'cross-source-fact-check' ),
			),
		);
	}

	/**
	 * Claims per level; empty without claims, so nothing is shown before a check.
	 *
	 * @param array<int,array<string,mixed>> $claims Stored claims.
	 * @return array<string,int>
	 */
	private static function counts( array $claims ): array {
		if ( ! $claims ) {
			return array();
		}
		$counts = array_fill_keys( array_keys( self::levels() ), 0 );
		foreach ( $claims as $claim ) {
			++$counts[ self::level( (string) ( $claim['status'] ?? '' ) ) ];
		}
		return $counts;
	}

	/**
	 * Level of one claim status; unknown statuses count as not verifiable.
	 *
	 * @param string $status Status from ClaimStatus.
	 */
	private static function level( string $status ): string {
		foreach ( self::levels() as $level => $def ) {
			if ( in_array( $status, $def['statuses'], true ) ) {
				return $level;
			}
		}
		return 'unverifiable';
	}

	/**
	 * One line with the number of claims and their distribution, e.g.
	 * "7 claims: 4 covered, 2 partially covered, 1 not verifiable".
	 *
	 * @param array<string,int> $counts Count per level.
	 */
	private static function sum_line( array $counts ): string {
		$total = array_sum( $counts );
		/* translators: %d: number of claims */
		$line  = sprintf( _n( '%d claim', '%d claims', $total, 'cross-source-fact-check' ), $total );
		$parts = array();
		foreach ( self::levels() as $level => $def ) {
			if ( $counts[ $level ] > 0 ) {
				$parts[] = $counts[ $level ] . ' ' . mb_strtolower( $def['label'] );
			}
		}
		return $parts ? $line . ': ' . implode( ', ', $parts ) : $line;
	}

	/**
	 * Body of the widget; empty when the shown post has nothing to show.
	 *
	 * @param array<string,mixed> $instance Settings.
	 */
	private function body( array $instance ): string {
		$post_id = Sidebar::current_post();
		if ( self::SUMMARY === $this->slug ) {
			return self::render( array( 'compact' => ! empty( $instance['compact'] ) ), $post_id );
		}
		return Sidebar::render(
			$this->slug,
			array(
				'title'   => '',
				'compact' => ! empty( $instance['compact'] ),
				'count'   => (int) ( $instance['count'] ?? self::part( $this->slug )['count'] ),
			),
			$post_id
		);
	}

	/**
	 * Definition of a building block; the summary is no part of Sidebar::SLUGS.
	 *
	 * @param string $slug Building block.
	 * @return array{title:string,description:string,count:int}
	 */
	private static function part( string $slug ): array {
		if ( self::SUMMARY === $slug ) {
			return array(
				'title'       => __( 'Summary', 'cross-source-fact-check' ),
				'description' => __( 'Traffic light of the check with the number of covered, partially covered, contradicted and not verifiable claims.', 'cross-source-fact-check' ),
				'count'       => 0,
			);
		}
		return Sidebar::part( $slug );
	}

	/**
	 * Registers the summary widget once, while the widgets are set up next to
	 * the building blocks of Sidebar::widgets().
	 */
	private static function register_summary(): void {
		static $registered = false;
		if ( $registered ) {
			return;
		}
		$registered = true;
		register_widget( new self( self::SUMMARY ) );
	}
}
