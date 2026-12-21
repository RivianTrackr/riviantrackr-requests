<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Emails in the passkeys plugin's branded template (logo, palette, gold
 * button, its from address), or plain text through wp_mail when that plugin
 * is inactive. Brevo sends them via WP Mail SMTP on the site.
 * Members get one email when something they posted, voted for or follow
 * is first Planned or In early access, one more when it ships, and the
 * poster hears when their request is approved or closed, unless
 * they turned email off in My account. The owner hears about held
 * requests, reports and release-note matches.
 */
final class Notifier {

	public const SHIPPED_EVENT  = 'riviantrackr_requests_shipped_mail';
	public const APPROVED_EVENT = 'riviantrackr_requests_approved_mail';
	public const CLOSED_EVENT   = 'riviantrackr_requests_closed_mail';
	public const PLANNED_EVENT  = 'riviantrackr_requests_planned_mail';
	public const OPT_OUT_META  = 'riviantrackr_requests_email_off';

	public function __construct( private Settings $settings ) {}

	public function register_hooks(): void {
		add_action( 'riviantrackr_requests_status_changed', [ $this, 'on_status' ], 10, 2 );
		add_action( self::SHIPPED_EVENT, [ $this, 'send_shipped' ] );
		add_action( 'transition_post_status', [ $this, 'on_publish' ], 10, 3 );
		add_action( self::APPROVED_EVENT, [ $this, 'send_approved' ] );
		add_action( self::CLOSED_EVENT, [ $this, 'send_closed' ] );
		add_action( self::PLANNED_EVENT, [ $this, 'send_planned' ] );
	}

	/** A held request was approved: tell the poster, from cron. */
	public function on_publish( string $new, string $old, \WP_Post $post ): void {
		if ( 'publish' === $new && 'pending' === $old && PostType::TYPE === $post->post_type && ! get_post_meta( $post->ID, '_rtr_approved_mailed', true ) ) {
			wp_schedule_single_event( time() + 60, self::APPROVED_EVENT, [ (int) $post->ID ] );
		}
	}

	public function send_approved( int $id ): void {
		// A held request merged into another is closed, and gets the closed email instead.
		if ( 'publish' !== get_post_status( $id ) || 'closed' === Requests::status( $id ) || get_post_meta( $id, '_rtr_approved_mailed', true ) ) {
			return;
		}
		update_post_meta( $id, '_rtr_approved_mailed', time() );
		$to = self::poster( $id );
		if ( '' !== $to ) {
			self::send( $to, self::approved_mail( Requests::view( $id ), self::prefs_url() ) );
		}
	}

	public function send_closed( int $id ): void {
		if ( 'closed' !== Requests::status( $id ) || get_post_meta( $id, '_rtr_closed_mailed', true ) ) {
			return;
		}
		update_post_meta( $id, '_rtr_closed_mailed', time() );
		$to = self::poster( $id );
		if ( '' !== $to ) {
			self::send( $to, self::closed_mail( Requests::view( $id ), Single::closed_summary( $id ), self::prefs_url() ) );
		}
	}

	/** The poster's address, or '' when they opted out or run the board. */
	private static function poster( int $id ): string {
		$author = (int) get_post_field( 'post_author', $id );
		$user   = get_userdata( $author );
		if ( ! $user instanceof \WP_User || '' === $user->user_email || user_can( $user, 'edit_others_posts' ) || [] === self::recipients( $author, [] ) ) {
			return '';
		}
		return $user->user_email;
	}

	/**
	 * Where a member turns these emails off: the Notifications tab, or the
	 * Requests tab on passkeys versions before 1.16.0.
	 */
	public static function prefs_url(): string {
		return Settings::account_url() . ( AccountTab::has_notifications_tab() ? '#notifications' : '#requests' );
	}

	/**
	 * Your request is live. Pure apart from translation.
	 *
	 * @param array<string,mixed> $view Requests::view().
	 * @return array<string,string>
	 */
	public static function approved_mail( array $view, string $prefs_url ): array {
		return [
			/* translators: %s: request title */
			'subject'     => sprintf( __( 'Your request is live: %s', 'riviantrackr-requests' ), $view['title'] ),
			/* translators: %s: request title */
			'body'        => sprintf( __( 'Your request "%s" was approved and is on the board now. Share it with other owners so they can vote for it.', 'riviantrackr-requests' ), $view['title'] ),
			'link'        => (string) $view['url'],
			'button'      => __( 'View request', 'riviantrackr-requests' ),
			'footnote'    => __( 'You get an email when a request you posted is approved, closed, planned or ships.', 'riviantrackr-requests' ),
			'unsubscribe' => $prefs_url,
		];
	}

