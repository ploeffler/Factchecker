<?php
/**
 * Header element view: focus topic choice (P19-21).
 *
 * @package Factchecker
 */

defined( 'ABSPATH' ) || exit;

$factchecker_atts = is_array( $atts ?? null ) ? $atts : array();

if ( function_exists( 'blocksy_translate_dynamic' ) && isset( $factchecker_atts['header_focus_label'] ) ) {
	$factchecker_atts['header_focus_label'] = blocksy_translate_dynamic(
		(string) $factchecker_atts['header_focus_label'],
		( $panel_type ?? '' ) . ':' . ( $section_id ?? '' ) . ':' . ( $item_id ?? '' ) . ':header_focus_label'
	);
}

$factchecker_markup = \Factchecker\Frontend\HeaderItems\FocusSelect::markup( $factchecker_atts );

if ( '' === $factchecker_markup ) {
	return;
}

$factchecker_attr       = isset( $attr ) && is_array( $attr ) ? $attr : array();
$factchecker_visibility = blocksy_default_akg(
	'visibility',
	$factchecker_atts,
	array(
		'tablet' => true,
		'mobile' => true,
	)
);
$factchecker_class      = trim( 'ct-header-focus-select ' . blocksy_visibility_classes( $factchecker_visibility ) );
?>
<div class="<?php echo esc_attr( $factchecker_class ); ?>" <?php echo blocksy_attr_to_html( $factchecker_attr ); // phpcs:ignore WordPress.Security.EscapeOutput -- Blocksy escapes the attribute values. ?>>
	<?php echo $factchecker_markup; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in FocusSelect::markup(). ?>
</div>
