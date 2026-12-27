<?php
/**
 * Featured images of event posts. Default: the image of a source, with
 * credit. Fallback: a photorealistic AI image, clearly marked as
 * AI-generated and never showing real people or events. A featured image set
 * by hand is never replaced.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish;

use Factchecker\Check\Checker;
use Factchecker\Check\Rating;
use Factchecker\Connections\Connection;
use Factchecker\Connections\Gate;
use Factchecker\Connections\Repository;
use Factchecker\Data\Store;
use Factchecker\Fetch\Url;
use Factchecker\Focus\Focus;
use Factchecker\Focus\Page as FocusPage;
use Factchecker\Publish\Image\Badge;
use Factchecker\Publish\Image\Commons;
use Factchecker\Publish\Image\Fal;
use Factchecker\Publish\Image\OpenAIImage;
use Factchecker\Sources\SourcePostType;

defined( 'ABSPATH' ) || exit;

/**
 * Chooses, downloads and marks the featured image of a post.
 */
final class Images {

	public const MODE_OPTION           = 'factchecker_image_mode';
	public const MODE_LEGACY_OPTION    = 'factchecker_image_mode_legacy'; // Old preset, kept for a rollback.
	public const AI_DAY_OPTION         = 'factchecker_image_ai_per_day'; // Only read when old settings are taken over.
	public const DEFAULT_OPTION        = 'factchecker_image_default';
	public const ERROR_OPTION          = 'factchecker_image_last_error';
	public const BUILTIN_OPTION        = 'factchecker_image_builtin';
	public const STAGES_OPTION         = 'factchecker_image_stages';
	public const MIGRATED_OPTION       = 'factchecker_image_stages_migrated';
	public const MODES_MIGRATED_OPTION = 'factchecker_image_modes_migrated';
	public const PERSON_RULE_OPTION    = 'factchecker_image_public_person_rule';
	public const PERSON_REVIEW_OPTION  = 'factchecker_image_public_person_legal_review'; // Reference of the documented legal review.
	public const RIGHTS_META           = 'fc_image_rights';
	public const BUILTIN_META          = '_fc_builtin_image';
	public const META                  = '_fc_image';
	public const DECISION_META         = '_fc_image_decision';
	public const MIN_WIDTH             = 1000;
	private const MAX_BYTES            = 5000000;
	private const RETRY_AFTER          = 12 * HOUR_IN_SECONDS;
	private const LOCK_FOR             = 10 * MINUTE_IN_SECONDS;

	/**
	 * The three choices for the featured image.
	 *
	 * @return array<string,string>
	 */
	public static function modes(): array {
		return array(
			'list'    => __( 'as in the list', 'cross-source-fact-check' ),
			'default' => __( 'always the default image', 'cross-source-fact-check' ),
			'none'    => __( 'no featured image', 'cross-source-fact-check' ),
		);
	}

	/**
	 * The list when nothing is stored: every stage, in the order of the chain.
	 *
	 * @return array<string,bool>
	 */
	public static function default_stages(): array {
		return array(
			'source'  => true,
			'commons' => true,
			'ai'      => true,
			'focus'   => true,
		);
	}

	/**
	 * Stages of the image chain, without the default image: it is always the last
	 * stage, cannot be moved and cannot be switched off.
	 *
	 * @return string[]
	 */
	public static function stage_keys(): array {
		return array( 'source', 'commons', 'ai', 'focus' );
	}

	/**
	 * Short names of the stages, for the list and the preview.
	 *
	 * @return array<string,string> Stage => name; "default" is the fixed last stage.
	 */
	public static function stage_names(): array {
		return array(
			'source'  => __( 'Source image', 'cross-source-fact-check' ),
			'commons' => __( 'Wikimedia Commons', 'cross-source-fact-check' ),
			'ai'      => __( 'AI image', 'cross-source-fact-check' ),
			'focus'   => __( 'Focus image', 'cross-source-fact-check' ),
			'default' => __( 'Default image', 'cross-source-fact-check' ),
		);
	}

	/**
	 * The stages with their switches, in the order of the chain. The key order of
	 * the stored option is the order, so a later reordering of the settings survives.
	 * Only known stages count, whatever the database holds. The switches travel with
	 * the order: a list with every stage switched off is still a saved list, an empty
	 * option means "never saved" and leaves the default list in charge.
	 *
	 * @return array<string,bool> Stage => switched on, in the order of the chain.
	 */
	public static function stage_map(): array {
		$saved = get_option( self::STAGES_OPTION, array() );
		$map   = array();
		foreach ( is_array( $saved ) ? $saved : array() as $stage => $on ) {
			if ( is_string( $stage ) && in_array( $stage, self::stage_keys(), true ) ) {
				$map[ $stage ] = ! empty( $on );
			}
		}
		if ( ! $map ) {
			return self::default_stages();
		}
		// Settings saved before the focus stage existed keep it on. It joins the list
		// at the end, as every stage a list lacks.
		foreach ( self::stage_keys() as $stage ) {
			if ( ! array_key_exists( $stage, $map ) ) {
				$map[ $stage ] = 'focus' === $stage;
			}
		}
		return $map;
	}

	/**
	 * Enabled stages: the flags of the list, otherwise none.
	 *
	 * @param string|null $mode Mode; null = the stored mode.
	 * @return array<string,bool> source, commons, ai and focus.
	 */
	public static function stages( ?string $mode = null ): array {
		$mode = self::mode_or_default( $mode );
		$map  = 'list' === $mode ? self::stage_map() : array();
		$out  = array();
		foreach ( self::stage_keys() as $stage ) {
			$out[ $stage ] = ! empty( $map[ $stage ] );
		}
		return $out;
	}

	/**
	 * Stages to try, in the stored order, without the ones that are switched off.
	 * Only the choice "as in the list" runs stages.
	 *
	 * @param string|null $mode Mode; null = the stored mode.
	 * @return string[] source, commons, ai and focus.
	 */
	public static function sequence( ?string $mode = null ): array {
		if ( 'list' !== self::mode_or_default( $mode ) ) {
			return array();
		}
		$out = array();
		foreach ( self::stage_map() as $stage => $on ) {
			if ( $on ) {
				$out[] = $stage;
			}
		}
		return $out;
	}

	/**
	 * The chain as a line of text for the settings, the default image at the end.
	 *
	 * @param string|null $mode Mode; null = the stored mode.
	 */
	public static function preview( ?string $mode = null ): string {
		$mode  = self::mode_or_default( $mode );
		$names = self::stage_names();
		if ( 'none' === $mode ) {
			return __( 'No featured images.', 'cross-source-fact-check' );
		}
		if ( 'default' === $mode ) {
			return '1. ' . $names['default'];
		}
		$order   = self::sequence( $mode );
		$order[] = 'default';
		$parts   = array();
		foreach ( $order as $i => $stage ) {
			$parts[] = ( $i + 1 ) . '. ' . $names[ $stage ];
		}
		return implode( ' → ', $parts );
	}

	/**
	 * Takes the three checkboxes of 1.18 over into the ordered list, once. The old
	 * chain stays as it was, except "AI first", which now carries the AI image before
	 * Commons in the list. Runs again only on a site without the marker.
	 */
	public static function migrate(): void {
		if ( get_option( self::MIGRATED_OPTION ) ) {
			return;
		}
		$saved = get_option( self::STAGES_OPTION, array() );
		if ( is_array( $saved ) && $saved ) {
			$legacy = (string) get_option( self::MODE_OPTION, 'source_ai' );
			$keys   = 'ai_first' === $legacy ? array( 'source', 'ai', 'commons', 'focus' ) : array_keys( self::default_stages() );
			$focus  = ! in_array( $legacy, array( 'source', 'off' ), true );
			$order  = array();
			foreach ( $keys as $stage ) {
				if ( array_key_exists( $stage, $saved ) ) {
					$order[ $stage ] = ! empty( $saved[ $stage ] );
				} elseif ( 'focus' === $stage ) {
					$order[ $stage ] = $focus;
				}
			}
			update_option( self::STAGES_OPTION, $order );
		}
		update_option( self::MIGRATED_OPTION, '1', false );
	}