	/**
	 * Your request was closed, and why. Pure apart from translation.
	 *
	 * @param array<string,mixed> $view Requests::view().
	 * @param string              $why  Single::closed_summary().
	 * @return array<string,string>
	 */
	public static function closed_mail( array $view, string $why, string $prefs_url ): array {
		return [
			/* translators: %s: request title */
			'subject'     => sprintf( __( 'Your request was closed: %s', 'riviantrackr-requests' ), $view['title'] ),
			/* translators: %s: request title */
			'body'        => sprintf( __( 'Your request "%s" was closed.', 'riviantrackr-requests' ), $view['title'] ) . ( '' !== $why ? "\n\n" . $why : '' ),
			'link'        => (string) $view['url'],
			'button'      => __( 'View request', 'riviantrackr-requests' ),
			'footnote'    => __( 'You get an email when a request you posted is approved, closed, planned or ships.', 'riviantrackr-requests' ),
			'unsubscribe' => $prefs_url,
		];
	}

	/** Mail goes out from cron, not inside the click that shipped it. */
	public function on_status( int $id, string $status ): void {
		if ( 'shipped' === $status && ! get_post_meta( $id, '_rtr_shipped_mailed', true ) ) {
			wp_schedule_single_event( time() + 60, self::SHIPPED_EVENT, [ $id ] );
		}
		// One email the first time it's Planned or In early access, with the
		// source or release saved alongside it a minute later.
		if ( in_array( $status, [ 'planned', 'early' ], true ) && ! get_post_meta( $id, '_rtr_planned_mailed', true ) ) {
			wp_schedule_single_event( time() + 60, self::PLANNED_EVENT, [ $id ] );
		}
		// A minute later, so the closed reason and note saved with it are in.
		if ( 'closed' === $status && ! get_post_meta( $id, '_rtr_closed_mailed', true ) ) {
			wp_schedule_single_event( time() + 60, self::CLOSED_EVENT, [ $id ] );
		}
	}

	public function send_shipped( int $id ): void {
		if ( 'shipped' !== Requests::status( $id ) || get_post_meta( $id, '_rtr_shipped_mailed', true ) ) {
			return;
		}
		update_post_meta( $id, '_rtr_shipped_mailed', time() );
		self::send_progress( $id );
	}

	/** Planned or In early access, once per request. Skipped when it moved on to Shipped first. */
	public function send_planned( int $id ): void {
		if ( ! in_array( Requests::status( $id ), [ 'planned', 'early' ], true ) || get_post_meta( $id, '_rtr_planned_mailed', true ) ) {
			return;
		}
		update_post_meta( $id, '_rtr_planned_mailed', time() );
		self::send_progress( $id );
	}

