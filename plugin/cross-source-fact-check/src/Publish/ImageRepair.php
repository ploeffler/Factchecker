<?php
/**
 * Repair task "Fill in missing featured images". Preview first, then apply:
 * the free default image (or source image) comes first for every post, AI
 * images only within the daily limit of the image connection and never above
 * it. Work is done in small packages with a time limit per click and goes on
 * with the next click. Posts an editor changed and images set by hand are
 * left alone.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Usage;
use Factchecker\Publish\Image\Fal;
use Factchecker\Publish\Image\OpenAIImage;

defined( 'ABSPATH' ) || exit;

/**
 * Plan, preview and apply of the image repair.
 */
final class ImageRepair {

	public const TASK          = 'images';
	public const META          = '_fc_image_repair';
	public const TIME_BUDGET_S = 60;
	public const SHOWN         = 50;
	private const RETRY_AFTER  = 12 * HOUR_IN_SECONDS;
	private const POOL         = 3000;

	/**
	 * Hooks the task into the repair list.
	 */
	public static function register(): void {
		add_filter( 'factchecker_repair_tasks', array( self::class, 'add_task' ) );
		add_filter(
			'factchecker_repair_run_' . self::TASK,
			static fn( $count, $apply ) => self::run( (bool) $apply, self::options() ),
			10,
			2
		);
		add_filter( 'factchecker_repair_after_' . self::TASK, array( self::class, 'detail_html' ) );
		add_filter( 'factchecker_repair_form_' . self::TASK, array( self::class, 'form_html' ), 10, 2 );
	}

	/**
	 * Repair task entry.
	 *
	 * @param array<string,array{label:string,text:string}> $tasks Tasks.
	 * @return array<string,array{label:string,text:string}>
	 */
	public static function add_task( array $tasks ): array {
		$tasks[ self::TASK ] = array(
			'label' => __( 'Fill in missing featured images', 'cross-source-fact-check' ),
			'text'  => __( 'Finds published posts without a featured image. Apply sets the free default or source image first; AI images only within the daily limit of the image connection, in small packages (click again to go on). Images you set yourself and posts you edited are skipped.', 'cross-source-fact-check' ),
		);
		return $tasks;
	}

	/**
	 * Whether a post takes part in the repair.
	 *
	 * @param array{has_thumb:bool,is_default:bool,mark:string,locked:bool} $row     Post: has a featured image, it is a default image, repair marker ('' | 'pending' | time), edited by hand.
	 * @param bool                                                          $replace Also replace default images by AI images.
	 * @param int                                                           $now     Time.
	 */
	public static function eligible( array $row, bool $replace, int $now ): bool {
		if ( $row['locked'] ) {
			return false;
		}
		if ( ! $row['has_thumb'] ) {
			return true;
		}
		if ( ! $row['is_default'] ) {
			return false; // Set by hand or already a real image.
		}
		if ( 'pending' === $row['mark'] ) {
			return true; // Got the default image from an earlier click of this repair and waits for a better one.
		}
		return $replace && ( '' === $row['mark'] || $now - (int) $row['mark'] >= self::RETRY_AFTER );
	}

	/**
	 * How many AI images the daily limit still allows.
	 *
	 * @param int|null   $limit_calls Calls per day (null/0 = none).
	 * @param int        $calls       Calls today.
	 * @param float|null $limit_usd   Amount per day in USD (null = none).
	 * @param float      $usd         Spent today.
	 * @param float|null $price       Price of one image (null = unknown).
	 * @return int|null Images left; null = no limit.
	 */
	public static function room( ?int $limit_calls, int $calls, ?float $limit_usd, float $usd, ?float $price ): ?int {
		$room = null;
		if ( null !== $limit_calls && $limit_calls > 0 ) {
			$room = max( 0, $limit_calls - $calls );
		}
		if ( null !== $limit_usd ) {
			if ( null === $price || $price <= 0.0 ) {
				$left = null === $room ? 0 : $room; // Price unknown: only the call limit counts.
			} else {
				$left = max( 0, (int) floor( ( $limit_usd - $usd + 1e-9 ) / $price ) );
			}
			$room = null === $room ? $left : min( $room, $left );
		}
		return $room;
	}

