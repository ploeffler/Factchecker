<?php
/**
 * Customizer control with one preview tile per choice. Used for the start page
 * selection of the Blocksy theme.
 *
 * @package Factchecker
 */

namespace Factchecker\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a radio group whose choices carry a preview image and a title.
 */
final class TileRadio extends \WP_Customize_Control {

	/**
	 * Control type for the Customizer markup.
	 *
	 * @var string
	 */
	public $type = 'factchecker-tiles';

	/**
	 * Prints the tiles.
	 */
	public function render_content(): void {
		if ( empty( $this->choices ) ) {
			return;
		}
		?>
		<?php if ( '' !== (string) $this->label ) : ?>
			<span class="customize-control-title"><?php echo esc_html( (string) $this->label ); ?></span>
		<?php endif; ?>
		<?php if ( '' !== (string) $this->description ) : ?>
			<span class="description customize-control-description"><?php echo esc_html( (string) $this->description ); ?></span>
		<?php endif; ?>
		<div class="fc-tiles" role="radiogroup" aria-label="<?php echo esc_attr( (string) $this->label ); ?>">
			<?php foreach ( (array) $this->choices as $value => $choice ) : ?>
				<?php
				$title = is_array( $choice ) && isset( $choice['title'] ) ? (string) $choice['title'] : (string) $choice;
				$src   = is_array( $choice ) && isset( $choice['src'] ) ? (string) $choice['src'] : '';
				?>
				<label class="fc-tile">
					<?php // The shared name lets WP_Customize_Control::linkElements() group the radios; without it the choice never reaches the setting. ?>
					<input class="fc-tile__input" type="radio" name="<?php echo esc_attr( (string) $this->id ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" <?php $this->link(); ?> <?php checked( $this->value(), $value ); ?>>
					<?php if ( '' !== $src ) : ?>
						<span class="fc-tile__preview"><img src="<?php echo esc_url( $src ); ?>" alt=""></span>
					<?php endif; ?>
					<span class="fc-tile__title"><?php echo esc_html( $title ); ?></span>
				</label>
			<?php endforeach; ?>
		</div>
		<?php
	}
}
