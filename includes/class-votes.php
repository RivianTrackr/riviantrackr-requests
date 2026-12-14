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
		$count = self::members( $request_id ) + self::outside( $request_id );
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

	/**
	 * A member's most recent votes, newest first.
	 *
	 * @return array<int,array{request_id:int,time:int}>
	 */
	public static function latest_for_user( int $user_id, int $limit = 5 ): array {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return [];
		}
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT request_id, created FROM ' . self::table() . ' WHERE user_id = %d ORDER BY created DESC, id DESC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name.
				$user_id,
				max( 1, $limit )
			),
			ARRAY_A
		);
		return array_map(
			static fn( array $r ): array => [
				'request_id' => (int) $r['request_id'],
				'time'       => (int) strtotime( (string) $r['created'] . ' UTC' ),
			],
			$rows
		);
	}

	/** User meta: set when a member doesn't want their name shown on requests they vote for. */
	public const HIDE_NAME_META = 'riviantrackr_requests_name_off';

	/** Members (not outside votes) who voted for a request. */
	public static function members( int $request_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE request_id = %d', $request_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Up to $limit members who voted most recently and show their name,
	 * newest first. The author is left out: the page already names them.
	 *
	 * @return array<int,string> User ID => first name.
	 */
	public static function named( int $request_id, int $limit = 3 ): array {
		global $wpdb;
		$ids    = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM ' . self::table() . ' WHERE request_id = %d ORDER BY created DESC LIMIT 40', $request_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$author = (int) get_post_field( 'post_author', $request_id );
		$named  = [];
		foreach ( $ids as $id ) {
			if ( $id === $author || get_user_meta( $id, self::HIDE_NAME_META, true ) ) {
				continue;
			}
			$name = self::first_name( $id );
			if ( '' !== $name ) {
				$named[ $id ] = $name;
			}
			if ( count( $named ) >= $limit ) {
				break;
			}
		}
		return $named;
	}

	/** A member's first name, or '' when there's nothing fit to show. */
	public static function first_name( int $user_id ): string {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return '';
		}
		$name = trim( (string) get_user_meta( $user_id, 'first_name', true ) );
		if ( '' === $name ) {
			$name = (string) strtok( trim( (string) $user->display_name ), ' ' );
		}
		return ( '' === $name || str_contains( $name, '@' ) ) ? '' : mb_substr( $name, 0, 20 );
	}

	/**
	 * "Carmine, Dana and Marcus voted for this, with 8 other members and 11
	 * owners on X and Threads." Names in <strong>, everything escaped.
	 *
	 * @param string[] $names First names, newest voter first.
	 */
	public static function sentence( array $names, int $others, int $outside ): string {
		$names = array_values( array_map( 'esc_html', $names ) );
		if ( [] === $names ) {
			return '';
		}
		$last = array_pop( $names );
		/* translators: 1: names, comma separated, 2: last name */
		$who  = '<strong>' . ( [] === $names ? $last : sprintf( esc_html__( '%1$s and %2$s', 'riviantrackr-requests' ), implode( ', ', $names ), $last ) ) . '</strong>';
		$tail = [];
		if ( $others > 0 ) {
			/* translators: %d: members */
			$tail[] = esc_html( sprintf( _n( '%d other member', '%d other members', $others, 'riviantrackr-requests' ), $others ) );
		}
		if ( $outside > 0 ) {
			/* translators: %d: votes from outside the site */
			$tail[] = esc_html( sprintf( _n( '%d owner on X and Threads', '%d owners on X and Threads', $outside, 'riviantrackr-requests' ), $outside ) );
		}
		if ( [] === $tail ) {
			/* translators: %s: names */
			return sprintf( esc_html__( '%s voted for this.', 'riviantrackr-requests' ), $who );
		}
		/* translators: 1: names, 2: who else voted */
		return sprintf( esc_html__( '%1$s voted for this, with %2$s.', 'riviantrackr-requests' ), $who, implode( ' ' . esc_html__( 'and', 'riviantrackr-requests' ) . ' ', $tail ) );
	}

	/**
	 * Member votes per request since $since (Unix time), for Trending.
	 *
	 * @return array<int,int> Request ID => votes.
	 */
	public static function recent( int $since ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT request_id, COUNT(*) AS n FROM ' . self::table() . ' WHERE created >= %s GROUP BY request_id', gmdate( 'Y-m-d H:i:s', $since ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$out  = [];
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->request_id ] = (int) $row->n;
		}
		return $out;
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