	/**
	 * Summary of a plan: posts per way, AI images within the room and the cost.
	 *
	 * @param array<int,array{plan:string,topic_blocked:bool}> $routes Way per post.
	 * @param int|null                                         $room   AI images still allowed today; null = no limit.
	 * @param float|null                                       $price  Price of one AI image.
	 * @return array{source:int,default:int,ai:int,ai_over:int,none:int,topic:int,usd:float|null}
	 */
	public static function summarize( array $routes, ?int $room, ?float $price ): array {
		$sum = array(
			'source'  => 0,
			'default' => 0,
			'ai'      => 0,
			'ai_over' => 0,
			'none'    => 0,
			'topic'   => 0,
			'usd'     => null,
		);
		foreach ( $routes as $route ) {
			$plan = $route['plan'];
			if ( 'ai' === $plan ) {
				if ( null === $room || $sum['ai'] < $room ) {
					++$sum['ai'];
				} else {
					++$sum['ai_over']; // Above today's limit: waits for tomorrow.
				}
				continue;
			}
			if ( 'none' === $plan && $route['topic_blocked'] ) {
				++$sum['topic'];
				continue;
			}
			++$sum[ isset( $sum[ $plan ] ) ? $plan : 'none' ];
		}
		$sum['usd'] = null !== $price ? $sum['ai'] * $price : null;
		return $sum;
	}

	/**
	 * Short name of the way of a post for the preview.
	 *
	 * @param array{plan:string,topic_blocked:bool} $route Way.
	 */
	public static function label( array $route ): string {
		if ( $route['topic_blocked'] && 'ai' !== $route['plan'] ) {
			return __( 'default image (no AI image because of the topic filter)', 'cross-source-fact-check' );
		}
		return array(
			'source'  => __( 'source image', 'cross-source-fact-check' ),
			'ai'      => __( 'AI image', 'cross-source-fact-check' ),
			'default' => __( 'default image', 'cross-source-fact-check' ),
		)[ $route['plan'] ] ?? __( 'no image possible', 'cross-source-fact-check' );
	}

	/**
	 * Options of the click (days of the period, replace default images).
	 *
	 * @return array{days:int,replace:bool}
	 */
	public static function options(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce was checked by Repair::action().
		return array(
			'days'    => isset( $_GET['days'] ) ? max( 0, min( 3650, (int) $_GET['days'] ) ) : 30,
			'replace' => isset( $_GET['replace'] ) && '1' === $_GET['replace'],
		);
		// phpcs:enable
	}

	/**
	 * First usable image connection: price per image and room today.
	 *
	 * @return array{price:float|null,room:int|null,connection:Connection}|null
	 */
	private static function connection(): ?array {
		$usable = Images::usable();
		if ( ! $usable ) {
			return null;
		}
		$c     = $usable[0];
		$class = \Factchecker\Connections\Repository::drivers()[ $c->driver ] ?? null;
		$price = Fal::class === $class ? Fal::estimate( $c ) : ( OpenAIImage::class === $class ? OpenAIImage::PRICE : null );
		$today = Usage::today( $c );
		return array(
			'price'      => $price,
			'room'       => self::room( $c->limit_calls, $today['calls'], $c->limit_usd(), $today['usd'], $price ),
			'connection' => $c,
		);
	}

