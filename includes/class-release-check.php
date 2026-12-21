<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Matches software update posts (rivian-software-updates) to open requests.
 *
 * When an update post is saved with an "Early access since" or a Released
 * date, a cron job a minute later:
 *  1. moves requests already linked to it from In early access to Shipped
 *     once it has a Released date (no AI call), and
 *  2. asks Claude which open requests the notes cover, once per version of
 *     the notes. Each match must quote the notes. Matches wait for you on
 *     Owner requests → Release matches; nothing changes until you approve.
 */
final class ReleaseCheck {

	public const EVENT     = 'riviantrackr_requests_release_check';
	public const META_HASH = '_rtr_release_hash';
	public const META_SUGG = '_rtr_suggestions';

	public function __construct( private Notifier $notifier ) {}

	public function register_hooks(): void {
		// save_post, not save_post_post: rivian-software-updates saves its
		// dates on save_post at priority 10, which runs after save_post_post.
		add_action( 'save_post', [ $this, 'on_save' ], 30, 2 );
		add_action( self::EVENT, [ $this, 'run' ] );
	}

	/**
	 * "early", "shipped" or "" for an update's dates. Pure.
	 */
	public static function phase_for( string $noticed, string $released ): string {
		if ( '' !== trim( $released ) ) {
			return 'shipped';
		}
		return '' !== trim( $noticed ) ? 'early' : '';
	}

	public static function phase( int $post_id ): string {
		if ( ! get_post_meta( $post_id, '_rsu_is_update', true ) ) {
			return '';
		}
		return self::phase_for( (string) get_post_meta( $post_id, '_rsu_date_noticed', true ), (string) get_post_meta( $post_id, '_rsu_date_released', true ) );
	}

	/**
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 */
	public function on_save( $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post || 'post' !== $post->post_type || wp_is_post_revision( (int) $post_id ) || 'publish' !== $post->post_status || '' === self::phase( (int) $post_id ) ) {
			return;
		}
		$args = [ (int) $post_id ];
		if ( ! wp_next_scheduled( self::EVENT, $args ) ) {
			wp_schedule_single_event( time() + 60, self::EVENT, $args );
		}
	}

	public function run( int $post_id ): void {
		$phase = self::phase( $post_id );
		if ( '' === $phase || 'publish' !== get_post_status( $post_id ) ) {
			return;
		}
		if ( 'shipped' === $phase ) {
			self::promote_linked( $post_id );
		}

		$notes = self::notes( $post_id );
		$hash  = md5( $notes );
		if ( '' === $notes || get_post_meta( $post_id, self::META_HASH, true ) === $hash || ! Claude::available() ) {
			return;
		}
		update_post_meta( $post_id, self::META_HASH, $hash );

		$open = array_values( array_filter( Requests::index(), static fn( array $i ): bool => in_array( $i['status'], [ 'open', 'planned' ], true ) ) );
		if ( [] === $open ) {
			return;
		}
		$allowed  = array_map( static fn( array $i ): int => (int) $i['id'], $open );
		$version  = Requests::version_label( (string) get_the_title( $post_id ) );
		$response = Claude::send( Claude::release_body( $version, $notes, $open ), 120 );
		$matches  = is_wp_error( $response ) ? $response : Claude::parse_release( $response, $allowed, $notes );
		if ( is_wp_error( $matches ) ) {
			delete_post_meta( $post_id, self::META_HASH ); // Try again on the next save.
			return;
		}

		$existing = self::suggestions( $post_id );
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
		update_post_meta( $post_id, self::META_SUGG, array_merge( $existing, $new ) );
		$this->notifier->release_matches( $post_id, $new );
	}

	/** Requests in early access with this release move to Shipped once it ships. */
	public static function promote_linked( int $post_id ): void {
		$ids = get_posts(
			[
				'post_type'      => PostType::TYPE,
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => 500,
				'no_found_rows'  => true,
				'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery
					'relation' => 'AND',
					[
						'key'   => Requests::META_UPDATE,
						'value' => $post_id,
					],
					[
						'key'   => Requests::META_STATUS,
						'value' => 'early',
					],
				],
			]
		);
		foreach ( $ids as $id ) {
			Requests::set_status( (int) $id, 'shipped', $post_id );
		}
	}

	/** @return array<int,array{id:int,quote:string,reason:string,state:string}> */
	public static function suggestions( int $post_id ): array {
		$saved = get_post_meta( $post_id, self::META_SUGG, true );
		return is_array( $saved ) ? array_values( $saved ) : [];
	}

	/**
	 * Approve or skip one suggestion. Approving moves the request to this
	 * release's phase, or for an article, to Planned with the article as
	 * its source (only while the request is still open).
	 */
	public static function decide( int $post_id, int $request_id, bool $approve ): void {
		$all = self::suggestions( $post_id );
		foreach ( $all as $i => $s ) {
			if ( (int) $s['id'] !== $request_id || 'pending' !== $s['state'] ) {
				continue;
			}
			$all[ $i ]['state'] = $approve ? 'approved' : 'skipped';
			if ( ! $approve ) {
				continue;
			}
			if ( get_post_meta( $post_id, '_rsu_is_update', true ) ) {
				$phase = self::phase( $post_id );
				Requests::set_status( $request_id, '' !== $phase ? $phase : 'early', $post_id );
			} elseif ( 'open' === Requests::status( $request_id ) ) {
				update_post_meta( $request_id, Requests::META_SRC_URL, (string) get_permalink( $post_id ) );
				update_post_meta( $request_id, Requests::META_SRC_LABEL, (string) ( $s['label'] ?? '' ) );
				Requests::set_status( $request_id, 'planned' );
			}
		}
		update_post_meta( $post_id, self::META_SUGG, $all );
	}

	/**
	 * The release notes as plain text: each vehicle's rendered notes, then
	 * the post body, one line per bullet or paragraph, repeated lines
	 * dropped (the same note often appears for several vehicles).
	 */
	public static function notes( int $post_id ): string {
		$html  = '';
		$slugs = get_post_meta( $post_id, '_rsu_vehicles', true );
		foreach ( is_array( $slugs ) ? $slugs : [] as $slug ) {
			$html .= "\n" . (string) get_post_meta( $post_id, '_rsu_content_' . sanitize_key( (string) $slug ), true );
		}
		$html .= "\n" . (string) get_post_field( 'post_content', $post_id );
		return self::html_to_lines( $html, 60000 );
	}

	/** Block HTML to unique plain lines, capped at $max characters. Pure. */
	public static function html_to_lines( string $html, int $max ): string {
		$html  = (string) preg_replace( '#<(br|/p|/li|/h[1-6]|/div|/tr)\b[^>]*>#i', "\n", $html );
		$text  = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
		$lines = [];
		foreach ( preg_split( '/\R/u', $text ) as $line ) {
			$line = trim( (string) preg_replace( '/\s+/u', ' ', $line ) );
			if ( '' !== $line ) {
				$lines[ $line ] = true;
			}
		}
		return mb_substr( implode( "\n", array_keys( $lines ) ), 0, $max );
	}
}