	/** The poster, voters and followers each get the status email once, minus opt-outs. */
	private static function send_progress( int $id ): void {
		$view       = Requests::view( $id );
		$voters     = Votes::voters( $id );
		$recipients = self::recipients( (int) get_post_field( 'post_author', $id ), array_merge( $voters, Requests::followers( $id ) ) );
		foreach ( $recipients as $user_id ) {
			$user = get_userdata( $user_id );
			if ( ! $user instanceof \WP_User || '' === $user->user_email ) {
				continue;
			}
			$author = $user_id === (int) get_post_field( 'post_author', $id );
			self::send( $user->user_email, self::shipped_mail( $view, $author, self::prefs_url(), ! $author && ! in_array( $user_id, $voters, true ) ) );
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

	/**
	 * The member email for Planned, In early access or Shipped: subject,
	 * body, button and the stop link. Pure apart from translation.
	 *
	 * @param array<string,mixed> $view Requests::view().
	 * @return array<string,string>
	 */
	public static function shipped_mail( array $view, bool $is_author, string $prefs_url, bool $following = false ): array {
		$status = (string) ( $view['status'] ?? 'shipped' );
		$body   = $is_author
			/* translators: 1: request title, 2: status like "Shipped in 2026.42" */
			? sprintf( __( 'Good news. Your request "%1$s" is now marked %2$s.', 'riviantrackr-requests' ), $view['title'], $view['status_label'] )
			: ( $following
				/* translators: 1: request title, 2: status like "Shipped in 2026.42" */
				? sprintf( __( 'Good news. "%1$s", which you follow, is now marked %2$s.', 'riviantrackr-requests' ), $view['title'], $view['status_label'] )
				/* translators: 1: request title, 2: status like "Shipped in 2026.42" */
				: sprintf( __( 'Good news. "%1$s", which you voted for, is now marked %2$s.', 'riviantrackr-requests' ), $view['title'], $view['status_label'] ) );
		$label = trim( (string) ( $view['source_label'] ?? '' ) );
		if ( '' !== (string) ( $view['update_url'] ?? '' ) ) {
			$body .= "\n\n" . __( 'Release notes:', 'riviantrackr-requests' ) . ' ' . $view['update_url'];
		} elseif ( '' !== (string) ( $view['source_url'] ?? '' ) ) {
			$body .= "\n\n" . ( '' !== $label ? rtrim( $label, '.:' ) . ':' : __( 'Where we saw it:', 'riviantrackr-requests' ) ) . ' ' . $view['source_url'];
		} elseif ( '' !== $label ) {
			$body .= "\n\n" . rtrim( $label, '.' ) . '.';
		}
		$subjects = [
			/* translators: %s: request title */
			'planned' => __( 'Planned: %s', 'riviantrackr-requests' ),
			/* translators: %s: request title */
			'early'   => __( 'In early access: %s', 'riviantrackr-requests' ),
			/* translators: %s: request title */
			'shipped' => __( 'Shipped: %s', 'riviantrackr-requests' ),
		];
		return [
			'subject'     => sprintf( $subjects[ $status ] ?? $subjects['shipped'], $view['title'] ),
			'body'        => $body,
			'link'        => (string) $view['url'],
			'button'      => __( 'View request', 'riviantrackr-requests' ),
			'footnote'    => __( 'You get an email when something you posted, voted for or follow is planned or ships.', 'riviantrackr-requests' ),
			'unsubscribe' => $prefs_url,
		];
	}

	/**
	 * The member email as plain text. Pure apart from translation.
	 *
	 * @param array<string,mixed> $view Requests::view().
	 */
	public static function shipped_body( array $view, bool $is_author, string $prefs_url ): string {
		return self::plain( self::shipped_mail( $view, $is_author, $prefs_url ) );
	}

	/**
	 * Plain-text version of a mail. Pure apart from translation.
	 *
	 * @param array<string,string> $mail subject, body, link, button, footnote, unsubscribe.
	 */
	public static function plain( array $mail ): string {
		$text = (string) ( $mail['body'] ?? '' );
		if ( '' !== (string) ( $mail['link'] ?? '' ) ) {
			$text .= "\n\n" . ( '' !== (string) ( $mail['button'] ?? '' ) ? $mail['button'] . ': ' : '' ) . $mail['link'];
		}
		$foot = (string) ( $mail['footnote'] ?? $mail['footer'] ?? '' );
		if ( '' !== $foot ) {
			$text .= "\n\n--\n" . $foot;
		}
		if ( '' !== (string) ( $mail['unsubscribe'] ?? '' ) ) {
			$text .= ' ' . __( 'Turn these off here:', 'riviantrackr-requests' ) . ' ' . $mail['unsubscribe'];
		}
		return $text . "\n";
	}

	/**
	 * Send in the passkeys plugin's branded template, or as plain text.
	 *
	 * @param array<string,mixed> $mail subject, body, link, button, footnote, unsubscribe, headers, and what InviteService::render_branded() takes.
	 */
	public static function send( string $to, array $mail ): bool {
		$headers = (array) ( $mail['headers'] ?? [] );
		if ( class_exists( \RivianTrackr\Passkeys\Plugin::class ) && method_exists( \RivianTrackr\Passkeys\Plugin::class, 'invites' ) ) {
			try {
				$invites  = \RivianTrackr\Passkeys\Plugin::instance()->invites();
				$rendered = $invites->render_branded( $mail );
				return $invites->deliver(
					[
						'to'      => $to,
						'subject' => $rendered['subject'],
						'message' => $rendered['html'],
						'headers' => array_merge( [ 'Content-Type: text/html; charset=UTF-8' ], $headers ),
					]
				);
			} catch ( \Throwable $e ) {
				unset( $e ); // Fall through to plain text.
			}
		}
		return wp_mail( $to, (string) ( $mail['subject'] ?? '' ), self::plain( $mail ), $headers );
	}

	/* ───────────────────────── Owner ───────────────────────── */

	public function held( int $id, bool $spam ): void {
		$reason = $spam
			? __( 'Akismet thinks it may be spam.', 'riviantrackr-requests' )
			: __( 'Approve it to put it on the board.', 'riviantrackr-requests' );
		$this->owner(
			/* translators: %s: request title */
			sprintf( __( 'Request waiting for approval: %s', 'riviantrackr-requests' ), get_the_title( $id ) ),
			[
				self::summary( $id ),
				$reason,
				'',
				(string) get_post_field( 'post_content', $id ),
			],
			admin_url( 'post.php?post=' . $id . '&action=edit' ),
			__( 'Review it', 'riviantrackr-requests' )
		);
	}

	/** A member's request went live without a hold. Lets the owner check its type, status and vehicle. */
	public function posted( int $id ): void {
		$this->owner(
			/* translators: %s: request title */
			sprintf( __( 'New request: %s', 'riviantrackr-requests' ), get_the_title( $id ) ),
			[
				self::summary( $id ),
				'',
				(string) get_post_field( 'post_content', $id ),
			],
			admin_url( 'post.php?post=' . $id . '&action=edit' ),
			__( 'Check it', 'riviantrackr-requests' )
		);
	}

	/** "Wish · R2 · from Dana Smith (dana@example.com)" for owner emails. */
	private static function summary( int $id ): string {
		$view   = Requests::view( $id );
		$author = get_userdata( (int) get_post_field( 'post_author', $id ) );
		$who    = $author ? $author->display_name . ' (' . $author->user_email . ')' : __( 'a member', 'riviantrackr-requests' );
		/* translators: 1: type, 2: vehicles or "All models", 3: member name and email */
		return sprintf( __( '%1$s · %2$s · from %3$s', 'riviantrackr-requests' ), $view['type_label'], $view['vehicle'], $who );
	}

	public function reported( string $kind, int $id, int $count, string $reason = '', string $note = '' ): void {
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
				/* translators: %s: report reason */
				sprintf( __( 'Reason: %s', 'riviantrackr-requests' ), Requests::report_reason_label( $reason ) ) . ( '' !== $note ? ' “' . $note . '”' : '' ),
				/* translators: %d: number of reports */
				sprintf( _n( '%d report so far.', '%d reports so far.', $count, 'riviantrackr-requests' ), $count ),
				'',
				wp_strip_all_tags( (string) $text ),
			],
			$link,
			__( 'Look at it', 'riviantrackr-requests' )
		);
	}