	/**
	 * Posts that take part, newest first.
	 *
	 * @param int  $days    Period in days (0 = all).
	 * @param bool $replace Also default images.
	 * @return array<int,int> Post id => event id.
	 */
	private static function posts( int $days, bool $replace ): array {
		$args = array(
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'posts_per_page' => self::POOL,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'meta_key'       => '_fc_event_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- run on request.
		);
		if ( $days > 0 ) {
			$args['date_query'] = array(
				array(
					'after'  => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ),
					'column' => 'post_date_gmt',
				),
			);
		}
		$out = array();
		foreach ( get_posts( $args ) as $id ) {
			$id    = (int) $id;
			$thumb = (int) get_post_thumbnail_id( $id );
			$row   = array(
				'has_thumb'  => $thumb > 0,
				'is_default' => $thumb > 0 && Images::is_default( $thumb ),
				'mark'       => (string) get_post_meta( $id, self::META, true ),
				'locked'     => self::locked( $id ),
			);
			if ( self::eligible( $row, $replace, time() ) ) {
				$out[ $id ] = (int) get_post_meta( $id, '_fc_event_id', true );
			}
		}
		return $out;
	}

	/**
	 * Whether an editor changed the post since the plugin saved it.
	 *
	 * @param int $id Post.
	 */
	private static function locked( int $id ): bool {
		$post = get_post( $id );
		return ! $post || Repair::locked( $post );
	}

	/**
	 * Runs the task.
	 *
	 * @param bool                         $apply   False only counts.
	 * @param array{days:int,replace:bool} $options Options of the click.
	 * @return int Posts that get (or would get) an image.
	 */
	public static function run( bool $apply, array $options ): int {
		if ( 'off' === Images::mode() ) {
			self::remember( array( 'off' => true ) );
			return 0;
		}
		$posts = self::posts( $options['days'], $options['replace'] );
		return $apply ? self::apply( $posts, $options ) : self::preview( $posts, $options );
	}

	/**
	 * Preview: the way of each post, summary, cost and the room of today.
	 *
	 * @param array<int,int>               $posts   Post id => event id.
	 * @param array{days:int,replace:bool} $options Options.
	 */
	private static function preview( array $posts, array $options ): int {
		$conn   = self::connection();
		$routes = array();
		$rows   = array();
		foreach ( $posts as $id => $event ) {
			$route = Images::route( $id, $event ) ?? array(
				'plan'          => 'none',
				'topic_blocked' => false,
			);
			if ( 'none' === $route['plan'] && Images::default_id() > 0 ) {
				$route['plan'] = 'default';
			}
			$routes[ $id ] = $route;
			if ( count( $rows ) < self::SHOWN ) {
				$rows[] = array(
					'id'    => $id,
					'title' => (string) get_the_title( $id ),
					'label' => self::label( $route ),
				);
			}
		}
		$sum = self::summarize( $routes, $conn ? $conn['room'] : 0, $conn ? $conn['price'] : null );
		self::remember(
			array(
				'apply'   => false,
				'rows'    => $rows,
				'total'   => count( $posts ),
				'sum'     => $sum,
				'room'    => $conn ? $conn['room'] : 0,
				'ai_able' => null !== $conn,
				'options' => $options,
			)
		);
		return count( $posts );
	}

	/**
	 * Apply: the free image for every post first, then source and AI images within the time limit and the daily limit.
	 *
	 * @param array<int,int>               $posts   Post id => event id.
	 * @param array{days:int,replace:bool} $options Options.
	 */
	private static function apply( array $posts, array $options ): int {
		$start   = microtime( true );
		$default = Images::default_id();
		$set     = 0;
		$better  = 0;
		// 1. The default image everywhere (fast, free).
		foreach ( $posts as $id => $event ) {
			if ( $default > 0 && ! (int) get_post_thumbnail_id( $id ) ) {
				set_post_thumbnail( $id, $default );
				update_post_meta( $id, self::META, 'pending' );
				Images::trace( $id, 'repair: default image set' );
				++$set;
			}
		}
		// 2. Source image or AI image, newest first, until the time is up.
		$left = 0;
		foreach ( $posts as $id => $event ) {
			$thumb = (int) get_post_thumbnail_id( $id );
			if ( $thumb && ! Images::is_default( $thumb ) ) {
				continue; // Set meanwhile.
			}
			if ( microtime( true ) - $start > self::TIME_BUDGET_S ) {
				++$left;
				continue;
			}
			$conn  = self::connection();
			$route = Images::route( $id, $event );
			if ( ! $route || ! in_array( $route['plan'], array( 'source', 'ai' ), true ) ) {
				delete_post_meta( $id, self::META );
				continue; // Default image is all there is (or the topic filter forbids an AI image).
			}
			if ( 'ai' === $route['plan'] && ( ! $conn || 0 === $conn['room'] ) ) {
				++$left;
				continue; // Limit of today used up: not above it, tomorrow.
			}
			Images::ensure( $id, $event, true, true );
			$after = (int) get_post_thumbnail_id( $id );
			$ok    = $after && ! Images::is_default( $after );
			update_post_meta( $id, self::META, (string) time() );
			Images::trace( $id, 'repair: ' . ( $ok ? 'image set' : 'no better image, default image stays' ) . ' (plan ' . $route['plan'] . ')' );
			$better += $ok ? 1 : 0;
		}
		self::remember(
			array(
				'apply'   => true,
				'set'     => $set,
				'better'  => $better,
				'left'    => $left,
				'options' => $options,
			)
		);
		return $set + $better;
	}

	/**
	 * Keeps the details of the last click for the screen.
	 *
	 * @param array<string,mixed> $detail Details.
	 */
	private static function remember( array $detail ): void {
		set_transient( 'factchecker_image_repair_' . get_current_user_id(), $detail, HOUR_IN_SECONDS );
	}

	/**
	 * Options of the task in the repair list: period and the replace tick (GET form fields).
	 *
	 * @param string $html Markup so far.
	 * @param string $url  Not used.
	 */
	public static function form_html( string $html, string $url = '' ): string {
		unset( $url );
		$opt   = self::options();
		$html .= ' <label>' . esc_html__( 'Period', 'cross-source-fact-check' ) . ' <select name="days">';
		foreach ( array( 7, 30, 90, 0 ) as $d ) {
			$name  = 0 === $d ? __( 'All', 'cross-source-fact-check' ) : sprintf( /* translators: %d: number of days */ __( 'Last %d days', 'cross-source-fact-check' ), $d );
			$html .= '<option value="' . (int) $d . '"' . selected( $opt['days'], $d, false ) . '>' . esc_html( $name ) . '</option>';
		}
		return $html . '</select></label> <label><input type="checkbox" name="replace" value="1"' . checked( $opt['replace'], true, false ) . '> ' . esc_html__( 'Replace default images by AI images', 'cross-source-fact-check' ) . '</label>';
	}

	/**
	 * Result of the last click below the task.
	 *
	 * @param string $html Markup so far.
	 */
	public static function detail_html( string $html ): string {
		$d = get_transient( 'factchecker_image_repair_' . get_current_user_id() );
		if ( ! is_array( $d ) ) {
			return $html;
		}
		if ( ! empty( $d['off'] ) ) {
			return $html . '<p role="status">' . esc_html__( 'Featured images are switched off (Images tab). Nothing to do.', 'cross-source-fact-check' ) . '</p>';
		}
		if ( ! empty( $d['apply'] ) ) {
			/* translators: 1: posts that got the default or source image, 2: posts that got a better image, 3: posts still waiting */
			$line = sprintf( __( 'Default image set on %1$d posts, better image (source or AI) on %2$d. %3$d posts still wait: click Apply again to go on (AI images only within the daily limit).', 'cross-source-fact-check' ), (int) $d['set'], (int) $d['better'], (int) $d['left'] );
			return $html . '<p role="status">' . esc_html( $line ) . '</p>';
		}
		$s    = (array) $d['sum'];
		$cost = null !== $s['usd'] ? sprintf( /* translators: %s: USD */ __( 'about %s USD', 'cross-source-fact-check' ), number_format_i18n( (float) $s['usd'], 3 ) ) : __( 'price unknown', 'cross-source-fact-check' );
		$room = null === $d['room'] ? __( 'no limit', 'cross-source-fact-check' ) : (string) (int) $d['room'];
		/* translators: 1: posts, 2: source images, 3: default images, 4: AI images, 5: AI images over today's limit, 6: posts the topic filter excludes from AI images, 7: cost, 8: AI images still free today */
		$line  = sprintf( __( '%1$d posts without a featured image: %2$d get a source image, %3$d the default image, %4$d an AI image (%5$d more would wait for tomorrow\'s limit, %6$d get no AI image because of the topic filter). Cost of the AI images %7$s. AI images still possible today: %8$s.', 'cross-source-fact-check' ), (int) $d['total'], (int) $s['source'], (int) $s['default'], (int) $s['ai'], (int) $s['ai_over'], (int) $s['topic'], $cost, $room );
		$html .= '<p role="status">' . esc_html( $line ) . '</p>';
		if ( empty( $d['ai_able'] ) ) {
			$html .= '<p class="description">' . esc_html__( 'No image connection can run now (key, limit or daily limit): only default and source images are possible.', 'cross-source-fact-check' ) . '</p>';
		}
		if ( ! empty( $d['rows'] ) ) {
			$html .= '<table class="widefat striped" style="max-width:50em"><tbody>';
			foreach ( (array) $d['rows'] as $row ) {
				$html .= '<tr><td><a href="' . esc_url( (string) get_permalink( (int) $row['id'] ) ) . '">' . esc_html( (string) $row['title'] ) . '</a></td><td>' . esc_html( (string) $row['label'] ) . '</td></tr>';
			}
			$html .= '</tbody></table>';
			if ( (int) $d['total'] > count( (array) $d['rows'] ) ) {
				/* translators: %d: number of posts shown */
				$html .= '<p class="description">' . esc_html( sprintf( __( 'The first %d posts are listed.', 'cross-source-fact-check' ), count( (array) $d['rows'] ) ) ) . '</p>';
			}
		}
		return $html;
	}
}
