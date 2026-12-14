<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plain word matching, no AI. Picks the requests worth showing Claude, and
 * stands in for Claude when it is off, slow or down. Pure, for tests.
 */
final class Candidates {

	private const STOP = [ 'the', 'and', 'for', 'with', 'that', 'this', 'from', 'when', 'into', 'have', 'has', 'are', 'was', 'not', 'but', 'can', 'all', 'any', 'you', 'your', 'our', 'its', 'it\'s', 'there', 'their', 'then', 'than', 'they', 'would', 'could', 'should', 'please', 'add', 'make', 'like', 'just', 'also', 'more', 'some', 'what', 'which', 'while', 'after', 'before', 'about', 'every', 'each', 'other', 'only', 'rivian', 'car', 'truck', 'vehicle', 'app', 'option', 'feature', 'able', 'way', 'get', 'will', 'want' ];

	/**
	 * Lowercase words of three letters or more, minus filler, crudely
	 * singularised so "limits" matches "limit".
	 *
	 * @return string[]
	 */
	public static function tokens( string $text ): array {
		$text  = mb_strtolower( wp_strip_all_tags( $text ) );
		$words = preg_split( '/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$out   = [];
		foreach ( (array) $words as $word ) {
			if ( mb_strlen( $word ) < 3 || in_array( $word, self::STOP, true ) ) {
				continue;
			}
			if ( mb_strlen( $word ) > 4 && str_ends_with( $word, 's' ) && ! str_ends_with( $word, 'ss' ) ) {
				$word = mb_substr( $word, 0, -1 );
			}
			$out[ $word ] = true;
		}
		return array_keys( $out );
	}

	/**
	 * Score each request against the draft: a shared title word counts two,
	 * a shared word from the excerpt counts one.
	 *
	 * @param array<int,array{id:int,title:string,excerpt:string,status:string}> $items Requests::index().
	 * @return array<int,int> Request ID => score, best first, zero scores dropped.
	 */
	public static function score( string $draft, array $items ): array {
		$want = array_flip( self::tokens( $draft ) );
		if ( [] === $want ) {
			return [];
		}
		$scores = [];
		foreach ( $items as $item ) {
			$title = self::tokens( (string) $item['title'] );
			$body  = array_diff( self::tokens( (string) $item['excerpt'] ), $title );
			$score = 2 * count( array_intersect_key( array_flip( $title ), $want ) ) + count( array_intersect_key( array_flip( $body ), $want ) );
			if ( $score > 0 ) {
				$scores[ (int) $item['id'] ] = $score;
			}
		}
		arsort( $scores );
		return $scores;
	}

	/**
	 * What Claude gets to judge: the closest $limit requests by wording,
	 * plus anything Planned or in early access (those are the ones people
	 * most often ask for again), capped at $limit * 1.5.
	 *
	 * @param array<int,array{id:int,title:string,excerpt:string,status:string}> $items Requests::index().
	 * @return array<int,array{id:int,title:string,excerpt:string,status:string}>
	 */
	public static function shortlist( string $draft, array $items, int $limit = 40 ): array {
		$by_id = [];
		foreach ( $items as $item ) {
			$by_id[ (int) $item['id'] ] = $item;
		}
		$ids = array_slice( array_keys( self::score( $draft, $items ) ), 0, $limit );
		foreach ( $items as $item ) {
			if ( in_array( $item['status'], [ 'planned', 'early' ], true ) ) {
				$ids[] = (int) $item['id'];
			}
		}
		$ids = array_slice( array_values( array_unique( $ids ) ), 0, (int) ceil( $limit * 1.5 ) );
		return array_values( array_map( static fn( int $id ): array => $by_id[ $id ], $ids ) );
	}

	/**
	 * The fallback: up to $max requests scoring 3 or more, which takes a
	 * shared title word plus at least one more shared word.
	 *
	 * @param array<int,array{id:int,title:string,excerpt:string,status:string}> $items Requests::index().
	 * @return int[]
	 */
	public static function keyword_matches( string $draft, array $items, int $max = 3 ): array {
		$out = [];
		foreach ( self::score( $draft, $items ) as $id => $score ) {
			if ( $score >= 3 ) {
				$out[] = (int) $id;
			}
			if ( count( $out ) >= $max ) {
				break;
			}
		}
		return $out;
	}
}