	/** @param array<int,array{id:int,quote:string,reason:string}> $matches Release matches. */
	public function release_matches( int $update_id, array $matches ): void {
		$lines = [];
		foreach ( $matches as $match ) {
			$lines[] = '• ' . get_the_title( $match['id'] ) . "\n" . '"' . $match['quote'] . '"';
			$lines[] = '';
		}
		array_pop( $lines );
		$this->owner(
			/* translators: 1: number of matches, 2: release title */
			sprintf( _n( '%1$d request may be covered by %2$s', '%1$d requests may be covered by %2$s', count( $matches ), 'riviantrackr-requests' ), count( $matches ), get_the_title( $update_id ) ),
			$lines,
			Admin::matches_url(),
			__( 'Approve or skip', 'riviantrackr-requests' )
		);
	}

	/** @param array<int,array{id:int,quote:string,reason:string,label:string}> $matches Article matches. */
	public function news_matches( int $post_id, array $matches ): void {
		$lines = [];
		foreach ( $matches as $match ) {
			$lines[] = '• ' . get_the_title( $match['id'] ) . "\n" . '"' . $match['quote'] . '"' . ( '' !== $match['label'] ? "\n" . $match['label'] : '' );
			$lines[] = '';
		}
		array_pop( $lines );
		$this->owner(
			/* translators: 1: number of matches, 2: article title */
			sprintf( _n( '%1$d request may be planned, per %2$s', '%1$d requests may be planned, per %2$s', count( $matches ), 'riviantrackr-requests' ), count( $matches ), get_the_title( $post_id ) ),
			$lines,
			Admin::matches_url(),
			__( 'Approve or skip', 'riviantrackr-requests' )
		);
	}

	/** @param array<int,array{keep:int,merge:int[],reason:string}> $groups Suggested merges. */
	public function duplicates( array $groups ): void {
		$lines = [];
		foreach ( $groups as $g ) {
			$lines[] = '• ' . get_the_title( (int) $g['keep'] ) . ' (' . Requests::votes( (int) $g['keep'] ) . ')';
			foreach ( (array) $g['merge'] as $id ) {
				$lines[] = '  + ' . get_the_title( (int) $id ) . ' (' . Requests::votes( (int) $id ) . ')';
			}
			$lines[] = (string) $g['reason'];
			$lines[] = '';
		}
		array_pop( $lines );
		$this->owner(
			/* translators: %d: number of suggested merges */
			sprintf( _n( '%d possible duplicate on the board', '%d possible duplicates on the board', count( $groups ), 'riviantrackr-requests' ), count( $groups ) ),
			$lines,
			Duplicates::url(),
			__( 'Review and merge', 'riviantrackr-requests' )
		);
	}

	/** @param string[] $lines Body lines. */
	private function owner( string $subject, array $lines, string $link, string $button ): void {
		self::send(
			$this->settings->notify_email(),
			[
				'subject'  => $subject,
				'body'     => implode( "\n", $lines ),
				'link'     => $link,
				'button'   => $button,
				'footnote' => __( 'Sent by Owner requests on RivianTrackr.', 'riviantrackr-requests' ),
			]
		);
	}
}
