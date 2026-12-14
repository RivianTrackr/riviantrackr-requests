<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One upvote per member per request, in wp_riviantrackr_request_votes. The
 * count is also kept in post meta so lists can sort by it. Votes from
 * outside the site (owners who asked on X, say) are added on top from
 * Requests::META_OUTSIDE, set by an admin.
 */
final class Votes {

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'riviantrackr_request_votes';
	}

	public static function add( int $request_id, int $user_id ): int {
		global $wpdb;
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . self::table() . ' (request_id, user_id, created) VALUES (%d, %d, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name.
				$request_id,
				$user_id,
				current_time( 'mysql', true )
			)
		);
		return self::recount( $request_id );
	}

	public static function remove( int $request_id, int $user_id ): int {
		global $wpdb;
		$wpdb->delete( self::table(), [ 'request_id' => $request_id, 'user_id' => $user_id ], [ '%d', '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return self::recount( $request_id );
	}

	public static function recount( int $request_id ): int {
		global $wpdb;
		$count  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE request_id = %d', $request_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$count += self::outside( $request_id );
		update_post_meta( $request_id, Requests::META_VOTES, $count );
		return $count;
	}

	/** Votes counted from outside the site. */
	public static function outside( int $request_id ): int {
		return max( 0, (int) get_post_meta( $request_id, Requests::META_OUTSIDE, true ) );
	}

	public static function set_outside( int $request_id, int $count ): int {
		$count > 0 ? update_post_meta( $request_id, Requests::META_OUTSIDE, $count ) : delete_post_meta( $request_id, Requests::META_OUTSIDE );
		return self::recount( $request_id );
	}

	/**
	 * Which of these requests the member has voted for. With no IDs, all of them.
	 *
	 * @param int[] $ids Request IDs.
	 * @return int[]
	 */
	public static function mine( int $user_id, array $ids = [] ): array {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return [];
		}
		$sql = 'SELECT request_id FROM ' . self::table() . ' WHERE user_id = %d';
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( [] !== $ids ) {
			$sql .= ' AND request_id IN (' . implode( ',', $ids ) . ')';
		}
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $user_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- IDs are integers.
	}

	/** @return int[] Members who voted for a request. */
	public static function voters( int $request_id ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM ' . self::table() . ' WHERE request_id = %d', $request_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Merge: every vote on $from moves to $to (members who voted for both
	 * keep one vote).
	 */
	public static function move( int $from, int $to ): void {
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (request_id, user_id, created) SELECT %d, user_id, created FROM {$table} WHERE request_id = %d", $to, $from ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->delete( $table, [ 'request_id' => $from ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$outside = self::outside( $from );
		if ( $outside > 0 ) {
			update_post_meta( $to, Requests::META_OUTSIDE, self::outside( $to ) + $outside );
			delete_post_meta( $from, Requests::META_OUTSIDE );
		}
		self::recount( $from );
		self::recount( $to );
	}

	/** Remove a member's votes (account erasure). */
	public static function erase_user( int $user_id ): void {
		global $wpdb;
		$ids = self::mine( $user_id );
		$wpdb->delete( self::table(), [ 'user_id' => $user_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $ids as $id ) {
			self::recount( $id );
		}
	}
}
