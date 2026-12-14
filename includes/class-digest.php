<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The board's part of RivianTrackr Weekly: requests newly Planned in the
 * issue's window, then the most voted new requests from it. The newsletter
 * plugin asks through the riviantrackr_newsletter_requests filter and draws
 * the section; nothing here sends mail.
 */
final class Digest {

	public const MAX_NEW = 4;

	public function register_hooks(): void {
		add_filter( 'riviantrackr_newsletter_requests', [ $this, 'section' ], 10, 3 );
	}

	/**
	 * @param mixed $out   Whatever an earlier filter returned.
	 * @return array{items:array<int,array{title:string,url:string,short:string}>,url:string}
	 */
	public function section( $out, int $start, int $end ): array {
		unset( $out );
		$planned = get_posts(
			[
				'post_type'      => PostType::TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 10,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery
					[
						'key'     => Requests::META_PLANNED_AT,
						'value'   => [ $start, $end ],
						'type'    => 'NUMERIC',
						'compare' => 'BETWEEN',
					],
				],
			]
		);
		$new     = get_posts(
			[
				'post_type'      => PostType::TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 30,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'date_query'     => [
					[
						'column'    => 'post_date_gmt',
						'after'     => gmdate( 'Y-m-d H:i:s', $start ),
						'before'    => gmdate( 'Y-m-d H:i:s', $end ),
						'inclusive' => true,
					],
				],
			]
		);
		$rows = [];
		foreach ( array_map( 'intval', $planned ) as $id ) {
			if ( in_array( Requests::status( $id ), [ 'planned', 'early' ], true ) ) {
				$rows[] = self::item( $id, __( 'Now planned', 'riviantrackr-requests' ) );
			}
		}
		$fresh = array_values( array_filter( array_map( 'intval', $new ), static fn( int $id ): bool => 'open' === Requests::status( $id ) ) );
		usort( $fresh, static fn( int $a, int $b ): int => Requests::votes( $b ) <=> Requests::votes( $a ) );
		foreach ( array_slice( $fresh, 0, self::MAX_NEW ) as $id ) {
			$votes = Requests::votes( $id );
			/* translators: %s: number of votes */
			$rows[] = self::item( $id, sprintf( _n( 'New, %s vote', 'New, %s votes', $votes, 'riviantrackr-requests' ), number_format_i18n( $votes ) ) );
		}
		return [
			'items' => $rows,
			'url'   => ( new Settings() )->board_url(),
		];
	}

	/** @return array{title:string,url:string,short:string} */
	private static function item( int $id, string $label ): array {
		return [
			'title' => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
			'url'   => (string) get_permalink( $id ),
			'short' => $label,
		];
	}
}