	/**
	 * Moves the four presets of 2.0.1 to the three choices of 2.0.2, once. The list is
	 * saved before the mode changes, so an installation without a stored list keeps
	 * its behaviour. The old preset stays in MODE_LEGACY_OPTION for a rollback.
	 */
	public static function migrate_modes(): void {
		if ( get_option( self::MODES_MIGRATED_OPTION ) ) {
			return;
		}
		$legacy = (string) get_option( self::MODE_OPTION, '' );
		if ( in_array( $legacy, array( 'ai_first', 'source_ai', 'source', 'off' ), true ) ) {
			update_option( self::MODE_LEGACY_OPTION, $legacy, false );
			$saved = get_option( self::STAGES_OPTION, array() );
			if ( 'off' !== $legacy && ( ! is_array( $saved ) || ! $saved ) ) {
				update_option( self::STAGES_OPTION, self::legacy_stages( $legacy ) );
			}
			update_option( self::MODE_OPTION, 'off' === $legacy ? 'none' : 'list' );
		} elseif ( ! isset( self::modes()[ $legacy ] ) ) {
			update_option( self::MODE_OPTION, 'list' );
		}
		update_option( self::MODES_MIGRATED_OPTION, '1', false );
	}

	/**
	 * The list an old preset stood for.
	 *
	 * @param string $mode Old preset.
	 * @return array<string,bool>
	 */
	private static function legacy_stages( string $mode ): array {
		if ( 'ai_first' === $mode ) {
			return array(
				'source'  => true,
				'ai'      => true,
				'commons' => true,
				'focus'   => true,
			);
		}
		if ( 'source' === $mode ) {
			return array(
				'source'  => true,
				'commons' => false,
				'ai'      => false,
				'focus'   => false,
			);
		}
		return self::default_stages();
	}

	/**
	 * Image rights of a source: approved, blocked or unknown. Unknown is the
	 * default, so a source delivers no image until its rights are approved.
	 *
	 * @param int $source_id Source id.
	 */
	public static function rights( int $source_id ): string {
		if ( $source_id <= 0 ) {
			return 'unknown';
		}
		if ( get_post_meta( $source_id, 'fc_no_image', true ) ) {
			return 'blocked';
		}
		$rights = (string) get_post_meta( $source_id, self::RIGHTS_META, true );
		return in_array( $rights, array( 'approved', 'blocked' ), true ) ? $rights : 'unknown';
	}

	/**
	 * Whether a source may provide the featured image: its image rights are approved.
	 *
	 * @param int $source_id Source id.
	 */
	public static function source_allowed( int $source_id ): bool {
		return 'approved' === self::rights( $source_id );
	}

	/**
	 * Whether only an approved source image or the default image may be used:
	 * sensitive topics (violence, people without a public role) and topics the
	 * check ruled out. While the public person rule is switched on, an approved
	 * public person (see public_person()) is no longer blocked as a whole; the
	 * model's own verdict still counts for that topic. Off is the default.
	 * A briefing without a kind of picture ("none") no longer blocks the topic.
	 *
	 * The raw verdict: the neutral place picture of violence, minors and missing
	 * persons lifts the block for the AI image (see place_only()).
	 *
	 * @param array<string,mixed> $details Stored check details.
	 */
	public static function restricted( array $details ): bool {
		$sensitivity = (string) ( $details['image_sensitivity'] ?? 'none' );
		if ( 'none' !== $sensitivity && ! self::public_person( $sensitivity ) ) {
			return true;
		}
		if ( 'none' === (string) ( $details['image_kind'] ?? '' ) ) {
			return false;
		}
		return isset( $details['image_ok'] ) && ! $details['image_ok'];
	}

