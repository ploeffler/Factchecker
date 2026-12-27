<?php
/**
 * Backend page "Factchecker › Connections": all connections to AI providers,
 * image services, search and page-text services with status, limits and currency.
 *
 * @package Factchecker
 */

namespace Factchecker\Admin;

use Factchecker\AI\AiException;
use Factchecker\AI\Base;
use Factchecker\AI\Anthropic;
use Factchecker\AI\Checks;
use Factchecker\AI\Connectors;
use Factchecker\AI\OpenAI;
use Factchecker\AI\OpenAICompatible;
use Factchecker\AI\OpenHands;
use Factchecker\Api\Jobs;
use Factchecker\Connections\CallerUsage;
use Factchecker\Mirror\Display;
use Factchecker\Mirror\Pickup;
use Factchecker\Mirror\Puller;
use Factchecker\Mirror\Queue;
use Factchecker\Mirror\Reconcile;
use Factchecker\Mirror\WpStore;
use Factchecker\AI\Registry;
use Factchecker\AI\TokenLog;
use Factchecker\AI\Warmup;
use Factchecker\Connections\Connection;
use Factchecker\Connections\Currency;
use Factchecker\Connections\Gate;
use Factchecker\Connections\Quota;
use Factchecker\Connections\Repository;
use Factchecker\Connections\Secrets;
use Factchecker\Connections\Status;
use Factchecker\Connections\StatusStore;
use Factchecker\Connections\Usage;
use Factchecker\Connectors\Repository as ConnectorRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Overview, tabs per connection, limits and currency. Keys are never printed.
 */
final class ConnectionsPage {

	public const SLUG       = 'factchecker-connections';
	public const OLD_SLUG   = 'factchecker-ai';
	public const COSTS_SLUG = 'factchecker-costs';
	private const NOTICE    = 'factchecker_connections_notice';

	/**
	 * Registers menu, actions, the status request and the assets.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 20 );
		add_action( 'admin_init', array( self::class, 'redirect_old_slug' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		foreach ( array( 'save', 'add', 'delete', 'activate', 'currency', 'openhands_init', 'openhands_resume', 'check_rights', 'check_connectors', 'check_mcp_openai', 'mirror' ) as $action ) {
			add_action( 'admin_post_factchecker_connection_' . $action, array( self::class, 'action_' . $action ) );
		}
		add_action( 'wp_ajax_factchecker_connection_status', array( self::class, 'ajax_status' ) );
		\Factchecker\Connectors\Admin::register();
	}

	/**
	 * Adds this page below the Factchecker menu.
	 */
	public static function menu(): void {
		add_submenu_page( EventsPage::SLUG, __( 'Connections', 'cross-source-fact-check' ), __( 'Connections', 'cross-source-fact-check' ), 'manage_options', self::SLUG, array( self::class, 'render' ) );
		add_submenu_page( EventsPage::SLUG, __( 'Costs', 'cross-source-fact-check' ), __( 'Costs', 'cross-source-fact-check' ), 'manage_options', self::COSTS_SLUG, array( self::class, 'render_costs' ) );
	}

