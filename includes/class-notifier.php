<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plain-text emails through wp_mail (Brevo via WP Mail SMTP on the site).
 * Members get one email when something they posted or voted for ships,
 * unless they turned it off in My account. The owner hears about held
 * requests, reports and release-note matches.
 */
final class Notifier {

	public const SHIPPED_EVENT = 'riviantrackr_requests_shipped_mail';
	public const OPT_OUT_META  = 'riviantrackr_requests_email_off';

	public function __construct( private Settings $settings ) {}

	public function register_hooks(): void {
		add_action( 'riviantrackr_requests_status_changed', [ $this, 'on_status' ], 10, 2 );
		add_action( self::SHIPPED_EVENT, [ $this, 'send_shipped' ] );
	}

	/** Mail goes out from cron, not inside the click that shipped it. */
	public function on_status( int $id, string $status ): void {
		if ( 'shipped' === $status && ! get_post_meta( $id, '_rtr_shipped_mailed', true ) ) {
			wp_schedule_single_event( time() + 60, self::SHIPPED_EVENT, [ $id ] );
		}
	}

	public function send_shipped( int $id ): void {
		if ( 'shipped' !== Requests::status( $id ) || get_post_meta( $id, '_rtr_shipped_mailed', true ) ) {
			return;
		}
		update_post_meta( $id, '_rtr_shipped_mailed', time() );
		$view       = Requests::view( $id );
		$recipients = self::recipients( (int) get_post_field( 'post_author', $id ), Votes::voters( $id ) );
		foreach ( $recipients as $user_id ) {
			$user = get_userdata( $user_id );
			if ( ! $user instanceof \WP_User || '' === $user->user_email ) {
				continue;
			}
			$body = self::shipped_body( $view, $user_id === (int) get_post_field( 'post_author', $id ), Settings::account_url() . '#requests' );
			/* translators: %s: request title */
			wp_mail( $user->user_email, sprintf( __( 'Shipped: %s', 'riviantrackr-requests' ), $view['title'] ), $body );
		}
	}

	/**
	 * Author first, then voters, once each, minus anyone who opted out.
	 *
	 * @param int[] $voters Voter IDs.
	 * @return int[]
	 */
	public static function recipients( int $author, array $voters ): array {
		$ids = array_values( array_unique( array_filter( array_merge( [ $author ], array_map( 'intval', $voters ) ) ) ) );
		return array_values( array_filter( $ids, static fn( int $id ): bool => ! get_user_meta( $id, self::OPT_OUT_META, true ) ) );
	}

	/** The member email. Pure apart from translation. */
	public static function shipped_body( array $view, bool $is_author, string $prefs_url ): string {
		$lines   = [];
		$lines[] = $is_author
			/* translators: 1: request title, 2: status like "Shipped in 2026.42" */
			? sprintf( __( 'Good news. Your request "%1$s" is now marked %2$s.', 'riviantrackr-requests' ), $view['title'], $view['status_label'] )
			/* translators: 1: request title, 2: status like "Shipped in 2026.42" */
			: sprintf( __( 'Good news. "%1$s", which you voted for, is now marked %2$s.', 'riviantrackr-requests' ), $view['title'], $view['status_label'] );
		if ( '' !== $view['update_url'] ) {
			$lines[] = '';
			$lines[] = __( 'Release notes:', 'riviantrackr-requests' ) . ' ' . $view['update_url'];
		} elseif ( '' !== (string) ( $view['source_url'] ?? '' ) ) {
			$lines[] = '';
			$lines[] = __( 'Where we saw it:', 'riviantrackr-requests' ) . ' ' . $view['source_url'];
		}
		$lines[] = '';
		$lines[] = __( 'The request:', 'riviantrackr-requests' ) . ' ' . $view['url'];
		$lines[] = '';
		$lines[] = '--';
		$lines[] = __( 'You get one email when something you posted or voted for ships. Turn these off here:', 'riviantrackr-requests' ) . ' ' . $prefs_url;
		return implode( "\n", $lines );
	}

	/* ───────────────────────── Owner ───────────────────────── */

	public function held( int $id, bool $spam ): void {
		$reason = $spam
			? __( 'Akismet thinks it may be spam.', 'riviantrackr-requests' )
			: __( 'It’s this member’s first request.', 'riviantrackr-requests' );
		$this->owner(
			/* translators: %s: request title */
			sprintf( __( 'Request waiting for approval: %s', 'riviantrackr-requests' ), get_the_title( $id ) ),
			[
				$reason,
				'',
				(string) get_post_field( 'post_content', $id ),
				'',
				__( 'Review it:', 'riviantrackr-requests' ) . ' ' . admin_url( 'post.php?post=' . $id . '&action=edit' ),
			]
		);
	}

	public function reported( string $kind, int $id, int $count ): void {
		if ( 'comment' === $kind ) {
			$comment = get_comment( $id );
			$text    = $comment instanceof \WP_Comment ? $comment->comment_content : '';
			$link    = admin_url( 'comment.php?action=editcomment&c=' . $id );
		} else {
			$text = get_the_title( $id );
			$link = admin_url( 'post.php?post=' . $id . '&action=edit' );
		}
		$this->owner(
			'comment' === $kind ? __( 'A comment on Owner requests was reported', 'riviantrackr-requests' ) : __( 'A request was reported', 'riviantrackr-requests' ),
			[
				/* translators: %d: number of reports */
				sprintf( _n( '%d report so far.', '%d reports so far.', $count, 'riviantrackr-requests' ), $count ),
				'',
				wp_strip_all_tags( (string) $text ),
				'',
				__( 'Look at it:', 'riviantrackr-requests' ) . ' ' . $link,
			]
		);
	}

	/** @param array<int,array{id:int,quote:string,reason:string}> $matches Release matches. */
	public function release_matches( int $update_id, array $matches ): void {
		$lines = [];
		foreach ( $matches as $match ) {
			$lines[] = '- ' . get_the_title( $match['id'] );
			$lines[] = '  "' . $match['quote'] . '"';
		}
		$lines[] = '';
		$lines[] = __( 'Approve or skip each one:', 'riviantrackr-requests' ) . ' ' . Admin::matches_url();
		$this->owner(
			/* translators: 1: number of matches, 2: release title */
			sprintf( _n( '%1$d request may be covered by %2$s', '%1$d requests may be covered by %2$s', count( $matches ), 'riviantrackr-requests' ), count( $matches ), get_the_title( $update_id ) ),
			$lines
		);
	}

	/** @param string[] $lines Body lines. */
	private function owner( string $subject, array $lines ): void {
		wp_mail( $this->settings->notify_email(), '[Owner requests] ' . $subject, implode( "\n", $lines ) );
	}
}