	/**
	 * Neutral default images shipped with the plugin (no photo, no text, no people).
	 *
	 * @return array<string,string> Slug => name.
	 */
	public static function builtins(): array {
		return array(
			'mosaic'   => __( 'Light mosaic', 'cross-source-fact-check' ),
			'network'  => __( 'Network (dark)', 'cross-source-fact-check' ),
			'converge' => __( 'Convergence (dark)', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Chosen built-in default image; '' = none.
	 */
	public static function builtin(): string {
		$slug = (string) get_option( self::BUILTIN_OPTION, 'mosaic' );
		return isset( self::builtins()[ $slug ] ) ? $slug : ( '' === $slug ? '' : 'mosaic' );
	}

	/**
	 * Address of a built-in image file.
	 *
	 * @param string $slug Slug from builtins().
	 */
	public static function builtin_url( string $slug ): string {
		return plugins_url( 'assets/default-images/' . $slug . '.jpg', FACTCHECKER_FILE );
	}

	/**
	 * Default image: the one chosen in the media library, otherwise the built-in one (copied into the media library once).
	 *
	 * @return int Attachment id or 0.
	 */
	public static function default_id(): int {
		$own = (int) get_option( self::DEFAULT_OPTION, 0 );
		if ( $own > 0 && 'attachment' === get_post_type( $own ) ) {
			return $own;
		}
		$slug = self::builtin();
		if ( '' === $slug || ! isset( self::builtins()[ $slug ] ) ) {
			return 0;
		}
		$found = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => self::BUILTIN_META, // phpcs:ignore WordPress.DB.SlowDBQuery -- one lookup of our own marker.
				'meta_value'     => $slug, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		if ( $found ) {
			return (int) $found[0];
		}
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php'; // Cron and command-line runs do not load it.
		}
		$file = FACTCHECKER_DIR . 'assets/default-images/' . $slug . '.jpg';
		$tmp  = is_readable( $file ) ? wp_tempnam( $slug . '.jpg' ) : '';
		if ( '' === $tmp || ! copy( $file, $tmp ) ) {
			return 0;
		}
		$id = self::sideload( $tmp, 0, $slug . '.jpg', __( 'Cross-Source Fact Check: default image', 'cross-source-fact-check' ) );
		if ( $id ) {
			update_post_meta( $id, self::BUILTIN_META, $slug );
			update_post_meta( $id, '_wp_attachment_image_alt', __( 'Neutral decorative image', 'cross-source-fact-check' ) );
		}
		return $id;
	}

	/**
	 * Whether an attachment is one of the default images.
	 *
	 * @param int $id Attachment id.
	 */
	public static function is_default( int $id ): bool {
		return $id > 0 && ( (int) get_option( self::DEFAULT_OPTION, 0 ) === $id || '' !== (string) get_post_meta( $id, self::BUILTIN_META, true ) );
	}

	/**
	 * Configured mode.
	 */
	public static function mode(): string {
		$mode = (string) get_option( self::MODE_OPTION, 'list' );
		return isset( self::modes()[ $mode ] ) ? $mode : 'list';
	}

	/**
	 * A mode given by the caller, otherwise the configured one.
	 *
	 * @param string|null $mode Mode; null or unknown = the stored mode.
	 */
	private static function mode_or_default( ?string $mode ): string {
		return isset( self::modes()[ (string) $mode ] ) ? (string) $mode : self::mode();
	}

	/**
	 * Hooks display and cleanup.
	 */
	public static function register(): void {
		Fal::register();
		OpenAIImage::register();
		Commons::register();
		add_action( 'init', array( self::class, 'migrate' ), 100 );
		add_action( 'init', array( self::class, 'migrate_modes' ), 101 );
		add_filter( 'post_thumbnail_html', array( self::class, 'credit' ), 10, 5 );
		add_filter( 'wp_get_attachment_caption', array( self::class, 'hide_stored_caption' ), 10, 2 );
		add_action( 'before_delete_post', array( self::class, 'cleanup' ) );
		add_action( 'rest_api_init', array( self::class, 'register_diagnosis_route' ) );
	}

	/**
	 * GET /wp-json/factchecker/v1/image-route/{post_id}: read-only diagnosis of the
	 * image choice of one post. Nothing is downloaded, generated, saved or logged;
	 * it reports only how route() would choose the stages.
	 */
	public static function register_diagnosis_route(): void {
		register_rest_route(
			'factchecker/v1',
			'/image-route/(?P<post_id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => static fn(): bool => current_user_can( 'edit_posts' ),
				'callback'            => static function ( \WP_REST_Request $request ) {
					$post_id  = (int) $request['post_id'];
					$event_id = (int) get_post_meta( $post_id, '_fc_event_id', true );
					return array(
						'post_id'       => $post_id,
						'mode'          => self::mode(),
						'event_id'      => $event_id,
						'route'         => $event_id ? self::route( $post_id, $event_id ) : null,
						'focus_image'   => null !== self::focus_image( $post_id ),
						'ai_ready'      => self::ai_ready(),
						'badge'         => Badge::available(),
						'default_id'    => self::default_id(),
						'current_thumb' => (int) get_post_thumbnail_id( $post_id ),
					);
				},
			)
		);
	}

	/**
	 * Which image to use. "As in the list" takes the order from the list of the
	 * settings: an approved source image, Commons, an AI image and the image of the
	 * focus topic, in the order the list gives; the default image is always the last
	 * resort. "Always the default image" skips every stage. "No featured image"
	 * returns none.
	 *
	 * @param string $mode        Mode.
	 * @param bool   $has_source  An approved source image exists.
	 * @param bool   $ai_ready    AI images are possible (key, limit left, topic).
	 * @param bool   $has_default A default image is configured.
	 * @param bool   $has_commons There are search terms for Commons.
	 * @param bool   $restricted  Sensitive topic: only source or default.
	 * @param bool   $has_focus   The focus topic of the post has an image.
	 * @return string source, commons, ai, focus, default or none.
	 */
	public static function plan( string $mode, bool $has_source, bool $ai_ready, bool $has_default, bool $has_commons = false, bool $restricted = false, bool $has_focus = false ): string {
		$mode = self::mode_or_default( $mode );
		if ( 'none' === $mode ) {
			return 'none';
		}
		if ( 'default' === $mode ) {
			return $has_default ? 'default' : 'none';
		}
		$order = self::order(
			$mode,
			array(
				'source'  => $has_source,
				'commons' => $has_commons,
				'ai'      => $ai_ready,
				'focus'   => $has_focus,
			),
			$restricted
		);
		if ( $order ) {
			return $order[0];
		}
		return $has_default ? 'default' : 'none';
	}

	/**
	 * Stages to try, in this order; every stage may fail and hand over to the next.
	 *
	 * @param string             $mode       Mode.
	 * @param array<string,bool> $available  Stages that can deliver now.
	 * @param bool               $restricted Sensitive topic: only source or default.
	 * @return string[] source, commons, ai and focus.
	 */
	public static function order( string $mode, array $available, bool $restricted = false ): array {
		if ( 'list' !== self::mode_or_default( $mode ) ) {
			return array();
		}
		if ( $restricted ) {
			$stages = self::stages( 'list' );
			return $stages['source'] && ! empty( $available['source'] ) ? array( 'source' ) : array();
		}
		$order = array();
		foreach ( self::sequence( 'list' ) as $stage ) {
			if ( ! empty( $available[ $stage ] ) ) {
				$order[] = $stage;
			}
		}
		return $order;
	}

	/**
	 * Image of the focus topic a post belongs to: the first topic with an image, in
	 * the order the topics were assigned (term_order, as WordPress stores it).
	 *
	 * @param int $post_id Post id.
	 * @return array{url:string,term:string,page:string}|null
	 */
	public static function focus_image( int $post_id ): ?array {
		$terms = wp_get_object_terms(
			$post_id,
			Focus::TAXONOMY,
			array(
				'orderby' => 'term_order',
				'order'   => 'ASC',
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			$url = FocusPage::image_url( $term );
			if ( '' !== $url ) {
				$link = get_term_link( $term );
				return array(
					'url'  => $url,
					'term' => (string) $term->name,
					'page' => is_string( $link ) ? $link : '',
				);
			}
		}
		return null;
	}

	/**
	 * Picks the image of a source: secured sources first, only sources with
	 * approved image rights, only public https addresses and only photos of the
	 * event (no logo, no placeholder).
	 *
	 * @param array<int,array<string,mixed>> $articles Article rows with image_url, publisher, source_id, url.
	 * @param callable|null                  $allowed  Whether a source id may provide images; default checks its image rights.
	 * @return array{url:string,publisher:string,page:string}|null
	 */
	public static function pick( array $articles, ?callable $allowed = null ): ?array {
		$allowed = $allowed ?? static fn( int $id ): bool => self::source_allowed( $id );
		$repeats = self::repeats( $articles );
		$best    = null;
		foreach ( $articles as $row ) {
			$image = (string) ( $row['image_url'] ?? '' );
			$id    = (int) ( $row['source_id'] ?? 0 );
			if ( '' === $image || ! str_starts_with( $image, 'https://' ) || ! $allowed( $id ) ) {
				continue;
			}
			if ( self::placeholder( $image ) || ( $repeats[ self::image_key( $image, $id ) ] ?? 0 ) > 1 ) {
				continue;
			}
			$secured = (bool) ( $row['secured'] ?? false );
			if ( null === $best || ( $secured && ! $best['secured'] ) ) {
				$best = array(
					'url'       => $image,
					'publisher' => (string) $row['publisher'],
					'page'      => (string) ( $row['url'] ?? '' ),
					'secured'   => $secured,
				);
			}
		}
		return $best ? array(
			'url'       => $best['url'],
			'publisher' => $best['publisher'],
			'page'      => $best['page'],
		) : null;
	}

	/**
	 * Whether an image address names a placeholder or a logo instead of a photo
	 * of the event, judged by its file name.
	 *
	 * @param string $url Image address.
	 */
	public static function placeholder( string $url ): bool {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$name = strtolower( rawurldecode( basename( $path ) ) );
		return 1 === preg_match( '/(?:^|[^a-z0-9])(?:logos?|logotype|placeholder|platzhalter|spacer|blank|transparent|pixel|dummy|fallback|avatar|icons?|sprite|favicon|no[-_]?image|bild[-_]?fehlt)(?:[^a-z0-9]|$)/', $name );
	}

	/**
	 * How often a source uses the same image in one event. A site shows its
	 * placeholder or logo with many articles, a real photo only with its own.
	 *
	 * @param array<int,array<string,mixed>> $articles Article rows with image_url and source_id.
	 * @return array<string,int> Key of the image (see image_key()) => number of articles.
	 */
	private static function repeats( array $articles ): array {
		$count = array();
		foreach ( $articles as $row ) {
			$key = self::image_key( (string) ( $row['image_url'] ?? '' ), (int) ( $row['source_id'] ?? 0 ) );
			if ( '' !== $key ) {
				$count[ $key ] = ( $count[ $key ] ?? 0 ) + 1;
			}
		}
		return $count;
	}

	/**
	 * Key of an image for one source; the same file with another query string
	 * counts as the same image.
	 *
	 * @param string $url       Image address.
	 * @param int    $source_id Source id.
	 */
	private static function image_key( string $url, int $source_id ): string {
		if ( '' === $url ) {
			return '';
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = strtolower( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
		return $source_id . '|' . $host . $path;
	}

	/**
	 * Alternative text: headline, rating and, for AI images, the marking.
	 *
	 * @param string $title  Headline.
	 * @param string $rating Rating key ("" if none).
	 * @param string $kind   source, ai or default.
	 */
	public static function alt( string $title, string $rating, string $kind ): string {
		$text = $title . ( '' !== $rating ? ' – ' . Rating::label( $rating ) : '' );
		return 'ai' === $kind ? __( 'AI-generated image:', 'cross-source-fact-check' ) . ' ' . $text : $text;
	}

	/**
	 * Credit line.
	 *
	 * @param string $kind      source, ai, focus or default.
	 * @param string $publisher Publisher of a source image, name of a focus topic.
	 */
	public static function caption( string $kind, string $publisher ): string {
		if ( 'ai' === $kind ) {
			return __( 'AI-generated image, not a real photo.', 'cross-source-fact-check' );
		}
		if ( 'source' === $kind ) {
			/* translators: %s: outlet */
			return sprintf( __( 'Image: %s (source image, copyright with the owner)', 'cross-source-fact-check' ), $publisher );
		}
		if ( 'focus' === $kind ) {
			/* translators: %s: focus topic */
			return sprintf( __( 'Image: %s (image of the focus topic)', 'cross-source-fact-check' ), $publisher );
		}
		return '';
	}

	/**
	 * Short credit for cards and lists.
	 *
	 * @param string $kind      source, ai, focus or default.
	 * @param string $publisher Publisher of a source image, name of a focus topic.
	 */
	public static function caption_short( string $kind, string $publisher ): string {
		if ( 'ai' === $kind ) {
			return __( 'AI image', 'cross-source-fact-check' );
		}
		if ( 'source' === $kind ) {
			/* translators: %s: outlet */
			return sprintf( __( 'Image: %s', 'cross-source-fact-check' ), $publisher );
		}
		if ( 'focus' === $kind ) {
			/* translators: %s: focus topic */
			return sprintf( __( 'Image: %s', 'cross-source-fact-check' ), $publisher );
		}
		return '';
	}

	/**
	 * Plain credit of a Commons file for the media library.
	 *
	 * @param string $author  Author.
	 * @param string $license Licence.
	 */
	public static function commons_caption( string $author, string $license ): string {
		/* translators: 1: author, 2: licence */
		return sprintf( __( 'Symbolbild. Foto: %1$s, %2$s, via Wikimedia Commons', 'cross-source-fact-check' ), $author, $license );
	}

	/**
	 * Short Commons credit for cards and lists.
	 *
	 * @param string $author Author.
	 */
	public static function commons_short( string $author ): string {
		/* translators: %s: author */
		return sprintf( __( 'Symbolbild: %s', 'cross-source-fact-check' ), $author );
	}

	/**
	 * Commons credit with links to the licence and the file page.
	 *
	 * @param array{author:string,license:string,license_url:string,page:string} $meta Credit data.
	 */
	public static function commons_credit_html( array $meta ): string {
		$author       = esc_html( (string) ( $meta['author'] ?? '' ) );
		$license      = esc_html( (string) ( $meta['license'] ?? '' ) );
		$license_url  = esc_url( (string) ( $meta['license_url'] ?? '' ) );
		$page         = esc_url( (string) ( $meta['page'] ?? '' ) );
		$license_html = '' !== $license_url ? '<a href="' . $license_url . '" rel="license noopener" target="_blank">' . $license . '</a>' : $license;
		$page_html    = '' !== $page ? '<a href="' . $page . '" rel="noopener" target="_blank">' . esc_html__( 'Wikimedia Commons', 'cross-source-fact-check' ) . '</a>' : esc_html__( 'Wikimedia Commons', 'cross-source-fact-check' );
		/* translators: 1: author, 2: licence with link, 3: Wikimedia Commons with link */
		return sprintf( __( 'Symbolbild. Foto: %1$s, %2$s, via %3$s', 'cross-source-fact-check' ), $author, $license_html, $page_html );
	}

	/**
	 * Prompt for the AI image: only the neutral scene the language model described
	 * (never the headline, so names cannot pull the picture towards a person), the
	 * place as a typical but unspecific setting, and positive instructions.
	 *
	 * @param string $scene Neutral scene description (English).
	 * @param string $place Place of the event, may be empty.
	 */
	public static function ai_prompt( string $scene, string $place = '' ): string {
		$scene = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $scene ) ) );
		$place = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $place ) ) );
		return 'Photorealistic editorial photo, natural light, documentary style. Subject: ' . $scene . '. '
			. ( '' !== $place ? 'Setting: typical surroundings of ' . $place . ', as an ordinary unspecific place without recognisable landmarks, showing the type of place and never a likeness of a concrete building. ' : '' )
			. 'Show only objects, buildings, vehicles or landscape in an empty scene, without any person, face or crowd, without text, logos or flags.';
	}

	/**
	 * Words that make a topic unsuitable for an AI image, on top of the
	 * judgement of the language model: violence, victims, the dead and minors.
	 */
	public const TOPIC_BLOCK = '/(*UCP)\b(missbrauch\w*|vergewaltig\w*|mord\w*|ermordet|tote[nr]?|todesopfer|opfer|getötet|erschossen|schüsse|anschlag|attentat|terror\w*|amok\w*|geisel\w*|folter\w*|selbstmord|suizid\w*|(?:straf|mord|gerichts|schau)prozess\w*|prozess\s+gegen|killed|dead(?!\s+(?:end|line|heat|sea))|victims?|abuse|murder\w*|shooting|(?:armed|knife|terror\w*|gun|bomb|rocket|missile|drone|mass)\s+attacks?|attacks?\s+on\s+(?:civilians|police|soldiers|school))\b/iu';

	/**
	 * Suspects: a neutral picture of the topic stays allowed, a picture of the
	 * suspect never (see person_image_allowed()).
	 */
	public const SUSPECT_TOPIC = '/(*UCP)\b(tatverdächtig\w*|verdächtig\w*|suspect\w*)\b/iu';

	/**
	 * Editorial list of public roles: each entry is one role the check may name
	 * (public_person() reads "image_sensitivity"). An entry counts only with a
	 * reason and the approval of the management; the editorial team maintains the
	 * list through the filter "factchecker_public_roles". There is no way to make
	 * a private person public, and victims, suspects and minors never are.
	 *
	 * @var array<string,array{role:string,reason:string,approved:bool}>
	 */
	public const PUBLIC_ROLES = array(
		'public_office'       => array(
			'role'     => 'office',
			'reason'   => 'Amt: öffentliches Amt mit Verantwortung gegenüber der Allgemeinheit.',
			'approved' => true,
		),
		'public_spokesperson' => array(
			'role'     => 'spokesperson',
			'reason'   => 'Sprecher: benannte Sprecherin oder benannter Sprecher einer Behörde oder eines Unternehmens.',
			'approved' => true,
		),
		'public_mandate'      => array(
			'role'     => 'mandate',
			'reason'   => 'Mandat: gewähltes politisches Mandat.',
			'approved' => true,
		),
	);

	/**
	 * Public roles as the editorial team maintains them.
	 *
	 * @return array<string,array{role:string,reason:string,approved:bool}>
	 */
	public static function public_roles(): array {
		$roles = apply_filters( 'factchecker_public_roles', self::PUBLIC_ROLES );
		return is_array( $roles ) ? $roles : array();
	}

	/**
	 * Whether the public person rule runs at all. Off by default. It only runs
	 * when the switch is on AND a documented legal review (right to one's own
	 * image, GDPR) is recorded: the switch alone enables nothing, and there is
	 * no other function that turns the rule on (#372, Peter 23.12.2026). While
	 * the rule is off, every person topic behaves as before.
	 */
	public static function public_person_rule(): bool {
		$review = get_option( self::PERSON_REVIEW_OPTION, '' );
		if ( ! is_string( $review ) || '' === trim( $review ) ) {
			return false;
		}
		return (bool) apply_filters( 'factchecker_public_person_rule', (bool) get_option( self::PERSON_RULE_OPTION, false ) );
	}

	/**
	 * Whether the check named a public person: a public role from the editorial
	 * list with a reason and the approval of the management, and only while the
	 * rule is switched on. Everything else, including every unclear case, is not
	 * public.
	 *
	 * @param string $sensitivity Briefing verdict (image_sensitivity).
	 */
	public static function public_person( string $sensitivity ): bool {
		if ( ! self::public_person_rule() || ! Checker::public_role( $sensitivity ) ) {
			return false;
		}
		$entry = self::public_roles()[ $sensitivity ] ?? null;
		return is_array( $entry ) && ! empty( $entry['approved'] ) && '' !== trim( (string) ( $entry['reason'] ?? '' ) );
	}

	/**
	 * Whether a picture rule names a person, public or not. Such a topic keeps the
	 * strict handling of 1.17.1 while the public person rule is off.
	 *
	 * @param string $sensitivity Briefing verdict (image_sensitivity).
	 */
	public static function person_sensitivity( string $sensitivity ): bool {
		return 'people' === $sensitivity || Checker::public_role( $sensitivity );
	}

	/**
	 * Whether a topic may carry a picture of the person in it. Never for victims,
	 * suspects, minors, missing persons or private persons; only for a public
	 * person from the approved editorial list.
	 *
	 * @param array<string,mixed> $details Stored check details.
	 * @param string              $title   Headline.
	 */
	public static function person_image_allowed( array $details, string $title = '' ): bool {
		if ( '' !== $title && ( self::person_topic( $title ) || preg_match( self::TOPIC_BLOCK, $title ) || preg_match( self::SUSPECT_TOPIC, $title ) ) ) {
			return false;
		}
		return self::public_person( (string) ( $details['image_sensitivity'] ?? 'none' ) );
	}

	/**
	 * Minors and missing persons: no picture of the person, only a neutral place picture when the place is known.
	 */
	public const PERSON_TOPIC = '/(*UCP)\b(kinder|kind(?!\s+of\b)|minderjährig\w*|jugendliche[rn]?|schüler\w*|child\w*|minors?|vermisst\w*|vermissung\w*|\d{1,2}[- ]?jährig\w*)\b/iu';

	/**
	 * Whether the topic may get an AI image at all.
	 *
	 * @param string $title       Headline.
	 * @param string $scene       Scene the model described.
	 * @param bool   $ok          The model\'s own verdict (image_ok).
	 * @param string $sensitivity Briefing verdict (image_sensitivity); violence only gets the neutral place picture.
	 * @param string $kind        Briefing kind (image_kind); "none" no longer rules the topic out.
	 * @param bool   $place_scene neutral_scene() made a place picture.
	 */
	public static function topic_suitable( string $title, string $scene, bool $ok, string $sensitivity = 'none', string $kind = '', bool $place_scene = false ): bool {
		if ( '' === trim( $scene ) ) {
			return false;
		}
		// Violence and people only with a neutral picture of the place (see neutral_scene()); the model's "no" is then not decisive.
		if ( 'violence' === $sensitivity && ! $place_scene ) {
			return false;
		}
		// Only a briefing that names no kind at all loses the model's "no"; people keep it.
		if ( ! $place_scene && 'violence' !== $sensitivity && ! $ok && ! ( 'none' === $kind && 'none' === $sensitivity ) ) {
			return false;
		}
		if ( preg_match( self::TOPIC_BLOCK, $title ) ) {
			return false;
		}
		// Minors and missing persons: a place picture only, and only when neutral_scene() made one.
		if ( ! $place_scene && self::person_topic( $title ) ) {
			return false;
		}
		if ( preg_match( '/(*UCP)\b(man|men|woman|women|person|people|crowd|child|children|boy|girl|face|faces|portrait|soldier|police officer|president|minister)\b/iu', $scene ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Whether a person clicked past the topic filter may get an AI image: only the
	 * softer reasons (model's "no", people words in the scene) can be overruled.
	 * Violence and victims, minors, missing persons, public persons and portraits
	 * never can: the AI never shows a real person.
	 *
	 * @param string $title       Headline.
	 * @param string $scene       Scene in use.
	 * @param string $sensitivity Briefing sensitivity.
	 */
	public static function overridable( string $title, string $scene, string $sensitivity ): bool {
		return '' !== trim( $scene ) && ! self::person_sensitivity( $sensitivity ) && 'violence' !== $sensitivity && ! self::person_topic( $title ) && ! preg_match( self::TOPIC_BLOCK, $title );
	}

	/**
	 * Whether the title is about minors or a missing person (no picture of that person, ever).
	 *
	 * @param string $title Headline.
	 */
	public static function person_topic( string $title ): bool {
		return (bool) preg_match( self::PERSON_TOPIC, $title ) || (bool) preg_match( '/(*UCP)\b\d{1,2}[- ]?jährig\w*/iu', $title );
	}

	/**
	 * Whether a sensitive topic may keep the neutral place picture although
	 * restricted() blocks it as a whole: minors and missing persons (see
	 * neutral_scene()), and violence with a known place whose headline names no
	 * victims or dead (topic_suitable()). People topics never get one.
	 *
	 * @param array<string,mixed>            $details  Stored check details.
	 * @param string                         $title    Headline.
	 * @param array{scene:string,place:bool} $neutral  Result of neutral_scene().
	 * @param bool                           $suitable Result of topic_suitable().
	 */
	public static function place_only( array $details, string $title, array $neutral, bool $suitable ): bool {
		if ( empty( $neutral['place'] ) || ! $suitable ) {
			return false;
		}
		return self::person_topic( $title ) || 'violence' === (string) ( $details['image_sensitivity'] ?? 'none' );
	}

	/**
	 * Neutral scene for the AI image, derived when the briefing leaves it empty or
	 * names the scene of the incident.
	 *
	 * Violence and topics without a recognisable kind get a picture of the place
	 * only (no damage, no people, no event); people topics never get one.
	 * Minors and missing persons get the town only: the scene of the briefing may
	 * name the street or the building of the incident, so it is never used.
	 *
	 * @param array<string,mixed> $details Stored check details.
	 * @param string              $title   Headline.
	 * @return array{scene:string,place:bool} Scene ('' when none is allowed) and whether it is a place picture.
	 */
	public static function neutral_scene( array $details, string $title = '' ): array {
		$place       = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) ( $details['place'] ?? '' ) ) ) );
		$sensitivity = (string) ( $details['image_sensitivity'] ?? 'none' );
		if ( self::person_topic( $title ) ) {
			return '' === $place
				? array(
					'scene' => '',
					'place' => false,
				)
				: array(
					'scene' => self::town_scene( $place ),
					'place' => true,
				);
		}
		$scene = trim( (string) ( $details['image_scene'] ?? '' ) );
		if ( '' !== $scene ) {
			return array(
				'scene' => $scene,
				'place' => false,
			);
		}
		if ( self::person_sensitivity( $sensitivity ) && ! self::public_person( $sensitivity ) ) {
			// Portraits and persons stay out; a switched-off rule keeps the strict handling.
			return array(
				'scene' => '',
				'place' => false,
			);
		}
		if ( '' !== $place ) {
			return array(
				'scene' => 'typical daytime view of ' . $place . ', an ordinary street or landscape without recognisable landmarks, undamaged and empty of any figures',
				'place' => true,
			);
		}
		if ( 'violence' === (string) ( $details['image_sensitivity'] ?? 'none' ) ) {
			return array(
				'scene' => '',
				'place' => false,
			);
		}
		return array(
			'scene' => 'exterior of an ordinary administration building in daylight, empty of any figures, without text',
			'place' => false,
		);
	}

	/**
	 * Neutral town view for a minor or a missing person: the town only, never the
	 * street or the building of the incident.
	 *
	 * @param string $place City or town of the event.
	 */
	private static function town_scene( string $place ): string {
		return 'typical daytime townscape of ' . $place . ', an ordinary place without recognisable landmarks, undamaged and empty of any figures, never the street or the building of the incident';
	}

	/**
	 * Image connections that may run now (active, key, limit left), main provider first.
	 *
	 * @return Connection[]
	 */
	public static function usable(): array {
		return array_values( array_filter( Repository::for_purpose( 'image' ), static fn( Connection $c ): bool => null === Gate::check( $c, 0.0 ) ) );
	}

	/**
	 * Whether AI images can be made now: an image connection with key and a limit with room left.
	 */
	public static function ai_ready(): bool {
		return (bool) self::usable();
	}

	/**
	 * Sets the featured image of a post when it has none of its own.
	 *
	 * @param int  $post_id  Post id.
	 * @param int  $event_id Event id.
	 * @param bool $force    Repair run: ignore the pause between tries.
	 * @param bool $allow_ai False: no AI image (free steps only).
	 */
	public static function ensure( int $post_id, int $event_id, bool $force = false, bool $allow_ai = true, bool $override = false ): void {
		$mode = self::mode();
		if ( 'none' === $mode ) {
			return;
		}
		$current = (int) get_post_thumbnail_id( $post_id );
		$ours    = $current > 0 && '' !== (string) get_post_meta( $current, self::META, true );
		if ( $current && ! self::is_default( $current ) && ! ( 'default' === $mode && $ours ) ) {
			// An image set by hand is never replaced. Our own image only gives way to the default image.
			return;
		}
		if ( 'default' === $mode ) {
			$default = self::default_id();
			if ( $default > 0 && $current !== $default ) {
				set_post_thumbnail( $post_id, $default );
			}
			return;
		}
		$event = Store::event( $event_id );
		if ( ! $event ) {
			return;
		}
		$details = Store::check_details( array( (int) $event->check_id ) )[ (int) $event->check_id ] ?? array();
		$tried   = (int) get_post_meta( $post_id, '_fc_image_tried', true );
		// A first try before the check (breaking news) does not count once the check brought the scene description.
		$fresh = isset( $details['image_scene'] ) && ! get_post_meta( $post_id, '_fc_image_after_check', true );
		if ( ! $force && $tried && time() - $tried < self::RETRY_AFTER && ! $fresh ) {
			return;
		}
		// A run that started recently and never finished (timeout, crash) blocks parallel runs only briefly.
		$started = (int) get_post_meta( $post_id, '_fc_image_started', true );
		if ( ! $force && $started > $tried && time() - $started < self::LOCK_FOR ) {
			return;
		}
		update_post_meta( $post_id, '_fc_image_started', time() );
		$default = self::default_id();
		// The default image comes first, so the post never stays without an image while the slow steps run.
		if ( ! $current && $default > 0 ) {
			set_post_thumbnail( $post_id, $default );
			$current = $default;
		}
		$articles = Store::event_articles( $event_id );
		foreach ( $articles as $i => $row ) {
			$articles[ $i ]['secured'] = (int) $row['source_id'] && SourcePostType::is_secured( (int) $row['source_id'] );
		}
		$title = (string) get_the_title( $post_id );

		// No source photo of minors or missing persons: those rights and the person's rights are not ours to take.
		$person = self::person_topic( $title );
		$source = $person ? null : self::pick( $articles );
		$why    = array( 'source' => null !== $source ? '' : ( $person ? __( 'Person topic, no source image', 'cross-source-fact-check' ) : __( 'no approved source image', 'cross-source-fact-check' ) ) );

		$neutral  = self::neutral_scene( $details, $title );
		$scene    = $neutral['scene'];
		$suitable = self::topic_suitable( $title, $scene, ! empty( $details['image_ok'] ), (string) ( $details['image_sensitivity'] ?? 'none' ), (string) ( $details['image_kind'] ?? '' ), $neutral['place'] );
		if ( $override && ! $suitable ) {
			$suitable = self::overridable( $title, $scene, (string) ( $details['image_sensitivity'] ?? 'none' ) );
		}
		// Minors, missing persons and violence keep the neutral place picture in a sensitive topic: it shows no person and no damage.
		$place_only = self::place_only( $details, $title, $neutral, $suitable );
		$restricted = self::restricted( $details ) && ! $place_only;

		// A sensitive topic keeps its approved source image or the default image: the topic image is not looked up at all.
		$ai_able        = $allow_ai && ! $restricted && self::ai_ready() && Badge::available() && $suitable;
		$queries        = self::commons_queries( $details, $title );
		$focus          = $restricted ? null : self::focus_image( $post_id );
		$order          = self::order(
			self::mode(),
			array(
				'source'  => null !== $source,
				'commons' => (bool) $queries,
				'ai'      => $ai_able,
				'focus'   => null !== $focus,
			),
			$restricted
		);
		$why['commons'] = $queries ? '' : __( 'no search terms', 'cross-source-fact-check' );
		$why['ai']      = $ai_able ? '' : self::ai_reason( $allow_ai, $restricted, $suitable );
		$why['focus']   = $focus ? '' : ( $restricted ? __( 'sensitive topic', 'cross-source-fact-check' ) : __( 'no focus image', 'cross-source-fact-check' ) );
		$prompt         = $ai_able ? self::ai_prompt( $scene, (string) ( $details['place'] ?? '' ) ) : '';
		self::trace( $post_id, sprintf( 'order=%s mode=%s source=%s commons=%s ai_able=%s focus=%s default=%d current=%d', implode( '>', $order ) ?: 'default', self::mode(), $source ? 'yes' : 'no', $queries ? 'yes' : 'no', $ai_able ? 'yes' : 'no', $focus ? 'yes' : 'no', $default, $current ) );
		$id = 0;
		foreach ( $order as $stage ) {
			if ( 'source' === $stage && $source ) {
				$id = self::sideload( self::download( $source['url'] ), $post_id, $source['url'], $title );
				if ( $id ) {
					self::mark( $id, 'source', $title, (string) $event->rating, $source['publisher'], $source['page'] );
					break;
				}
				$why['source'] = __( 'download failed', 'cross-source-fact-check' );
				self::trace( $post_id, 'source image failed, next stage' );
			}
			if ( 'commons' === $stage ) {
				$hit = Commons::find( $queries );
				if ( ! $hit ) {
					$why['commons'] = __( 'no Commons hit', 'cross-source-fact-check' );
				}
				if ( $hit ) {
					$id = self::sideload( self::download( $hit['url'] ), $post_id, $hit['url'], $title );
					if ( $id ) {
						self::mark(
							$id,
							'commons',
							$title,
							(string) $event->rating,
							'Wikimedia Commons',
							$hit['page'],
							'',
							'',
							array(
								'_fc_image_author'      => $hit['author'],
								'_fc_image_license'     => $hit['license'],
								'_fc_image_license_url' => $hit['license_url'],
								'_fc_image_title'       => $hit['title'],
							)
						);
						break;
					}
					$why['commons'] = __( 'download failed', 'cross-source-fact-check' );
					self::trace( $post_id, 'Commons image failed, next stage' );
				}
			}
			if ( 'ai' === $stage ) {
				$made = self::generate( $scene, (string) ( $details['place'] ?? '' ) );
				$id   = $made ? self::sideload( $made['file'], $post_id, 'ki-illustration.png', $title ) : 0;
				if ( $id ) {
					self::mark( $id, 'ai', $title, (string) $event->rating, '', '', $made['provider'], $made['model'] );
					break;
				}
				$why['ai'] = __( 'AI image failed', 'cross-source-fact-check' );
				self::trace( $post_id, 'AI image failed, next stage' );
			}
			if ( 'focus' === $stage && $focus ) {
				$id = self::sideload( self::download( $focus['url'] ), $post_id, $focus['url'], $title );
				if ( $id ) {
					self::mark( $id, 'focus', $title, (string) $event->rating, $focus['term'], $focus['page'], '', '', array( '_fc_image_source_url' => esc_url_raw( $focus['url'] ) ) );
					break;
				}
				$why['focus'] = __( 'download failed', 'cross-source-fact-check' );
				self::trace( $post_id, 'focus image failed, next stage' );
			}
		}
		if ( $id ) {
			set_post_thumbnail( $post_id, $id ); // Replaces the default image.
			self::trace( $post_id, 'image set: ' . $id );
		} else {
			self::trace( $post_id, 'no better image, keeping ' . ( $default ? 'the default image' : 'no image' ) );
		}
		// Noted only now: a run that died above is tried again soon instead of after 12 hours.
		update_post_meta( $post_id, '_fc_image_tried', time() );
		self::remember(
			$post_id,
			array(
				'at'      => time(),
				'mode'    => self::mode(),
				'order'   => $order,
				'chosen'  => $id ? (string) get_post_meta( $id, self::META, true ) : ( $default ? 'default' : 'none' ),
				'reasons' => $why,
				'prompt'  => $prompt,
			)
		);
		if ( isset( $details['image_scene'] ) ) {
			update_post_meta( $post_id, '_fc_image_after_check', 1 );
		}
	}

	/**
	 * Why no AI image is made: the first rule that rules it out.
	 */
	private static function ai_reason( bool $allow_ai, bool $restricted, bool $suitable ): string {
		if ( ! $allow_ai ) {
			return __( 'AI images off in this run', 'cross-source-fact-check' );
		}
		if ( $restricted ) {
			return __( 'sensitive topic', 'cross-source-fact-check' );
		}
		if ( ! $suitable ) {
			return __( 'topic not suitable for an AI image', 'cross-source-fact-check' );
		}
		if ( ! self::ai_ready() ) {
			return __( 'no image connection with key and limit left', 'cross-source-fact-check' );
		}
		return __( 'badge not available', 'cross-source-fact-check' );
	}

	/**
	 * Keeps the decision of the last image run of a post for the backend.
	 *
	 * @param int                 $post_id  Post id.
	 * @param array<string,mixed> $decision Stages, reasons, prompt and the image taken.
	 */
	private static function remember( int $post_id, array $decision ): void {
		update_post_meta( $post_id, self::DECISION_META, $decision );
	}

	/**
	 * Decision of the last image run of a post, or an empty array.
	 *
	 * @param int $post_id Post id.
	 * @return array<string,mixed>
	 */
	public static function decision( int $post_id ): array {
		$decision = get_post_meta( $post_id, self::DECISION_META, true );
		return is_array( $decision ) ? $decision : array();
	}

	/**
	 * Status of each stage of a recorded run: taken, the reason it was skipped, or not reached.
	 *
	 * @param array<string,mixed> $decision Decision as stored.
	 * @return array<string,string>
	 */
	public static function decision_table( array $decision ): array {
		$chosen = (string) ( $decision['chosen'] ?? '' );
		$order  = (array) ( $decision['order'] ?? array() );
		$why    = (array) ( $decision['reasons'] ?? array() );
		$out    = array();
		foreach ( self::stage_keys() as $stage ) {
			if ( $chosen === $stage ) {
				$status = __( 'taken', 'cross-source-fact-check' );
			} elseif ( ! empty( $why[ $stage ] ) ) {
				$status = (string) $why[ $stage ];
			} elseif ( ! in_array( $stage, $order, true ) ) {
				$status = __( 'not in the list', 'cross-source-fact-check' );
			} else {
				$status = __( 'not reached', 'cross-source-fact-check' );
			}
			$out[ $stage ] = $status;
		}
		return $out;
	}

	/**
	 * Search terms for Commons, or none for people without a public role and for
	 * violence topics. A public person may be searched by name; with a title the
	 * protected groups (victims, suspects, minors, missing persons) stay excluded.
	 *
	 * @param array<string,mixed> $details Stored check details.
	 * @param string              $title   Headline.
	 * @return string[]
	 */
	public static function commons_queries( array $details, string $title = '' ): array {
		$sensitivity = (string) ( $details['image_sensitivity'] ?? 'none' );
		if ( 'none' !== $sensitivity && ! self::public_person( $sensitivity ) ) {
			return array();
		}
		if ( self::public_person( $sensitivity ) && '' !== $title && ! self::person_image_allowed( $details, $title ) ) {
			return array();
		}
		$queries = array();
		foreach ( (array) ( $details['image_query'] ?? array() ) as $query ) {
			$query = trim( (string) $query );
			if ( '' !== $query && ! in_array( $query, $queries, true ) ) {
				$queries[] = $query;
			}
		}
		return array_slice( $queries, 0, 3 );
	}

	/**
	 * Whether Commons has a usable hit for the search terms: the preview counts a
	 * Commons image only then (see route()); otherwise the post falls to the AI
	 * image, as the apply step does.
	 *
	 * @param string[]      $queries Up to three search terms.
	 * @param callable|null $search  Search used; default Commons::search().
	 */
	public static function commons_hit( array $queries, ?callable $search = null ): bool {
		$search = $search ?? static fn( string $query ): array => Commons::search( $query );
		foreach ( array_slice( array_values( array_filter( array_map( 'strval', $queries ) ) ), 0, 3 ) as $query ) {
			if ( '' !== trim( $query ) && $search( $query ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The way an image would be found for a post, without changing anything (preview of the repair).
	 *
	 * @param int $event_id Event id.
	 * @param int $post_id  Post id.
	 * @return array{plan:string,topic_blocked:bool}|null Plan (source, commons, ai, default, none) and whether the topic filter ruled out a stage; null when the event is unknown.
	 */
	public static function route( int $post_id, int $event_id ): ?array {
		$event = Store::event( $event_id );
		if ( ! $event ) {
			return null;
		}
		$details  = Store::check_details( array( (int) $event->check_id ) )[ (int) $event->check_id ] ?? array();
		$articles = Store::event_articles( $event_id );
		foreach ( $articles as $i => $row ) {
			$articles[ $i ]['secured'] = (int) $row['source_id'] && SourcePostType::is_secured( (int) $row['source_id'] );
		}
		$title    = (string) get_the_title( $post_id );
		$neutral  = self::neutral_scene( $details, $title );
		$scene    = $neutral['scene'];
		$suitable = self::topic_suitable( $title, $scene, ! empty( $details['image_ok'] ), (string) ( $details['image_sensitivity'] ?? 'none' ), (string) ( $details['image_kind'] ?? '' ), $neutral['place'] );
		// Minors, missing persons and violence keep the neutral place picture in a sensitive topic: it shows no person and no damage.
		$place_only = self::place_only( $details, $title, $neutral, $suitable );
		$restricted = self::restricted( $details ) && ! $place_only;
		$ai_able    = ! $restricted && self::ai_ready() && Badge::available() && $suitable;
		$source     = ! self::person_topic( $title ) && null !== self::pick( $articles );
		$queries    = self::commons_queries( $details, $title );
		$commons    = self::commons_hit( $queries );
		$focus      = ! $restricted && null !== self::focus_image( $post_id );
		$plan       = self::plan( self::mode(), $source, $ai_able, self::default_id() > 0, $commons, $restricted, $focus );
		return array(
			'plan'          => $plan,
			'topic_blocked' => ! $suitable && ! $source && ! $commons,
		);
	}

	/**
	 * Writes one line about the image of a post to the server log.
	 *
	 * @param int    $post_id Post id.
	 * @param string $message Message.
	 */
	public static function trace( int $post_id, string $message ): void {
		error_log( 'factchecker images: post ' . $post_id . ': ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- diagnosis line for the server log.
	}

	/**
	 * Remembers the last failure of the AI image service (shown in the settings); '' clears it.
	 *
	 * @param string $message Message.
	 */
	public static function log_error( string $message ): void {
		if ( '' === $message ) {
			delete_option( self::ERROR_OPTION );
			return;
		}
		update_option(
			self::ERROR_OPTION,
			array(
				'at'      => time(),
				'message' => mb_substr( $message, 0, 500 ),
			),
			false
		);
	}

	/**
	 * Downloads a source image to a temporary file; checks size and type.
	 *
	 * @param string $url Image URL.
	 * @return string Temporary file or "".
	 */
	private static function download( string $url ): string {
		if ( ! Url::allowed( $url, true ) ) {
			return '';
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = download_url( $url, 15 );
		if ( is_wp_error( $tmp ) ) {
			return '';
		}
		$info = @getimagesize( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid files are rejected below.
		if ( ! $info || ! in_array( $info[2], array( IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF ), true ) || filesize( $tmp ) > self::MAX_BYTES || $info[0] < self::MIN_WIDTH ) {
			wp_delete_file( $tmp );
			return '';
		}
		return $tmp;
	}

	/**
	 * Makes an AI image: the main image connection first, then the fallbacks in their order.
	 *
	 * @param string $scene Neutral scene description.
	 * @param string $place Place of the event.
	 * @return array{file:string,provider:string,model:string}|null Temporary file and who made it, null when none worked.
	 */
	private static function generate( string $scene, string $place ): ?array {
		self::log_error( '' );
		$prompt = self::ai_prompt( $scene, $place );
		$errors = array();
		foreach ( self::usable() as $c ) {
			$class = Repository::drivers()[ $c->driver ] ?? null;
			if ( ! in_array( $class, array( Fal::class, OpenAIImage::class ), true ) ) {
				continue;
			}
			try {
				$estimate = Fal::class === $class ? Fal::estimate( $c ) : OpenAIImage::PRICE;
				$result   = Gate::call( $c, static fn( Connection $x ): array => $class::generate( $x, $prompt ), $estimate );
				$file     = self::result_file( $result );
			} catch ( \Throwable $e ) {
				$errors[] = $c->label . ': ' . \Factchecker\Connections\Secrets::mask( $e->getMessage(), $c );
				continue;
			}
			if ( '' !== $file && ! Badge::apply( $file, Badge::label( \Factchecker\Lang\Target::code() ) ) ) {
				wp_delete_file( $file );
				$errors[] = $c->label . ': ' . __( 'The AI mark could not be added to the image.', 'cross-source-fact-check' );
				continue; // Never an AI image without its mark.
			}
			if ( '' !== $file ) {
				return array(
					'file'     => $file,
					'provider' => $c->driver,
					'model'    => (string) ( $result['model'] ?? '' ),
				);
			}
			$errors[] = $c->label . ': ' . __( 'The image service returned no usable image.', 'cross-source-fact-check' );
		}
		if ( $errors ) {
			self::log_error( implode( ' | ', $errors ) );
		}
		return null;
	}

	/**
	 * Turns a driver result (image address or base64 data) into a checked temporary file.
	 *
	 * @param array<string,string> $result url or b64.
	 * @return string Temporary file or "".
	 */
	private static function result_file( array $result ): string {
		if ( ! empty( $result['url'] ) ) {
			return self::download( (string) $result['url'] );
		}
		$raw = base64_decode( (string) ( $result['b64'] ?? '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- image data from the API.
		if ( false === $raw || '' === $raw || strlen( $raw ) > 15000000 ) {
			return '';
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( 'fc-ai.png' );
		if ( ! $tmp || false === file_put_contents( $tmp, $raw ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- temporary file.
			return '';
		}
		return $tmp;
	}

	/**
	 * Moves a temporary file into the media library.
	 *
	 * @param string $tmp     Temporary file ("" = nothing).
	 * @param int    $post_id Parent post.
	 * @param string $name    File name or URL it comes from.
	 * @param string $title   Title of the attachment.
	 * @return int Attachment id or 0.
	 */
	private static function sideload( string $tmp, int $post_id, string $name, string $title ): int {
		if ( '' === $tmp ) {
			return 0;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$file = basename( (string) wp_parse_url( $name, PHP_URL_PATH ) );
		$file = '' === $file || ! preg_match( '/\.(jpe?g|png|webp|gif)$/i', $file ) ? 'factchecker-' . $post_id . '.jpg' : $file;
		$id   = media_handle_sideload(
			array(
				'name'     => sanitize_file_name( $file ),
				'tmp_name' => $tmp,
			),
			$post_id,
			$title
		);
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			return 0;
		}
		return (int) $id;
	}

	/**
	 * Marks an attachment as made by the plugin and sets alt text and caption.
	 *
	 * @param int                  $id        Attachment id.
	 * @param string               $kind      source, commons, ai or focus.
	 * @param string               $title     Headline.
	 * @param string               $rating    Rating key.
	 * @param string               $publisher Publisher.
	 * @param string               $page      Page the image comes from.
	 * @param string               $provider  Image connection driver (AI images).
	 * @param string               $model     Model (AI images).
	 * @param array<string,string> $extra     Further meta values (Commons author, licence and file title).
	 */
	private static function mark( int $id, string $kind, string $title, string $rating, string $publisher, string $page, string $provider = '', string $model = '', array $extra = array() ): void {
		update_post_meta( $id, self::META, $kind );
		update_post_meta( $id, '_fc_image_publisher', $publisher );
		update_post_meta( $id, '_fc_image_page', esc_url_raw( $page ) );
		foreach ( $extra as $key => $value ) {
			update_post_meta( $id, $key, $value );
		}
		if ( '' !== $provider ) {
			update_post_meta( $id, '_fc_image_provider', $provider );
			update_post_meta( $id, '_fc_image_model', $model );
		}
		update_post_meta( $id, '_wp_attachment_image_alt', self::alt( $title, $rating, $kind ) );
		wp_update_post(
			array(
				'ID'           => $id,
				'post_excerpt' => 'commons' === $kind ? self::commons_caption( (string) ( $extra['_fc_image_author'] ?? '' ), (string) ( $extra['_fc_image_license'] ?? '' ) ) : self::caption( $kind, $publisher ),
			)
		);
	}

	/**
	 * Adds the credit below the featured image of our images.
	 *
	 * @param string $html      Image HTML.
	 * @param int    $post_id   Post id.
	 * @param int    $thumb_id  Attachment id.
	 * @return string
	 */
	public static function credit( string $html, int $post_id, int $thumb_id ): string {
		$kind = (string) get_post_meta( $thumb_id, self::META, true );
		if ( '' === $html || '' === $kind ) {
			return $html;
		}
		if ( 'commons' === $kind ) {
			$author  = (string) get_post_meta( $thumb_id, '_fc_image_author', true );
			$caption = is_singular()
				? self::commons_credit_html(
					array(
						'author'      => $author,
						'license'     => (string) get_post_meta( $thumb_id, '_fc_image_license', true ),
						'license_url' => (string) get_post_meta( $thumb_id, '_fc_image_license_url', true ),
						'page'        => (string) get_post_meta( $thumb_id, '_fc_image_page', true ),
					)
				)
				: esc_html( self::commons_short( $author ) );
		} else {
			$caption = is_singular() ? self::caption( $kind, (string) get_post_meta( $thumb_id, '_fc_image_publisher', true ) ) : self::caption_short( $kind, (string) get_post_meta( $thumb_id, '_fc_image_publisher', true ) );
			$caption = esc_html( $caption );
		}
		return '' === $caption ? $html : $html . '<span class="fc-image-credit" style="display:block;font-size:.8em;opacity:.8">' . $caption . '</span>';
	}

	/**
	 * On the public site our images get their credit only once, from credit(),
	 * in the language of the site: themes that print the stored caption of the
	 * featured image would show it twice. Admin and REST keep the caption.
	 *
	 * @param string|false $caption Stored caption.
	 * @param int          $id      Attachment id.
	 * @return string|false
	 */
	public static function hide_stored_caption( $caption, $id ) {
		if ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || '' === (string) get_post_meta( (int) $id, self::META, true ) ) {
			return $caption;
		}
		return '';
	}

	/**
	 * Deletes the images the plugin created for a post that is deleted.
	 *
	 * @param int $post_id Post id.
	 */
	public static function cleanup( int $post_id ): void {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'post_parent'    => $post_id,
				'posts_per_page' => 5,
				'fields'         => 'ids',
				'meta_key'       => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- few attachments of one post.
			)
		);
		foreach ( $ids as $id ) {
			wp_delete_attachment( (int) $id, true );
		}
	}

	/**
	 * URL of the featured image of a post, for markup ("" if none).
	 *
	 * @param int $post_id Post id.
	 */
	public static function url( int $post_id ): string {
		return (string) ( get_the_post_thumbnail_url( $post_id, 'large' ) ?: '' );
	}
}
