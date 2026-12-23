<?php
/**
 * Blocksy header element "Language switch": output in the header.
 *
 * @package Factchecker
 */

defined( 'ABSPATH' ) || exit;

$factchecker_language_html = \Factchecker\Frontend\HeaderItems\LanguageSwitcher::render( is_array( $atts ) ? $atts : array() );
if ( '' === $factchecker_language_html ) {
	return;
}

$factchecker_language_visibility = blocksy_default_akg(
	'visibility',
	$atts,
	array(
		'tablet' => true,
		'mobile' => true,
	)
);
$factchecker_language_class      = trim( 'ct-header-language fc-language-header ' . blocksy_visibility_classes( $factchecker_language_visibility ) );

wp_enqueue_style(
	'factchecker-language-switcher',
	plugins_url( 'language.css', __FILE__ ),
	array(),
	defined( 'FACTCHECKER_VERSION' ) ? FACTCHECKER_VERSION : false
);
?>
<div class="<?php echo esc_attr( $factchecker_language_class ); ?>" <?php echo blocksy_attr_to_html( is_array( $attr ) ? $attr : array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attributes are escaped by Blocksy. ?>>
	<?php echo $factchecker_language_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in LanguageSwitcher::render(). ?>
</div>
