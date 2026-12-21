<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads new articles for requests Rivian has said are coming.
 *
 * When a news article (or blog post) is published, a cron job a minute
 * later asks Claude which open requests it confirms as planned, once per
 * article. Each match quotes the article and names who said it. Matches
 * wait on Requests → Release matches next to the release-note ones;
 * approving marks the request Planned with the article as its source.
 * Software update posts are left to ReleaseCheck.
 */
final class NewsCheck {

	public const EVENT     = 'riviantrackr_requests_news_check';
	public const META_DONE = '_rtr_news_checked';
	/** Only articles this new are read, so editing an old one costs nothing. */
	public const MAX_AGE = 14 * DAY_IN_SECONDS;

	public function __construct( private Notifier $notifier ) {}

	public function register_hooks(): void {
		add_action( 'save_post', [ $this, 'on_save' ], 30, 2 );
		add_action( self::EVENT, [ $this, 'run' ] );
	}

	/** @return string[] Post types that carry articles. */
	public static function post_types(): array {
		return (array) apply_filters( 'riviantrackr_requests_news_post_types', [ 'news', 'post' ] );
	}

	/** Whether an article should be read: new enough and not read yet. Pure. */
	public static function due( int $published_gmt, int $now, bool $checked, bool $is_update ): bool {
		return ! $checked && ! $is_update && $published_gmt > 0 && $now - $published_gmt <= self::MAX_AGE;
	}

	/**
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 */
	public function on_save( $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, self::post_types(), true ) || 'publish' !== $post->post_status || wp_is_post_revision( (int) $post_id ) ) {
			return;
		}
		if ( ! self::due( (int) strtotime( $post->post_date_gmt . ' UTC' ), time(), (bool) get_post_meta( (int) $post_id, self::META_DONE, true ), false ) ) {
			return;
		}
		$args = [ (int) $post_id ];
		if ( ! wp_next_scheduled( self::EVENT, $args ) ) {
			wp_schedule_single_event( time() + 60, self::EVENT, $args );
		}
	}

	public function run( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || ! Claude::available() ) {
			return;
		}
		// rivian-software-updates saves its flag after the post, so check it here.
		$is_update = (bool) get_post_meta( $post_id, '_rsu_is_update', true );
		if ( ! self::due( (int) strtotime( $post->post_date_gmt . ' UTC' ), time(), (bool) get_post_meta( $post_id, self::META_DONE, true ), $is_update ) ) {
			return;
		}
		$text = ReleaseCheck::html_to_lines( (string) $post->post_content, 40000 );
		$open = array_values( array_filter( Requests::index(), static fn( array $i ): bool => 'open' === $i['status'] ) );
		if ( '' === $text || [] === $open ) {
			return;
		}
		update_post_meta( $post_id, self::META_DONE, time() );

		$allowed  = array_map( static fn( array $i ): int => (int) $i['id'], $open );
		$response = Claude::send( Claude::news_body( (string) $post->post_title, $text, $open ), 120 );
		$matches  = is_wp_error( $response ) ? $response : Claude::parse_news( $response, $allowed, $text );
		if ( is_wp_error( $matches ) ) {
			delete_post_meta( $post_id, self::META_DONE ); // Try again on the next save.
			return;
		}

		$existing = ReleaseCheck::suggestions( $post_id );
		$known    = array_column( $existing, 'id' );
		$new      = [];
		foreach ( $matches as $match ) {
			if ( ! in_array( $match['id'], $known, true ) ) {
				$new[] = $match + [ 'state' => 'pending' ];
			}
		}
		if ( [] === $new ) {
			return;
		}
		update_post_meta( $post_id, ReleaseCheck::META_SUGG, array_merge( $existing, $new ) );
		$this->notifier->news_matches( $post_id, $new );
	}
}
