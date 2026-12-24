<?php
/**
 * Repair tasks around the featured images. "Fill in missing featured images":
 * preview first, then apply: the free default image (or source image) comes
 * first for every post, AI images only within the daily limit of the image
 * connection and never above it. "Replace source images with unclear rights":
 * a post whose image comes from a source without approved image rights gets
 * an image of an approved source, a Commons image, an AI image or the default
 * image in that order, and the original stays in the media library. "Catch up
 * the picture briefing": a post whose check is from before the briefing gets
 * one small model call (headline and summary only) that fills in the briefing
 * of its check, with the cost shown before the first call. All tasks work in
 * small packages with a time limit per click and go on with the next click.
 * Posts an editor changed and images set by hand are left alone. The preview of
 * the image tasks names the new stage and the reason of the check for each post.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish;

use Factchecker\AI\AiException;
use Factchecker\AI\Base;
use Factchecker\AI\Registry;
use Factchecker\Connections\Connection;
use Factchecker\Connections\Usage;
use Factchecker\Data\Store;
use Factchecker\Publish\Image\Briefing;
use Factchecker\Publish\Image\Fal;
use Factchecker\Publish\Image\OpenAIImage;

defined( 'ABSPATH' ) || exit;

/**
 * Plan, preview and apply of the image repair.
 */
final class ImageRepair {

	public const TASK          = 'images';
	public const TASK_RIGHTS   = 'image_rights';
	public const TASK_BRIEFING = 'image_briefing';
	public const META          = '_fc_image_repair';
	public const TIME_BUDGET_S = 60;
	public const SHOWN         = 50;
	private const RETRY_AFTER  = 12 * HOUR_IN_SECONDS;
	private const POOL         = 3000;

	/**
	 * Hooks the tasks into the repair list.
	 */
	public static function register(): void {
		add_filter( 'factchecker_repair_tasks', array( self::class, 'add_task' ) );
		add_filter(
			'factchecker_repair_run_' . self::TASK,
			static fn( $count, $apply ) => self::run( (bool) $apply, self::options() ),
			10,
			2
		);
		add_filter(
			'factchecker_repair_run_' . self::TASK_RIGHTS,
			static fn( $count, $apply ) => self::run_rights( (bool) $apply ),
			10,
			2
		);
		add_filter(
			'factchecker_repair_run_' . self::TASK_BRIEFING,
			static fn( $count, $apply ) => self::run_briefing( (bool) $apply ),
			10,
			2
		);
		add_filter( 'factchecker_repair_after_' . self::TASK, array( self::class, 'detail_html' ) );
		add_filter( 'factchecker_repair_after_' . self::TASK_RIGHTS, array( self::class, 'rights_detail_html' ) );
		add_filter( 'factchecker_repair_after_' . self::TASK_BRIEFING, array( self::class, 'briefing_detail_html' ) );
		add_filter( 'factchecker_repair_form_' . self::TASK, array( self::class, 'form_html' ), 10, 2 );
	}

