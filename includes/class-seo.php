<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Search engines see the board and requests with enough votes to be worth
 * a result. Newer, thinner requests are noindex until they earn votes, and
 * closed ones stay out. AIOSEO prints robots on this site, so both core
 * and AIOSEO get the same answer.
 */
final class Seo {

	public function register_hooks(): void {
		add_filter( 'wp_robots', [ $this, 'wp_robots' ], 20 );
		add_filter( 'aioseo_robots_meta', [ $this, 'aioseo_robots' ], 20 );
		add_filter( 'aioseo_facebook_tags', [ $this, 'facebook' ], 20 );
		add_filter( 'aioseo_twitter_tags', [ $this, 'twitter' ], 20 );
	}

	/** The share card for the request being viewed, or ''. */
	private static function card(): string {
		return is_singular( PostType::TYPE ) && 'publish' === get_post_status( (int) get_queried_object_id() ) ? Card::url( (int) get_queried_object_id() ) : '';
	}

	/**
	 * @param array<string,mixed> $tags
	 * @return array<string,mixed>
	 */
	public function facebook( $tags ): array {
		$tags = is_array( $tags ) ? $tags : [];
		$url  = self::card();
		if ( '' !== $url ) {
			$tags['og:image']            = $url;
			$tags['og:image:secure_url'] = $url;
			$tags['og:image:width']      = Card::W;
			$tags['og:image:height']     = Card::H;
		}
		return $tags;
	}

	/**
	 * @param array<string,mixed> $tags
	 * @return array<string,mixed>
	 */
	public function twitter( $tags ): array {
		$tags = is_array( $tags ) ? $tags : [];
		$url  = self::card();
		if ( '' !== $url ) {
			$tags['twitter:card']  = 'summary_large_image';
			$tags['twitter:image'] = $url;
		}
		return $tags;
	}

	private function hide(): bool {
		if ( ! is_singular( PostType::TYPE ) ) {
			return false;
		}
		$id        = (int) get_queried_object_id();
		$threshold = (int) ( new Settings() )->get( 'index_votes' );
		return ! Requests::indexable( (string) get_post_status( $id ), Requests::status( $id ), Requests::votes( $id ), $threshold );
	}

	/**
	 * @param array<string,mixed> $robots Directives.
	 * @return array<string,mixed>
	 */
	public function wp_robots( $robots ): array {
		$robots = is_array( $robots ) ? $robots : [];
		if ( $this->hide() ) {
			unset( $robots['index'] );
			$robots['noindex'] = true;
			$robots['follow']  = true;
		}
		return $robots;
	}

	/**
	 * @param mixed $meta AIOSEO robots value.
	 * @return mixed
	 */
	public function aioseo_robots( $meta ) {
		if ( ! $this->hide() ) {
			return $meta;
		}
		if ( is_array( $meta ) ) {
			$meta['noindex'] = 'noindex';
			unset( $meta['index'] );
			return $meta;
		}
		return 'noindex,follow';
	}
}