	/**
	 * Bookmarks of the old "AI provider" page keep working.
	 */
	public static function redirect_old_slug(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only compares a page name.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( self::OLD_SLUG === $page && current_user_can( 'manage_options' ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
			exit;
		}
	}

	/**
	 * Loads script and style on this page only.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function enqueue( $hook ): void {
		if ( false === strpos( (string) $hook, self::SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'factchecker-connections', plugins_url( 'assets/admin-connections.css', FACTCHECKER_FILE ), array( 'factchecker-admin' ), FACTCHECKER_VERSION );
		wp_enqueue_script( 'factchecker-connections', plugins_url( 'assets/admin-connections.js', FACTCHECKER_FILE ), array(), FACTCHECKER_VERSION, true );
		wp_localize_script(
			'factchecker-connections',
			'factcheckerConnections',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'factchecker_connection_status' ),
				'checking' => __( 'Checking …', 'cross-source-fact-check' ),
				'failed'   => __( 'The check did not answer.', 'cross-source-fact-check' ),
			)
		);
	}

	// ---------------------------------------------------------------- display data (no WordPress output).

	/**
	 * Titles of the groups of connections.
	 *
	 * @return array<string,string> Type => title.
	 */
	public static function type_labels(): array {
		return array(
			'ai'           => __( 'AI providers', 'cross-source-fact-check' ),
			'image'        => __( 'Image services', 'cross-source-fact-check' ),
			'image-search' => __( 'Image search', 'cross-source-fact-check' ),
			'search'       => __( 'News search', 'cross-source-fact-check' ),
			'fetch'        => __( 'Page text', 'cross-source-fact-check' ),
			'mirror'       => __( 'Display instances', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Label of a connection state.
	 *
	 * @param string $state ok|error|unchecked|not_configured|off.
	 */
	public static function state_text( string $state ): string {
		switch ( $state ) {
			case Status::OK:
				return __( 'OK', 'cross-source-fact-check' );
			case Status::ERROR:
				return __( 'Error', 'cross-source-fact-check' );
			case Status::NOT_CONFIGURED:
				return __( 'Not set up', 'cross-source-fact-check' );
			case 'off':
				return __( 'Off', 'cross-source-fact-check' );
		}
		return __( 'Not checked', 'cross-source-fact-check' );
	}

	/**
	 * Symbol of a connection state (the text next to it carries the meaning, not the colour).
	 *
	 * @param string $state State.
	 */
	public static function state_symbol( string $state ): string {
		return array(
			Status::OK    => '✓',
			Status::ERROR => '✕',
			'off'         => '–',
		)[ $state ] ?? '○';
	}

	/**
	 * Number in the site's style.
	 *
	 * @param float $n        Number.
	 * @param int   $decimals Decimals.
	 */
	private static function num( float $n, int $decimals = 0 ): string {
		return function_exists( 'number_format_i18n' ) ? number_format_i18n( $n, $decimals ) : number_format( $n, $decimals );
	}

	/**
	 * Text and bar for a quota: percent of the limit, unlimited, free or not queryable.
	 *
	 * @param Quota           $q Quota.
	 * @param Connection|null $c Connection, to show an own amount limit in the currency it was entered in.
	 * @return array{kind:string,text:string,percent:float|null}
	 */
	public static function quota_view( Quota $q, ?Connection $c = null ): array {
		if ( Quota::UNLIMITED === $q->kind ) {
			return array(
				'kind'    => 'unlimited',
				'text'    => __( 'unlimited', 'cross-source-fact-check' ),
				'percent' => null,
			);
		}
		if ( Quota::FREE === $q->kind ) {
			return array(
				'kind'    => 'free',
				'text'    => __( 'free', 'cross-source-fact-check' ),
				'percent' => null,
			);
		}
		$percent = $q->percent();
		if ( null === $percent ) {
			$text = __( 'not queryable', 'cross-source-fact-check' );
			if ( 'own' === $q->source && null !== $q->used ) {
				if ( Quota::TOKENS === $q->unit ) {
					/* translators: %s: number of tokens */
					$text .= ' · ' . sprintf( __( '%s tokens today (own counter)', 'cross-source-fact-check' ), self::num( $q->used ) );
				} elseif ( Quota::CREDITS === $q->unit ) {
					/* translators: %s: number of credits */
					$text .= ' · ' . sprintf( __( '%s credits today (own counter)', 'cross-source-fact-check' ), self::num( $q->used ) );
				} else {
					/* translators: %s: number of calls */
					$text .= ' · ' . sprintf( __( '%s calls today (own counter)', 'cross-source-fact-check' ), self::num( $q->used ) );
				}
			}
			return array(
				'kind'    => 'unknown',
				'text'    => $text,
				'percent' => null,
			);
		}
		$shown = self::num( $percent );
		if ( 'usd' === $q->unit ) {
			$amount = $c && is_array( $c->limit_amount ) && 'own' === $q->source
				? Currency::format( (float) $c->limit_amount['amount'], (string) $c->limit_amount['currency'] )
				: Currency::format_usd( (float) $q->limit );
			/* translators: 1: percent, 2: limit amount */
			$text = sprintf( __( '%1$s %% of %2$s used', 'cross-source-fact-check' ), $shown, $amount );
		} elseif ( 'credits' === $q->unit ) {
			/* translators: 1: credits used, 2: credits allowed, 3: percent */
			$text = sprintf( __( '%1$s of %2$s credits used (%3$s %%)', 'cross-source-fact-check' ), self::num( (float) $q->used ), self::num( (float) $q->limit ), $shown );
		} elseif ( 'tokens' === $q->unit ) {
			/* translators: 1: tokens used, 2: tokens allowed, 3: percent */
			$text = sprintf( __( '%1$s of %2$s tokens used (%3$s %%)', 'cross-source-fact-check' ), self::num( (float) $q->used ), self::num( (float) $q->limit ), $shown );
		} else {
			/* translators: 1: calls used, 2: calls allowed, 3: percent */
			$text = sprintf( __( '%1$s of %2$s calls today (%3$s %%)', 'cross-source-fact-check' ), self::num( (float) $q->used ), self::num( (float) $q->limit ), $shown );
		}
		if ( 'own' === $q->source ) {
			$text .= ' · ' . __( 'own counter', 'cross-source-fact-check' );
		}
		return array(
			'kind'    => $percent >= 100 ? 'full' : ( $percent >= 80 ? 'high' : 'percent' ),
			'text'    => $text,
			'percent' => min( 100.0, $percent ),
		);
	}

	/**
	 * What to show as "state of balance or limit": the provider's figure when there is one,
	 * else the own counter against the set limit, else unlimited (free services) or "limit missing".
	 *
	 * @param Connection  $c Connection.
	 * @param Status|null $s Last status.
	 * @return array{kind:string,text:string,percent:float|null}
	 */
	public static function standing( Connection $c, ?Status $s ): array {
		$class = Repository::drivers()[ $c->driver ] ?? null;
		$paid  = ( $class ? $class::paid() : true ) && '1' !== $c->get( 'free' );
		if ( $s && $s->quota && 'provider' === $s->quota->source && Quota::UNKNOWN !== $s->quota->kind ) {
			return self::quota_view( $s->quota, $c );
		}
		if ( $c->has_limit() ) {
			return self::quota_view( Usage::quota( $c ), $c );
		}
		if ( ! $paid ) {
			return self::quota_view( new Quota( Quota::UNLIMITED ), $c );
		}
		return array(
			'kind'    => 'missing',
			'text'    => __( 'Limit missing', 'cross-source-fact-check' ),
			'percent' => null,
		);
	}

	/**
	 * "Balance or limit" of the OpenHands row from the figures of the API: sandbox starts
	 * left today and, when read, the credit balance. The plugin's own call counter would
	 * show zero forever because OpenHands does not run through Gate.
	 *
	 * @param array<string,mixed>|null $starts  Last known answer of /api/quota/status.
	 * @param array<string,mixed>|null $credits Last known answer of /api/billing/credits.
	 * @return array{kind:string,text:string,percent:float|null}
	 */
	public static function openhands_standing( ?array $starts, ?array $credits = null ): array {
		$balance = null !== $credits && isset( $credits['usd'] )
			/* translators: %s: credit balance in the site currency */
			? ' · ' . sprintf( __( 'credit %s', 'cross-source-fact-check' ), Currency::format_usd( (float) $credits['usd'] ) )
			: '';
		if ( null === $starts ) {
			return array(
				'kind'    => 'unknown',
				'text'    => __( 'Sandbox starts and credit: not read yet. Press "Check".', 'cross-source-fact-check' ) . $balance,
				'percent' => null,
			);
		}
		$remaining = (int) ( $starts['remaining'] ?? 0 );
		$limit     = (int) ( $starts['daily_limit'] ?? 0 );
		return array(
			'kind'    => $remaining <= 0 ? 'full' : ( $remaining <= 3 ? 'high' : 'percent' ),
			'text'    => sprintf(
				/* translators: 1: starts left, 2: daily limit */
				_n( '%1$s of %2$s sandbox start left today', '%1$s of %2$s sandbox starts left today', $limit, 'cross-source-fact-check' ),
				self::num( (float) $remaining ),
				self::num( (float) $limit )
			) . $balance,
			'percent' => $limit > 0 ? min( 100.0, max( 0.0, ( $limit - $remaining ) / $limit * 100 ) ) : null,
		);
	}

	/**
	 * Everything one row needs; also the answer of the status request.
	 *
	 * @param Connection  $c Connection.
	 * @param Status|null $s Last status.
	 * @return array<string,mixed>
	 */
	public static function row_data( Connection $c, ?Status $s ): array {
		$state = ! $c->enabled ? 'off' : ( $s ? $s->state : Status::UNCHECKED );
		$bits  = array();
		if ( $s && $c->enabled ) {
			foreach ( array( $s->account, $s->model ) as $bit ) {
				if ( null !== $bit && '' !== $bit ) {
					$bits[] = $bit;
				}
			}
			if ( null !== $s->latency_ms ) {
				/* translators: %d: milliseconds */
				$bits[] = sprintf( __( '%d ms', 'cross-source-fact-check' ), $s->latency_ms );
			}
		}
		$is_openhands = OpenHands::id() === $c->driver;
		$starts       = $is_openhands ? OpenHands::starts_stored() : null;
		$credits      = $is_openhands ? OpenHands::credits_stored() : null;
		$blocked      = '';
		$code         = $c->enabled ? Gate::check( $c, 0.0 ) : null;
		if ( null !== $code ) {
			$blocked = Gate::reason_text( $code, $c );
		}
		if ( '' === $blocked && null !== $starts && (int) $starts['remaining'] <= 0 ) {
			$blocked = __( 'No sandbox start left today. Running sessions stay usable.', 'cross-source-fact-check' );
		}
		$error = '';
		if ( $s && null !== $s->error && '' !== $s->error ) {
			$error = Secrets::mask( $s->error, $c ); // Defence in depth: stored text is already masked.
			if ( $s->error_at ) {
				$error .= ' (' . self::time( $s->error_at ) . ')';
			}
		}
		return array(
			'id'             => $c->id,
			'state'          => $state,
			'symbol'         => self::state_symbol( $state ),
			'label'          => self::state_text( $state ),
			'detail'         => implode( ' · ', $bits ),
			'standing'       => $is_openhands ? self::openhands_standing( $starts, $credits ) : self::standing( $c, $s ),
			'blocked'        => $blocked,
			'error'          => $error,
			'adopted'        => $c->limit_adopted ? __( 'Limit taken over from the update, please review.', 'cross-source-fact-check' ) : '',
			'starts'         => $is_openhands ? array_merge( self::openhands_starts_lines( $starts ), array( self::openhands_credits_line( $credits ) ) ) : array(),
			'starts_blocked' => null !== $starts && (int) $starts['remaining'] <= 0,
		);
	}

	/**
	 * Date and time for display.
	 *
	 * @param int $t Timestamp.
	 */
	private static function time( int $t ): string {
		return function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i', $t ) : gmdate( 'Y-m-d H:i', $t ) . ' UTC';
	}

	// ---------------------------------------------------------------- saving (pure part).

	/**
	 * Applies a submitted form to a connection. Empty key fields keep the stored key.
	 *
	 * @param Connection          $c    Connection.
	 * @param array<string,mixed> $post Unslashed form data.
	 */
	public static function apply_post( Connection $c, array $post ): Connection {
		$class    = Repository::drivers()[ $c->driver ] ?? null;
		$settings = $c->settings;
		if ( $class ) {
			foreach ( $class::fields() as $key => $spec ) {
				$posted = isset( $post['f'][ $key ] ) ? trim( (string) $post['f'][ $key ] ) : '';
				if ( 'password' === $spec[1] ) {
					if ( ! empty( $post['clear'][ $key ] ) ) {
						unset( $settings[ $key ] );
					} elseif ( '' !== $posted ) {
						$value            = sanitize_text_field( $posted );
						$settings[ $key ] = method_exists( $class, 'protect_secret' ) ? $class::protect_secret( $key, $value ) : $value;
					}
					continue;
				}
				if ( 'select' === $spec[1] ) {
					$posted = isset( $spec[3] ) && array_key_exists( $posted, (array) $spec[3] ) ? $posted : (string) $spec[2];
				} else {
					$posted = 'url' === $spec[1] ? esc_url_raw( $posted ) : sanitize_text_field( $posted );
				}
				if ( '' === $posted ) {
					unset( $settings[ $key ] );
				} else {
					$settings[ $key ] = $posted;
				}
			}
		}
		if ( $class && 'ai' === $class::type() ) { // Connectors of an AI connection (at most three, default none).
			$settings = ConnectorRepository::assign( $c->with_settings( $settings ), \Factchecker\Connectors\Admin::posted_assignment( $post ) )->settings;
		}
		$label = isset( $post['label'] ) ? sanitize_text_field( (string) $post['label'] ) : '';

		$calls = isset( $post['limit_calls'] ) ? (int) $post['limit_calls'] : 0;
		$sum   = isset( $post['limit_amount'] ) ? (float) str_replace( ',', '.', (string) $post['limit_amount'] ) : 0.0;
		$unit  = sanitize_key( (string) ( $post['limit_unit'] ?? Quota::USD ) );
		$unit  = in_array( $unit, array( Quota::CREDITS, Quota::TOKENS ), true ) ? $unit : Quota::USD;
		$code  = strtoupper( sanitize_text_field( (string) ( $post['limit_currency'] ?? Currency::code() ) ) );
		$code  = in_array( $code, Currency::supported(), true ) ? $code : Currency::code();
		$old   = $c->limit_amount;
		if ( Quota::USD !== $unit ) {
			$amount = $sum > 0 ? array(
				'amount' => $sum,
				'unit'   => $unit,
			) : null;
		} elseif ( $sum > 0 && is_array( $old ) && (float) $old['amount'] === $sum && ( $old['currency'] ?? '' ) === $code ) {
			$amount = $old; // Unchanged: keep the rate it was saved with.
		} else {
			$amount = $sum > 0 ? Currency::limit( $sum, $code ) : null;
		}

		return $c->with(
			array(
				'label'         => '' !== $label ? $label : $c->label,
				'enabled'       => ! empty( $post['enabled'] ),
				'settings'      => $settings,
				'limit_calls'   => $calls > 0 ? $calls : null,
				'limit_amount'  => $amount,
				'order'         => isset( $post['order'] ) ? (int) $post['order'] : $c->order,
				'limit_adopted' => false, // Saving the form confirms a taken-over limit.
			)
		);
	}

	/**
	 * A new connection of a driver with the driver's usual purposes.
	 *
	 * @param string $driver Driver id.
	 * @param string $label  Name; empty = the driver's name.
	 */
	public static function new_connection( string $driver, string $label = '' ): ?Connection {
		$class = Repository::drivers()[ $driver ] ?? null;
		if ( ! $class ) {
			return null;
		}
		$label = '' !== trim( $label ) ? trim( $label ) : $class::label();
		return new Connection( '', $driver, $label, true, 'ai' === $class::type() ? Base::PURPOSES : array( $class::type() ) );
	}

	// ---------------------------------------------------------------- actions.

	/**
	 * Stops without the right or a valid nonce.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cross-source-fact-check' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Stores a one-time notice and returns to the page.
	 *
	 * @param bool   $ok   Success.
	 * @param string $text Message.
	 * @param string $tab  Connection to show.
	 */
	private static function back( bool $ok, string $text, string $tab = '' ): void {
		set_transient(
			self::NOTICE,
			array(
				'ok'   => $ok,
				'text' => Secrets::mask( $text ),
			),
			60
		);
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . ( '' !== $tab ? '&tab=' . rawurlencode( $tab ) : '' ) ) );
		exit;
	}

	/**
	 * Posted connection id.
	 */
	private static function posted_id(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- called after guard().
		return isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
	}

	/**
	 * Saves one connection.
	 */
	public static function action_save(): void {
		self::guard( 'factchecker_connection_save' );
		$c = Repository::get( self::posted_id() );
		if ( ! $c ) {
			self::back( false, __( 'Connection not found.', 'cross-source-fact-check' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guard() ran; apply_post() sanitizes every field.
		$saved = Repository::save( self::apply_post( $c, wp_unslash( $_POST ) ) );
		StatusStore::forget( $saved->id );
		self::back( true, __( 'Saved.', 'cross-source-fact-check' ), $saved->id );
	}

	/**
	 * Adds a connection.
	 */
	public static function action_add(): void {
		self::guard( 'factchecker_connection_add' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() ran.
		$driver = isset( $_POST['driver'] ) ? sanitize_key( wp_unslash( $_POST['driver'] ) ) : '';
		$label  = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';
		// phpcs:enable
		$c = self::new_connection( $driver, $label );
		if ( ! $c ) {
			self::back( false, __( 'Unknown kind of connection.', 'cross-source-fact-check' ) );
		}
		$saved = Repository::save( $c );
		self::back( true, __( 'Connection added. Enter the key and set a limit.', 'cross-source-fact-check' ), $saved->id );
	}

	/**
	 * Removes a connection.
	 */
	public static function action_delete(): void {
		self::guard( 'factchecker_connection_delete' );
		Checks::forget( self::posted_id() );
		Repository::delete( self::posted_id() );
		self::back( true, __( 'Connection removed.', 'cross-source-fact-check' ) );
	}

	/**
	 * Makes an AI connection the one in use.
	 */
	public static function action_activate(): void {
		self::guard( 'factchecker_connection_activate' );
		$id = self::posted_id();
		$c  = Repository::get( $id );
		if ( ! $c || ! isset( Registry::providers()[ $c->driver ] ) ) {
			self::back( false, __( 'Connection not found.', 'cross-source-fact-check' ) );
		}
		Registry::set_active( $id );
		self::back( true, __( 'This connection is now in use.', 'cross-source-fact-check' ), $id );
	}

	/**
	 * Saves the currency and its rate.
	 */
	public static function action_currency(): void {
		self::guard( 'factchecker_connection_currency' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() ran.
		$code = isset( $_POST['currency'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_POST['currency'] ) ) ) : '';
		$rate = isset( $_POST['rate'] ) ? (float) str_replace( ',', '.', sanitize_text_field( wp_unslash( $_POST['rate'] ) ) ) : 0.0;
		// phpcs:enable
		if ( ! in_array( $code, Currency::supported(), true ) ) {
			self::back( false, __( 'Unknown currency.', 'cross-source-fact-check' ) );
		}
		update_option( Currency::CODE_OPTION, $code, false );
		Currency::set_rate( $code, $rate );
		self::back( true, __( 'Currency saved.', 'cross-source-fact-check' ) );
	}

	/**
	 * "Check key and rights" for Anthropic: read-only calls, result stored with its time.
	 */
	public static function action_check_rights(): void {
		self::guard( 'factchecker_connection_check_rights' );
		$c = Repository::get( self::posted_id() );
		if ( ! $c || ! self::has_rights_check( $c->driver ) ) {
			self::back( false, __( 'Connection not found.', 'cross-source-fact-check' ) );
		}
		$provider = Anthropic::id() === $c->driver ? new Anthropic( $c ) : ( OpenHands::id() === $c->driver ? new OpenHands( $c ) : ( OpenAI::id() === $c->driver ? new OpenAI( $c ) : new OpenAICompatible( $c ) ) );
		Checks::put( $c->id, 'rights', $provider->inspect() );
		self::back( true, __( 'Key and rights checked.', 'cross-source-fact-check' ), $c->id );
	}

	/**
	 * "Test with OpenAI" (costs a few tokens): one small call that imports the allowed tools.
	 */
	public static function action_check_mcp_openai(): void {
		self::guard( 'factchecker_connection_check_mcp_openai' );
		$c = Repository::get( self::posted_id() );
		if ( ! $c || OpenAI::id() !== $c->driver ) {
			self::back( false, __( 'Connection not found.', 'cross-source-fact-check' ) );
			return;
		}
		$result = ( new OpenAI( $c ) )->probe();
		Checks::put( $c->id, OpenAI::MCP_KIND, $result );
		self::back( 'ok' === $result['status'], __( 'Connector tested with OpenAI.', 'cross-source-fact-check' ), $c->id );
	}

	/**
	 * "Check connectors" for a provider tab: reads which services hang on it as MCP connectors.
	 */
	public static function action_check_connectors(): void {
		self::guard( 'factchecker_connection_check_connectors' );
		$c = Repository::get( self::posted_id() );
		if ( ! $c ) {
			self::back( false, __( 'Connection not found.', 'cross-source-fact-check' ) );
		}
		try {
			if ( in_array( $c->driver, array( Anthropic::id(), OpenAI::id() ), true ) ) {
				$result = Connectors::inspect_tools( $c );
			} elseif ( OpenHands::id() === $c->driver ) {
				$result = ( new OpenHands( $c ) )->connectors();
			} else {
				$result = array(
					'checked' => time(),
					'mode'    => 'unsupported',
					'servers' => array(),
				);
			}
		} catch ( \Throwable $e ) {
			self::back( false, $e->getMessage(), $c->id );
			return;
		}
		Checks::put( $c->id, Connectors::KIND, $result );
		self::back( true, __( 'Connectors checked.', 'cross-source-fact-check' ), $c->id );
	}

	/**
	 * Buttons of a display instance: send now, retry failed entries, queue all posts.
	 */
	public static function action_mirror(): void {
		self::guard( 'factchecker_connection_mirror' );
		$c = Repository::get( self::posted_id() );
		if ( ! $c || ! in_array( $c->driver, array( Display::id(), Puller::id() ), true ) ) {
			self::back( false, __( 'Connection not found.', 'cross-source-fact-check' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() ran.
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( Puller::id() === $c->driver ) {
			try {
				$result = Puller::pull( $c, new WpStore() );
				/* translators: %d: number of posts */
				self::back( true, sprintf( __( 'Fetched: %d posts.', 'cross-source-fact-check' ), $result['posts'] ), $c->id );
			} catch ( \Throwable $e ) {
				self::back( false, $e->getMessage(), $c->id );
			}
		}
		if ( 'newkey' === $do ) {
			set_transient( 'factchecker_pickup_key_' . get_current_user_id(), Pickup::create_key( $c ), 300 );
			self::back( true, __( 'A new pickup key was created. It is shown once below; the old key no longer works.', 'cross-source-fact-check' ), $c->id );
		}
		if ( 'reconcile' === $do ) {
			try {
				$r = Reconcile::run( $c );
				/* translators: 1: missing, 2: changed, 3: to trash, 4: cleaned up */
				self::back( true, sprintf( __( 'Compared. Missing there: %1$d, different: %2$d, to trash: %3$d, cleaned up: %4$d. Repairs are queued.', 'cross-source-fact-check' ), $r['missing'], $r['changed'], $r['trash'], $r['pruned'] ), $c->id );
			} catch ( \Throwable $e ) {
				self::back( false, ( new \Factchecker\Mirror\Client( $c ) )->mask( $e->getMessage() ), $c->id );
			}
		}
		if ( 'retry' === $do ) {
			/* translators: %d: number of entries */
			self::back( true, sprintf( __( '%d entries are tried again.', 'cross-source-fact-check' ), Queue::retry( $c->id ) ), $c->id );
		}
		if ( 'all' === $do ) {
			/* translators: %d: number of posts */
			self::back( true, sprintf( __( '%d posts are queued for transfer.', 'cross-source-fact-check' ), Queue::enqueue_all( $c->id ) ), $c->id );
		}
		$result = Queue::run();
		/* translators: 1: sent, 2: failed */
		self::back( 0 === $result['failed'], sprintf( __( 'Sent: %1$d, failed: %2$d.', 'cross-source-fact-check' ), $result['done'], $result['failed'] ), $c->id );
	}

	/**
	 * Text lines for the state of a display instance.
	 *
	 * @param array<string,mixed> $s Result of Queue::summary().
	 * @return array<int,array{0:string,1:string}> [kind ok|warn|bad|info, text].
	 */
	public static function mirror_lines( array $s ): array {
		$lines = array();
		if ( $s['degraded'] ) {
			/* translators: %d: failures in a row */
			$lines[] = array( 'bad', sprintf( __( 'Error: the last %d transfers in a row failed.', 'cross-source-fact-check' ), (int) $s['fails'] ) );
		} elseif ( $s['warning'] ) {
			$lines[] = array( 'warn', __( 'Warning: a transfer failed; it is tried again automatically.', 'cross-source-fact-check' ) );
		}
		if ( '' !== (string) $s['last_error'] && $s['warning'] ) {
			$lines[] = array( 'info', (string) $s['last_error'] );
		}
		/* translators: 1: queued, 2: waiting for retry */
		$lines[] = array( 'info', sprintf( __( 'In the queue: %1$d. Stopped after too many tries: %2$d.', 'cross-source-fact-check' ), (int) $s['queued'], (int) $s['failed'] ) );
		if ( $s['last_ok'] > 0 ) {
			/* translators: %s: date and time */
			$lines[] = array( 'ok', sprintf( __( 'Last successful transfer: %s.', 'cross-source-fact-check' ), self::time( (int) $s['last_ok'] ) ) );
		}
		return $lines;
	}

	/**
	 * Queue state and buttons of a display instance.
	 *
	 * @param Connection $c Connection.
	 */
	private static function render_mirror( Connection $c ): void {
		if ( Puller::id() === $c->driver ) {
			self::render_pull( $c );
			return;
		}
		$pull = 'pull' === $c->get( 'transfer', 'push' );
		$last = Reconcile::last( $c->id );
		$key  = (string) get_transient( 'factchecker_pickup_key_' . get_current_user_id() );
		if ( '' !== $key ) {
			delete_transient( 'factchecker_pickup_key_' . get_current_user_id() );
		}
		?>
		<h4><?php esc_html_e( 'Transfer', 'cross-source-fact-check' ); ?></h4>
		<ul class="fc-rights">
			<?php foreach ( self::mirror_lines( Queue::summary( $c->id ) ) as $line ) : ?>
				<li class="fc-rights-<?php echo esc_attr( $line[0] ); ?>"><?php echo esc_html( ( 'ok' === $line[0] ? '✓ ' : ( 'bad' === $line[0] ? '✗ ' : ( 'warn' === $line[0] ? '⚠ ' : '' ) ) ) . $line[1] ); ?></li>
			<?php endforeach; ?>
		</ul>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fc-inline">
			<input type="hidden" name="action" value="factchecker_connection_mirror">
			<input type="hidden" name="id" value="<?php echo esc_attr( $c->id ); ?>">
			<?php wp_nonce_field( 'factchecker_connection_mirror' ); ?>
			<?php if ( $pull ) : ?>
				<button type="submit" name="do" value="newkey" class="button"><?php echo esc_html( '' === $c->get( 'pickup_hash' ) ? __( 'Create pickup key', 'cross-source-fact-check' ) : __( 'Create a new pickup key', 'cross-source-fact-check' ) ); ?></button>
			<?php else : ?>
				<button type="submit" name="do" value="run" class="button"><?php esc_html_e( 'Send now', 'cross-source-fact-check' ); ?></button>
				<button type="submit" name="do" value="retry" class="button"><?php esc_html_e( 'Retry', 'cross-source-fact-check' ); ?></button>
				<button type="submit" name="do" value="all" class="button"><?php esc_html_e( 'Queue all posts', 'cross-source-fact-check' ); ?></button>
				<button type="submit" name="do" value="reconcile" class="button"><?php esc_html_e( 'Compare now', 'cross-source-fact-check' ); ?></button>
			<?php endif; ?>
		</form>
		<?php if ( '' !== $key ) : ?>
			<p><strong><?php esc_html_e( 'Pickup key (shown once, enter it on the display instance):', 'cross-source-fact-check' ); ?></strong> <code><?php echo esc_html( $key ); ?></code></p>
		<?php endif; ?>
		<?php if ( ! $pull && ! empty( $last['at'] ) ) : ?>
			<p class="description">
				<?php
				$r = (array) ( $last['result'] ?? array() );
				/* translators: 1: date and time, 2: missing, 3: different, 4: cleaned up */
				printf( esc_html__( 'Last comparison: %1$s. Missing there: %2$d, different: %3$d, cleaned up: %4$d.', 'cross-source-fact-check' ), esc_html( self::time( (int) $last['at'] ) ), (int) ( $r['missing'] ?? 0 ), (int) ( $r['changed'] ?? 0 ), (int) ( $r['pruned'] ?? 0 ) );
				?>
			</p>
		<?php endif; ?>
		<?php if ( ! $pull && ! empty( $last['error'] ) ) : ?>
			<p class="fc-rights-bad">✗ <?php echo esc_html( (string) $last['error'] ); ?></p>
		<?php endif; ?>
		<p class="description"><?php esc_html_e( 'Changes are sent about a minute after they are made. Deleting a post here moves it to the trash on the display instance. What is changed on the display instance is overwritten.', 'cross-source-fact-check' ); ?></p>
		<?php
	}

	/**
	 * State and button of a connection that pulls from the executor.
	 *
	 * @param Connection $c Connection.
	 */
	private static function render_pull( Connection $c ): void {
		$all   = (array) get_option( Puller::STATE, array() );
		$state = (array) ( $all[ $c->id ] ?? array() );
		?>
		<h4><?php esc_html_e( 'Transfer', 'cross-source-fact-check' ); ?></h4>
		<ul class="fc-rights">
			<?php if ( ! empty( $state['last_ok'] ) ) : ?>
				<?php /* translators: %s: date and time */ ?>
				<li class="fc-rights-ok">✓ <?php echo esc_html( sprintf( __( 'Last successful pull: %s.', 'cross-source-fact-check' ), self::time( (int) $state['last_ok'] ) ) ); ?></li>
			<?php endif; ?>
			<?php if ( ! empty( $state['error'] ) ) : ?>
				<li class="fc-rights-bad">✗ <?php echo esc_html( (string) $state['error'] ); ?></li>
			<?php endif; ?>
			<li><?php esc_html_e( 'Posts are fetched every 15 minutes. What is changed here is overwritten by the executor.', 'cross-source-fact-check' ); ?></li>
		</ul>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fc-inline">
			<input type="hidden" name="action" value="factchecker_connection_mirror">
			<input type="hidden" name="id" value="<?php echo esc_attr( $c->id ); ?>">
			<?php wp_nonce_field( 'factchecker_connection_mirror' ); ?>
			<button type="submit" name="do" value="pull" class="button"><?php esc_html_e( 'Fetch now', 'cross-source-fact-check' ); ?></button>
		</form>
		<?php
	}

	/**
	 * "Initialize" for OpenHands: sandbox plus anchor conversation. An existing pair is only
	 * replaced after the confirmation checkbox of "Rebuild" was ticked.
	 */
	public static function action_openhands_init(): void {
		self::guard( 'factchecker_connection_openhands_init' );
		$id      = self::posted_id();
		$rebuild = '' !== (string) get_option( OpenHands::OPT_CONVERSATION, '' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() ran.
		if ( $rebuild && empty( $_POST['confirm'] ) ) {
			self::back( false, __( 'Nothing rebuilt: please confirm the new sandbox and base session first.', 'cross-source-fact-check' ), $id );
		}
		try {
			$c      = Repository::get( $id );
			$result = ( new OpenHands( $c ) )->initialize();
			/* translators: 1: sandbox id, 2: conversation id */
			self::back( true, sprintf( __( 'Created sandbox %1$s and anchor conversation %2$s.', 'cross-source-fact-check' ), $result['sandbox_id'], $result['conversation_id'] ), $id );
		} catch ( AiException $e ) {
			self::back( false, $e->getMessage(), $id );
		}
	}

	/**
	 * "Resume": wakes a paused sandbox. Only this click resumes; the page itself never does.
	 */
	public static function action_openhands_resume(): void {
		self::guard( 'factchecker_connection_openhands_resume' );
		$id = self::posted_id();
		$c  = Repository::get( $id );
		if ( ! $c || OpenHands::id() !== $c->driver ) {
			self::back( false, __( 'Connection not found.', 'cross-source-fact-check' ) );
		}
		try {
			$result = ( new OpenHands( $c ) )->resume();
			/* translators: %s: sandbox id */
			self::back( true, sprintf( __( 'Sandbox %s is waking up. "Check key and rights" shows the new state.', 'cross-source-fact-check' ), $result['sandbox_id'] ), $c->id );
		} catch ( AiException $e ) {
			self::back( false, $e->getMessage(), $c->id );
		}
	}

	/**
	 * Answers the status request of the page: one connection per request, free check, 8 s at most.
	 */
	public static function ajax_status(): void {
		check_ajax_referer( 'factchecker_connection_status', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		$id = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		$c  = Repository::get( $id );
		if ( ! $c ) {
			wp_send_json_error( null, 404 );
		}
		$force  = ! empty( $_POST['force'] );
		$status = $force ? null : StatusStore::fresh( $id );
		$class  = Repository::drivers()[ $c->driver ] ?? null;
		if ( ! $status && $class && $c->enabled ) {
			try {
				$status = ( new $class( $c ) )->status( $c );
			} catch ( \Throwable $e ) {
				$status = new Status( Status::ERROR, null, null, null, null, null, $e->getMessage(), time(), null, time() );
			}
			$row = $status->to_array();
			if ( null !== $row['error'] ) {
				$row['error'] = Secrets::mask( (string) $row['error'], $c );
			}
			$status = Status::from_array( $row );
			StatusStore::put( $id, $status );
			$status = StatusStore::get( $id );
		}
		wp_send_json_success( self::row_data( $c, $status ?? StatusStore::get( $id ) ) );
	}

	// ---------------------------------------------------------------- output.

	/**
	 * Renders the page.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$notice = get_transient( self::NOTICE );
		delete_transient( self::NOTICE );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- selects a tab only.
		$tab      = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$types    = self::type_labels();
		$all      = Repository::all();
		$sections = array( 'overview' => __( 'Overview', 'cross-source-fact-check' ) ) + $types + array(
			'connectors' => __( 'Connectors', 'cross-source-fact-check' ),
			'currency'   => __( 'Currency', 'cross-source-fact-check' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- selects a section only.
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		if ( ! isset( $sections[ $section ] ) ) {
			$section = self::section_of_tab( $tab, $all );
		}
		?>
		<div class="wrap fc-connections">
			<?php
			Branding::heading( __( 'Connections', 'cross-source-fact-check' ) );
			Branding::nav( self::SLUG );
			?>
			<?php if ( is_array( $notice ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice['ok'] ? 'success' : 'error' ); ?>"><p><?php echo esc_html( $notice['text'] ); ?></p></div>
			<?php endif; ?>
			<p class="description"><?php esc_html_e( 'Services that cost money only run once a limit is set. Checks here are free of charge. Keys are never shown again after saving.', 'cross-source-fact-check' ); ?></p>

			<?php self::render_sections_nav( $section, $sections ); ?>

			<?php if ( 'overview' === $section ) : ?>
				<h2 class="screen-reader-text"><?php esc_html_e( 'Overview', 'cross-source-fact-check' ); ?></h2>
				<?php self::render_overview( $all, $types ); ?>
				<?php self::render_services(); ?>
			<?php elseif ( 'connectors' === $section ) : ?>
				<?php \Factchecker\Connectors\Admin::render(); ?>
			<?php elseif ( 'currency' === $section ) : ?>
				<?php self::render_currency(); ?>
			<?php else : ?>
				<?php self::render_group( $section, $types[ $section ], $all, $tab ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	// ---------------------------------------------------------------- costs.

	/**
	 * Renders the page "Costs": own counters per connection in the unit of the
	 * provider, with the sums of 1, 7 and 30 days and the cost in USD.
	 */
	public static function render_costs(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$groups = self::cost_rows(
			Repository::all(),
			array(
				1  => Usage::totals( 1 ),
				7  => Usage::totals( 7 ),
				30 => Usage::totals( 30 ),
			),
			Repository::drivers()
		);
		?>
		<div class="wrap fc-connections">
			<?php
			Branding::heading( __( 'Costs', 'cross-source-fact-check' ) );
			Branding::nav( self::COSTS_SLUG );
			?>
			<p class="description"><?php esc_html_e( 'Own counter of the plugin per connection, in the unit of the provider, with the sum for the last 1, 7 and 30 days. Usage is shown in the unit of the provider; costs are shown in USD, with the site currency as an approximate extra.', 'cross-source-fact-check' ); ?></p>
			<?php if ( ! $groups['ai'] && ! $groups['other'] ) : ?>
				<p><?php esc_html_e( 'No connections yet.', 'cross-source-fact-check' ); ?></p>
			<?php else : ?>
				<?php
				self::render_cost_table( __( 'AI providers', 'cross-source-fact-check' ), $groups['ai'] );
				self::render_cost_table( __( 'Connectors', 'cross-source-fact-check' ), $groups['other'] );
				?>
			<?php endif; ?>
			<?php
			self::render_callers();
			self::render_jobs();
			?>
		</div>
		<?php
	}

	/**
	 * Calls of other plugins over the AI connections and jobs, per plugin.
	 */
	private static function render_callers(): void {
		$month = CallerUsage::totals( 30 );
		if ( ! $month ) {
			return;
		}
		$today = CallerUsage::totals( 1 );
		$week  = CallerUsage::totals( 7 );
		?>
		<h2><?php esc_html_e( 'Use by other plugins', 'cross-source-fact-check' ); ?></h2>
		<table class="widefat striped fc-costs">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Plugin', 'cross-source-fact-check' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Used today', 'cross-source-fact-check' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last 7 days', 'cross-source-fact-check' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last 30 days', 'cross-source-fact-check' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Cost 30 days (USD)', 'cross-source-fact-check' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $month as $caller => $row ) : ?>
					<tr>
						<td><?php echo esc_html( $caller ); ?></td>
						<td><?php echo esc_html( self::num( (float) ( $today[ $caller ]['calls'] ?? 0 ) ) ); ?></td>
						<td><?php echo esc_html( self::num( (float) ( $week[ $caller ]['calls'] ?? 0 ) ) ); ?></td>
						<td><?php echo esc_html( self::num( (float) $row['calls'] ) ); ?></td>
						<td><?php echo self::cost_money( (float) $row['usd'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside. ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * The newest jobs of other plugins.
	 */
	private static function render_jobs(): void {
		$jobs = Jobs::recent( 20 );
		if ( ! $jobs ) {
			return;
		}
		$states = array(
			Jobs::QUEUED    => __( 'queued', 'cross-source-fact-check' ),
			Jobs::RUNNING   => __( 'running', 'cross-source-fact-check' ),
			Jobs::DONE      => __( 'done', 'cross-source-fact-check' ),
			Jobs::FAILED    => __( 'failed', 'cross-source-fact-check' ),
			Jobs::CANCELLED => __( 'cancelled', 'cross-source-fact-check' ),
		);
		?>
		<h2><?php esc_html_e( 'Jobs of other plugins', 'cross-source-fact-check' ); ?></h2>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Job', 'cross-source-fact-check' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Plugin', 'cross-source-fact-check' ); ?></th>
					<th scope="col"><?php esc_html_e( 'State', 'cross-source-fact-check' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Progress', 'cross-source-fact-check' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $jobs as $job ) : ?>
					<tr>
						<td><?php echo esc_html( $job['id'] . ' · ' . wp_date( 'j.n.Y H:i', (int) $job['created'] ) ); ?></td>
						<td><?php echo esc_html( (string) $job['caller'] ); ?></td>
						<td><?php echo esc_html( trim( ( $states[ $job['status'] ] ?? $job['status'] ) . ' ' . $job['error'] . $job['note'] ) ); ?></td>
						<td><?php echo esc_html( (int) ( $job['progress']['percent'] ?? 0 ) . ' %' ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Groups the rows of the cost table by kind of service.
	 *
	 * @param Connection[]                      $connections Connections.
	 * @param array<int,array<string,array<string,mixed>>> $totals Sums per days, then per connection.
	 * @param array<string,class-string>        $drivers     Driver classes by id.
	 * @return array{ai:array<int,array<string,mixed>>,other:array<int,array<string,mixed>>}
	 */
	public static function cost_rows( array $connections, array $totals, array $drivers ): array {
		$groups = array(
			'ai'    => array(),
			'other' => array(),
		);
		foreach ( $connections as $c ) {
			$class = $drivers[ $c->driver ] ?? null;
			if ( ! $class ) {
				continue;
			}
			$row = self::cost_row(
				$c,
				(array) ( $totals[1][ $c->id ] ?? array() ),
				(array) ( $totals[7][ $c->id ] ?? array() ),
				(array) ( $totals[30][ $c->id ] ?? array() ),
				$class::type(),
				$class::label()
			);
			$groups[ 'ai' === $class::type() ? 'ai' : 'other' ][] = $row;
		}
		return $groups;
	}

	/**
	 * One row of the cost table.
	 *
	 * @param Connection          $c      Connection.
	 * @param array<string,mixed> $today  Counters of today.
	 * @param array<string,mixed> $week   Counters of the last 7 days.
	 * @param array<string,mixed> $month  Counters of the last 30 days.
	 * @param string              $type   Kind of service.
	 * @param string              $driver Driver label.
	 * @return array<string,mixed>
	 */
	public static function cost_row( Connection $c, array $today, array $week, array $month, string $type, string $driver ): array {
		$unit = $c->limit_unit();
		$get  = static fn( array $row ): float => (float) ( $row[ $unit ] ?? 0 );
		return array(
			'id'        => $c->id,
			'label'     => $c->label,
			'driver'    => $driver,
			'type'      => $type,
			'unit'      => $unit,
			'today'     => $get( $today ),
			'week'      => $get( $week ),
			'month'     => $get( $month ),
			'limit'     => $c->limit_value(),
			'usd_today' => (float) ( $today['usd'] ?? 0 ),
			'usd_week'  => (float) ( $week['usd'] ?? 0 ),
			'usd_month' => (float) ( $month['usd'] ?? 0 ),
			'enabled'   => $c->enabled,
		);
	}

	/**
	 * Table of one group; empty groups are left out.
	 *
	 * @param string                                $title Group title.
	 * @param array<int,array<string,mixed>>        $rows  Rows.
	 */
	private static function render_cost_table( string $title, array $rows ): void {
		if ( ! $rows ) {
			return;
		}
		?>
		<h2><?php echo esc_html( $title ); ?></h2>
		<table class="widefat striped fc-costs">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Connection', 'cross-source-fact-check' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Provider', 'cross-source-fact-check' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Unit', 'cross-source-fact-check' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Used today', 'cross-source-fact-check' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last 7 days', 'cross-source-fact-check' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last 30 days', 'cross-source-fact-check' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Limit', 'cross-source-fact-check' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Cost today (USD)', 'cross-source-fact-check' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Cost 7 days (USD)', 'cross-source-fact-check' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Cost 30 days (USD)', 'cross-source-fact-check' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<td><?php echo esc_html( (string) $row['label'] ); ?><?php echo $row['enabled'] ? '' : ' <em>(' . esc_html__( 'inactive', 'cross-source-fact-check' ) . ')</em>'; ?></td>
						<td><?php echo esc_html( (string) $row['driver'] ); ?></td>
						<td><?php echo esc_html( self::unit_name( (string) $row['unit'] ) ); ?></td>
						<td><?php echo esc_html( self::cost_amount( (float) $row['today'], (string) $row['unit'] ) ); ?></td>
						<td><?php echo esc_html( self::cost_amount( (float) $row['week'], (string) $row['unit'] ) ); ?></td>
						<td><?php echo esc_html( self::cost_amount( (float) $row['month'], (string) $row['unit'] ) ); ?></td>
						<td class="<?php echo esc_attr( null === $row['limit'] ? 'fc-cost-none' : '' ); ?>"><?php echo null === $row['limit'] ? '—' : esc_html( self::cost_amount( (float) $row['limit'], (string) $row['unit'] ) ); ?></td>
						<td><?php echo self::cost_money( (float) $row['usd_today'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside. ?></td>
						<td><?php echo self::cost_money( (float) $row['usd_week'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside. ?></td>
						<td><?php echo self::cost_money( (float) $row['usd_month'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside. ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( in_array( null, array_column( $rows, 'limit' ), true ) ) : ?>
			<p class="description fc-costs-note"><?php esc_html_e( '— = no limit set. This row is an exception, e.g. a test connection.', 'cross-source-fact-check' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Amount in the unit of the provider: USD with its ISO code, everything else
	 * as a plain number.
	 *
	 * @param float  $value Amount.
	 * @param string $unit  calls|usd|credits|tokens.
	 */
	private static function cost_amount( float $value, string $unit ): string {
		return Quota::USD === $unit ? Currency::format_code( $value, 'USD' ) : self::num( $value );
	}

	/**
	 * Money column: USD first, the site currency only as an approximate extra.
	 *
	 * @param float $usd Amount in USD.
	 */
	private static function cost_money( float $usd ): string {
		$primary = esc_html( Currency::format_code( $usd, 'USD' ) );
		if ( 'USD' === Currency::code() ) {
			return $primary;
		}
		return $primary . ' <span class="fc-cost-converted">' . esc_html( Currency::format_usd( $usd ) ) . '</span>';
	}

	/**
	 * Name of a unit for the table.
	 *
	 * @param string $unit calls|usd|credits|tokens.
	 */
	private static function unit_name( string $unit ): string {
		return match ( $unit ) {
			Quota::CALLS   => __( 'Calls', 'cross-source-fact-check' ),
			Quota::CREDITS => __( 'Credits', 'cross-source-fact-check' ),
			Quota::TOKENS  => __( 'Tokens', 'cross-source-fact-check' ),
			default        => 'USD',
		};
	}

	/**
	 * Section a connection belongs to; the overview when the tab names none.
	 *
	 * @param string       $tab Connection id from the address.
	 * @param Connection[] $all Connections.
	 */
	public static function section_of_tab( string $tab, array $all ): string {
		foreach ( $all as $c ) {
			if ( $c->id === $tab ) {
				$class = Repository::drivers()[ $c->driver ] ?? null;
				return $class ? $class::type() : 'overview';
			}
		}
		return 'overview';
	}

	/**
	 * Navigation between the sections: overview, one per kind of service, currency.
	 * Plain links, so every section is reachable without JavaScript.
	 *
	 * @param string               $current  Selected section.
	 * @param array<string,string> $sections Section => title.
	 */
	private static function render_sections_nav( string $current, array $sections ): void {
		?>
		<nav class="nav-tab-wrapper fc-sections" aria-label="<?php esc_attr_e( 'Connections', 'cross-source-fact-check' ); ?>">
			<?php foreach ( $sections as $key => $title ) : ?>
				<a class="nav-tab<?php echo $key === $current ? ' nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&section=' . rawurlencode( $key ) ) ); ?>"<?php echo $key === $current ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $title ); ?></a>
			<?php endforeach; ?>
		</nav>
		<?php
	}

	/**
	 * Overview table, one row per connection.
	 *
	 * @param Connection[]        $all   Connections.
	 * @param array<string,string> $types Type labels.
	 */
	private static function render_overview( array $all, array $types ): void {
		$active = Registry::active_connection_id();
		if ( ! $all ) :
			?>
			<p><?php esc_html_e( 'No connection yet. Add one below.', 'cross-source-fact-check' ); ?></p>
			<?php
			return;
		endif;
		?>
		<table class="widefat striped fc-conn-table">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Connection', 'cross-source-fact-check' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Status', 'cross-source-fact-check' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Account, model, response time', 'cross-source-fact-check' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Balance or limit', 'cross-source-fact-check' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Last error', 'cross-source-fact-check' ); ?></th>
				<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'cross-source-fact-check' ); ?></span></th>
			</tr></thead>
			<tbody>
			<?php
			foreach ( $all as $c ) :
				$class = Repository::drivers()[ $c->driver ] ?? null;
				$row   = self::row_data( $c, StatusStore::get( $c->id ) );
				?>
				<tr data-fc-conn="<?php echo esc_attr( $c->id ); ?>" data-fc-checked="<?php echo esc_attr( (string) ( StatusStore::get( $c->id )->checked_at ?? 0 ) ); ?>">
					<th scope="row">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=' . rawurlencode( $c->id ) . '#fc-panel-' . $c->id ) ); ?>"><?php echo esc_html( $c->label ); ?></a>
						<br><span class="description"><?php echo esc_html( ( $class ? $types[ $class::type() ] ?? $class::type() : $c->driver ) . ( $c->id === $active ? ' · ' . __( 'in use', 'cross-source-fact-check' ) : '' ) ); ?></span>
						<?php $linked = Connectors::summary( Checks::get( $c->id, Connectors::KIND ) ); ?>
						<?php if ( '' !== $linked ) : ?>
							<br><span class="description"><?php echo esc_html( sprintf( /* translators: %s: names of services */ __( 'Linked: %s', 'cross-source-fact-check' ), $linked ) ); ?></span>
						<?php endif; ?>
					</th>
					<td><span class="fc-state fc-state-<?php echo esc_attr( $row['state'] ); ?>" data-fc="state"><span aria-hidden="true"><?php echo esc_html( $row['symbol'] ); ?></span> <?php echo esc_html( $row['label'] ); ?></span></td>
					<td data-fc="detail"><?php echo esc_html( $row['detail'] ); ?></td>
					<td><?php self::standing_html( $row ); ?></td>
					<td data-fc="error"><?php echo esc_html( $row['error'] ); ?></td>
					<td><button type="button" class="button button-small fc-check" data-id="<?php echo esc_attr( $c->id ); ?>"><?php esc_html_e( 'Check', 'cross-source-fact-check' ); ?></button></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p><button type="button" class="button" id="fc-check-all"><?php esc_html_e( 'Check all', 'cross-source-fact-check' ); ?></button> <span id="fc-check-note" class="description" aria-live="polite"></span></p>
		<?php
	}

	/**
	 * Balance/limit cell: bar and text, plus why a connection is blocked.
	 *
	 * @param array<string,mixed> $row          Row data.
	 * @param bool                $with_adopted Show the "limit taken over" hint.
	 */
	private static function standing_html( array $row, bool $with_adopted = true ): void {
		$st = $row['standing'];
		?>
		<span data-fc="standing">
			<?php if ( null !== $st['percent'] ) : ?>
				<span class="fc-bar" role="img" aria-label="<?php echo esc_attr( $st['text'] ); ?>"><span class="fc-bar-fill fc-bar-<?php echo esc_attr( $st['kind'] ); ?>" style="width:<?php echo esc_attr( (string) $st['percent'] ); ?>%"></span></span><br>
			<?php endif; ?>
			<span class="fc-standing fc-standing-<?php echo esc_attr( $st['kind'] ); ?>"><?php echo esc_html( $st['text'] ); ?></span>
		</span>
		<span class="fc-blocked" data-fc="blocked"><?php echo '' !== $row['blocked'] ? '<br>' . esc_html( $row['blocked'] ) : ''; ?></span>
		<span class="fc-adopted" data-fc="adopted"><?php echo $with_adopted && '' !== $row['adopted'] ? '<br>' . esc_html( $row['adopted'] ) : ''; ?></span>
		<?php
	}

	/**
	 * One group (AI, images, search, page text): tabs plus the form to add a connection.
	 *
	 * @param string       $type  Type.
	 * @param string       $title Group title.
	 * @param Connection[] $all   All connections.
	 * @param string       $tab   Selected connection id.
	 */
	private static function render_group( string $type, string $title, array $all, string $tab ): void {
		$drivers = array_filter( Repository::drivers(), static fn( $driver_class ): bool => $driver_class::type() === $type );
		if ( ! $drivers ) {
			return;
		}
		$conns = array_values( array_filter( $all, static fn( Connection $c ): bool => isset( $drivers[ $c->driver ] ) ) );
		$ids   = array_map( static fn( Connection $c ): string => $c->id, $conns );
		$sel   = in_array( $tab, $ids, true ) ? $tab : ( $ids[0] ?? '' );
		if ( 'ai' === $type ) {
			$sel = in_array( $tab, $ids, true ) ? $tab : Registry::active_connection_id();
		}
		?>
		<h2 id="fc-group-<?php echo esc_attr( $type ); ?>" class="screen-reader-text"><?php echo esc_html( $title ); ?></h2>
		<?php if ( in_array( $type, array( 'search', 'fetch' ), true ) ) : ?>
			<div class="notice notice-info inline"><p><?php esc_html_e( 'These direct connections are the replacement. The plugin first tries the connectors (see Connectors) and uses these only when no connector can answer. Direct connections will be removed in a later release.', 'cross-source-fact-check' ); ?></p></div>
		<?php endif; ?>
		<div class="fc-tabs-group" data-selected="<?php echo esc_attr( $sel ); ?>">
			<?php if ( $conns ) : ?>
				<ul class="fc-tablist" role="tablist" aria-label="<?php echo esc_attr( $title ); ?>">
					<?php
					foreach ( $conns as $c ) :
						$row = self::row_data( $c, StatusStore::get( $c->id ) );
						?>
						<li role="presentation">
							<a role="tab" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=' . rawurlencode( $c->id ) . '#fc-panel-' . $c->id ) ); ?>" id="fc-tab-<?php echo esc_attr( $c->id ); ?>" aria-controls="fc-panel-<?php echo esc_attr( $c->id ); ?>" data-id="<?php echo esc_attr( $c->id ); ?>" aria-selected="<?php echo esc_attr( $c->id === $sel ? 'true' : 'false' ); ?>">
								<?php if ( 'ai' === $type && Registry::active_connection_id() === $c->id ) : ?>
									<span class="fc-tab-active">✓ <?php esc_html_e( 'in use', 'cross-source-fact-check' ); ?></span>
								<?php endif; ?>
								<?php echo esc_html( $c->label ); ?>
								<span class="fc-state fc-state-<?php echo esc_attr( $row['state'] ); ?>" data-fc-tabstate="<?php echo esc_attr( $c->id ); ?>" title="<?php echo esc_attr( $row['error'] ); ?>"><span aria-hidden="true"><?php echo esc_html( $row['symbol'] ); ?></span> <?php echo esc_html( $row['label'] ); ?></span>
							</a>
						</li>
					<?php endforeach; ?>
				</ul>
				<?php foreach ( $conns as $c ) : ?>
					<?php self::render_panel( $c, $drivers[ $c->driver ], $c->id === $sel ); ?>
				<?php endforeach; ?>
			<?php else : ?>
				<p><?php esc_html_e( 'No connection of this kind yet.', 'cross-source-fact-check' ); ?></p>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fc-add">
				<input type="hidden" name="action" value="factchecker_connection_add">
				<?php wp_nonce_field( 'factchecker_connection_add' ); ?>
				<label for="fc-add-driver-<?php echo esc_attr( $type ); ?>"><?php esc_html_e( 'Add a connection', 'cross-source-fact-check' ); ?></label>
				<select id="fc-add-driver-<?php echo esc_attr( $type ); ?>" name="driver">
					<?php foreach ( $drivers as $id => $class ) : ?>
						<option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $class::label() ); ?></option>
					<?php endforeach; ?>
				</select>
				<input type="text" name="label" placeholder="<?php esc_attr_e( 'Name (optional)', 'cross-source-fact-check' ); ?>" aria-label="<?php esc_attr_e( 'Name (optional)', 'cross-source-fact-check' ); ?>">
				<?php submit_button( __( 'Add', 'cross-source-fact-check' ), 'secondary', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Token use of a connection per model, with the average per call (measured, not estimated).
	 *
	 * @param Connection $c Connection.
	 */
	private static function tokens_html( Connection $c ): void {
		$rows = TokenLog::for_connection( $c->id );
		if ( ! $rows ) {
			return;
		}
		?>
		<table class="widefat striped fc-tokens" style="max-width:48em">
			<caption class="screen-reader-text"><?php esc_html_e( 'Token use per model', 'cross-source-fact-check' ); ?></caption>
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Model', 'cross-source-fact-check' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Calls', 'cross-source-fact-check' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Input tokens', 'cross-source-fact-check' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Output tokens', 'cross-source-fact-check' ); ?></th>
				<th scope="col"><?php esc_html_e( 'of which thinking', 'cross-source-fact-check' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Average cost per call', 'cross-source-fact-check' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $rows as $model => $r ) : ?>
				<tr>
					<td><?php echo esc_html( (string) $model ); ?></td>
					<td><?php echo esc_html( self::num( (float) $r['calls'] ) ); ?></td>
					<td><?php echo esc_html( self::num( (float) $r['input'] ) ); ?></td>
					<td><?php echo esc_html( self::num( (float) $r['output'] ) ); ?></td>
					<td><?php echo esc_html( self::num( (float) $r['thinking'] ) ); ?></td>
					<td><?php echo null === $r['usd'] || $r['calls'] < 1 ? '–' : esc_html( '$' . self::num( $r['usd'] / $r['calls'], 4 ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * One tab panel: the form of a connection.
	 *
	 * @param Connection $c        Connection.
	 * @param string     $driver_class Driver class.
	 * @param bool       $selected Initially visible with JavaScript.
	 */
	private static function render_panel( Connection $c, string $driver_class, bool $selected ): void {
		$row         = self::row_data( $c, StatusStore::get( $c->id ) );
		$is_ai       = 'ai' === $driver_class::type();
		$active      = $is_ai && Registry::active_connection_id() === $c->id;
		$limit       = is_array( $c->limit_amount ) ? $c->limit_amount : array();
		$code        = (string) ( $limit['currency'] ?? Currency::code() );
		$amount_unit = (string) ( $limit['unit'] ?? Quota::USD );
		$amount_unit = in_array( $amount_unit, array( Quota::CREDITS, Quota::TOKENS ), true ) ? $amount_unit : Quota::USD;
		?>
		<section class="fc-panel" role="tabpanel" id="fc-panel-<?php echo esc_attr( $c->id ); ?>" aria-labelledby="fc-tab-<?php echo esc_attr( $c->id ); ?>" data-id="<?php echo esc_attr( $c->id ); ?>" <?php echo $selected ? '' : 'data-fc-unselected="1"'; ?>>
			<h3><?php echo esc_html( $c->label ); ?><?php echo $c->label !== $driver_class::label() ? ' <small>(' . esc_html( $driver_class::label() ) . ')</small>' : ''; ?></h3>
			<?php if ( '' !== $row['adopted'] ) : ?>
				<div class="notice notice-warning inline"><p><?php echo esc_html( $row['adopted'] ); ?> <?php esc_html_e( 'Saving this form confirms it.', 'cross-source-fact-check' ); ?></p></div>
			<?php endif; ?>
			<?php if ( '' !== $row['blocked'] ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $row['blocked'] ); ?></p></div>
			<?php endif; ?>
			<p>
				<?php self::standing_html( $row, false ); ?>
				<?php if ( '' !== $row['error'] ) : ?>
					<br><?php esc_html_e( 'Last error:', 'cross-source-fact-check' ); ?> <?php echo esc_html( $row['error'] ); ?>
				<?php endif; ?>
			</p>
			<?php
			if ( $is_ai ) {
				self::tokens_html( $c );
			}
			if ( $is_ai && is_subclass_of( $driver_class, \Factchecker\AI\ToolCapable::class ) && ConnectorRepository::assigned( $c ) ) {
				echo '<p class="description">' . esc_html( \Factchecker\AI\Tools::usage_line( $c ) ) . '</p>';
			}
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="factchecker_connection_save">
				<input type="hidden" name="id" value="<?php echo esc_attr( $c->id ); ?>">
				<?php wp_nonce_field( 'factchecker_connection_save' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="fc-label-<?php echo esc_attr( $c->id ); ?>"><?php esc_html_e( 'Name', 'cross-source-fact-check' ); ?></label></th>
						<td><input type="text" class="regular-text" id="fc-label-<?php echo esc_attr( $c->id ); ?>" name="label" value="<?php echo esc_attr( $c->label ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Switched on', 'cross-source-fact-check' ); ?></th>
						<td><label><input type="checkbox" name="enabled" value="1" <?php checked( $c->enabled ); ?>> <?php esc_html_e( 'Use this connection (switching off keeps the key)', 'cross-source-fact-check' ); ?></label></td>
					</tr>
					<?php foreach ( $driver_class::fields() as $key => $spec ) : ?>
						<?php $fid = 'fc-' . $c->id . '-' . $key; ?>
						<tr>
							<th scope="row"><label for="<?php echo esc_attr( $fid ); ?>"><?php echo esc_html( $spec[0] ); ?></label></th>
							<td>
								<?php if ( 'password' === $spec[1] ) : ?>
									<input type="password" class="regular-text" id="<?php echo esc_attr( $fid ); ?>" name="f[<?php echo esc_attr( $key ); ?>]" value="" autocomplete="new-password"
										placeholder="<?php echo esc_attr( '' === $c->get( $key ) ? '' : __( 'saved – leave empty to keep it', 'cross-source-fact-check' ) ); ?>">
									<?php if ( '' !== $c->get( $key ) ) : ?>
										<label><input type="checkbox" name="clear[<?php echo esc_attr( $key ); ?>]" value="1"> <?php esc_html_e( 'Delete the saved key', 'cross-source-fact-check' ); ?></label>
									<?php endif; ?>
								<?php elseif ( 'select' === $spec[1] ) : ?>
									<select id="<?php echo esc_attr( $fid ); ?>" name="f[<?php echo esc_attr( $key ); ?>]">
										<?php foreach ( (array) ( $spec[3] ?? array() ) as $value => $text ) : ?>
											<option value="<?php echo esc_attr( (string) $value ); ?>" <?php selected( $c->get( $key, (string) $spec[2] ), (string) $value ); ?>><?php echo esc_html( $text ); ?></option>
										<?php endforeach; ?>
									</select>
								<?php else : ?>
									<input type="<?php echo esc_attr( 'url' === $spec[1] ? 'url' : 'text' ); ?>" class="regular-text" id="<?php echo esc_attr( $fid ); ?>" name="f[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $c->get( $key ) ); ?>" placeholder="<?php echo esc_attr( $spec[2] ); ?>">
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					<tr>
						<th scope="row"><label for="fc-calls-<?php echo esc_attr( $c->id ); ?>"><?php esc_html_e( 'Limit: calls per day', 'cross-source-fact-check' ); ?></label></th>
						<td>
							<input type="number" min="0" step="1" class="small-text" id="fc-calls-<?php echo esc_attr( $c->id ); ?>" name="limit_calls" value="<?php echo esc_attr( null === $c->limit_calls ? '' : (string) $c->limit_calls ); ?>">
							<p class="description">
								<?php echo $driver_class::paid() ? esc_html__( 'This service costs money and only runs once a limit (calls or amount) is set.', 'cross-source-fact-check' ) : esc_html__( 'Optional. This service runs without a limit.', 'cross-source-fact-check' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fc-amount-<?php echo esc_attr( $c->id ); ?>"><?php esc_html_e( 'Limit: amount per day', 'cross-source-fact-check' ); ?></label></th>
						<td>
							<input type="text" inputmode="decimal" class="small-text" id="fc-amount-<?php echo esc_attr( $c->id ); ?>" name="limit_amount" value="<?php echo esc_attr( isset( $limit['amount'] ) ? (string) $limit['amount'] : '' ); ?>">
							<label class="screen-reader-text" for="fc-unit-<?php echo esc_attr( $c->id ); ?>"><?php esc_html_e( 'Limit unit', 'cross-source-fact-check' ); ?></label>
							<select id="fc-unit-<?php echo esc_attr( $c->id ); ?>" name="limit_unit">
								<option value="<?php echo esc_attr( Quota::USD ); ?>" <?php selected( $amount_unit, Quota::USD ); ?>>USD</option>
								<option value="<?php echo esc_attr( Quota::CREDITS ); ?>" <?php selected( $amount_unit, Quota::CREDITS ); ?>><?php esc_html_e( 'Credits', 'cross-source-fact-check' ); ?></option>
								<option value="<?php echo esc_attr( Quota::TOKENS ); ?>" <?php selected( $amount_unit, Quota::TOKENS ); ?>><?php esc_html_e( 'Tokens', 'cross-source-fact-check' ); ?></option>
							</select>
							<label class="screen-reader-text" for="fc-cur-<?php echo esc_attr( $c->id ); ?>"><?php esc_html_e( 'Currency', 'cross-source-fact-check' ); ?></label>
							<select id="fc-cur-<?php echo esc_attr( $c->id ); ?>" name="limit_currency">
								<?php foreach ( Currency::supported() as $cur ) : ?>
									<option value="<?php echo esc_attr( $cur ); ?>" <?php selected( $code, $cur ); ?>><?php echo esc_html( $cur ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description">
								<?php
								if ( Quota::USD !== $amount_unit ) {
									esc_html_e( 'Credits and tokens are counted in the unit of the provider; the currency is only used for USD limits.', 'cross-source-fact-check' );
								} elseif ( $limit ) {
									/* translators: 1: rate, 2: currency, 3: date */
									printf( esc_html__( 'Approximation: 1 USD = %1$s %2$s as of %3$s (rate when saved).', 'cross-source-fact-check' ), esc_html( self::num( (float) $limit['rate'], 4 ) ), esc_html( (string) $limit['currency'] ), esc_html( (string) ( $limit['date'] ?? '' ) ) );
								} else {
									/* translators: 1: rate, 2: currency, 3: date */
									printf( esc_html__( 'Providers bill in US dollars. Approximation: 1 USD = %1$s %2$s as of %3$s (see Currency below).', 'cross-source-fact-check' ), esc_html( self::num( Currency::rate( $code ), 4 ) ), esc_html( $code ), esc_html( Currency::rate_date( $code ) ) );
								}
								?>
							</p>
						</td>
					</tr>
					<?php
					if ( $is_ai ) {
						\Factchecker\Connectors\Admin::render_assignment_row( $c, $driver_class );
					}
					?>
					<?php if ( ! $is_ai ) : ?>
						<tr>
							<th scope="row"><label for="fc-order-<?php echo esc_attr( $c->id ); ?>"><?php esc_html_e( 'Position', 'cross-source-fact-check' ); ?></label></th>
							<td><input type="number" step="1" class="small-text" id="fc-order-<?php echo esc_attr( $c->id ); ?>" name="order" value="<?php echo esc_attr( (string) $c->order ); ?>">
								<p class="description"><?php esc_html_e( 'Lowest number is tried first, the others serve as fallback.', 'cross-source-fact-check' ); ?></p></td>
						</tr>
					<?php endif; ?>
				</table>
				<?php submit_button( __( 'Save', 'cross-source-fact-check' ), 'primary', 'submit', false ); ?>
				<button type="button" class="button fc-check" data-id="<?php echo esc_attr( $c->id ); ?>"><?php esc_html_e( 'Check', 'cross-source-fact-check' ); ?></button>
			</form>

			<?php if ( $is_ai ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fc-inline">
					<input type="hidden" name="action" value="factchecker_connection_activate">
					<input type="hidden" name="id" value="<?php echo esc_attr( $c->id ); ?>">
					<?php wp_nonce_field( 'factchecker_connection_activate' ); ?>
					<?php if ( $active ) : ?>
						<span class="fc-tab-active">✓ <?php esc_html_e( 'This connection is in use.', 'cross-source-fact-check' ); ?></span>
					<?php else : ?>
						<?php submit_button( __( 'Use as the connection in use', 'cross-source-fact-check' ), 'secondary', 'submit', false ); ?>
					<?php endif; ?>
				</form>
			<?php endif; ?>

			<?php
			if ( OpenHands::id() === $c->driver ) {
				self::render_health( $c );
				self::render_openhands( $c );
			}
			if ( self::has_rights_check( $c->driver ) ) {
				self::render_rights( $c );
			}
			if ( in_array( $c->driver, array( Display::id(), Puller::id() ), true ) ) {
				self::render_mirror( $c );
			}
			if ( in_array( $c->driver, array( Anthropic::id(), OpenAI::id(), OpenHands::id() ), true ) ) {
				self::render_connectors( $c );
			}
			?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fc-inline">
				<input type="hidden" name="action" value="factchecker_connection_delete">
				<input type="hidden" name="id" value="<?php echo esc_attr( $c->id ); ?>">
				<?php wp_nonce_field( 'factchecker_connection_delete' ); ?>
				<?php submit_button( __( 'Remove this connection', 'cross-source-fact-check' ), 'delete', 'submit', false ); ?>
			</form>
		</section>
		<?php
	}

	/**
	 * OpenHands: sandbox and anchor conversation.
	 *
	 * @param Connection $c Connection.
	 */
	private static function render_openhands( Connection $c ): void {
		$conversation = (string) get_option( OpenHands::OPT_CONVERSATION, '' );
		$ui_url       = (string) get_option( OpenHands::OPT_UI_URL, '' );
		$starts       = OpenHands::starts_stored();
		$blocked      = null !== $starts && (int) $starts['remaining'] <= 0;
		?>
		<h4><?php esc_html_e( 'OpenHands: sandbox and anchor conversation', 'cross-source-fact-check' ); ?></h4>
		<p>
			<?php if ( '' === $conversation ) : ?>
				<?php esc_html_e( 'Not initialized yet. Initializing creates a sandbox and starts an anchor conversation on it that receives all check requests.', 'cross-source-fact-check' ); ?>
			<?php else : ?>
				<?php
				/* translators: 1: sandbox id, 2: conversation id */
				echo esc_html( sprintf( __( 'Sandbox %1$s, anchor conversation %2$s.', 'cross-source-fact-check' ), (string) get_option( OpenHands::OPT_SANDBOX, '' ), $conversation ) );
				?>
				<?php if ( '' !== $ui_url ) : ?>
					<a href="<?php echo esc_url( $ui_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open in OpenHands', 'cross-source-fact-check' ); ?></a>
				<?php endif; ?>
			<?php endif; ?>
		</p>
		<div data-fc="starts">
			<?php foreach ( self::openhands_starts_lines( $starts ) as $line ) : ?>
				<p class="fc-starts fc-starts-<?php echo esc_attr( $line[0] ); ?>"><?php echo esc_html( $line[1] ); ?></p>
			<?php endforeach; ?>
			<?php $credit = self::openhands_credits_line( OpenHands::credits_stored() ); ?>
			<p class="fc-starts fc-starts-<?php echo esc_attr( $credit[0] ); ?>"><?php echo esc_html( $credit[1] ); ?></p>
		</div>
		<?php $warm = Warmup::state(); ?>
		<?php if ( $warm ) : ?>
			<p class="fc-note">
				<strong><?php esc_html_e( 'Warm-up at run start:', 'cross-source-fact-check' ); ?></strong>
				<?php echo esc_html( Warmup::text( $warm ) ); ?>
				<?php
				/* translators: %s: time of day (UTC) */
				echo esc_html( sprintf( __( 'Last attempt at %s UTC.', 'cross-source-fact-check' ), gmdate( 'H:i', (int) ( $warm['at'] ?? 0 ) ) ) );
				?>
			</p>
		<?php endif; ?>
		<?php $pending = OpenHands::pending(); ?>
		<?php if ( null !== $pending ) : ?>
			<p class="fc-note">
				<?php
				/* translators: %s: time of day (UTC) */
				echo esc_html( sprintf( __( 'Answer pending since %s UTC. No second task is sent while it waits; a late answer is picked up by the next run.', 'cross-source-fact-check' ), gmdate( 'H:i', (int) ( $pending['started'] ?? 0 ) ) ) );
				?>
			</p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fc-inline">
			<input type="hidden" name="action" value="factchecker_connection_openhands_init">
			<input type="hidden" name="id" value="<?php echo esc_attr( $c->id ); ?>">
			<?php wp_nonce_field( 'factchecker_connection_openhands_init' ); ?>
			<?php if ( '' === $conversation ) : ?>
				<?php submit_button( __( 'Initialize', 'cross-source-fact-check' ), 'secondary', 'submit', false, $blocked ? array( 'disabled' => 'disabled' ) : null ); ?>
			<?php else : ?>
				<label class="fc-confirm">
					<input type="checkbox" name="confirm" value="1" required>
					<?php esc_html_e( 'Yes, create a new sandbox and a new base session. The old sandbox stays in OpenHands.', 'cross-source-fact-check' ); ?>
				</label>
				<?php submit_button( __( 'Rebuild', 'cross-source-fact-check' ), 'secondary', 'submit', false, $blocked ? array( 'disabled' => 'disabled' ) : null ); ?>
			<?php endif; ?>
		</form>
		<?php
	}

	/**
	 * Health block of the OpenHands tab: state with reason and the two actions.
	 *
	 * The state comes from the stored result of the last read-only check, so opening the
	 * page sends no request. "Resume" only appears when the last check saw a sandbox that
	 * can be woken; "Rebuild" sits with the sandbox block and asks for confirmation.
	 *
	 * @param Connection $c Connection.
	 */
	private static function render_health( Connection $c ): void {
		$result = Checks::get( $c->id, 'rights' );
		if ( null !== $result ) {
			// The model is a local setting: show the current value even when the last check is older.
			$result['model']         = trim( (string) $c->get( 'llm_model' ) );
			$result['model_started'] = OpenHands::model_started();
		}
		$pending = null !== OpenHands::pending();
		$health  = OpenHands::health( $result, $pending );
		?>
		<h4><?php esc_html_e( 'Health', 'cross-source-fact-check' ); ?></h4>
		<ul class="fc-rights">
			<?php foreach ( self::health_lines( $health ) as $line ) : ?>
				<li class="fc-rights-<?php echo esc_attr( $line[0] ); ?>"><?php echo esc_html( ( 'ok' === $line[0] ? '✓ ' : ( 'bad' === $line[0] ? '✗ ' : ( 'warn' === $line[0] ? '⚠ ' : '' ) ) ) . $line[1] ); ?></li>
			<?php endforeach; ?>
		</ul>
		<?php if ( self::health_can_resume( $result ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fc-inline">
				<input type="hidden" name="action" value="factchecker_connection_openhands_resume">
				<input type="hidden" name="id" value="<?php echo esc_attr( $c->id ); ?>">
				<?php wp_nonce_field( 'factchecker_connection_openhands_resume' ); ?>
				<?php submit_button( __( 'Resume', 'cross-source-fact-check' ), 'secondary', 'submit', false ); ?>
			</form>
		<?php endif; ?>
		<p class="description"><?php esc_html_e( 'Read from the last "Check key and rights", including the running sessions. The model line follows the current setting. Nothing is repaired or deleted automatically: every action runs only on click.', 'cross-source-fact-check' ); ?></p>
		<?php
	}

	/**
	 * State, reason and notes of the health block as lines.
	 *
	 * @param array<string,mixed> $health Result of OpenHands::health().
	 * @return array<int,array{0:string,1:string}> Pairs of [kind ok|warn|bad|info, text].
	 */
	public static function health_lines( array $health ): array {
		$state  = (string) ( $health['state'] ?? 'limited' );
		$labels = array(
			'ready'   => __( 'Ready', 'cross-source-fact-check' ),
			'limited' => __( 'Limited', 'cross-source-fact-check' ),
			'broken'  => __( 'Out of order', 'cross-source-fact-check' ),
		);
		$kinds  = array(
			'ready'   => 'ok',
			'limited' => 'warn',
			'broken'  => 'bad',
		);
		$lines  = array(
			array(
				$kinds[ $state ] ?? 'warn',
				( $labels[ $state ] ?? $labels['limited'] ) . ': ' . (string) ( $health['reason'] ?? '' ),
			),
		);
		foreach ( (array) ( $health['notes'] ?? array() ) as $note ) {
			if ( is_array( $note ) && isset( $note[0], $note[1] ) ) {
				$lines[] = array( (string) $note[0], (string) $note[1] );
			}
		}
		return $lines;
	}

	/**
	 * Whether the last check saw a sandbox that "Resume" can wake.
	 *
	 * @param array<string,mixed>|null $result Stored result of OpenHands::inspect().
	 */
	public static function health_can_resume( ?array $result ): bool {
		if ( null === $result || 'present' !== (string) ( $result['anchor'] ?? '' ) ) {
			return false;
		}
		return ! in_array( strtoupper( (string) ( $result['sandbox'] ?? '' ) ), array( 'RUNNING', 'MISSING', 'ERROR' ), true );
	}

	/**
	 * Start counter and cost hint for the OpenHands tab.
	 *
	 * @param array<string,mixed>|null $starts Last known answer of /api/quota/status.
	 * @return array<int,array{0:string,1:string}> Pairs of [kind ok|bad|info, text].
	 */
	public static function openhands_starts_lines( ?array $starts ): array {
		if ( null === $starts ) {
			return array( array( 'info', __( 'Sandbox starts today: not read yet. Press "Check" to read the daily quota.', 'cross-source-fact-check' ) ) );
		}
		$remaining = (int) ( $starts['remaining'] ?? 0 );
		$limit     = (int) ( $starts['daily_limit'] ?? 0 );
		$lines     = array(
			array(
				$remaining <= 3 ? 'bad' : 'ok',
				sprintf(
					/* translators: 1: starts left, 2: daily limit */
					_n( '%1$s of %2$s sandbox start left today', '%1$s of %2$s sandbox starts left today', $limit, 'cross-source-fact-check' ),
					self::num( (float) $remaining ),
					self::num( (float) $limit )
				),
			),
		);
		if ( $remaining <= 0 ) {
			$text  = __( 'No sandbox start left today. Running sessions stay usable.', 'cross-source-fact-check' );
			$reset = strtotime( (string) ( $starts['reset_at'] ?? '' ) );
			if ( false !== $reset ) {
				/* translators: %s: date and time of the reset */
				$text .= ' ' . sprintf( __( 'A new start is possible after the reset at %s.', 'cross-source-fact-check' ), self::time( $reset ) );
			}
			$lines[] = array( 'bad', $text );
		} else {
			/* translators: %d: daily limit */
			$lines[] = array( 'info', sprintf( __( 'A new sandbox start counts as 1 of %d starts today.', 'cross-source-fact-check' ), $limit ) );
		}
		return $lines;
	}

	/**
	 * Credit balance from /api/billing/credits, last known. Shown next to the start counter
	 * because a start costs one place and credits.
	 *
	 * @param array<string,mixed>|null $credits Last known answer of /api/billing/credits.
	 * @return array{0:string,1:string} [kind ok|info, text].
	 */
	public static function openhands_credits_line( ?array $credits ): array {
		if ( null === $credits || ! isset( $credits['usd'] ) ) {
			return array( 'info', __( 'Credit balance: not read yet. Press "Check" to read it.', 'cross-source-fact-check' ) );
		}
		$text = sprintf(
			/* translators: %s: credit balance in the site currency */
			__( 'Credit balance: %s.', 'cross-source-fact-check' ),
			Currency::format_usd( (float) $credits['usd'] )
		);
		if ( ! empty( $credits['fetched_at'] ) ) {
			/* translators: %s: date and time of the last read */
			$text .= ' ' . sprintf( __( 'Read at %s.', 'cross-source-fact-check' ), self::time( (int) $credits['fetched_at'] ) );
		}
		return array( 'info', $text );
	}

	/**
	 * Whether a driver offers the read-only "Check key and rights".
	 *
	 * @param string $driver Driver id.
	 */
	private static function has_rights_check( string $driver ): bool {
		return in_array( $driver, array( Anthropic::id(), OpenAI::id(), OpenAICompatible::id(), OpenHands::id() ), true );
	}

	/**
	 * Result of the OpenAI (and compatible) check as plain lines.
	 *
	 * @param array<string,mixed> $r Stored result of OpenAICompatible::inspect().
	 * @return array<int,array{0:string,1:string}> Pairs of [kind ok|warn|bad|info, text].
	 */
	public static function openai_rights_lines( array $r ): array {
		$kind  = (string) ( $r['kind'] ?? '' );
		$own   = 'openai' !== (string) ( $r['provider'] ?? '' );
		$lines = array();
		if ( 'empty' === $kind ) {
			return array( array( 'bad', __( 'No key entered.', 'cross-source-fact-check' ) ) );
		}
		if ( isset( $r['error'] ) ) {
			return array( array( 'bad', (string) $r['error'] ) );
		}
		if ( empty( $r['valid'] ) ) {
			/* translators: %d: HTTP status */
			$lines[] = array( 'bad', sprintf( __( 'Key rejected (HTTP %d).', 'cross-source-fact-check' ), (int) ( $r['http'] ?? 0 ) ) );
			if ( 'admin' === $kind ) {
				$lines[] = array( 'warn', __( 'The key looks like an Admin key. Admin keys are meant for managing the organization; if OpenAI refuses it here, create a normal project key.', 'cross-source-fact-check' ) );
			}
			return $lines;
		}
		$lines[] = array( 'ok', $own ? __( 'Server reachable, the key (if needed) was accepted.', 'cross-source-fact-check' ) : __( 'API key accepted: it can list models.', 'cross-source-fact-check' ) );
		$names   = array(
			'project'         => __( 'Key type: project key.', 'cross-source-fact-check' ),
			'service_account' => __( 'Key type: service account key.', 'cross-source-fact-check' ),
			'legacy'          => __( 'Key type: older key (usable).', 'cross-source-fact-check' ),
		);
		if ( isset( $names[ $kind ] ) ) {
			$lines[] = array( 'info', $names[ $kind ] );
		} elseif ( 'admin' === $kind ) {
			$lines[] = array( 'warn', __( 'The key looks like an Admin key. OpenAI accepted it for the model list, but it is meant for managing the organization; use a normal project key for checks.', 'cross-source-fact-check' ) );
		}
		$count = (int) ( $r['models'] ?? 0 );
		if ( 0 === $count ) {
			$lines[] = array( 'warn', __( 'The model list is empty.', 'cross-source-fact-check' ) );
		} else {
			/* translators: %d: number of models */
			$lines[] = array( 'info', sprintf( _n( '%d model available.', '%d models available.', $count, 'cross-source-fact-check' ), $count ) );
		}
		if ( false === ( $r['model_found'] ?? null ) && 0 < $count ) {
			/* translators: %s: model */
			$lines[] = array( 'bad', sprintf( __( 'The set model %s is not in the list of this key.', 'cross-source-fact-check' ), (string) $r['model'] ) );
		} elseif ( true === ( $r['model_found'] ?? null ) ) {
			/* translators: %s: model */
			$lines[] = array( 'ok', sprintf( __( 'The set model %s is in the list.', 'cross-source-fact-check' ), (string) $r['model'] ) );
		}
		$lines[] = array( 'info', __( 'Capabilities and context size: not queryable (the model list of this API does not provide them).', 'cross-source-fact-check' ) );
		if ( '' !== (string) ( $r['shutdown'] ?? '' ) && Anthropic::retires_soon( (string) $r['shutdown'], 90, (int) ( $r['checked'] ?? 0 ) ) ) {
			/* translators: %s: date */
			$lines[] = array( 'warn', sprintf( __( 'The set model is shut down on %s. Switch to a newer one in time.', 'cross-source-fact-check' ), (string) $r['shutdown'] ) );
		}
		$rate = (array) ( $r['rate'] ?? array() );
		if ( ! $rate ) {
			$lines[] = array( 'info', __( 'Rate limits: not queryable (they arrive with model answers, not with the model list).', 'cross-source-fact-check' ) );
		}
		foreach ( $rate as $name => $value ) {
			$lines[] = array( 'info', str_replace( 'x-ratelimit-', '', (string) $name ) . ': ' . (string) $value );
		}
		return $lines;
	}

	/**
	 * Result of the OpenHands check as plain lines.
	 *
	 * @param array<string,mixed> $r Stored result of OpenHands::inspect().
	 * @return array<int,array{0:string,1:string}> Pairs of [kind ok|warn|bad|info, text].
	 */
	public static function openhands_rights_lines( array $r ): array {
		if ( 'empty' === (string) ( $r['kind'] ?? '' ) ) {
			return array( array( 'bad', __( 'No key entered.', 'cross-source-fact-check' ) ) );
		}
		if ( isset( $r['error'] ) ) {
			return array( array( 'bad', (string) $r['error'] ) );
		}
		$http = (int) ( $r['http'] ?? 0 );
		if ( empty( $r['valid'] ) ) {
			if ( in_array( $http, array( 401, 403 ), true ) ) {
				/* translators: %d: HTTP status */
				return array( array( 'bad', sprintf( __( 'Key rejected (HTTP %d).', 'cross-source-fact-check' ), $http ) ) );
			}
			/* translators: %d: HTTP status */
			return array( array( 'bad', sprintf( __( 'The server answered with HTTP %d.', 'cross-source-fact-check' ), $http ) ) );
		}
		$lines   = array();
		$lines[] = array( 'ok', ! empty( $r['cloud'] ) ? __( 'Key accepted by OpenHands Cloud.', 'cross-source-fact-check' ) : __( 'Key accepted by your own OpenHands server.', 'cross-source-fact-check' ) );
		if ( '' !== (string) ( $r['account'] ?? '' ) ) {
			/* translators: %s: account */
			$lines[] = array( 'info', sprintf( __( 'Account: %s', 'cross-source-fact-check' ), (string) $r['account'] ) );
		}
		if ( isset( $r['starts'] ) && is_array( $r['starts'] ) ) {
			$remaining = (int) ( $r['starts']['remaining'] ?? 0 );
			$limit     = (int) ( $r['starts']['daily_limit'] ?? 0 );
			$lines[]   = array(
				$remaining <= 3 ? 'warn' : 'ok',
				sprintf(
					/* translators: 1: starts left, 2: daily limit */
					_n( '%1$s of %2$s sandbox start left today.', '%1$s of %2$s sandbox starts left today.', $limit, 'cross-source-fact-check' ),
					self::num( (float) $remaining ),
					self::num( (float) $limit )
				),
			);
		}
		if ( isset( $r['credits'] ) && is_numeric( $r['credits'] ) ) {
			$credit = sprintf(
				/* translators: %s: credit balance in the site currency */
				__( 'Credit balance: %s.', 'cross-source-fact-check' ),
				Currency::format_usd( (float) $r['credits'] )
			);
			if ( ! empty( $r['credits_at'] ) ) {
				/* translators: %s: date and time of the last read */
				$credit .= ' ' . sprintf( __( 'Last read at %s.', 'cross-source-fact-check' ), self::time( (int) $r['credits_at'] ) );
			}
			$lines[] = array( 'info', $credit );
		}
		if ( array_key_exists( 'running', $r ) ) {
			$session = OpenHands::session_note( $r['running'] );
			if ( null !== $session ) {
				$lines[] = $session;
			}
		}
		$lines[] = array( 'info', __( 'Key type: not queryable (OpenHands keys have no prefix that can be read; the answer of the server decides).', 'cross-source-fact-check' ) );
		$anchor  = (string) ( $r['anchor'] ?? 'unknown' );
		if ( 'missing' === $anchor ) {
			$lines[] = array( 'warn', __( 'Sandbox and anchor conversation are missing: click "Initialize".', 'cross-source-fact-check' ) );
		} elseif ( 'gone' === $anchor ) {
			$lines[] = array( 'bad', __( 'The anchor conversation no longer exists: click "Initialize again".', 'cross-source-fact-check' ) );
		} elseif ( 'present' === $anchor ) {
			$state = (string) ( $r['sandbox'] ?? '' );
			if ( 'RUNNING' === $state ) {
				$lines[] = array( 'ok', __( 'Anchor conversation exists, sandbox is running.', 'cross-source-fact-check' ) );
			} elseif ( 'PAUSED' === $state ) {
				$lines[] = array( 'info', __( 'Anchor conversation exists, sandbox is paused. It is woken up by the next check; this check does not wake it.', 'cross-source-fact-check' ) );
			} elseif ( in_array( $state, array( 'MISSING', 'ERROR' ), true ) ) {
				/* translators: %s: sandbox state */
				$lines[] = array( 'bad', sprintf( __( 'Anchor conversation exists, but the sandbox is in state %s: click "Initialize again".', 'cross-source-fact-check' ), strtolower( $state ) ) );
			} else {
				/* translators: %s: sandbox state */
				$lines[] = array( 'info', sprintf( __( 'Anchor conversation exists, sandbox state: %s.', 'cross-source-fact-check' ), '' !== $state ? strtolower( $state ) : __( 'unknown', 'cross-source-fact-check' ) ) );
			}
		} else {
			$lines[] = array( 'info', __( 'Anchor conversation: could not be determined.', 'cross-source-fact-check' ) );
		}
		$model   = trim( (string) ( $r['model'] ?? '' ) );
		$started = $r['model_started'] ?? null;
		if ( is_string( $started ) ) {
			$note = OpenHands::model_note( $started, $model );
			if ( null !== $note ) {
				$lines[] = $note;
			}
		} else {
			/* translators: %s: model */
			$lines[] = array( 'info', '' !== $model ? sprintf( __( 'Model: %s', 'cross-source-fact-check' ), $model ) : __( 'Model: account default (set in OpenHands).', 'cross-source-fact-check' ) );
		}
		$lines[] = array( 'info', __( 'Model list and capabilities: not queryable (the OpenHands app API does not provide them).', 'cross-source-fact-check' ) );
		$lines[] = array( 'info', ! empty( $r['tools'] ) ? __( 'Tools (connectors) are switched on in the settings of this connection.', 'cross-source-fact-check' ) : __( 'Tools (connectors) are switched off in the settings of this connection.', 'cross-source-fact-check' ) );
		$rate    = (array) ( $r['rate'] ?? array() );
		if ( ! $rate ) {
			$lines[] = isset( $r['credits'] )
				? array( 'info', __( 'Rate limits: not queryable (the server sends none).', 'cross-source-fact-check' ) )
				: array( 'info', __( 'Rate limits and account balance: not queryable (the server sends none).', 'cross-source-fact-check' ) );
		}
		foreach ( $rate as $name => $value ) {
			$lines[] = array( 'info', (string) $name . ': ' . (string) $value );
		}
		if ( empty( $r['cloud'] ) ) {
			$lines[] = array( 'info', __( 'Own server: runs without a limit of this plugin.', 'cross-source-fact-check' ) );
		} elseif ( ! empty( $r['calls_limit'] ) ) {
			/* translators: %d: calls per day */
			$lines[] = array( 'info', sprintf( __( 'Limit of this plugin: %d calls per day.', 'cross-source-fact-check' ), (int) $r['calls_limit'] ) );
		}
		return $lines;
	}

	/**
	 * Result of the keys-and-rights check as plain lines.
	 *
	 * @param array<string,mixed> $r Stored result of the provider's inspect().
	 * @return array<int,array{0:string,1:string}> Pairs of [kind ok|warn|bad|info, text].
	 */
	public static function rights_lines( array $r ): array {
		$provider = (string) ( $r['provider'] ?? '' );
		if ( 'openhands' === $provider ) {
			return self::openhands_rights_lines( $r );
		}
		if ( 'openai' === $provider || 'openai_compatible' === $provider ) {
			return self::openai_rights_lines( $r );
		}
		$lines = array();
		$kind  = (string) ( $r['kind'] ?? '' );
		if ( 'empty' === $kind ) {
			return array( array( 'bad', __( 'No key entered.', 'cross-source-fact-check' ) ) );
		}
		if ( 'admin' === $kind ) {
			return array( array( 'bad', __( 'Admin key: it manages the organization but cannot call Claude. Enter a normal API key from the Console.', 'cross-source-fact-check' ) ) );
		}
		if ( 'subscription' === $kind ) {
			return array( array( 'bad', __( 'This looks like a subscription sign-in token, not an API key. Enter an API key from the Console.', 'cross-source-fact-check' ) ) );
		}
		if ( isset( $r['error'] ) ) {
			return array( array( 'bad', (string) $r['error'] ) );
		}
		if ( empty( $r['valid'] ) ) {
			/* translators: %d: HTTP status */
			return array( array( 'bad', sprintf( __( 'Key rejected (HTTP %d).', 'cross-source-fact-check' ), (int) ( $r['http'] ?? 0 ) ) ) );
		}
		$lines[] = array( 'ok', __( 'API key accepted: it can call Claude.', 'cross-source-fact-check' ) );
		/* translators: %d: number of models */
		$lines[] = array( 'info', sprintf( _n( '%d model available.', '%d models available.', (int) ( $r['models'] ?? 0 ), 'cross-source-fact-check' ), (int) ( $r['models'] ?? 0 ) ) );
		if ( false === ( $r['model_found'] ?? null ) ) {
			/* translators: %s: model */
			$lines[] = array( 'bad', sprintf( __( 'The set model %s is not in the list of this key.', 'cross-source-fact-check' ), (string) $r['model'] ) );
		} elseif ( ! empty( $r['capabilities'] ) ) {
			/* translators: 1: model, 2: list of capabilities */
			$lines[] = array( 'info', sprintf( __( '%1$s can: %2$s.', 'cross-source-fact-check' ), (string) $r['model'], implode( ', ', array_map( static fn( $n ): string => str_replace( '_', ' ', (string) $n ), (array) $r['capabilities'] ) ) ) );
		}
		if ( Anthropic::retires_soon( (string) ( $r['retires_at'] ?? '' ), 90, (int) ( $r['checked'] ?? 0 ) ) ) {
			/* translators: %s: date */
			$lines[] = array( 'warn', sprintf( __( 'The set model is retired on %s. Switch to a newer one in time.', 'cross-source-fact-check' ), (string) $r['retires_at'] ) );
		}
		$agents = (string) ( $r['agents'] ?? 'unknown' );
		$env    = (string) ( $r['environments'] ?? 'unknown' );
		if ( 'yes' === $agents && 'yes' === $env ) {
			$lines[] = array( 'ok', __( 'Managed Agents (beta): access available (read only checked; nothing is created).', 'cross-source-fact-check' ) );
		} elseif ( 'no' === $agents || 'no' === $env ) {
			$lines[] = array( 'info', __( 'Managed Agents (beta): not enabled for this key.', 'cross-source-fact-check' ) );
		} else {
			$lines[] = array( 'info', __( 'Managed Agents (beta): could not be determined.', 'cross-source-fact-check' ) );
		}
		foreach ( (array) ( $r['rate'] ?? array() ) as $name => $value ) {
			$lines[] = array( 'info', str_replace( 'anthropic-ratelimit-', '', (string) $name ) . ': ' . (string) $value );
		}
		return $lines;
	}

	/**
	 * Keys and rights, read only.
	 *
	 * @param Connection $c Connection.
	 */
	private static function render_rights( Connection $c ): void {
		$result = Checks::get( $c->id, 'rights' );
		?>
		<h4><?php esc_html_e( 'Key and rights', 'cross-source-fact-check' ); ?></h4>
		<?php if ( null === $result ) : ?>
			<p class="description"><?php esc_html_e( 'Not checked yet. The check only reads (key, models, state of the connection) and costs nothing.', 'cross-source-fact-check' ); ?></p>
		<?php else : ?>
			<ul class="fc-rights">
				<?php foreach ( self::rights_lines( $result ) as $line ) : ?>
					<li class="fc-rights-<?php echo esc_attr( $line[0] ); ?>"><?php echo esc_html( ( 'ok' === $line[0] ? '✓ ' : ( 'bad' === $line[0] ? '✗ ' : ( 'warn' === $line[0] ? '⚠ ' : '' ) ) ) . $line[1] ); ?></li>
				<?php endforeach; ?>
			</ul>
			<p class="description">
				<?php
				/* translators: %s: date and time */
				echo esc_html( sprintf( __( 'Checked %s.', 'cross-source-fact-check' ), self::time( (int) ( $result['checked'] ?? 0 ) ) ) );
				?>
			</p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fc-inline">
			<input type="hidden" name="action" value="factchecker_connection_check_rights">
			<input type="hidden" name="id" value="<?php echo esc_attr( $c->id ); ?>">
			<?php wp_nonce_field( 'factchecker_connection_check_rights' ); ?>
			<?php submit_button( __( 'Check key and rights', 'cross-source-fact-check' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * "Linked connectors (MCP)" of a provider tab, from the last stored check.
	 *
	 * @param Connection $c Connection.
	 */
	private static function render_connectors( Connection $c ): void {
		$result = Checks::get( $c->id, Connectors::KIND );
		?>
		<h4><?php esc_html_e( 'Linked connectors (MCP)', 'cross-source-fact-check' ); ?></h4>
		<?php if ( null === $result ) : ?>
			<p class="description"><?php esc_html_e( 'Not checked yet. The check only lists tools; it makes no model call and costs nothing.', 'cross-source-fact-check' ); ?></p>
		<?php else : ?>
			<ul class="fc-rights">
				<?php foreach ( Connectors::lines( $result ) as $line ) : ?>
					<li class="fc-rights-<?php echo esc_attr( $line[0] ); ?>"><?php echo esc_html( ( 'ok' === $line[0] ? '✓ ' : ( 'bad' === $line[0] ? '✗ ' : ( 'warn' === $line[0] ? '⚠ ' : '' ) ) ) . $line[1] ); ?></li>
				<?php endforeach; ?>
			</ul>
			<p class="description">
				<?php
				/* translators: %s: date and time */
				echo esc_html( sprintf( __( 'Checked %s.', 'cross-source-fact-check' ), self::time( (int) ( $result['checked'] ?? 0 ) ) ) );
				?>
			</p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fc-inline">
			<input type="hidden" name="action" value="factchecker_connection_check_connectors">
			<input type="hidden" name="id" value="<?php echo esc_attr( $c->id ); ?>">
			<?php wp_nonce_field( 'factchecker_connection_check_connectors' ); ?>
			<?php submit_button( __( 'Check connectors', 'cross-source-fact-check' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
		if ( OpenHands::id() === $c->driver ) {
			\Factchecker\Connectors\Admin::render_openhands( $c, $result );
		}
		if ( OpenAI::id() === $c->driver ) {
			self::render_mcp_openai( $c );
		}
	}

	/**
	 * Paid test of the connector through OpenAI, only on a button.
	 *
	 * @param Connection $c Connection.
	 */
	private static function render_mcp_openai( Connection $c ): void {
		$result = Checks::get( $c->id, OpenAI::MCP_KIND );
		?>
		<h4><?php esc_html_e( 'Connector through OpenAI (costs a few tokens)', 'cross-source-fact-check' ); ?></h4>
		<?php if ( null !== $result ) : ?>
			<ul class="fc-rights">
				<?php foreach ( OpenAI::probe_lines( $result ) as $line ) : ?>
					<li class="fc-rights-<?php echo esc_attr( $line[0] ); ?>"><?php echo esc_html( ( 'ok' === $line[0] ? '✓ ' : ( 'bad' === $line[0] ? '✗ ' : ( 'warn' === $line[0] ? '⚠ ' : '' ) ) ) . $line[1] ); ?></li>
				<?php endforeach; ?>
			</ul>
			<p class="description">
				<?php
				/* translators: %s: date and time */
				echo esc_html( sprintf( __( 'Tested %s.', 'cross-source-fact-check' ), self::time( (int) ( $result['checked'] ?? 0 ) ) ) );
				?>
			</p>
		<?php else : ?>
			<p class="description"><?php esc_html_e( 'Not tested yet. This test makes one small call to OpenAI that imports the allowed tools; it uses tokens, counts as one check with tools today and respects the limits of this connection. It only runs when you press the button.', 'cross-source-fact-check' ); ?></p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fc-inline">
			<input type="hidden" name="action" value="factchecker_connection_check_mcp_openai">
			<input type="hidden" name="id" value="<?php echo esc_attr( $c->id ); ?>">
			<?php wp_nonce_field( 'factchecker_connection_check_mcp_openai' ); ?>
			<?php submit_button( __( 'Test with OpenAI', 'cross-source-fact-check' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * Currency and rate.
	 */
	private static function render_currency(): void {
		$code = Currency::code();
		?>
		<h2 id="fc-currency" class="screen-reader-text"><?php esc_html_e( 'Currency', 'cross-source-fact-check' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="factchecker_connection_currency">
			<?php wp_nonce_field( 'factchecker_connection_currency' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="fc-currency-code"><?php esc_html_e( 'Currency of limits', 'cross-source-fact-check' ); ?></label></th>
					<td>
						<select id="fc-currency-code" name="currency">
							<?php foreach ( Currency::supported() as $cur ) : ?>
								<option value="<?php echo esc_attr( $cur ); ?>" <?php selected( $code, $cur ); ?>><?php echo esc_html( $cur ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Preset from the language of the site. Providers bill in US dollars.', 'cross-source-fact-check' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="fc-currency-rate"><?php esc_html_e( 'Rate (units per 1 USD)', 'cross-source-fact-check' ); ?></label></th>
					<td>
						<input type="text" inputmode="decimal" class="small-text" id="fc-currency-rate" name="rate" value="<?php echo esc_attr( (string) Currency::rate( $code ) ); ?>">
						<p class="description">
							<?php
							/* translators: 1: currency, 2: rate, 3: date */
							printf( esc_html__( 'Now: 1 USD = %2$s %1$s, as of %3$s. Built-in approximate values are not updated automatically; there is no live lookup. Enter the current rate yourself. Amounts in the overview are approximations (≈).', 'cross-source-fact-check' ), esc_html( $code ), esc_html( self::num( Currency::rate( $code ), 4 ) ), esc_html( Currency::rate_date( $code ) ) );
							?>
						</p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save currency', 'cross-source-fact-check' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * What each kind of connection sends where (mirrors "External services" in readme.txt).
	 */
	private static function render_services(): void {
		?>
		<h2 id="fc-services"><?php esc_html_e( 'External services', 'cross-source-fact-check' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Nothing is sent before you enter a key and switch a connection on.', 'cross-source-fact-check' ); ?></p>
		<?php foreach ( Repository::drivers() as $class ) : ?>
			<?php $info = $class::external_service(); ?>
			<details class="fc-service">
				<summary><?php echo esc_html( $info['name'] ); ?></summary>
				<p><?php echo esc_html( $info['purpose'] ); ?> <?php echo esc_html( $info['data'] ); ?>
					<?php if ( '' !== $info['terms_url'] ) : ?>
						<a href="<?php echo esc_url( $info['terms_url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Terms', 'cross-source-fact-check' ); ?></a>
					<?php endif; ?>
					<?php if ( '' !== $info['privacy_url'] ) : ?>
						<a href="<?php echo esc_url( $info['privacy_url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Privacy', 'cross-source-fact-check' ); ?></a>
					<?php endif; ?>
				</p>
			</details>
		<?php endforeach; ?>
		<?php
	}
}
