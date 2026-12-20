<?php
/**
 * Backend page "Factchecker › How it works": preview of the public page "How does FactChecker work?",
 * switches for its sections, the newsroom's own section, and a button that creates the page.
 *
 * @package Factchecker
 */

namespace Factchecker\Admin;

use Factchecker\Help\Content;
use Factchecker\Help\View;

defined( 'ABSPATH' ) || exit;

/**
 * Settings and preview.
 */
final class HelpPage {

	public const SLUG = 'factchecker-how';

	/**
	 * Registers the menu and the actions.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 20 );
		add_action( 'admin_post_factchecker_how_save', array( self::class, 'action_save' ) );
		add_action( 'admin_post_factchecker_how_create', array( self::class, 'action_create' ) );
	}

	/**
	 * Adds the sub menu entry.
	 */
	public static function menu(): void {
		add_submenu_page( EventsPage::SLUG, __( 'How it works', 'cross-source-fact-check' ), __( 'How it works', 'cross-source-fact-check' ), 'manage_options', self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * Saves the settings.
	 */
	public static function action_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cross-source-fact-check' ), 403 );
		}
		check_admin_referer( 'factchecker_how_save' );
		$shown  = isset( $_POST['show'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['show'] ) ) : array();
		$hidden = array_values( array_diff( array_keys( Content::sections() ), $shown ) );
		update_option( View::HIDDEN, $hidden );
		update_option( View::EXTRA, isset( $_POST['extra'] ) ? wp_kses_post( wp_unslash( $_POST['extra'] ) ) : '' );
		update_option( View::POS, isset( $_POST['pos'] ) && 'before' === $_POST['pos'] ? 'before' : 'after' );
		update_option( View::CONTACT, isset( $_POST['contact'] ) ? sanitize_textarea_field( wp_unslash( $_POST['contact'] ) ) : '' );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&saved=1' ) );
		exit;
	}

	/**
	 * Creates the public page with the shortcode (drafted, so the newsroom looks at it first).
	 */
	public static function action_create(): void {
		if ( ! current_user_can( 'publish_pages' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cross-source-fact-check' ), 403 );
		}
		check_admin_referer( 'factchecker_how_create' );
		$id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => __( 'How does FactChecker work?', 'cross-source-fact-check' ),
				'post_content' => '[factchecker_how]',
			)
		);
		if ( $id && ! is_wp_error( $id ) ) {
			update_option( View::PAGE, (int) $id );
			wp_safe_redirect( (string) get_edit_post_link( (int) $id, 'raw' ) );
			exit;
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Renders the page.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$hidden = View::hidden();
		$page   = (int) get_option( View::PAGE, 0 );
		echo '<div class="wrap"><h1>' . esc_html__( 'How does FactChecker work?', 'cross-source-fact-check' ) . '</h1>';
		if ( isset( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Saved.', 'cross-source-fact-check' ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'Readers see this page without any technical detail. Add the shortcode [factchecker_how] or the block "How does FactChecker work?" to any page, or create the page here.', 'cross-source-fact-check' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="factchecker_how_save">';
		wp_nonce_field( 'factchecker_how_save' );
		echo '<h2>' . esc_html__( 'Sections', 'cross-source-fact-check' ) . '</h2>';
		foreach ( Content::sections() as $id => $s ) {
			echo '<p><label><input type="checkbox" name="show[]" value="' . esc_attr( $id ) . '"' . checked( ! in_array( $id, $hidden, true ), true, false ) . '> ' . esc_html( $s['title'] ) . '</label></p>';
		}
		echo '<h2>' . esc_html__( 'Your own section', 'cross-source-fact-check' ) . '</h2>';
		wp_editor(
			(string) get_option( View::EXTRA, '' ),
			'factchecker_how_extra',
			array(
				'textarea_name' => 'extra',
				'textarea_rows' => 6,
				'media_buttons' => false,
			)
		);
		$pos = 'before' === get_option( View::POS, 'after' ) ? 'before' : 'after';
		echo '<p><label>' . esc_html__( 'Position', 'cross-source-fact-check' ) . ' <select name="pos"><option value="before"' . selected( $pos, 'before', false ) . '>' . esc_html__( 'Before the shipped text', 'cross-source-fact-check' ) . '</option><option value="after"' . selected( $pos, 'after', false ) . '>' . esc_html__( 'After the shipped text', 'cross-source-fact-check' ) . '</option></select></label></p>';
		echo '<p><label>' . esc_html__( 'Contact text (how readers report mistakes)', 'cross-source-fact-check' ) . '<br><textarea name="contact" rows="3" class="large-text">' . esc_textarea( (string) get_option( View::CONTACT, '' ) ) . '</textarea></label></p>';
		submit_button( __( 'Save', 'cross-source-fact-check' ) );
		echo '</form>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="factchecker_how_create">';
		wp_nonce_field( 'factchecker_how_create' );
		if ( $page && get_post( $page ) ) {
			echo '<p><a href="' . esc_url( (string) get_edit_post_link( $page, 'raw' ) ) . '">' . esc_html__( 'Edit the page', 'cross-source-fact-check' ) . '</a></p>';
		}
		submit_button( __( 'Create page (as draft)', 'cross-source-fact-check' ), 'secondary' );
		echo '</form>';
		echo '<h2>' . esc_html__( 'Preview', 'cross-source-fact-check' ) . '</h2>';
		wp_enqueue_style( 'factchecker-how' );
		echo wp_kses_post( View::html( true, $hidden ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}
}
