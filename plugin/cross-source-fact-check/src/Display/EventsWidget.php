<?php
/**
 * Classic widget for the event list.
 *
 * @package Factchecker
 */

namespace Factchecker\Display;

defined( 'ABSPATH' ) || exit;

/**
 * Widget "Checked events".
 */
final class EventsWidget extends \WP_Widget {

	/**
	 * Sets up the widget.
	 */
	public function __construct() {
		parent::__construct(
			'factchecker_events',
			__( 'Checked events', 'cross-source-fact-check' ),
			array(
				'description'                 => __( 'Latest events with rating, claims and outlets.', 'cross-source-fact-check' ),
				'customize_selective_refresh' => true,
			)
		);
	}

	/**
	 * Front end.
	 *
	 * @param array<string,mixed> $args     Sidebar arguments.
	 * @param array<string,mixed> $instance Settings.
	 */
	public function widget( $args, $instance ) {
		$title = apply_filters( 'widget_title', (string) ( $instance['title'] ?? __( 'Checked events', 'cross-source-fact-check' ) ), $instance, $this->id_base );
		echo $args['before_widget']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup of the theme.
		if ( '' !== $title ) {
			echo $args['before_title'] . esc_html( $title ) . $args['after_title']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup of the theme.
		}
		$list = EventList::render(
			array(
				'count'       => (int) ( $instance['count'] ?? 5 ),
				'filters'     => ! empty( $instance['filters'] ),
				'style'       => (string) ( $instance['style'] ?? '' ),
				'per_source'  => (int) ( $instance['per_source'] ?? 0 ),
				'per_ressort' => (int) ( $instance['per_ressort'] ?? 0 ),
				'mix'         => ! empty( $instance['mix'] ),
			)
		);
		echo $list; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in render().
		echo $args['after_widget']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup of the theme.
	}

	/**
	 * Settings form.
	 *
	 * @param array<string,mixed> $instance Settings.
	 */
	public function form( $instance ) {
		$title   = (string) ( $instance['title'] ?? __( 'Checked events', 'cross-source-fact-check' ) );
		$count   = (int) ( $instance['count'] ?? 5 );
		$filters = ! empty( $instance['filters'] );
		printf(
			'<p><label for="%1$s">%2$s</label><input class="widefat" id="%1$s" name="%3$s" type="text" value="%4$s"></p>',
			esc_attr( $this->get_field_id( 'title' ) ),
			esc_html__( 'Title', 'cross-source-fact-check' ),
			esc_attr( $this->get_field_name( 'title' ) ),
			esc_attr( $title )
		);
		printf(
			'<p><label for="%1$s">%2$s</label> <input class="tiny-text" id="%1$s" name="%3$s" type="number" min="1" max="50" value="%4$d"></p>',
			esc_attr( $this->get_field_id( 'count' ) ),
			esc_html__( 'Number of events', 'cross-source-fact-check' ),
			esc_attr( $this->get_field_name( 'count' ) ),
			(int) $count
		);
		printf(
			'<p><input class="checkbox" id="%1$s" name="%2$s" type="checkbox" value="1"%3$s> <label for="%1$s">%4$s</label></p>',
			esc_attr( $this->get_field_id( 'filters' ) ),
			esc_attr( $this->get_field_name( 'filters' ) ),
			checked( $filters, true, false ),
			esc_html__( 'Let visitors filter by section, rating and country', 'cross-source-fact-check' )
		);
		$style = (string) ( $instance['style'] ?? '' );
		printf(
			'<p><label for="%1$s">%2$s</label> <select id="%1$s" name="%3$s"><option value="">%4$s</option>',
			esc_attr( $this->get_field_id( 'style' ) ),
			esc_html__( 'Display style', 'cross-source-fact-check' ),
			esc_attr( $this->get_field_name( 'style' ) ),
			esc_html__( 'As in the settings', 'cross-source-fact-check' )
		);
		foreach ( Style::choices() as $key => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $key ), selected( $style, $key, false ), esc_html( strtoupper( 'mixed' === $key ? __( 'default', 'cross-source-fact-check' ) : $key ) ) );
		}
		echo '</select></p>';
		foreach ( array(
			'per_source'  => __( 'At most per source (0 = no limit)', 'cross-source-fact-check' ),
			'per_ressort' => __( 'At most per section (0 = no limit)', 'cross-source-fact-check' ),
		) as $key => $label ) {
			printf(
				'<p><label for="%1$s">%2$s</label> <input class="tiny-text" id="%1$s" name="%3$s" type="number" min="0" max="50" value="%4$d"></p>',
				esc_attr( $this->get_field_id( $key ) ),
				esc_html( $label ),
				esc_attr( $this->get_field_name( $key ) ),
				(int) ( $instance[ $key ] ?? 0 )
			);
		}
		printf(
			'<p><input class="checkbox" id="%1$s" name="%2$s" type="checkbox" value="1"%3$s> <label for="%1$s">%4$s</label></p>',
			esc_attr( $this->get_field_id( 'mix' ) ),
			esc_attr( $this->get_field_name( 'mix' ) ),
			checked( ! empty( $instance['mix'] ), true, false ),
			esc_html__( 'Mix sources', 'cross-source-fact-check' )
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
			'title'       => sanitize_text_field( (string) ( $new_instance['title'] ?? '' ) ),
			'count'       => max( 1, min( 50, (int) ( $new_instance['count'] ?? 5 ) ) ),
			'filters'     => ! empty( $new_instance['filters'] ),
			'style'       => '' === (string) ( $new_instance['style'] ?? '' ) ? '' : Style::sanitize( $new_instance['style'] ),
			'per_source'  => max( 0, min( 50, (int) ( $new_instance['per_source'] ?? 0 ) ) ),
			'per_ressort' => max( 0, min( 50, (int) ( $new_instance['per_ressort'] ?? 0 ) ) ),
			'mix'         => ! empty( $new_instance['mix'] ),
		);
	}
}
