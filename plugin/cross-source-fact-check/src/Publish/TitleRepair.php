<?php
/**
 * Repair task "Bring foreign-language titles into the target language". Preview
 * first, then apply: events without the title of a check whose headline is still in
 * another language get a translation (one small call each, within a limit per
 * click; click again to go on), and their posts are updated. Posts an editor
 * changed are left alone.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish;

use Factchecker\Breaking\Headline;
use Factchecker\Data\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Preview and apply of the title repair.
 */
final class TitleRepair {

	public const TASK      = 'titles';
	public const PER_CLICK = 20;

	/**
	 * Hooks the task into the repair list.
	 */
	public static function register(): void {
		add_filter( 'factchecker_repair_tasks', array( self::class, 'add_task' ) );
		add_filter(
			'factchecker_repair_run_' . self::TASK,
			static fn( $count, $apply ) => self::run( (bool) $apply ),
			10,
			2
		);
	}

	/**
	 * Repair task entry.
	 *
	 * @param array<string,array{label:string,text:string}> $tasks Tasks.
	 * @return array<string,array{label:string,text:string}>
	 */
	public static function add_task( array $tasks ): array {
		$tasks[ self::TASK ] = array(
			'label' => __( 'Bring foreign-language titles into the target language', 'cross-source-fact-check' ),
			'text'  => __( 'Finds events and posts whose title is still in the language of the source. Apply translates each headline once with a small call (up to 20 per click, click again to go on), removes ticker marks such as "++" and updates the posts. Posts you edited are skipped; titles of finished checks are not touched.', 'cross-source-fact-check' ),
		);
		return $tasks;
	}

	/**
	 * Events whose headline is foreign (and has no title of a check).
	 *
	 * @return array<int,array{event:object,articles:array<int,array<string,mixed>>}>
	 */
	public static function candidates(): array {
		$target = \Factchecker\Lang\Target::code();
		$out    = array();
		foreach ( Store::untitled_events() as $event ) {
			$articles = Store::event_articles( (int) $event->id );
			$headline = trim( (string) $event->headline );
			if ( '' === $headline || Headline::is_foreign( $headline, $articles, $target ) || Headline::clean( $headline ) !== $headline ) {
				if ( $articles ) {
					$out[] = array(
						'event'    => $event,
						'articles' => $articles,
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Runs the task.
	 *
	 * @param bool $apply False only counts.
	 * @return int Events (and with them posts) changed or that would change.
	 */
	public static function run( bool $apply ): int {
		$target = \Factchecker\Lang\Target::code();
		$todo   = self::candidates();
		if ( ! $apply ) {
			return count( $todo );
		}
		$calls     = 0;
		$translate = Headline::translator( $target, self::PER_CLICK, $calls );
		$changed   = 0;
		foreach ( $todo as $item ) {
			$event  = $item['event'];
			$result = Headline::localized( $item['articles'], $target, (string) $event->headline, $translate );
			if ( '' === $result['title'] ) {
				continue;
			}
			Store::save_event( (int) $event->id, array( 'headline' => mb_substr( $result['title'], 0, 1000 ) ) );
			++$changed;
			$post = (int) $event->post_id ? get_post( (int) $event->post_id ) : null;
			if ( $post && 'trash' !== $post->post_status && ! Repair::locked( $post ) ) {
				Publisher::publish_event( (int) $event->id );
			}
		}
		return $changed;
	}
}
