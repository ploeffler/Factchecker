<?php
/**
 * Featured images of event posts. Default: the image of a source, with
 * credit. Fallback: a photorealistic AI illustration, clearly marked as
 * AI-generated and never showing real people or events. A featured image set
 * by hand is never replaced.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish;

use Factchecker\Check\Rating;
use Factchecker\Connections\Connection;
use Factchecker\Connections\Gate;
use Factchecker\Connections\Repository;
use Factchecker\Data\Store;
use Factchecker\Fetch\Url;
use Factchecker\Publish\Image\Fal;
use Factchecker\Publish\Image\OpenAIImage;
use Factchecker\Sources\SourcePostType;

defined( 'ABSPATH' ) || exit;

/**
 * Chooses, downloads and marks the featured image of a post.
 */
final class Images {

	public const MODE_OPTION    = 'factchecker_image_mode';
	public const AI_DAY_OPTION  = 'factchecker_image_ai_per_day'; // Only read when old settings are taken over.
	public const DEFAULT_OPTION = 'factchecker_image_default';
	public const ERROR_OPTION   = 'factchecker_image_last_error';
	public const META           = '_fc_image';
	private const MAX_BYTES     = 5000000;
	private const RETRY_AFTER   = 12 * HOUR_IN_SECONDS;

