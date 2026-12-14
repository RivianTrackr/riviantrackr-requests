<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Akismet's comment-check for new requests. When Akismet is missing or
 * unreachable the answer is "not spam", so posting never breaks.
 */
final class Spam {

	public static function is_spam( \WP_User $user, string $title, string $details ): bool {
		if ( ! class_exists( '\Akismet' ) || ! is_callable( [ '\Akismet', 'get_api_key' ] ) || ! \Akismet::get_api_key() ) {
			return false;
		}
		$data = [
			'blog'                 => home_url(),
			'user_ip'              => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
			'user_agent'           => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
			'referrer'             => isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '',
			'permalink'            => home_url( '/' . PostType::SLUG . '/' ),
			'comment_type'         => 'forum-post',
			'comment_author'       => $user->display_name,
			'comment_author_email' => $user->user_email,
			'comment_content'      => $title . "\n\n" . $details,
			'blog_lang'            => get_locale(),
			'blog_charset'         => get_option( 'blog_charset' ),
		];
		$response = \Akismet::http_post( \Akismet::build_query( $data ), 'comment-check' );
		return is_array( $response ) && 'true' === trim( (string) ( $response[1] ?? '' ) );
	}
}