	/**
	 * Repair task entries.
	 *
	 * @param array<string,array{label:string,text:string}> $tasks Tasks.
	 * @return array<string,array{label:string,text:string}>
	 */
	public static function add_task( array $tasks ): array {
		$tasks[ self::TASK ]          = array(
			'label' => __( 'Fill in missing featured images', 'cross-source-fact-check' ),
			'text'  => __( 'Finds published posts without a featured image. Apply sets the free default or source image first; AI images only within the daily limit of the image connection, in small packages (click again to go on). Images you set yourself and posts you edited are skipped.', 'cross-source-fact-check' ),
		);
		$tasks[ self::TASK_RIGHTS ]   = array(
			'label' => __( 'Replace source images with unclear rights', 'cross-source-fact-check' ),
			'text'  => __( 'Finds posts whose featured image is a source image from a source without approved image rights. Apply replaces it in the fixed order: an image of an approved source, then Wikimedia Commons, then an AI image (within the daily limit of the image connection) and the default image as the last resort, in small packages (click again to go on). Images you set yourself are skipped and the original image stays in the media library.', 'cross-source-fact-check' ),
		);
		$tasks[ self::TASK_BRIEFING ] = array(
			'label' => __( 'Catch up the picture briefing of older posts', 'cross-source-fact-check' ),
			'text'  => __( 'Finds posts whose check is from before the picture briefing. Preview shows the number of AI calls and the estimated cost before anything is asked. Apply asks once per post, with the headline and the summary only, and stores the briefing in the check (up to 20 posts per click, click again to go on). Posts without a check are skipped and nothing runs by itself.', 'cross-source-fact-check' ),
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
	 * Whether the repair makes an image for a way: source, Commons or AI image. Default-image results wait for the retry pause.
	 *
	 * @param string $plan Way of the post (source | commons | ai | default | none).
	 */
	public static function takes( string $plan ): bool {
		return in_array( $plan, array( 'source', 'commons', 'ai' ), true );
	}

	/**
	 * Whether a featured image has to be replaced: it is a source image and the
	 * rights of its source are unknown or blocked. Images set by hand, images
	 * from Commons and AI images stay.
	 *
	 * @param array{kind:string,rights:string,mark:string,locked:bool} $row Featured image: kind ('' | source | commons | ai), rights of its source ('' | approved | unknown | blocked), repair marker ('' | pending | time), edited by hand.
	 * @param int                                                      $now Time.
	 */
	public static function unclear( array $row, int $now ): bool {
		if ( $row['locked'] || 'source' !== $row['kind'] || 'approved' === $row['rights'] ) {
			return false;
		}
		if ( 'pending' === $row['mark'] ) {
			return true; // Got the default image from an earlier click of this repair and waits for a better one.
		}
		return '' === $row['mark'] || $now - (int) $row['mark'] >= self::RETRY_AFTER;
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
	 * @return array{source:int,commons:int,default:int,ai:int,ai_over:int,none:int,topic:int,usd:float|null}
	 */
	public static function summarize( array $routes, ?int $room, ?float $price ): array {
		$sum = array(
			'source'  => 0,
			'commons' => 0,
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
			'commons' => __( 'Commons image', 'cross-source-fact-check' ),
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
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce was checked by Repair::action() or Repair::ajax_preview().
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
	 * Posts of the period that belong to an event, newest first.
	 *
	 * @param int $days Period in days (0 = all).
	 * @return array<int,int> Post id => event id.
	 */
	private static function pool( int $days ): array {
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
			$out[ (int) $id ] = (int) get_post_meta( (int) $id, '_fc_event_id', true );
		}
		return $out;
	}

	/**
	 * Posts without an image (or with the default image) that take part, newest first.
	 *
	 * @param int  $days    Period in days (0 = all).
	 * @param bool $replace Also default images.
	 * @return array<int,int> Post id => event id.
	 */
	private static function posts( int $days, bool $replace ): array {
		$out = array();
		foreach ( self::pool( $days ) as $id => $event ) {
			if ( self::eligible( self::row( $id ), $replace, time() ) ) {
				$out[ $id ] = $event;
			}
		}
		return $out;
	}

	/**
	 * Posts with a source image whose source has no approved image rights, newest first.
	 *
	 * @param int $days Period in days (0 = all).
	 * @return array<int,int> Post id => event id.
	 */
	private static function posts_unclear( int $days ): array {
		$out = array();
		foreach ( self::pool( $days ) as $id => $event ) {
			if ( self::unclear( self::rights_row( $id, $event ), time() ) ) {
				$out[ $id ] = $event;
			}
		}
		return $out;
	}

	/**
	 * Posts whose check has no picture briefing yet (written before the briefing
	 * existed), newest first; posts an editor changed stay out.
	 *
	 * @return array<int,array{id:int,event:int,title:string,summary:string}>
	 */
	private static function posts_briefing(): array {
		$out = array();
		foreach ( self::pool( 0 ) as $id => $event ) {
			$row = self::briefing_row( $id, $event );
			if ( null !== $row ) {
				$out[ $id ] = $row;
			}
		}
		return $out;
	}

	/**
	 * State of a post for the missing-images task.
	 *
	 * @param int $id Post.
	 * @return array{has_thumb:bool,is_default:bool,mark:string,locked:bool}
	 */
	private static function row( int $id ): array {
		$thumb = (int) get_post_thumbnail_id( $id );
		return array(
			'has_thumb'  => $thumb > 0,
			'is_default' => $thumb > 0 && Images::is_default( $thumb ),
			'mark'       => (string) get_post_meta( $id, self::META, true ),
			'locked'     => self::locked( $id ),
		);
	}

	/**
	 * State of the featured image of a post for the rights task.
	 *
	 * @param int $id    Post.
	 * @param int $event Event.
	 * @return array{kind:string,rights:string,mark:string,locked:bool}
	 */
	private static function rights_row( int $id, int $event ): array {
		$thumb = (int) get_post_thumbnail_id( $id );
		$kind  = $thumb > 0 ? (string) get_post_meta( $thumb, Images::META, true ) : '';
		return array(
			'kind'   => $kind,
			'rights' => 'source' === $kind ? self::image_rights( $thumb, $event ) : '',
			'mark'   => (string) get_post_meta( $id, self::META, true ),
			'locked' => self::locked( $id ),
		);
	}

	/**
	 * Rights of the source that delivered a source image: the article the image
	 * came from is looked up in the event and its source asked. An image whose
	 * origin is no longer known counts as unclear.
	 *
	 * @param int $attachment Featured image.
	 * @param int $event      Event.
	 */
	private static function image_rights( int $attachment, int $event ): string {
		$page = rtrim( (string) get_post_meta( $attachment, '_fc_image_page', true ), '/' );
		if ( '' === $page ) {
			return 'unknown';
		}
		foreach ( Store::event_articles( $event ) as $article ) {
			if ( rtrim( (string) ( $article['url'] ?? '' ), '/' ) === $page ) {
				return Images::rights( (int) ( $article['source_id'] ?? 0 ) );
			}
		}
		return 'unknown';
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
	 * Input of the catch-up briefing for one post: headline and summary of its
	 * check, or null when the post has no check, its check has a briefing already
	 * or an editor changed the post (the image repair leaves those alone too).
	 *
	 * @param int $id    Post.
	 * @param int $event Event.
	 * @return array{id:int,event:int,title:string,summary:string}|null
	 */
	private static function briefing_row( int $id, int $event ): ?array {
		$row = Store::event( $event );
		if ( ! $row || (int) $row->check_id <= 0 || self::locked( $id ) ) {
			return null;
		}
		$details = Store::check_details( array( (int) $row->check_id ) )[ (int) $row->check_id ] ?? array();
		if ( ! $details || ! Briefing::missing( $details ) ) {
			return null;
		}
		return array(
			'id'      => $id,
			'event'   => $event,
			'title'   => (string) get_the_title( $id ),
			'summary' => (string) ( $details['summary'] ?? '' ),
		);
	}

	/**
	 * Runs the task "fill in missing featured images".
	 *
	 * @param bool                         $apply   False only counts.
	 * @param array{days:int,replace:bool} $options Options of the click.
	 * @return int Posts that get (or would get) an image.
	 */
	public static function run( bool $apply, array $options ): int {
		if ( 'list' !== Images::mode() ) {
			self::remember( array( 'off' => true ) );
			return 0;
		}
		$posts = self::posts( $options['days'], $options['replace'] );
		return $apply ? self::apply( $posts, $options ) : self::preview( $posts, $options );
	}

	/**
	 * Runs the task "replace source images with unclear rights".
	 *
	 * @param bool $apply False only counts.
	 * @return int Posts that get (or would get) a new image.
	 */
	public static function run_rights( bool $apply ): int {
		if ( 'list' !== Images::mode() ) {
			self::remember( array( 'off' => true ), 'rights' );
			return 0;
		}
		$posts = self::posts_unclear( 0 );
		return $apply ? self::apply_unclear( $posts ) : self::preview_unclear( $posts );
	}

	/**
	 * Runs the task "catch up the picture briefing of older posts".
	 *
	 * @param bool $apply False only counts and shows the cost.
	 * @return int Posts that got (or would get) a briefing.
	 */
	public static function run_briefing( bool $apply ): int {
		if ( 'list' !== Images::mode() ) {
			self::remember( array( 'off' => true ), 'briefing' );
			return 0;
		}
		$posts = self::posts_briefing();
		return $apply ? self::apply_briefing( $posts ) : self::preview_briefing( $posts );
	}

	/**
	 * Stage a post would get now (source, commons, ai, default or none) and whether the topic filter ruled out an AI image.
	 *
	 * @param int $id    Post.
	 * @param int $event Event.
	 * @return array{plan:string,topic_blocked:bool}
	 */
	private static function plan_for( int $id, int $event ): array {
		$route = Images::route( $id, $event ) ?? array(
			'plan'          => 'none',
			'topic_blocked' => false,
		);
		if ( 'none' === $route['plan'] && Images::default_id() > 0 ) {
			$route['plan'] = 'default';
		}
		return $route;
	}

	/**
	 * Rows of the preview: the first posts with their new stage and the reason of
	 * the picture in their check.
	 *
	 * @param array<int,int>                                   $posts  Post id => event id.
	 * @param array<int,array{plan:string,topic_blocked:bool}> $routes Way per post.
	 * @return array<int,array{id:int,title:string,label:string,reason:string}>
	 */
	private static function rows( array $posts, array $routes ): array {
		$rows  = array();
		$shown = array();
		foreach ( $posts as $id => $event ) {
			if ( count( $rows ) >= self::SHOWN ) {
				break;
			}
			$rows[]       = array(
				'id'    => $id,
				'title' => (string) get_the_title( $id ),
				'label' => self::label( $routes[ $id ] ),
			);
			$shown[ $id ] = $event;
		}
		$reasons = self::reasons( $shown );
		foreach ( $rows as $i => $row ) {
			$rows[ $i ]['reason'] = $reasons[ $row['id'] ] ?? '';
		}
		return $rows;
	}

	/**
	 * Reason of the picture in the check of each post ("image_reason"); '' when the
	 * check has none (checks from before the reason).
	 *
	 * @param array<int,int> $posts Post id => event id.
	 * @return array<int,string> Post id => reason.
	 */
	private static function reasons( array $posts ): array {
		$check = array();
		$ids   = array();
		foreach ( $posts as $id => $event ) {
			$row          = Store::event( $event );
			$check[ $id ] = $row ? (int) ( $row->check_id ?? 0 ) : 0;
			if ( $check[ $id ] > 0 ) {
				$ids[ $check[ $id ] ] = true;
			}
		}
		$details = $ids ? Store::check_details( array_keys( $ids ) ) : array();
		$reasons = array();
		foreach ( $check as $id => $check_id ) {
			$reasons[ $id ] = $check_id > 0 ? trim( (string) ( $details[ $check_id ]['image_reason'] ?? '' ) ) : '';
		}
		return $reasons;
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
		foreach ( $posts as $id => $event ) {
			$routes[ $id ] = self::plan_for( $id, $event );
		}
		$rows = self::rows( $posts, $routes );
		$sum  = self::summarize( $routes, $conn ? $conn['room'] : 0, $conn ? $conn['price'] : null );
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
			if ( ! $route || ! self::takes( $route['plan'] ) ) {
				// Default image is all there is (or the topic filter forbids an AI image): noted, so the post waits for the retry pause instead of coming back at every click.
				update_post_meta( $id, self::META, (string) time() );
				continue;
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
	 * Preview of the rights task: the new stage of each post, summary, cost and the room of today.
	 *
	 * @param array<int,int> $posts Post id => event id.
	 */
	private static function preview_unclear( array $posts ): int {
		$conn   = self::connection();
		$routes = array();
		foreach ( $posts as $id => $event ) {
			$routes[ $id ] = self::plan_for( $id, $event );
		}
		$rows = self::rows( $posts, $routes );
		$sum  = self::summarize( $routes, $conn ? $conn['room'] : 0, $conn ? $conn['price'] : null );
		self::remember(
			array(
				'apply'   => false,
				'rows'    => $rows,
				'total'   => count( $posts ),
				'sum'     => $sum,
				'room'    => $conn ? $conn['room'] : 0,
				'ai_able' => null !== $conn,
			),
			'rights'
		);
		return count( $posts );
	}

	/**
	 * Apply of the rights task: the default image first, so the post never stays
	 * without an image, then the fixed order within the time limit and the daily
	 * limit. The original image stays in the media library.
	 *
	 * @param array<int,int> $posts Post id => event id.
	 */
	private static function apply_unclear( array $posts ): int {
		$start        = microtime( true );
		$done         = 0;
		$better       = 0;
		$default_only = 0;
		$left         = 0;
		foreach ( $posts as $id => $event ) {
			if ( microtime( true ) - $start > self::TIME_BUDGET_S ) {
				++$left;
				continue;
			}
			$default = Images::default_id();
			$route   = self::plan_for( $id, $event );
			if ( 'none' === $route['plan'] && $default <= 0 ) {
				continue; // Nothing to put in its place: the image stays.
			}
			if ( 'ai' === $route['plan'] ) {
				$conn = self::connection();
				if ( ! $conn || 0 === $conn['room'] ) {
					if ( $default <= 0 ) {
						++$left;
						continue; // Only an AI image would help and today's limit is used up.
					}
					self::swap( $id, $default );
					Images::trace( $id, 'rights repair: daily limit reached, default image set' );
					++$done;
					++$default_only;
					continue;
				}
			}
			self::swap( $id, $default );
			Images::ensure( $id, $event, true, true );
			$after = (int) get_post_thumbnail_id( $id );
			$ok    = $after > 0 && ! Images::is_default( $after );
			update_post_meta( $id, self::META, $ok ? (string) time() : 'pending' );
			Images::trace( $id, 'rights repair: ' . ( $ok ? 'image replaced' : 'no better image, default image stays' ) . ' (plan ' . $route['plan'] . ')' );
			++$done;
			if ( $ok ) {
				++$better;
			} else {
				++$default_only;
			}
		}
		self::remember(
			array(
				'apply'        => true,
				'done'         => $done,
				'better'       => $better,
				'default_only' => $default_only,
				'left'         => $left,
			),
			'rights'
		);
		return $done;
	}

	/**
	 * Preview of the briefing task: the posts, the model and the estimated cost of
	 * one call per post. Nothing is asked.
	 *
	 * @param array<int,array{id:int,event:int,title:string,summary:string}> $posts Posts without a briefing.
	 */
	private static function preview_briefing( array $posts ): int {
		$lengths = array();
		$rows    = array();
		foreach ( $posts as $row ) {
			$lengths[] = strlen( Briefing::prompt( $row['title'], $row['summary'] ) );
			if ( count( $rows ) < self::SHOWN ) {
				$rows[] = array(
					'id'    => $row['id'],
					'title' => $row['title'],
					'label' => __( 'no picture briefing yet', 'cross-source-fact-check' ),
				);
			}
		}
		$model = '';
		try {
			$provider = Base::tiered( Registry::make(), 'routine' );
			$model    = $provider instanceof Base ? $provider->model() : '';
		} catch ( \Throwable $e ) {
			$model = '';
		}
		self::remember(
			array(
				'apply'    => false,
				'rows'     => $rows,
				'total'    => count( $posts ),
				'model'    => $model,
				'estimate' => Briefing::estimate( $model, $lengths ),
			),
			'briefing'
		);
		return count( $posts );
	}

	/**
	 * Apply of the briefing task: one small call per post (headline and summary),
	 * within the limit per click and the time limit. A failure of the model stops
	 * the run; the remaining posts wait for the next click.
	 *
	 * @param array<int,array{id:int,event:int,title:string,summary:string}> $posts Posts without a briefing.
	 */
	private static function apply_briefing( array $posts ): int {
		$start  = microtime( true );
		$calls  = 0;
		$done   = 0;
		$left   = 0;
		$failed = 0;
		$error  = '';
		try {
			$provider = Base::tiered( Registry::make(), 'routine' );
		} catch ( \Throwable $e ) {
			self::remember(
				array(
					'apply' => true,
					'done'  => 0,
					'left'  => count( $posts ),
					'error' => $e->getMessage(),
				),
				'briefing'
			);
			return 0;
		}
		foreach ( $posts as $row ) {
			if ( '' !== $error || $calls >= Briefing::PER_CLICK || microtime( true ) - $start > self::TIME_BUDGET_S ) {
				++$left;
				continue;
			}
			++$calls;
			try {
				$briefing = Briefing::ask( $provider, $row['title'], $row['summary'] );
			} catch ( AiException $e ) {
				++$failed;
				$error = $e->getMessage();
				continue;
			}
			if ( Briefing::save( $row['event'], $briefing ) ) {
				++$done;
			} else {
				++$failed;
			}
		}
		self::remember(
			array(
				'apply'  => true,
				'done'   => $done,
				'left'   => $left,
				'failed' => $failed,
				'error'  => $error,
			),
			'briefing'
		);
		return $done;
	}

	/**
	 * Puts the default image in place of the current one and marks the post as
	 * waiting for a better image.
	 *
	 * @param int $id       Post.
	 * @param int $fallback Default attachment (0 = none).
	 */
	private static function swap( int $id, int $fallback ): void {
		if ( $fallback > 0 ) {
			set_post_thumbnail( $id, $fallback );
		} else {
			delete_post_thumbnail( $id );
		}
		update_post_meta( $id, self::META, 'pending' );
	}

	/**
	 * Keeps the details of the last click for the screen.
	 *
	 * @param array<string,mixed> $detail Details.
	 * @param string              $task   Task other than the missing-images task ('rights', 'briefing').
	 */
	private static function remember( array $detail, string $task = '' ): void {
		set_transient( 'factchecker_image_repair_' . ( '' !== $task ? $task . '_' : '' ) . get_current_user_id(), $detail, HOUR_IN_SECONDS );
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
		if ( (int) $s['commons'] > 0 ) {
			/* translators: %d: number of posts */
			$html .= '<p role="status">' . esc_html( sprintf( __( '%d get a Commons image.', 'cross-source-fact-check' ), (int) $s['commons'] ) ) . '</p>';
		}
		if ( empty( $d['ai_able'] ) ) {
			$html .= '<p class="description">' . esc_html__( 'No image connection can run now (key, limit or daily limit): only default and source images are possible.', 'cross-source-fact-check' ) . '</p>';
		}
		return $html . self::table_html( $d, true );
	}

	/**
	 * Result of the last click of the rights task below the task.
	 *
	 * @param string $html Markup so far.
	 */
	public static function rights_detail_html( string $html ): string {
		$d = get_transient( 'factchecker_image_repair_rights_' . get_current_user_id() );
		if ( ! is_array( $d ) ) {
			return $html;
		}
		if ( ! empty( $d['off'] ) ) {
			return $html . '<p role="status">' . esc_html__( 'Featured images are switched off (Images tab). Nothing to do.', 'cross-source-fact-check' ) . '</p>';
		}
		if ( ! empty( $d['apply'] ) ) {
			/* translators: 1: posts with a new image, 2: posts with a source, Commons or AI image, 3: posts with only the default image, 4: posts still waiting */
			$line = sprintf( __( 'New image on %1$d posts (the original stays in the media library): %2$d got a source, Commons or AI image, %3$d only the default image (no better image yet or today\'s AI limit is used up). %4$d posts still wait: click Apply again to go on.', 'cross-source-fact-check' ), (int) $d['done'], (int) $d['better'], (int) $d['default_only'], (int) $d['left'] );
			return $html . '<p role="status">' . esc_html( $line ) . '</p>';
		}
		$s    = (array) $d['sum'];
		$cost = null !== $s['usd'] ? sprintf( /* translators: %s: USD */ __( 'about %s USD', 'cross-source-fact-check' ), number_format_i18n( (float) $s['usd'], 3 ) ) : __( 'price unknown', 'cross-source-fact-check' );
		$room = null === $d['room'] ? __( 'no limit', 'cross-source-fact-check' ) : (string) (int) $d['room'];
		/* translators: 1: posts, 2: source images, 3: Commons images, 4: default images, 5: AI images, 6: AI images over today's limit, 7: posts the topic filter excludes from AI images, 8: cost, 9: AI images still free today */
		$line  = sprintf( __( '%1$d posts with a source image without approved image rights: %2$d get an image of an approved source, %3$d a Commons image, %4$d the default image, %5$d an AI image (%6$d more would wait for tomorrow\'s limit, %7$d get no AI image because of the topic filter). Cost of the AI images %8$s. AI images still possible today: %9$s.', 'cross-source-fact-check' ), (int) $d['total'], (int) $s['source'], (int) $s['commons'], (int) $s['default'], (int) $s['ai'], (int) $s['ai_over'], (int) $s['topic'], $cost, $room );
		$html .= '<p role="status">' . esc_html( $line ) . '</p>';
		if ( empty( $d['ai_able'] ) ) {
			$html .= '<p class="description">' . esc_html__( 'No image connection can run now (key, limit or daily limit): only default, source and Commons images are possible.', 'cross-source-fact-check' ) . '</p>';
		}
		return $html . self::table_html( $d, true );
	}

	/**
	 * Result of the last click of the briefing task: the cost preview before the
	 * first call, then what the calls did.
	 *
	 * @param string $html Markup so far.
	 */
	public static function briefing_detail_html( string $html ): string {
		$d = get_transient( 'factchecker_image_repair_briefing_' . get_current_user_id() );
		if ( ! is_array( $d ) ) {
			return $html;
		}
		if ( ! empty( $d['off'] ) ) {
			return $html . '<p role="status">' . esc_html__( 'Featured images are switched off (Images tab). Nothing to do.', 'cross-source-fact-check' ) . '</p>';
		}
		if ( ! empty( $d['apply'] ) ) {
			/* translators: 1: posts with a new briefing, 2: posts still waiting, 3: posts that failed */
			$line  = sprintf( __( 'Picture briefing added for %1$d posts (one AI call each). %2$d posts still wait: click Apply again to go on. %3$d posts failed.', 'cross-source-fact-check' ), (int) $d['done'], (int) $d['left'], (int) $d['failed'] );
			$html .= '<p role="status">' . esc_html( $line ) . '</p>';
			if ( '' !== (string) ( $d['error'] ?? '' ) ) {
				$html .= '<p class="description">' . esc_html( (string) $d['error'] ) . '</p>';
			}
			return $html;
		}
		$est   = (array) $d['estimate'];
		$cost  = null !== $est['usd']
			? sprintf( /* translators: %s: USD */ __( 'about %s USD', 'cross-source-fact-check' ), number_format_i18n( (float) $est['usd'], 3 ) )
			: __( 'price unknown', 'cross-source-fact-check' );
		$model = (string) ( $d['model'] ?? '' );
		/* translators: 1: posts, 2: input tokens, 3: output tokens, 4: cost, 5: model */
		$line  = sprintf( __( '%1$d posts without a picture briefing: one AI call each (headline and summary only), about %2$d input and %3$d output tokens in total, %4$s (model %5$s). Nothing is asked yet: Apply starts the calls, up to 20 per click.', 'cross-source-fact-check' ), (int) $d['total'], (int) $est['input'], (int) $est['output'], $cost, '' !== $model ? $model : '–' );
		$html .= '<p role="status">' . esc_html( $line ) . '</p>';
		return $html . self::table_html( $d );
	}

	/**
	 * Reason of a post for the preview, with a note when the check has none.
	 *
	 * @param string $reason Reason of the check ('' = none).
	 */
	private static function reason_text( string $reason ): string {
		$reason = trim( $reason );
		return '' !== $reason ? $reason : __( 'no reason in the check', 'cross-source-fact-check' );
	}

	/**
	 * Table of the posts of the last preview with their new stage and, for the
	 * image tasks, the reason of the picture in their check.
	 *
	 * @param array<string,mixed> $d      Details of the click.
	 * @param bool                $reason Also show the reason of each post.
	 */
	private static function table_html( array $d, bool $reason = false ): string {
		if ( empty( $d['rows'] ) ) {
			return '';
		}
		$html = '<table class="widefat striped" style="max-width:50em"><tbody>';
		foreach ( (array) $d['rows'] as $row ) {
			$html .= '<tr><td><a href="' . esc_url( (string) get_permalink( (int) $row['id'] ) ) . '">' . esc_html( (string) $row['title'] ) . '</a></td><td>' . esc_html( (string) $row['label'] ) . '</td>';
			if ( $reason ) {
				$html .= '<td>' . esc_html( self::reason_text( (string) ( $row['reason'] ?? '' ) ) ) . '</td>';
			}
			$html .= '</tr>';
		}
		$html .= '</tbody></table>';
		if ( (int) $d['total'] > count( (array) $d['rows'] ) ) {
			/* translators: %d: number of posts shown */
			$html .= '<p class="description">' . esc_html( sprintf( __( 'The first %d posts are listed.', 'cross-source-fact-check' ), count( (array) $d['rows'] ) ) ) . '</p>';
		}
		return $html;
	}
}