	/**
	 * Modes.
	 *
	 * @return array<string,string>
	 */
	public static function modes(): array {
		return array(
			'ai_first'  => __( 'AI illustration first, otherwise the image of a source', 'cross-source-fact-check' ),
			'source_ai' => __( 'image of a source, otherwise an AI illustration', 'cross-source-fact-check' ),
			'source'    => __( 'image of a source only', 'cross-source-fact-check' ),
			'off'       => __( 'no featured images', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Configured mode.
	 */
	public static function mode(): string {
		$mode = (string) get_option( self::MODE_OPTION, 'source_ai' );
		return isset( self::modes()[ $mode ] ) ? $mode : 'source_ai';
	}

	/**
	 * Hooks display and cleanup.
	 */
	public static function register(): void {
		Fal::register();
		OpenAIImage::register();
		add_filter( 'post_thumbnail_html', array( self::class, 'credit' ), 10, 5 );
		add_filter( 'wp_get_attachment_caption', array( self::class, 'hide_stored_caption' ), 10, 2 );
		add_action( 'before_delete_post', array( self::class, 'cleanup' ) );
	}

	/**
	 * Which image to use.
	 *
	 * @param string $mode         Mode.
	 * @param bool   $has_source   A usable source image exists.
	 * @param bool   $ai_ready     AI images are possible (key and daily limit left).
	 * @param bool   $has_default  A default image is configured.
	 * @return string source, ai, default or none.
	 */
	public static function plan( string $mode, bool $has_source, bool $ai_ready, bool $has_default ): string {
		if ( 'off' === $mode ) {
			return 'none';
		}
		if ( 'ai_first' === $mode && $ai_ready ) {
			return 'ai';
		}
		if ( $has_source ) {
			return 'source';
		}
		if ( 'source_ai' === $mode && $ai_ready ) {
			return 'ai';
		}
		return $has_default ? 'default' : 'none';
	}

	/**
	 * Picks the image of a source: secured sources first, never from a
	 * source that opted out, only public https addresses.
	 *
	 * @param array<int,array<string,mixed>> $articles Article rows with image_url, publisher, source_id, url.
	 * @param callable|null                  $allowed  Whether a source id may provide images; default checks the source setting.
	 * @return array{url:string,publisher:string,page:string}|null
	 */
	public static function pick( array $articles, ?callable $allowed = null ): ?array {
		$allowed = $allowed ?? static fn( int $id ): bool => ! $id || ! get_post_meta( $id, 'fc_no_image', true );
		$best    = null;
		foreach ( $articles as $row ) {
			$image = (string) ( $row['image_url'] ?? '' );
			$id    = (int) ( $row['source_id'] ?? 0 );
			if ( '' === $image || ! str_starts_with( $image, 'https://' ) || ! $allowed( $id ) ) {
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
	 * Alternative text: headline, rating and, for AI images, the marking.
	 *
	 * @param string $title  Headline.
	 * @param string $rating Rating key ("" if none).
	 * @param string $kind   source, ai or default.
	 */
	public static function alt( string $title, string $rating, string $kind ): string {
		$text = $title . ( '' !== $rating ? ' – ' . Rating::label( $rating ) : '' );
		return 'ai' === $kind ? __( 'AI-generated illustration:', 'cross-source-fact-check' ) . ' ' . $text : $text;
	}

	/**
	 * Credit line.
	 *
	 * @param string $kind      source, ai or default.
	 * @param string $publisher Publisher of a source image.
	 */
	public static function caption( string $kind, string $publisher ): string {
		if ( 'ai' === $kind ) {
			return __( 'AI-generated illustration, not a photo of the event.', 'cross-source-fact-check' );
		}
		if ( 'source' === $kind ) {
			/* translators: %s: outlet */
			return sprintf( __( 'Image: %s (source image, copyright with the owner)', 'cross-source-fact-check' ), $publisher );
		}
		return '';
	}

	/**
	 * Prompt for the AI image: a generic, realistic scene, no real people,
	 * no recreation of the event, no text.
	 *
	 * @param string $headline Headline.
	 * @param string $ressort  Section.
	 */
	public static function ai_prompt( string $headline, string $ressort ): string {
		return 'Photorealistic editorial stock photo, natural light, documentary style, of a generic scene that fits this news topic: "' . wp_strip_all_tags( $headline ) . '"'
			. ( '' !== $ressort ? ' (section: ' . $ressort . ')' : '' )
			. '. Strict rules: no identifiable real people, no celebrities or politicians, no faces in close-up, do not recreate a specific real event or disaster, '
			. 'no text, no logos, no flags, no weapons or injured people. Show a neutral symbolic setting such as a street, building, landscape or objects.';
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
	 * @param int $post_id  Post id.
	 * @param int $event_id Event id.
	 */
	public static function ensure( int $post_id, int $event_id ): void {
		if ( 'off' === self::mode() ) {
			return;
		}
		$current = (int) get_post_thumbnail_id( $post_id );
		if ( $current ) {
			// Set by hand or already ours: leave it.
			return;
		}
		$tried = (int) get_post_meta( $post_id, '_fc_image_tried', true );
		if ( $tried && time() - $tried < self::RETRY_AFTER ) {
			return;
		}
		update_post_meta( $post_id, '_fc_image_tried', time() );
		$event = Store::event( $event_id );
		if ( ! $event ) {
			return;
		}
		$articles = Store::event_articles( $event_id );
		foreach ( $articles as $i => $row ) {
			$articles[ $i ]['secured'] = (int) $row['source_id'] && SourcePostType::is_secured( (int) $row['source_id'] );
		}
		$source  = self::pick( $articles );
		$default = (int) get_option( self::DEFAULT_OPTION, 0 );
		$plan    = self::plan( self::mode(), null !== $source, self::ai_ready(), $default > 0 && 'attachment' === get_post_type( $default ) );
		$title   = (string) get_the_title( $post_id );
		$id      = 0;
		if ( 'source' === $plan && $source ) {
			$id = self::sideload( self::download( $source['url'] ), $post_id, $source['url'], $title );
			if ( $id ) {
				self::mark( $id, 'source', $title, (string) $event->rating, $source['publisher'], $source['page'] );
			} elseif ( self::ai_ready() && in_array( self::mode(), array( 'source_ai', 'ai_first' ), true ) ) {
				$plan = 'ai';
			} else {
				$plan = $default ? 'default' : 'none';
			}
		}
		if ( 'ai' === $plan ) {
			$made = self::generate( $title, (string) ( Store::check_details( array( (int) $event->check_id ) )[ (int) $event->check_id ]['ressort'] ?? '' ) );
			$id   = $made ? self::sideload( $made['file'], $post_id, 'ki-illustration.png', $title ) : 0;
			if ( $id ) {
				self::mark( $id, 'ai', $title, (string) $event->rating, '', '', $made['provider'], $made['model'] );
			} else {
				$plan = $default ? 'default' : 'none';
			}
		}
		if ( 'default' === $plan ) {
			$id = $default;
		}
		if ( $id ) {
			set_post_thumbnail( $post_id, $id );
		}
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
		if ( ! $info || ! in_array( $info[2], array( IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF ), true ) || filesize( $tmp ) > self::MAX_BYTES || $info[0] < 400 ) {
			wp_delete_file( $tmp );
			return '';
		}
		return $tmp;
	}

	/**
	 * Makes an AI image: the main image connection first, then the fallbacks in their order.
	 *
	 * @param string $headline Headline.
	 * @param string $ressort  Section.
	 * @return array{file:string,provider:string,model:string}|null Temporary file and who made it, null when none worked.
	 */
	private static function generate( string $headline, string $ressort ): ?array {
		self::log_error( '' );
		$prompt = self::ai_prompt( $headline, $ressort );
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
	 * @param int    $id        Attachment id.
	 * @param string $kind      source or ai.
	 * @param string $title     Headline.
	 * @param string $rating    Rating key.
	 * @param string $publisher Publisher.
	 * @param string $page      Page the image comes from.
	 * @param string $provider  Image connection driver (AI images).
	 * @param string $model     Model (AI images).
	 */
	private static function mark( int $id, string $kind, string $title, string $rating, string $publisher, string $page, string $provider = '', string $model = '' ): void {
		update_post_meta( $id, self::META, $kind );
		update_post_meta( $id, '_fc_image_publisher', $publisher );
		update_post_meta( $id, '_fc_image_page', esc_url_raw( $page ) );
		if ( '' !== $provider ) {
			update_post_meta( $id, '_fc_image_provider', $provider );
			update_post_meta( $id, '_fc_image_model', $model );
		}
		update_post_meta( $id, '_wp_attachment_image_alt', self::alt( $title, $rating, $kind ) );
		wp_update_post(
			array(
				'ID'           => $id,
				'post_excerpt' => self::caption( $kind, $publisher ),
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
		$caption = self::caption( $kind, (string) get_post_meta( $thumb_id, '_fc_image_publisher', true ) );
		return '' === $caption ? $html : $html . '<span class="fc-image-credit" style="display:block;font-size:.8em;opacity:.8">' . esc_html( $caption ) . '</span>';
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
