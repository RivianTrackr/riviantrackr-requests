<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The rt_request post type. Each request lives at /requests/{slug}/. The
 * board itself is a normal page at /requests/ holding [riviantrackr_requests],
 * so the post type has no archive.
 */
final class PostType {

	public const TYPE = 'rt_request';
	public const SLUG = 'requests';

	public function register_hooks(): void {
		add_action( 'init', [ $this, 'register' ] );
		add_action( 'init', [ self::class, 'add_rewrites' ] );
		add_filter( 'wp_unique_post_slug', [ $this, 'reserve_slugs' ], 10, 4 );
		add_action( 'save_post_' . self::TYPE, [ $this, 'defaults' ], 5 );
		add_action( 'save_post_' . self::TYPE, [ Requests::class, 'flush_index' ] );
		add_action( 'deleted_post', [ Requests::class, 'flush_index' ] );
		add_action( 'deleted_user', [ Votes::class, 'erase_user' ] );
	}

	public function register(): void {
		register_post_type(
			self::TYPE,
			[
				'labels'          => [
					'name'               => __( 'Owner requests', 'riviantrackr-requests' ),
					'singular_name'      => __( 'Request', 'riviantrackr-requests' ),
					'menu_name'          => __( 'Owner requests', 'riviantrackr-requests' ),
					'all_items'          => __( 'All requests', 'riviantrackr-requests' ),
					'add_new_item'       => __( 'Add request', 'riviantrackr-requests' ),
					'edit_item'          => __( 'Edit request', 'riviantrackr-requests' ),
					'search_items'       => __( 'Search requests', 'riviantrackr-requests' ),
					'not_found'          => __( 'No requests yet.', 'riviantrackr-requests' ),
					'not_found_in_trash' => __( 'No requests in the trash.', 'riviantrackr-requests' ),
				],
				'public'          => true,
				'has_archive'     => false,
				'show_in_rest'    => false,
				'menu_icon'       => 'dashicons-megaphone',
				'menu_position'   => 26,
				'supports'        => [ 'title', 'editor', 'author', 'comments' ],
				'rewrite'         => [
					'slug'       => self::SLUG,
					'with_front' => false,
				],
				'capability_type' => 'post',
			]
		);
	}

	/**
	 * Requests made in wp-admin still need a type, status and vote count,
	 * or the board's vote-ordered query would skip them.
	 *
	 * @param int $post_id Post ID.
	 */
	public function defaults( $post_id ): void {
		if ( wp_is_post_revision( (int) $post_id ) ) {
			return;
		}
		foreach ( [ Requests::META_TYPE => 'wish', Requests::META_STATUS => 'open', Requests::META_VOTES => 0 ] as $key => $value ) {
			if ( '' === (string) get_post_meta( (int) $post_id, $key, true ) ) {
				update_post_meta( (int) $post_id, $key, $value );
			}
		}
	}

	/**
	 * /requests/whats-new/ is the What's new page (a child of the board
	 * page), not a request. This rule wins over the post type's.
	 */
	public static function add_rewrites(): void {
		add_rewrite_rule( '^' . self::SLUG . '/' . WhatsNew::SLUG . '/?$', 'index.php?pagename=' . self::SLUG . '/' . WhatsNew::SLUG, 'top' );
	}

	/**
	 * Never give a request the What's new slug.
	 *
	 * @param string $slug        Proposed slug.
	 * @param int    $post_id     Post ID.
	 * @param string $post_status Status.
	 * @param string $post_type   Post type.
	 */
	public function reserve_slugs( $slug, $post_id, $post_status, $post_type ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Filter signature.
		if ( self::TYPE === $post_type && WhatsNew::SLUG === $slug ) {
			return $slug . '-2';
		}
		return (string) $slug;
	}
}
