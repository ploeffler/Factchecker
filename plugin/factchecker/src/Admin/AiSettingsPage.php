<?php
/**
 * Backend page "Factchecker › KI-Anbieter": choose Ollama, OpenHands,
 * Anthropic, OpenAI or an OpenAI-compatible server.
 *
 * @package Factchecker
 */

namespace Factchecker\Admin;

use Factchecker\AI\AiException;
use Factchecker\AI\OpenHands;
use Factchecker\AI\Registry;
use Factchecker\AI\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Settings page for the AI provider.
 */
final class AiSettingsPage {

	private const SLUG   = 'factchecker-ai';
	private const GROUP  = 'factchecker_ai';
	private const NOTICE = 'factchecker_ai_notice';

	/**
	 * Registers menu, settings and actions.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_init', array( self::class, 'settings' ) );
		add_action( 'admin_post_factchecker_ai_test', array( self::class, 'action_test' ) );
		add_action( 'admin_post_factchecker_openhands_init', array( self::class, 'action_openhands_init' ) );
	}

	/**
	 * Adds the top-level menu and this page.
	 */
	public static function menu(): void {
		add_menu_page( 'Factchecker', 'Factchecker', 'manage_options', self::SLUG, array( self::class, 'render' ), 'dashicons-search', 58 );
		add_submenu_page( self::SLUG, __( 'KI-Anbieter', 'factchecker' ), __( 'KI-Anbieter', 'factchecker' ), 'manage_options', self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * Registers one option per provider field.
	 */
	public static function settings(): void {
		register_setting(
			self::GROUP,
			Registry::OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => static fn( $value ): string => isset( Registry::providers()[ $value ] ) ? (string) $value : 'ollama',
				'default'           => 'ollama',
			)
		);
		foreach ( Registry::providers() as $id => $class ) {
			foreach ( $class::fields() as $field => $spec ) {
				$option = Settings::option( $id, $field );
				register_setting(
					self::GROUP,
					$option,
					array(
						'type'              => 'string',
						'sanitize_callback' => static function ( $value ) use ( $option, $spec ) {
							$value = trim( (string) $value );
							// An empty password field keeps the stored key.
							if ( 'password' === $spec[1] && '' === $value ) {
								return (string) get_option( $option, '' );
							}
							return 'url' === $spec[1] ? esc_url_raw( $value ) : sanitize_text_field( $value );
						},
					)
				);
			}
		}
	}

	/**
	 * Renders the page.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$active = Registry::active_id();
		$notice = get_transient( self::NOTICE );
		delete_transient( self::NOTICE );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'KI-Anbieter', 'factchecker' ); ?></h1>
			<?php if ( is_array( $notice ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice['ok'] ? 'success' : 'error' ); ?>"><p><?php echo esc_html( $notice['text'] ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="fc-provider"><?php esc_html_e( 'Anbieter', 'factchecker' ); ?></label></th>
						<td>
							<select id="fc-provider" name="<?php echo esc_attr( Registry::OPTION ); ?>">
								<?php foreach ( Registry::providers() as $id => $class ) : ?>
									<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $active, $id ); ?>><?php echo esc_html( $class::label() ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
				</table>

				<?php foreach ( Registry::providers() as $id => $class ) : ?>
					<fieldset class="fc-provider-fields" data-provider="<?php echo esc_attr( $id ); ?>" <?php echo $active === $id ? '' : 'hidden'; ?>>
						<h2><?php echo esc_html( $class::label() ); ?></h2>
						<table class="form-table" role="presentation">
							<?php foreach ( $class::fields() as $field => $spec ) : ?>
								<?php
								$option = Settings::option( $id, $field );
								$stored = (string) get_option( $option, '' );
								?>
								<tr>
									<th scope="row"><label for="<?php echo esc_attr( $option ); ?>"><?php echo esc_html( $spec[0] ); ?></label></th>
									<td>
										<?php if ( 'password' === $spec[1] ) : ?>
											<input type="password" class="regular-text" id="<?php echo esc_attr( $option ); ?>" name="<?php echo esc_attr( $option ); ?>" value="" autocomplete="off"
												placeholder="<?php echo esc_attr( '' === $stored ? '' : __( 'gespeichert – leer lassen, um ihn zu behalten', 'factchecker' ) ); ?>">
										<?php else : ?>
											<input type="<?php echo esc_attr( 'url' === $spec[1] ? 'url' : 'text' ); ?>" class="regular-text" id="<?php echo esc_attr( $option ); ?>" name="<?php echo esc_attr( $option ); ?>"
												value="<?php echo esc_attr( $stored ); ?>" placeholder="<?php echo esc_attr( $spec[2] ); ?>">
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</table>
					</fieldset>
				<?php endforeach; ?>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Verbindung', 'factchecker' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="factchecker_ai_test">
				<?php wp_nonce_field( 'factchecker_ai_test' ); ?>
				<?php submit_button( __( 'Gespeicherten Anbieter testen', 'factchecker' ), 'secondary', 'submit', false ); ?>
			</form>

			<div class="fc-provider-fields" data-provider="openhands" <?php echo 'openhands' === $active ? '' : 'hidden'; ?>>
				<h2><?php esc_html_e( 'OpenHands: Sandbox und Anker-Conversation', 'factchecker' ); ?></h2>
				<?php
				$conversation = (string) get_option( OpenHands::OPT_CONVERSATION, '' );
				$ui_url       = (string) get_option( OpenHands::OPT_UI_URL, '' );
				?>
				<p>
					<?php if ( '' === $conversation ) : ?>
						<?php esc_html_e( 'Noch nicht initialisiert. Beim Initialisieren legt das Plugin eine Sandbox an und startet darauf eine Anker-Conversation, an die alle Prüfaufträge gehen.', 'factchecker' ); ?>
					<?php else : ?>
						<?php
						/* translators: 1: sandbox id, 2: conversation id */
						echo esc_html( sprintf( __( 'Sandbox %1$s, Anker-Conversation %2$s.', 'factchecker' ), (string) get_option( OpenHands::OPT_SANDBOX, '' ), $conversation ) );
						?>
						<?php if ( '' !== $ui_url ) : ?>
							<a href="<?php echo esc_url( $ui_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'In OpenHands öffnen', 'factchecker' ); ?></a>
						<?php endif; ?>
					<?php endif; ?>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="factchecker_openhands_init">
					<?php wp_nonce_field( 'factchecker_openhands_init' ); ?>
					<?php submit_button( '' === $conversation ? __( 'Initialisieren', 'factchecker' ) : __( 'Neu initialisieren', 'factchecker' ), 'secondary', 'submit', false ); ?>
				</form>
			</div>
		</div>
		<script>
		document.getElementById('fc-provider').addEventListener('change', function (e) {
			document.querySelectorAll('.fc-provider-fields').forEach(function (el) { el.hidden = el.dataset.provider !== e.target.value; });
		});
		</script>
		<?php
	}

