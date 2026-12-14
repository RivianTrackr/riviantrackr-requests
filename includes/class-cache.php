<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cloudflare. The site's Cloudflare plugin purges a post's own URL when it
 * is published or edited. This adds the board to that list for requests,
 * and asks for the same purge when a status changes (statuses live in post
 * meta, which the Cloudflare plugin doesn't watch). A vote purges its
 * request's page too, since the page names recent voters (counts themselves
 * load fresh after the page does).
 */
final class Cache {

	public function __construct( private Settings $settings ) {}

	public function register_hooks(): void {
		add_filter( 'cloudflare_purge_by_url', [ $this, 'add_board' ], 10, 2 );
		add_action( 'riviantrackr_requests_status_changed', [ $this, 'purge' ] );
	}

	/**
	 * @param array<int,string> $urls    URLs the Cloudflare plugin will purge.
	 * @param int               $post_id Post being purged.
	 * @return array<int,string>
	 */
	public function add_board( $urls, $post_id ): array {
		$urls = is_array( $urls ) ? $urls : [];
		if ( PostType::TYPE === get_post_type( (int) $post_id ) ) {
			$urls[] = $this->settings->board_url();
		}
		return array_values( array_unique( $urls ) );
	}

	public function purge( int $id ): void {
		self::purge_post( $id );
	}

	/** Ask the Cloudflare plugin to purge a request's page and the board. */
	public static function purge_post( int $id ): void {
		global $cloudflareHooks;
		if ( is_object( $cloudflareHooks ) && method_exists( $cloudflareHooks, 'purgeCacheByRelevantURLs' ) ) {
			$cloudflareHooks->purgeCacheByRelevantURLs( $id );
		}
	}
}
