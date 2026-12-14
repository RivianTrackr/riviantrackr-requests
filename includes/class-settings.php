<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One option, riviantrackr_requests_options.
 */
final class Settings {

	public const OPTION = 'riviantrackr_requests_options';

	/** @return array<string,mixed> */
	public static function defaults(): array {
		return [
			'board_page_id'     => 0,
			'whats_new_page_id' => 0,
			'notify_email'      => '',
			'claude'            => true,
			'index_votes'       => 10,
		];
	}

	/** @return array<string,mixed> */
	public function all(): array {
		$saved = get_option( self::OPTION, [] );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : [] );
	}

	public function get( string $key ): mixed {
		return $this->all()[ $key ] ?? null;
	}

	/** @param array<string,mixed> $values Values to merge in. */
	public function update( array $values ): void {
		update_option( self::OPTION, array_merge( $this->all(), array_intersect_key( $values, self::defaults() ) ) );
	}

	/** Where the board lives. Falls back to /requests/. */
	public function board_url(): string {
		$id = (int) $this->get( 'board_page_id' );
		if ( $id > 0 && 'publish' === get_post_status( $id ) ) {
			return (string) get_permalink( $id );
		}
		return home_url( '/' . PostType::SLUG . '/' );
	}

	public function whats_new_url(): string {
		$id = (int) $this->get( 'whats_new_page_id' );
		if ( $id > 0 && 'publish' === get_post_status( $id ) ) {
			return (string) get_permalink( $id );
		}
		return home_url( '/' . PostType::SLUG . '/' . WhatsNew::SLUG . '/' );
	}

	/** Who hears about new requests, reports and release matches. */
	public function notify_email(): string {
		$email = sanitize_email( (string) $this->get( 'notify_email' ) );
		return '' !== $email ? $email : (string) get_option( 'admin_email' );
	}

	public function claude_on(): bool {
		return (bool) $this->get( 'claude' ) && Claude::available();
	}

	/** The passkeys plugin's account page, where the Requests tab lives. */
	public static function account_url(): string {
		$options = get_option( 'riviantrackr_passkeys_options', [] );
		$id      = is_array( $options ) ? (int) ( $options['account_page_id'] ?? 0 ) : 0;
		return $id > 0 ? (string) get_permalink( $id ) : admin_url( 'profile.php' );
	}
}
