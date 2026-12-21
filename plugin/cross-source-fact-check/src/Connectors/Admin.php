<?php
/**
 * Backend section "Connectors" of the Connections page: create connectors from the catalog, check them,
 * see today's use, set the total limit, and assign connectors to AI connections.
 *
 * @package Factchecker
 */

namespace Factchecker\Connectors;

use Factchecker\AI\Checks;
use Factchecker\AI\Connectors as Inspect;
use Factchecker\AI\ToolCapable;
use Factchecker\Connections\Connection;
use Factchecker\Connections\Currency;
use Factchecker\Connections\Repository as Connections;
use Factchecker\Connections\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * Tokens are never printed: an empty field keeps the saved one.
 */
final class Admin {

	public const SLUG    = 'factchecker-connections';
	public const KIND    = 'connector';
	private const NOTICE = 'factchecker_connections_notice';

	/**
	 * Registers the form actions.
	 */
	public static function register(): void {
		foreach ( array( 'add', 'save', 'delete', 'check', 'total', 'adopt' ) as $action ) {
			add_action( 'admin_post_factchecker_connector_' . $action, array( self::class, 'action_' . $action ) );
		}
		\Factchecker\OAuth\Admin::register();
	}

	// ---------------------------------------------------------------- pure parts.

	/**
	 * Applies a submitted form to a connector. An empty token field keeps the saved token.
	 * The address of a catalog service is not changed, so the token only goes where the catalog says.
	 *
	 * @param Connector           $k    Connector.
	 * @param array<string,mixed> $post Unslashed form data.
	 */
	public static function apply_post( Connector $k, array $post ): Connector {
		$f       = (array) ( $post['f'] ?? array() );
		$changes = array(
			'label'      => sanitize_text_field( (string) ( $post['label'] ?? $k->label ) ),
			'enabled'    => ! empty( $post['enabled'] ),
			'name'       => (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $f['name'] ?? $k->name ) ),
			'tools'      => sanitize_text_field( (string) ( $f['tools'] ?? '' ) ),
			'per_day'    => max( 0, (int) ( $f['per_day'] ?? 0 ) ),
			'max_calls'  => max( 0, (int) ( $f['max_calls'] ?? 0 ) ),
			'cost_limit' => self::number( (string) ( $f['cost_limit'] ?? '' ) ),
			'run_cap'    => self::number( (string) ( $f['run_cap'] ?? '' ) ),
		);
		if ( null === Catalog::get( $k->service ) || '' === (string) ( Catalog::get( $k->service )['url'] ?? '' ) ) {
			$changes['url'] = esc_url_raw( trim( (string) ( $f['url'] ?? $k->url ) ) );
		}
		if ( ! empty( $post['clear_token'] ) ) {
			$changes['token'] = '';
		} elseif ( '' !== trim( (string) ( $f['token'] ?? '' ) ) ) {
			$changes['token'] = sanitize_text_field( trim( (string) $f['token'] ) );
		}
		return $k->with( $changes );
	}

	/**
	 * A decimal number as text (empty when none).
	 *
	 * @param string $text Input.
	 */
	private static function number( string $text ): string {
		$text = str_replace( ',', '.', trim( $text ) );
		return is_numeric( $text ) && (float) $text > 0 ? (string) (float) $text : '';
	}

	/**
	 * New connector with the defaults of a catalog service ("custom" = empty).
	 *
	 * @param string $service Catalog key or "custom".
	 * @param string $label   Name, empty = name of the service.
	 */
	public static function new_connector( string $service, string $label = '' ): Connector {
		$def  = Catalog::get( $service );
		$name = $def ? (string) $def['name'] : __( 'Own connector', 'cross-source-fact-check' );
		return new Connector(
			'',
			$def ? $service : 'custom',
			'' !== trim( $label ) ? trim( $label ) : $name,
			false,
			$def ? (string) $def['url'] : '',
			$def ? sanitize_key( $service ) : 'tools',
			'',
			$def ? implode( ',', (array) $def['tools'] ) : '',
			0,
			5,
			'',
			$def ? (string) (float) ( $def['run_cap'] ?? 0.5 ) : '0.5'
		);
	}

	/**
	 * Warnings for the list (codes of AI\Connectors::lines()), without a network call.
	 *
	 * @param Connector $k Connector.
	 * @return string[] Lines of text.
	 */
	public static function warning_lines( Connector $k ): array {
		$k     = \Factchecker\OAuth\Link::placeholder( $k );
		$entry = Inspect::inspect_connector_offline( $k );
		$lines = array();
		foreach ( Inspect::lines(
			array(
				'mode'    => 'settings',
				'servers' => array( $entry ),
			)
		) as $line ) {
			if ( 'warn' === $line[0] ) {
				$lines[] = $line[1];
			}
		}
		$def = Catalog::get( $k->service );
		if ( $def && 'oauth' === ( $def['auth'] ?? '' ) && ! ( \Factchecker\OAuth\Link::linked( $k->id ) && \Factchecker\OAuth\Store::get( $k->id )['token'] ) ) {
			$lines[] = __( 'This service needs a sign-in (OAuth). Sign in below; until then the connector stays off here (OpenHands can use it if it is set up there).', 'cross-source-fact-check' );
		}
		if ( $def && ! empty( $def['require_run_cap'] ) && (float) str_replace( ',', '.', $k->run_cap ) <= 0 ) {
			$lines[] = __( 'This service costs money per run: a highest price per run is required.', 'cross-source-fact-check' );
		}
		if ( null === $k->config() && $k->enabled ) {
			$lines[] = __( 'Not complete: it needs an https address, a token, allowed tools and all limits (checks per day, calls per check, cost per day). Until then it does not run.', 'cross-source-fact-check' );
		}
		return $lines;
	}

	/**
	 * Ids chosen in the form of an AI connection (at most three).
	 *
	 * @param array<string,mixed> $post Unslashed form data.
	 * @return string[]
	 */
	public static function posted_assignment( array $post ): array {
		$ids = array();
		foreach ( (array) ( $post['connectors'] ?? array() ) as $id ) {
			$id = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $id );
			if ( '' !== $id && null !== Repository::get( $id ) ) {
				$ids[] = $id;
			}
		}
		return array_slice( array_values( array_unique( $ids ) ), 0, Repository::MAX_PER_CONNECTION );
	}

	/**
	 * A connector from what an OpenHands agent reported about itself (no token, no address of its own: OpenHands
	 * keeps those). Limits stay empty, so the connector never runs through an API provider until the operator completes it.
	 *
	 * @param array<string,mixed> $server Entry of AI\Connectors::from_agent_report().
	 */
	public static function from_report( array $server ): Connector {
		$key = '';
		foreach ( Catalog::services() as $catalog_key => $def ) {
			if ( 0 === strcasecmp( (string) $def['name'], (string) ( $server['service'] ?? '' ) ) ) {
				$key = (string) $catalog_key;
			}
		}
		$def  = Catalog::get( $key );
		$name = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $server['name'] ?? '' ) );
		return new Connector(
			'',
			'' !== $key ? $key : 'custom',
			sprintf( /* translators: %s: name of the server */ __( '%s (from OpenHands)', 'cross-source-fact-check' ), (string) ( $server['name'] ?? '' ) ),
			true,
			$def ? (string) $def['url'] : '',
			'' !== $name ? $name : 'tools',
			'',
			implode( ',', array_map( 'strval', (array) ( $server['names'] ?? array() ) ) ),
			0,
			5,
			'',
			$def ? (string) (float) ( $def['run_cap'] ?? 0.5 ) : '0.5'
		);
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
	 * Stores a notice and returns to the section.
	 *
	 * @param bool   $ok   Success.
	 * @param string $text Message.
	 * @param string $tab  Connector whose tab opens again.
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
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&section=connectors' . ( '' !== $tab ? '&tab=' . rawurlencode( $tab ) : '' ) ) );
		exit;
	}

	/**
	 * Posted connector.
	 */
	private static function posted(): ?Connector {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- called after guard().
		return Repository::get( isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '' );
	}

	/**
	 * Adds a connector from the catalog.
	 */
	public static function action_add(): void {
		self::guard( 'factchecker_connector_add' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() ran.
		$service = isset( $_POST['service'] ) ? sanitize_key( wp_unslash( $_POST['service'] ) ) : '';
		$label   = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';
		// phpcs:enable
		if ( 'custom' !== $service && null === Catalog::get( $service ) ) {
			self::back( false, __( 'Unknown service.', 'cross-source-fact-check' ) );
		}
		$k = Repository::save( self::new_connector( $service, $label ) );
		self::back( true, __( 'Connector added. It stays off until you enter the token and set all limits.', 'cross-source-fact-check' ), $k->id );
	}

	/**
	 * Saves a connector.
	 */
	public static function action_save(): void {
		self::guard( 'factchecker_connector_save' );
		$k = self::posted();
		if ( ! $k ) {
			self::back( false, __( 'Connector not found.', 'cross-source-fact-check' ) );
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guard() ran; apply_post() sanitizes every field.
		Repository::save( self::apply_post( $k, wp_unslash( $_POST ) ) );
		Checks::forget( 'connector:' . $k->id );
		self::back( true, __( 'Saved.', 'cross-source-fact-check' ), $k->id );
	}

	/**
	 * Removes a connector.
	 */
	public static function action_delete(): void {
		self::guard( 'factchecker_connector_delete' );
		$k = self::posted();
		if ( $k ) {
			Repository::delete( $k->id );
			Checks::forget( 'connector:' . $k->id );
		}
		self::back( true, __( 'Connector removed.', 'cross-source-fact-check' ) );
	}

	/**
	 * Lists the tools of a connector (free of charge, no model call).
	 */
	public static function action_check(): void {
		self::guard( 'factchecker_connector_check' );
		$k = self::posted();
		if ( ! $k ) {
			self::back( false, __( 'Connector not found.', 'cross-source-fact-check' ) );
			return;
		}
		Checks::put( 'connector:' . $k->id, self::KIND, Inspect::inspect_connector( \Factchecker\OAuth\Link::resolve( $k ) ) );
		self::back( true, __( 'Connector checked.', 'cross-source-fact-check' ), $k->id );
	}

	/**
	 * Takes a server the OpenHands agent reported over as a connector and assigns it to that connection.
	 */
	public static function action_adopt(): void {
		self::guard( 'factchecker_connector_adopt' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() ran.
		$conn  = Connections::get( isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '' );
		$index = isset( $_POST['server'] ) ? (int) $_POST['server'] : -1;
		// phpcs:enable
		$result = $conn ? Checks::get( $conn->id, Inspect::KIND ) : null;
		$server = $result['servers'][ $index ] ?? null;
		if ( ! $conn || 'agent' !== ( $result['mode'] ?? '' ) || ! is_array( $server ) ) {
			self::back( false, __( 'Nothing to take over. Check the connectors first.', 'cross-source-fact-check' ) );
			return;
		}
		$ids = Repository::assigned_ids( $conn );
		if ( count( $ids ) >= Repository::MAX_PER_CONNECTION ) {
			self::back( false, __( 'This connection has three connectors already.', 'cross-source-fact-check' ) );
			return;
		}
		$k = Repository::save( self::from_report( $server ) );
		Connections::save( Repository::assign( $conn, array_merge( $ids, array( $k->id ) ) ) );
		self::back( true, __( 'Taken over as a connector and assigned to this connection. Enter token and limits only if an API provider should use it too.', 'cross-source-fact-check' ) );
	}

	/**
	 * Saves the total limit over all connectors.
	 */
	public static function action_total(): void {
		self::guard( 'factchecker_connector_total' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() ran.
		$checks = isset( $_POST['total_checks'] ) ? (int) $_POST['total_checks'] : 0;
		$cost   = isset( $_POST['total_cost'] ) ? self::number( sanitize_text_field( wp_unslash( $_POST['total_cost'] ) ) ) : '';
		// phpcs:enable
		Budget::set_total_limit( $checks, $cost );
		self::back( true, __( 'Total limit saved.', 'cross-source-fact-check' ) );
	}

	// ---------------------------------------------------------------- output.

	/**
	 * Today's use of a connector as one line.
	 *
	 * @param Connector $k Connector.
	 */
	public static function usage_line( Connector $k ): string {
		$config = $k->config();
		if ( null === $config ) {
			return __( 'Off or not complete.', 'cross-source-fact-check' );
		}
		/* translators: 1: checks today, 2: checks allowed, 3: cost so far (approx.), 4: cost limit (approx.) */
		return sprintf( __( 'Today: %1$d of %2$d checks, %3$s of %4$s (approximate, converted from US dollars).', 'cross-source-fact-check' ), Budget::used_today( $k ), $config['per_day'], Currency::format_usd( Budget::cost_today( $k ) ), Currency::format_usd( $config['cost_limit_usd'] ) );
	}

	/**
	 * Renders the section.
	 */
	public static function render(): void {
		$all = Repository::all();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- selects a tab only.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$sel = self::selected_id( $all, $tab );
		?>
		<h2><?php esc_html_e( 'Connectors', 'cross-source-fact-check' ); ?></h2>
		<p class="description"><?php esc_html_e( 'A connector is a tool server (MCP) an AI provider may use while it checks an event, for example to search the web. Each connector has its own token, a list of allowed tools and limits, and is assigned to the AI connections that may use it (in the tab of the connection, at most three). Findings of connectors are only hints: evidence counts only from texts the plugin has stored. The token is sent to the AI provider the connector is assigned to. Without all limits a connector does not run.', 'cross-source-fact-check' ); ?></p>
		<?php if ( ! $all ) : ?>
			<p><?php esc_html_e( 'No connector yet.', 'cross-source-fact-check' ); ?></p>
		<?php else : ?>
			<div class="fc-tabs-group fc-tabs-server" data-selected="<?php echo esc_attr( $sel ); ?>">
				<ul class="fc-tablist" role="tablist" aria-label="<?php esc_attr_e( 'Connectors', 'cross-source-fact-check' ); ?>">
					<?php foreach ( $all as $k ) : ?>
						<li role="presentation">
							<a role="tab" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&section=connectors&tab=' . rawurlencode( $k->id ) ) ); ?>" id="fc-conn-tab-<?php echo esc_attr( $k->id ); ?>" aria-controls="fc-conn-<?php echo esc_attr( $k->id ); ?>" data-id="<?php echo esc_attr( $k->id ); ?>" aria-selected="<?php echo esc_attr( $k->id === $sel ? 'true' : 'false' ); ?>"<?php echo $k->id === $sel ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $k->label ); ?></a>
						</li>
					<?php endforeach; ?>
				</ul>
				<?php foreach ( $all as $k ) : ?>
					<?php self::render_connector( $k, $k->id === $sel ); ?>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
		<?php self::render_add(); ?>
		<?php self::render_total(); ?>
		<?php
	}

	/**
	 * Connector whose tab is open: the one asked for, else the first.
	 *
	 * @param Connector[] $all Connectors.
	 * @param string      $tab Connector id from the address.
	 */
	public static function selected_id( array $all, string $tab ): string {
		foreach ( $all as $k ) {
			if ( $k->id === $tab ) {
				return $k->id;
			}
		}
		return $all ? $all[0]->id : '';
	}

	/**
	 * One connector with its form, check result and buttons.
	 *
	 * @param Connector $k        Connector.
	 * @param bool      $selected Whether its tab is open (the others are hidden, also without JavaScript).
	 */
	private static function render_connector( Connector $k, bool $selected = true ): void {
		$def   = Catalog::get( $k->service );
		$fixed = $def && '' !== (string) ( $def['url'] ?? '' );
		$check = Checks::get( 'connector:' . $k->id, self::KIND );
		$users = array();
		foreach ( Connections::all() as $conn ) {
			if ( in_array( $k->id, Repository::assigned_ids( $conn ), true ) ) {
				$users[] = $conn->label;
			}
		}
		$id = 'fc-conn-' . $k->id;
		?>
		<section class="fc-panel" role="tabpanel" id="<?php echo esc_attr( $id ); ?>" aria-labelledby="fc-conn-tab-<?php echo esc_attr( $k->id ); ?>"<?php echo $selected ? '' : ' hidden'; ?>>
			<h3><?php echo esc_html( $k->label ); ?> <small>(<?php echo esc_html( $def ? (string) $def['name'] : __( 'own connector', 'cross-source-fact-check' ) ); ?>)</small></h3>
			<p>
				<?php echo esc_html( self::usage_line( $k ) ); ?><br>
				<?php echo $users ? esc_html( sprintf( /* translators: %s: names of AI connections */ __( 'Assigned to: %s', 'cross-source-fact-check' ), implode( ', ', $users ) ) ) : esc_html__( 'Not assigned to any AI connection.', 'cross-source-fact-check' ); ?>
			</p>
			<?php foreach ( self::warning_lines( $k ) as $line ) : ?>
				<div class="notice notice-warning inline"><p>⚠ <?php echo esc_html( $line ); ?></p></div>
			<?php endforeach; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="factchecker_connector_save">
				<input type="hidden" name="id" value="<?php echo esc_attr( $k->id ); ?>">
				<?php wp_nonce_field( 'factchecker_connector_save' ); ?>
				<table class="form-table" role="presentation">
					<tr><th scope="row"><label for="<?php echo esc_attr( $id ); ?>-label"><?php esc_html_e( 'Name', 'cross-source-fact-check' ); ?></label></th>
						<td><input type="text" class="regular-text" id="<?php echo esc_attr( $id ); ?>-label" name="label" value="<?php echo esc_attr( $k->label ); ?>"></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Switched on', 'cross-source-fact-check' ); ?></th>
						<td><label><input type="checkbox" name="enabled" value="1" <?php checked( $k->enabled ); ?>> <?php esc_html_e( 'Allow this connector (switching off keeps the token)', 'cross-source-fact-check' ); ?></label></td></tr>
					<tr><th scope="row"><label for="<?php echo esc_attr( $id ); ?>-url"><?php esc_html_e( 'Server address (https)', 'cross-source-fact-check' ); ?></label></th>
						<td><?php if ( $fixed ) : ?>
							<code><?php echo esc_html( $k->url ); ?></code>
						<?php else : ?>
							<input type="url" class="regular-text" id="<?php echo esc_attr( $id ); ?>-url" name="f[url]" value="<?php echo esc_attr( $k->url ); ?>">
						<?php endif; ?></td></tr>
					<tr><th scope="row"><label for="<?php echo esc_attr( $id ); ?>-name"><?php esc_html_e( 'Name of the server', 'cross-source-fact-check' ); ?></label></th>
						<td><input type="text" class="regular-text" id="<?php echo esc_attr( $id ); ?>-name" name="f[name]" value="<?php echo esc_attr( $k->name ); ?>"></td></tr>
					<tr><th scope="row"><label for="<?php echo esc_attr( $id ); ?>-token"><?php esc_html_e( 'Token (bearer)', 'cross-source-fact-check' ); ?></label></th>
						<td><input type="password" class="regular-text" id="<?php echo esc_attr( $id ); ?>-token" name="f[token]" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( '' === $k->token ? '' : __( 'saved – leave empty to keep it', 'cross-source-fact-check' ) ); ?>">
						<?php if ( '' !== $k->token ) : ?>
							<label><input type="checkbox" name="clear_token" value="1"> <?php esc_html_e( 'Delete the saved token', 'cross-source-fact-check' ); ?></label>
						<?php endif; ?></td></tr>
					<tr><th scope="row"><label for="<?php echo esc_attr( $id ); ?>-tools"><?php esc_html_e( 'Allowed tools, comma separated (only these can run)', 'cross-source-fact-check' ); ?></label></th>
						<td><input type="text" class="large-text" id="<?php echo esc_attr( $id ); ?>-tools" name="f[tools]" value="<?php echo esc_attr( $k->tools ); ?>"></td></tr>
					<tr><th scope="row"><label for="<?php echo esc_attr( $id ); ?>-day"><?php esc_html_e( 'Checks with this connector per day (0 = off)', 'cross-source-fact-check' ); ?></label></th>
						<td><input type="number" min="0" step="1" class="small-text" id="<?php echo esc_attr( $id ); ?>-day" name="f[per_day]" value="<?php echo esc_attr( (string) $k->per_day ); ?>"></td></tr>
					<tr><th scope="row"><label for="<?php echo esc_attr( $id ); ?>-calls"><?php esc_html_e( 'Most tool calls in one check (0 = off)', 'cross-source-fact-check' ); ?></label></th>
						<td><input type="number" min="0" step="1" class="small-text" id="<?php echo esc_attr( $id ); ?>-calls" name="f[max_calls]" value="<?php echo esc_attr( (string) $k->max_calls ); ?>"></td></tr>
					<tr><th scope="row"><label for="<?php echo esc_attr( $id ); ?>-cost"><?php echo esc_html( sprintf( /* translators: %s: currency code */ __( 'Cost limit per day in %s (empty = connector stays off)', 'cross-source-fact-check' ), Currency::code() ) ); ?></label></th>
						<td><input type="text" inputmode="decimal" class="small-text" id="<?php echo esc_attr( $id ); ?>-cost" name="f[cost_limit]" value="<?php echo esc_attr( $k->cost_limit ); ?>"></td></tr>
					<tr><th scope="row"><label for="<?php echo esc_attr( $id ); ?>-cap"><?php esc_html_e( 'Highest price of one service run in US dollars (told to the model; Apify: maxTotalChargeUsd)', 'cross-source-fact-check' ); ?></label></th>
						<td><input type="text" inputmode="decimal" class="small-text" id="<?php echo esc_attr( $id ); ?>-cap" name="f[run_cap]" value="<?php echo esc_attr( $k->run_cap ); ?>"></td></tr>
				</table>
				<?php submit_button( __( 'Save', 'cross-source-fact-check' ), 'primary', 'submit', false ); ?>
			</form>
			<?php \Factchecker\OAuth\Admin::render_box( $k ); ?>
			<?php if ( null !== $check ) : ?>
				<ul class="fc-rights">
					<?php
					foreach ( Inspect::lines(
						array(
							'mode'    => 'settings',
							'servers' => array( $check ),
						)
					) as $line ) :
						?>
						<li class="fc-rights-<?php echo esc_attr( $line[0] ); ?>"><?php echo esc_html( ( 'ok' === $line[0] ? '✓ ' : ( 'bad' === $line[0] ? '✗ ' : ( 'warn' === $line[0] ? '⚠ ' : '' ) ) ) . $line[1] ); ?></li>
					<?php endforeach; ?>
				</ul>
				<p class="description">
					<?php
					/* translators: %s: date and time */
					echo esc_html( sprintf( __( 'Checked %s.', 'cross-source-fact-check' ), wp_date( 'Y-m-d H:i', (int) ( $check['checked'] ?? time() ) ) ) );
					?>
				</p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fc-inline">
				<input type="hidden" name="action" value="factchecker_connector_check">
				<input type="hidden" name="id" value="<?php echo esc_attr( $k->id ); ?>">
				<?php wp_nonce_field( 'factchecker_connector_check' ); ?>
				<?php submit_button( __( 'Check connector (lists tools, free of charge)', 'cross-source-fact-check' ), 'secondary', 'submit', false ); ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fc-inline">
				<input type="hidden" name="action" value="factchecker_connector_delete">
				<input type="hidden" name="id" value="<?php echo esc_attr( $k->id ); ?>">
				<?php wp_nonce_field( 'factchecker_connector_delete' ); ?>
				<?php submit_button( __( 'Remove this connector', 'cross-source-fact-check' ), 'delete', 'submit', false ); ?>
			</form>
		</section>
		<?php
	}

	/**
	 * Form "Add a connector".
	 */
	private static function render_add(): void {
		?>
		<h3><?php esc_html_e( 'Add a connector', 'cross-source-fact-check' ); ?></h3>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="factchecker_connector_add">
			<?php wp_nonce_field( 'factchecker_connector_add' ); ?>
			<label for="fc-conn-service" class="screen-reader-text"><?php esc_html_e( 'Service', 'cross-source-fact-check' ); ?></label>
			<select id="fc-conn-service" name="service">
				<?php foreach ( Catalog::services() as $key => $def ) : ?>
					<option value="<?php echo esc_attr( (string) $key ); ?>"><?php echo esc_html( (string) $def['name'] ); ?></option>
				<?php endforeach; ?>
				<option value="custom"><?php esc_html_e( 'Own connector (any https address)', 'cross-source-fact-check' ); ?></option>
			</select>
			<label for="fc-conn-label" class="screen-reader-text"><?php esc_html_e( 'Name', 'cross-source-fact-check' ); ?></label>
			<input type="text" id="fc-conn-label" name="label" class="regular-text" placeholder="<?php esc_attr_e( 'Name (optional)', 'cross-source-fact-check' ); ?>">
			<?php submit_button( __( 'Add', 'cross-source-fact-check' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * Total limit over all connectors, with today's use.
	 */
	private static function render_total(): void {
		$total = Budget::total_limit();
		?>
		<h3><?php esc_html_e( 'Total limit of all connectors', 'cross-source-fact-check' ); ?></h3>
		<p class="description">
			<?php
			/* translators: 1: checks today, 2: cost today (approx.) */
			echo esc_html( sprintf( __( 'Today: %1$d checks, %2$s (approximate, converted from US dollars). The total limit applies on top of the limits of each connector. 0 or empty = no extra cap.', 'cross-source-fact-check' ), Budget::total_used_today(), Currency::format_usd( Budget::total_cost_today() ) ) );
			?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="factchecker_connector_total">
			<?php wp_nonce_field( 'factchecker_connector_total' ); ?>
			<label><?php esc_html_e( 'Checks per day', 'cross-source-fact-check' ); ?> <input type="number" min="0" step="1" class="small-text" name="total_checks" value="<?php echo esc_attr( (string) $total['checks'] ); ?>"></label>
			<label><?php echo esc_html( sprintf( /* translators: %s: currency code */ __( 'Cost per day in %s', 'cross-source-fact-check' ), Currency::code() ) ); ?> <input type="text" inputmode="decimal" class="small-text" name="total_cost" value="<?php echo esc_attr( $total['cost'] ); ?>"></label>
			<?php submit_button( __( 'Save', 'cross-source-fact-check' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * Table row "Connectors of this connection" for the tab of an AI connection.
	 *
	 * @param Connection        $c            AI connection.
	 * @param class-string|null $driver_class Driver class of the connection.
	 */
	public static function render_assignment_row( Connection $c, ?string $driver_class ): void {
		$all      = Repository::all();
		$assigned = Repository::assigned_ids( $c );
		$capable  = null !== $driver_class && is_subclass_of( $driver_class, ToolCapable::class );
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Connectors of this connection', 'cross-source-fact-check' ); ?></th>
			<td>
				<?php if ( ! $all ) : ?>
					<p class="description"><?php esc_html_e( 'No connector yet. Add one in the section "Connectors".', 'cross-source-fact-check' ); ?></p>
				<?php endif; ?>
				<?php foreach ( $all as $k ) : ?>
					<label style="display:block"><input type="checkbox" name="connectors[]" value="<?php echo esc_attr( $k->id ); ?>" <?php checked( in_array( $k->id, $assigned, true ) ); ?>> <?php echo esc_html( $k->label ); ?><?php echo $k->enabled ? '' : ' (' . esc_html__( 'off', 'cross-source-fact-check' ) . ')'; ?></label>
				<?php endforeach; ?>
				<p class="description"><?php esc_html_e( 'At most three. Default: none. The token of each connector is sent to this provider.', 'cross-source-fact-check' ); ?></p>
				<?php if ( \Factchecker\AI\OpenHands::class === $driver_class ) : ?>
					<p class="description"><?php esc_html_e( 'For OpenHands the choice is a permission: the agent is told to use only these connectors. The servers and tokens stay in OpenHands.', 'cross-source-fact-check' ); ?></p>
				<?php elseif ( ! $capable ) : ?>
					<p class="description"><?php esc_html_e( 'Not effective yet for this provider: the choice is saved but no connector runs.', 'cross-source-fact-check' ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * OpenHands: what the agent may use (permission, not a setting OpenHands can be given), and the take-over of reported servers.
	 *
	 * @param Connection               $c      OpenHands connection.
	 * @param array<string,mixed>|null $result Stored result of "Check connectors".
	 */
	public static function render_openhands( Connection $c, ?array $result ): void {
		$agent   = new \Factchecker\AI\OpenHands( $c );
		$allowed = $agent->allowed_connectors();
		?>
		<h4><?php esc_html_e( 'Permission for the agent', 'cross-source-fact-check' ); ?></h4>
		<p class="description">
			<?php
			if ( '1' !== $c->get( 'tools' ) ) {
				esc_html_e( 'Tools are off for this connection: the agent is told to use none. The assigned connectors are only shown.', 'cross-source-fact-check' );
			} elseif ( null === $allowed ) {
				esc_html_e( 'No connector is assigned: the agent may use every connector set up in OpenHands.', 'cross-source-fact-check' );
			} elseif ( ! $allowed ) {
				esc_html_e( 'The assigned connectors allow no tool or are switched off: the agent is told to use none.', 'cross-source-fact-check' );
			} else {
				$names = array();
				foreach ( $allowed as $entry ) {
					$names[] = $entry['name'] . ' (' . implode( ', ', $entry['tools'] ) . ')';
				}
				/* translators: %s: connectors and their tools */
				echo esc_html( sprintf( __( 'The agent is told to use only: %s. OpenHands keeps the servers and tokens itself; the plugin cannot enforce this there and the limits of the connectors do not apply to it.', 'cross-source-fact-check' ), implode( '; ', $names ) ) );
			}
			?>
		</p>
		<?php if ( $agent->permission_changed() ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'The permission changed after the last "Initialize". The agent only learns it with the next initialization.', 'cross-source-fact-check' ); ?></p></div>
		<?php endif; ?>
		<?php
		if ( 'agent' !== ( $result['mode'] ?? '' ) ) {
			return;
		}
		$have = array_map( static fn( Connector $k ): string => $k->name, Repository::assigned( $c ) );
		foreach ( (array) $result['servers'] as $index => $server ) {
			$name = (string) ( $server['name'] ?? '' );
			if ( '' === $name || in_array( preg_replace( '/[^A-Za-z0-9_-]/', '', $name ), $have, true ) ) {
				continue;
			}
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fc-inline">
				<input type="hidden" name="action" value="factchecker_connector_adopt">
				<input type="hidden" name="id" value="<?php echo esc_attr( $c->id ); ?>">
				<input type="hidden" name="server" value="<?php echo esc_attr( (string) $index ); ?>">
				<?php wp_nonce_field( 'factchecker_connector_adopt' ); ?>
				<?php submit_button( sprintf( /* translators: %s: name of the server */ __( 'Take over "%s" as a connector (no token)', 'cross-source-fact-check' ), $name ), 'secondary', 'submit', false ); ?>
			</form>
			<?php
		}
	}
}
