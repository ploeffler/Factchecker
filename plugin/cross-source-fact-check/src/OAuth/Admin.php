<?php
/**
 * Admin side of the sign-in: the buttons "Sign in" and "Sign out" on a connector, and the return address.
 * Only for users who may manage options; start and sign-out are protected by a nonce, the return by the stored state.
 *
 * @package Factchecker
 */

namespace Factchecker\OAuth;

use Factchecker\Connectors\Connector;
use Factchecker\Connectors\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Form actions and the box on the connector card.
 */
final class Admin {

	private const NOTICE = 'factchecker_connections_notice';

	/**
	 * Registers the form actions.
	 */
	public static function register(): void {
		add_action( 'admin_post_factchecker_oauth_start', array( self::class, 'action_start' ) );
		add_action( 'admin_post_factchecker_oauth_return', array( self::class, 'action_return' ) );
		add_action( 'admin_post_factchecker_oauth_signout', array( self::class, 'action_signout' ) );
	}

	/**
	 * Short text for an error code of the sign-in (no provider text, nothing secret).
	 *
	 * @param string $code Code from Link or Flow.
	 */
	public static function error_text( string $code ): string {
		$texts = array(
			'address'       => __( 'The connector address must use https.', 'cross-source-fact-check' ),
			'discovery'     => __( 'The server does not offer a sign-in the plugin can use (it needs https and PKCE).', 'cross-source-fact-check' ),
			'registration'  => __( 'The sign-in server did not accept the registration of this site.', 'cross-source-fact-check' ),
			'state'         => __( 'The sign-in expired or does not belong to this session. Please start again.', 'cross-source-fact-check' ),
			'access_denied' => __( 'The sign-in was cancelled at the provider.', 'cross-source-fact-check' ),
			'token'         => __( 'The provider did not hand out a token.', 'cross-source-fact-check' ),
		);
		return $texts[ $code ] ?? __( 'The sign-in failed.', 'cross-source-fact-check' );
	}

	/**
	 * Stops without the right or a valid nonce.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cross-source-fact-check' ), 403 );
		}
		if ( '' !== $action ) {
			check_admin_referer( $action );
		}
	}

	/**
	 * Stores a notice and returns to the connectors.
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
		wp_safe_redirect( admin_url( 'admin.php?page=factchecker-connections&section=connectors' ) );
		exit;
	}

	/**
	 * "Sign in": sends the admin to the provider.
	 */
	public static function action_start(): void {
		self::guard( 'factchecker_oauth_start' );
		$k = Repository::get( isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() ran.
		if ( ! $k ) {
			self::back( false, __( 'Connector not found.', 'cross-source-fact-check' ) );
			return;
		}
		$r = ( new Link() )->begin( $k, get_current_user_id() );
		if ( isset( $r['error'] ) ) {
			self::back( false, self::error_text( $r['error'] ) );
			return;
		}
		wp_redirect( $r['url'] ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the provider's address, https only (checked in Discovery).
		exit;
	}

	/**
	 * Return address: the provider sends the admin back with a code.
	 */
	public static function action_return(): void {
		self::guard( '' ); // The stored state, bound to this user, takes the place of the nonce.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- state check in Link::finish(); values are only compared or sent to the provider.
		$query = wp_unslash( $_GET );
		$r     = ( new Link() )->finish( (array) $query, get_current_user_id(), time() );
		if ( isset( $r['error'] ) ) {
			self::back( false, self::error_text( (string) $r['error'] ) );
			return;
		}
		self::back( true, __( 'Signed in.', 'cross-source-fact-check' ) );
	}

	/**
	 * "Sign out": revokes the token at the provider and forgets it.
	 */
	public static function action_signout(): void {
		self::guard( 'factchecker_oauth_signout' );
		$id = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() ran.
		$ok = ( new Session() )->sign_out( $id );
		self::back( true, $ok ? __( 'Signed out and the token was revoked at the provider.', 'cross-source-fact-check' ) : __( 'Signed out here. The provider does not offer revocation or did not confirm it; you can remove the access in your account there.', 'cross-source-fact-check' ) );
	}

	/**
	 * Status line of the sign-in of a connector.
	 *
	 * @param string $id  Connector id.
	 * @param int    $now Time.
	 * @return string One of signed_out, signed_in, renew (signed in, expired, renewal possible), again (sign in again needed).
	 */
	public static function status( string $id, int $now ): string {
		$token = Store::get( $id )['token'];
		if ( ! $token ) {
			return Link::linked( $id ) ? 'again' : 'signed_out';
		}
		if ( ! $token->needs_refresh( $now ) ) {
			return 'signed_in';
		}
		return $token->can_refresh() ? 'renew' : 'again';
	}

	/**
	 * Box on the connector card: status and buttons. The token is never shown.
	 *
	 * @param Connector $k Connector.
	 */
	public static function render_box( Connector $k ): void {
		$status = self::status( $k->id, time() );
		$labels = array(
			'signed_out' => __( 'Not signed in. Instead of a token you can sign in at the provider.', 'cross-source-fact-check' ),
			'signed_in'  => __( 'Signed in.', 'cross-source-fact-check' ),
			'renew'      => __( 'Signed in; the access is renewed automatically on the next use.', 'cross-source-fact-check' ),
			'again'      => __( 'Sign in again: the access ran out or was withdrawn.', 'cross-source-fact-check' ),
		);
		$token  = Store::get( $k->id )['token'];
		echo '<h4>' . esc_html__( 'Sign-in (OAuth)', 'cross-source-fact-check' ) . '</h4><p>' . esc_html( $labels[ $status ] );
		if ( $token && $token->expires_at > 0 ) {
			/* translators: %s: date and time */
			echo ' ' . esc_html( sprintf( __( 'Access token valid until %s.', 'cross-source-fact-check' ), wp_date( 'Y-m-d H:i', $token->expires_at ) ) );
		}
		echo '</p>';
		if ( Link::is_local( Link::redirect_uri() ) ) {
			echo '<div class="notice notice-warning inline"><p>⚠ ' . esc_html__( 'The return address of this site is not public. The sign-in only works if the browser you use can open it (for example on the same network).', 'cross-source-fact-check' ) . '</p></div>';
		}
		echo '<p class="description">' . esc_html__( 'The plugin asks the server of the connector for its sign-in, registers itself there and sends you to the provider. Tokens are stored encrypted. Without a limit and an allow-list the connector stays off.', 'cross-source-fact-check' ) . ' ' . esc_html( sprintf( /* translators: %s: return address */ __( 'Return address: %s', 'cross-source-fact-check' ), Link::redirect_uri() ) ) . '</p>';
		foreach ( array(
			'factchecker_oauth_start'   => 'signed_in' === $status || 'renew' === $status ? __( 'Sign in again', 'cross-source-fact-check' ) : __( 'Sign in', 'cross-source-fact-check' ),
			'factchecker_oauth_signout' => __( 'Sign out and revoke', 'cross-source-fact-check' ),
		) as $action => $label ) {
			if ( 'factchecker_oauth_signout' === $action && 'signed_out' === $status ) {
				continue;
			}
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="fc-inline"><input type="hidden" name="action" value="' . esc_attr( $action ) . '"><input type="hidden" name="id" value="' . esc_attr( $k->id ) . '">';
			wp_nonce_field( $action );
			submit_button( $label, 'secondary', 'submit', false );
			echo '</form> ';
		}
	}
}
