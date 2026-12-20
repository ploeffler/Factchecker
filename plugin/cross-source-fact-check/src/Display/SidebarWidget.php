<?php
/**
 * Classic widget for one sidebar building block (see Sidebar).
 *
 * @package Factchecker
 */

namespace Factchecker\Display;

defined( 'ABSPATH' ) || exit;

/**
 * One class for all building blocks, set up with the slug.
 */
final class SidebarWidget extends \WP_Widget {

	/** @var string Building block. */
	private string $slug;

	/**
	 * Sets up the widget.
	 *
	 * @param string $slug Building block.
	 */
	public function __construct( string $slug ) {
		$this->slug = $slug;
		$part       = Sidebar::part( $slug );
		parent::__construct(
			'factchecker_' . $slug,
			/* translators: %s: name of the building block, e.g. Rating */
			sprintf( __( 'Fact check: %s', 'cross-source-fact-check' ), $part['title'] ),
			array(
				'description'                 => $part['description'],
				'customize_selective_refresh' => true,
			)
		);
	}

	/**
	 * Front end. Nothing is printed, not even the frame, outside a checked event.
	 *
	 * @param array<string,mixed> $args     Sidebar arguments.
	 * @param array<string,mixed> $instance Settings.
	 */
	public function widget( $args, $instance ) {
		$part = Sidebar::part( $this->slug );
		$body = Sidebar::render(
			$this->slug,
			array(
				'title'   => '',
				'compact' => ! empty( $instance['compact'] ),
				'count'   => (int) ( $instance['count'] ?? $part['count'] ),
			),
			Sidebar::current_post()
		);
		if ( '' === $body ) {
			return;
		}
		$title = apply_filters( 'widget_title', (string) ( $instance['title'] ?? $part['title'] ), $instance, $this->id_base );
		echo $args['before_widget']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup of the theme.
		if ( '' !== $title ) {
			echo $args['before_title'] . esc_html( $title ) . $args['after_title']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup of the theme.
		}
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Sidebar.
		echo $args['after_widget']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup of the theme.
	}

	/**
	 * Settings form.
	 *
	 * @param array<string,mixed> $instance Settings.
	 */
	public function form( $instance ) {
		$part = Sidebar::part( $this->slug );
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
		return array(
			'title'   => sanitize_text_field( (string) ( $new_instance['title'] ?? '' ) ),
			'count'   => max( 1, min( 50, (int) ( $new_instance['count'] ?? Sidebar::part( $this->slug )['count'] ) ) ),
			'compact' => ! empty( $new_instance['compact'] ),
		);
	}
}
