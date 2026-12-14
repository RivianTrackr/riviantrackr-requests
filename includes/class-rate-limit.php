<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Per-member limits, kept as a short list of timestamps in user meta.
 */
final class RateLimit {

	/**
	 * Timestamps still inside the window. Pure.
	 *
	 * @param int[] $hits Earlier timestamps.
	 * @return int[]
	 */
	public static function prune( array $hits, int $now, int $window ): array {
		return array_values( array_filter( array_map( 'intval', $hits ), static fn( int $t ): bool => $t > $now - $window && $t <= $now ) );
	}

	/**
	 * Whether one more is allowed. Pure.
	 *
	 * @param int[] $hits Earlier timestamps.
	 */
	public static function allowed( array $hits, int $now, int $window, int $max ): bool {
		return count( self::prune( $hits, $now, $window ) ) < $max;
	}

	/** Check and, when allowed, record a hit. */
	public static function hit( int $user_id, string $kind, int $window, int $max ): bool {
		$key  = '_rtr_hits_' . $kind;
		$now  = time();
		$hits = get_user_meta( $user_id, $key, true );
		$hits = self::prune( is_array( $hits ) ? $hits : [], $now, $window );
		if ( count( $hits ) >= $max ) {
			return false;
		}
		$hits[] = $now;
		update_user_meta( $user_id, $key, $hits );
		return true;
	}
}