	/**
	 * Stores a one-time notice and returns to the page.
	 *
	 * @param bool   $ok   Success.
	 * @param string $text Message.
	 */
	private static function back( bool $ok, string $text ): void {
		set_transient(
			self::NOTICE,
			array(
				'ok'   => $ok,
				'text' => $text,
			),
			60
		);
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * "Gespeicherten Anbieter testen".
	 */
	public static function action_test(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'factchecker' ), 403 );
		}
		check_admin_referer( 'factchecker_ai_test' );
		try {
			self::back( true, Registry::make()->test() );
		} catch ( AiException $e ) {
			self::back( false, $e->getMessage() );
		}
	}

	/**
	 * "Initialisieren" for OpenHands: sandbox plus anchor conversation.
	 */
	public static function action_openhands_init(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'factchecker' ), 403 );
		}
		check_admin_referer( 'factchecker_openhands_init' );
		try {
			$result = ( new OpenHands() )->initialize();
			/* translators: 1: sandbox id, 2: conversation id */
			self::back( true, sprintf( __( 'Sandbox %1$s und Anker-Conversation %2$s angelegt.', 'factchecker' ), $result['sandbox_id'], $result['conversation_id'] ) );
		} catch ( AiException $e ) {
			self::back( false, $e->getMessage() );
		}
	}
}
