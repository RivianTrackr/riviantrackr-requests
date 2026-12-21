<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The board summary: one opt-in email a day or a week with what was added,
 * planned, put in early access or shipped.
 *
 * Members pick Off, Daily or Weekly on My account → Notifications (passkeys
 * 1.20.0 and later); it is off until they do. At 8 AM site time a cron job
 * covers the day before, and on Mondays the week before. Votes and comments
 * are not activity, so a day with nothing else sends nothing. The links in
 * the footer are signed, so changing or stopping it needs no sign-in.
 */
final class Summary {

	/** User meta: 'daily' or 'weekly'. Missing means off. */
	public const META = 'riviantrackr_requests_summary';
	/** User meta: the last one sent, "weekly:{end}", so a rerun never sends twice. */
	public const SENT_META = '_rtr_summary_sent';
	public const EVENT     = 'riviantrackr_requests_summary';
	public const SEND      = 'riviantrackr_requests_summary_send';
	public const ACTION    = 'rtr-summary';
	/** Emails per cron run, so other scheduled jobs get their turn. */
	public const BATCH = 50;
	/** Requests listed per section before "See all". */
	public const SHOWN = [
		'daily'  => 5,
		'weekly' => 3,
	];

	public function register_hooks(): void {
		add_action( 'init', [ $this, 'schedule' ] );
		add_action( self::EVENT, [ $this, 'run' ] );
		add_action( self::SEND, [ $this, 'send' ], 10, 4 );
		add_action( 'login_form_' . self::ACTION, [ $this, 'handle_link' ] );
		add_filter( 'riviantrackr_passkeys_notifications', [ $this, 'add_choice' ], 10, 2 );
	}

	/* ───────────────────────── The setting ───────────────────────── */

	public static function choice( int $user_id ): string {
		$value = (string) get_user_meta( $user_id, self::META, true );
		return isset( self::SHOWN[ $value ] ) ? $value : 'off';
	}

	/** Save Off, Daily or Weekly for a member. */
	public static function set_choice( int $user_id, string $value ): bool {
		if ( isset( self::SHOWN[ $value ] ) ) {
			update_user_meta( $user_id, self::META, $value );
		} else {
			delete_user_meta( $user_id, self::META );
		}
		return true;
	}

	/**
	 * The Off, Daily, Weekly row on the Notifications tab.
	 *
	 * @param array<int,array<string,mixed>> $items Notification items.
	 * @param \WP_User|null                  $user  The member.
	 * @return array<int,array<string,mixed>>
	 */
	public function add_choice( $items, $user = null ): array {
		$items = is_array( $items ) ? $items : [];
		// Older passkeys versions would draw this as a switch.
		if ( ! $user instanceof \WP_User || ! defined( 'RivianTrackr\\Passkeys\\Notifications::CHOICES' ) ) {
			return $items;
		}
		$items[] = [
			'id'      => 'requests_summary',
			'label'   => __( 'Owner requests summary', 'riviantrackr-requests' ),
			'choices' => [
				'off'    => [
					'label' => __( 'Off', 'riviantrackr-requests' ),
					'desc'  => __( 'New, planned and shipped requests from the whole board, in one email.', 'riviantrackr-requests' ),
				],
				'daily'  => [
					'label' => __( 'Daily', 'riviantrackr-requests' ),
					'desc'  => __( 'What was added, planned or shipped the day before, at 8 AM ET. Quiet days are skipped.', 'riviantrackr-requests' ),
				],
				'weekly' => [
					'label' => __( 'Weekly', 'riviantrackr-requests' ),
					'desc'  => __( 'What was added, planned or shipped the week before, Mondays at 8 AM ET. Quiet weeks are skipped.', 'riviantrackr-requests' ),
				],
			],
			'value'   => self::choice( (int) $user->ID ),
			'set'     => [ self::class, 'set_choice' ],
			'order'   => 21,
		];
		return $items;
	}

	/* ───────────────────────── Schedule ───────────────────────── */

	/** The next 8 AM in the given time's zone. Pure. */
	public static function next_run( \DateTimeImmutable $now ): \DateTimeImmutable {
		$today = $now->setTime( 8, 0 );
		return $now < $today ? $today : $today->modify( '+1 day' );
	}

	/**
	 * The time a summary covers: yesterday, or last Monday through Sunday.
	 * The end is not included. Pure.
	 *
	 * @return array{0:\DateTimeImmutable,1:\DateTimeImmutable}
	 */
	public static function window( string $period, \DateTimeImmutable $now ): array {
		$end = $now->setTime( 0, 0 );
		if ( 'weekly' === $period ) {
			$end = $end->modify( '-' . ( (int) $end->format( 'N' ) - 1 ) . ' days' );
			return [ $end->modify( '-7 days' ), $end ];
		}
		return [ $end->modify( '-1 day' ), $end ];
	}

	/** Booked one run at a time, so 8 AM stays 8 AM when the clocks change. */
	public function schedule(): void {
		if ( ! wp_next_scheduled( self::EVENT ) ) {
			wp_schedule_single_event( self::next_run( new \DateTimeImmutable( 'now', wp_timezone() ) )->getTimestamp(), self::EVENT );
		}
	}

	/** Cron, 8 AM: start the daily send, and on Mondays the weekly one. */
	public function run(): void {
		$now = new \DateTimeImmutable( 'now', wp_timezone() );
		foreach ( '1' === $now->format( 'N' ) ? [ 'daily', 'weekly' ] : [ 'daily' ] as $period ) {
			[ $start, $end ] = self::window( $period, $now );
			$this->send( $period, $start->getTimestamp(), $end->getTimestamp(), 0 );
		}
	}

	/** One batch: members after $after who picked this period, then book the next batch. */
	public function send( string $period, int $start, int $end, int $after ): void {
		global $wpdb;
		$ids = array_map(
			'intval',
			$wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WP_User_Query can't page by ID.
				$wpdb->prepare( "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value = %s AND user_id > %d ORDER BY user_id LIMIT %d", self::META, $period, $after, self::BATCH )
			)
		);
		if ( [] === $ids ) {
			return;
		}
		$sections = self::sections( self::collect( $start, $end ), $period, ( new Settings() )->board_url() );
		if ( [] === $sections ) {
			return; // A quiet day or week.
		}
		foreach ( $ids as $id ) {
			$user = get_userdata( $id );
			$mark = $period . ':' . $end;
			if ( ! $user instanceof \WP_User || '' === $user->user_email || get_user_meta( $id, self::SENT_META, true ) === $mark ) {
				continue;
			}
			update_user_meta( $id, self::SENT_META, $mark );
			Notifier::send( $user->user_email, self::mail( $sections, $period, self::dates( $period, $start, $end ), self::link( $id, 'daily' === $period ? 'weekly' : 'daily' ), self::link( $id, 'off' ) ) );
		}
		if ( count( $ids ) === self::BATCH ) {
			wp_schedule_single_event( time() + 30, self::SEND, [ $period, $start, $end, max( $ids ) ] );
		}
	}

	/* ───────────────────────── What happened ───────────────────────── */

	/**
	 * Requests that moved or were added in the window, by where they are
	 * now, most votes first. A request that was posted and planned in the
	 * same window counts as planned only.
	 *
	 * @return array{shipped:array<int,array<string,mixed>>,early:array<int,array<string,mixed>>,planned:array<int,array<string,mixed>>,new:array<int,array<string,mixed>>}
	 */
	public static function collect( int $start, int $end ): array {
		$out   = [
			'shipped' => [],
			'early'   => [],
			'planned' => [],
			'new'     => [],
		];
		$query = [
			'post_type'      => PostType::TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => 500,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		];
		$moved = get_posts(
			$query + [
				'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery
					[
						'key'     => Requests::META_STATUS,
						'value'   => array_keys( Requests::STEPS ),
						'compare' => 'IN',
					],
				],
			]
		);
		foreach ( array_map( 'intval', $moved ) as $id ) {
			$history = Requests::history( $id );
			$last    = end( $history );
			if ( $last && $last['time'] >= $start && $last['time'] < $end && isset( $out[ $last['status'] ] ) ) {
				$out[ $last['status'] ][] = Requests::view( $id );
			}
		}
		$added = get_posts(
			$query + [
				'date_query' => [
					[
						'column'    => 'post_date_gmt',
						'after'     => gmdate( 'Y-m-d H:i:s', $start ),
						'before'    => gmdate( 'Y-m-d H:i:s', $end - 1 ),
						'inclusive' => true,
					],
				],
			]
		);
		foreach ( array_map( 'intval', $added ) as $id ) {
			if ( 'open' === Requests::status( $id ) ) {
				$out['new'][] = Requests::view( $id );
			}
		}
		foreach ( $out as $key => $views ) {
			usort( $views, static fn( array $a, array $b ): int => $b['votes'] <=> $a['votes'] );
			$out[ $key ] = $views;
		}
		return $out;
	}

	/**
	 * The email's sections, in order: shipped, early access, planned, new.
	 * Empty ones are left out. Pure apart from translation.
	 *
	 * @param array<string,array<int,array<string,mixed>>> $found collect().
	 * @return array<string,array{title:string,count:int,rows:array<int,array{title:string,url:string,meta:string}>,more:string,more_url:string}>
	 */
	public static function sections( array $found, string $period, string $board_url ): array {
		$shown = self::SHOWN[ $period ] ?? self::SHOWN['weekly'];
		$out   = [];
		foreach ( [ 'shipped', 'early', 'planned', 'new' ] as $key ) {
			$views = array_values( $found[ $key ] ?? [] );
			$count = count( $views );
			if ( 0 === $count ) {
				continue;
			}
			// One release for all of them goes in the heading, several go on the rows.
			$versions = array_unique( array_column( $views, 'version' ) );
			$one      = in_array( $key, [ 'shipped', 'early' ], true ) && 1 === count( $versions ) ? (string) reset( $versions ) : '';
			$rows     = [];
			foreach ( array_slice( $views, 0, $shown ) as $v ) {
				$rows[] = [
					'title' => html_entity_decode( (string) $v['title'], ENT_QUOTES, 'UTF-8' ),
					'url'   => (string) $v['url'],
					'meta'  => self::row_meta( $key, $v, '' === $one ),
				];
			}
			/* translators: %s: number of requests */
			$more = [
				'shipped' => __( 'See all %s shipped requests', 'riviantrackr-requests' ),
				'early'   => __( 'See all %s requests in early access', 'riviantrackr-requests' ),
				'planned' => __( 'See all %s newly planned requests', 'riviantrackr-requests' ),
				'new'     => __( 'See all %s new requests', 'riviantrackr-requests' ),
			];
			// Early access sits under the board's Planned tab.
			$tab         = 'early' === $key ? 'planned' : $key;
			$out[ $key ] = [
				'title'    => match ( $key ) {
					'planned' => __( 'Now planned', 'riviantrackr-requests' ),
					'new'     => $count > $shown && 'weekly' === $period ? __( 'Top new requests', 'riviantrackr-requests' ) : __( 'New', 'riviantrackr-requests' ),
					default   => Requests::status_label( $key, $one ),
				},
				'count'    => $count,
				'rows'     => $rows,
				'more'     => $count > $shown ? sprintf( $more[ $key ], number_format_i18n( $count ) ) : '',
				'more_url' => $board_url . ( str_contains( $board_url, '?' ) ? '&' : '?' ) . 'tab=' . $tab,
			];
		}
		return $out;
	}

	/**
	 * "Coming in Q1, per Wassym Bensaid · 87 votes". Pure apart from translation.
	 *
	 * @param array<string,mixed> $v Requests::view().
	 */
	private static function row_meta( string $key, array $v, bool $with_version ): string {
		$parts = [];
		if ( 'new' === $key ) {
			$parts[] = (string) $v['type_label'];
			if ( __( 'All models', 'riviantrackr-requests' ) !== $v['vehicle'] ) {
				$parts[] = (string) $v['vehicle'];
			}
		} elseif ( 'planned' === $key ) {
			$parts[] = rtrim( Requests::excerpt( (string) ( $v['source_label'] ?? '' ), 100 ), '. ' );
		} elseif ( $with_version ) {
			$parts[] = (string) $v['version'];
		}
		/* translators: %s: number of votes */
		$parts[] = sprintf( _n( '%s vote', '%s votes', (int) $v['votes'], 'riviantrackr-requests' ), number_format_i18n( (int) $v['votes'] ) );
		return implode( ' · ', array_filter( $parts ) );
	}

	/* ───────────────────────── The email ───────────────────────── */

	/**
	 * "9 new requests on the board", or "Last week on the board: 3 shipped,
	 * 6 planned" when something moved. Pure apart from translation.
	 *
	 * @param array<string,array{count:int}> $sections sections().
	 */
	public static function subject( array $sections, string $period ): string {
		$counts = array_map( static fn( array $s ): int => (int) $s['count'], $sections );
		$moves  = [];
		foreach ( [
			/* translators: %s: number of requests */
			'shipped' => __( '%s shipped', 'riviantrackr-requests' ),
			/* translators: %s: number of requests */
			'early'   => __( '%s in early access', 'riviantrackr-requests' ),
			/* translators: %s: number of requests */
			'planned' => __( '%s planned', 'riviantrackr-requests' ),
		] as $key => $text ) {
			if ( ( $counts[ $key ] ?? 0 ) > 0 ) {
				$moves[] = sprintf( $text, number_format_i18n( $counts[ $key ] ) );
			}
		}
		if ( [] === $moves ) {
			$new = $counts['new'] ?? 0;
			/* translators: %s: number of requests */
			return sprintf( _n( '%s new request on the board', '%s new requests on the board', $new, 'riviantrackr-requests' ), number_format_i18n( $new ) );
		}
		$lead = 'weekly' === $period
			/* translators: %s: a list like "3 shipped, 6 planned" */
			? __( 'Last week on the board: %s', 'riviantrackr-requests' )
			/* translators: %s: a list like "3 shipped, 6 planned" */
			: __( 'Yesterday on the board: %s', 'riviantrackr-requests' );
		return sprintf( $lead, implode( ', ', $moves ) );
	}

	/** "Monday, Dec 21, 2026" or "Dec 14 to 20, 2026" (site time). */
	public static function dates( string $period, int $start, int $end ): string {
		if ( 'weekly' !== $period ) {
			return (string) wp_date( 'l, M j, Y', $start );
		}
		$last       = $end - 1;
		$same_year  = wp_date( 'Y', $start ) === wp_date( 'Y', $last );
		$same_month = $same_year && wp_date( 'n', $start ) === wp_date( 'n', $last );
		/* translators: 1: first day, 2: last day */
		return sprintf( __( '%1$s to %2$s', 'riviantrackr-requests' ), wp_date( $same_year ? 'M j' : 'M j, Y', $start ), wp_date( $same_month ? 'j, Y' : 'M j, Y', $last ) );
	}

	/**
	 * The whole email for Notifier::send(). Pure apart from translation.
	 *
	 * @param array<string,array<string,mixed>> $sections sections().
	 * @return array<string,mixed>
	 */
	public static function mail( array $sections, string $period, string $dates, string $switch_url, string $stop_url ): array {
		$weekly = 'weekly' === $period;
		return [
			'subject'     => self::subject( $sections, $period ),
			'dateline'    => $dates,
			'body'        => self::text( $sections ),
			'body_html'   => static fn( array $c ): string => self::html( $sections, $c ),
			'link'        => ( new Settings() )->board_url(),
			'button'      => __( 'Open the board', 'riviantrackr-requests' ),
			'fallback'    => false, // Every title is a link already.
			'footnote'    => $weekly
				? __( 'You get this on Mondays when something was added, planned or shipped. Quiet weeks are skipped.', 'riviantrackr-requests' )
				: __( 'You get this on days when something was added, planned or shipped. Quiet days are skipped.', 'riviantrackr-requests' ),
			'manage'      => $weekly ? __( 'Switch to daily', 'riviantrackr-requests' ) : __( 'Switch to weekly', 'riviantrackr-requests' ),
			'manage_url'  => $switch_url,
			'unsubscribe' => $stop_url,
			'headers'     => [
				'List-Unsubscribe: <' . $stop_url . '>',
				'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
			],
		];
	}

	/** @param array<string,array<string,mixed>> $sections sections(). */
	public static function text( array $sections ): string {
		$blocks = [];
		foreach ( $sections as $s ) {
			$lines = [ $s['title'] ];
			foreach ( $s['rows'] as $row ) {
				$lines[] = $row['title'] . ' (' . $row['meta'] . ')' . "\n" . $row['url'];
			}
			if ( '' !== $s['more'] ) {
				$lines[] = $s['more'] . ': ' . $s['more_url'];
			}
			$blocks[] = implode( "\n", $lines );
		}
		return implode( "\n\n", $blocks );
	}

	/**
	 * The sections as email HTML, in the passkeys palette. Its rtpk- classes
	 * let the template switch the colors in dark mode.
	 *
	 * @param array<string,array<string,mixed>> $sections sections().
	 * @param array<string,string>              $c        InviteService::palette().
	 */
	public static function html( array $sections, array $c ): string {
		$html = '';
		foreach ( $sections as $s ) {
			$html .= '<h2 class="rtpk-h" style="margin:24px 0 0;font-size:16px;font-weight:600;line-height:1.35;color:' . $c['heading'] . ';">' . esc_html( $s['title'] ) . '</h2>'
				. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">';
			foreach ( $s['rows'] as $i => $row ) {
				$html .= '<tr><td class="rtpk-line" style="padding:12px 0;' . ( $i > 0 ? 'border-top:1px solid ' . $c['border'] . ';' : '' ) . '">'
					. '<a href="' . esc_url( $row['url'] ) . '" class="rtpk-h" style="font-size:15px;font-weight:600;line-height:1.4;color:' . $c['heading'] . ';text-decoration:underline;text-decoration-color:#8a857b;text-decoration-thickness:1px;text-underline-offset:3px;">' . esc_html( $row['title'] ) . '</a>'
					. '<div class="rtpk-s" style="margin-top:2px;font-size:13px;line-height:1.45;color:' . $c['secondary'] . ';">' . esc_html( $row['meta'] ) . '</div></td></tr>';
			}
			$html .= '</table>';
			if ( '' !== $s['more'] ) {
				$html .= '<p style="margin:4px 0 0;font-size:14px;font-weight:500;line-height:1.45;"><a href="' . esc_url( $s['more_url'] ) . '" class="rtpk-l" style="color:' . $c['link'] . ';">' . esc_html( $s['more'] ) . '</a></p>';
			}
		}
		return $html . '<div style="height:16px;line-height:16px;font-size:0;">&nbsp;</div>';
	}

	/* ───────────────────────── Footer links ───────────────────────── */

	/** A signed link that sets a member's choice without signing in. */
	public static function link( int $user_id, string $to ): string {
		return add_query_arg(
			[
				'action' => self::ACTION,
				'u'      => $user_id,
				'to'     => $to,
				'k'      => self::key( $user_id, $to ),
			],
			site_url( 'wp-login.php', 'login' )
		);
	}

	public static function key( int $user_id, string $to ): string {
		return substr( hash_hmac( 'sha256', 'rtr-summary|' . $user_id . '|' . $to, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * wp-login.php?action=rtr-summary. A GET shows a button (mail scanners
	 * open links); a POST, from that button or the mail app's one-click
	 * unsubscribe, saves the choice.
	 */
	public function handle_link(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- The HMAC key in the link is the authorisation.
		$uid = absint( $_REQUEST['u'] ?? 0 );
		$to  = sanitize_key( wp_unslash( (string) ( $_REQUEST['to'] ?? '' ) ) );
		$key = sanitize_key( wp_unslash( (string) ( $_REQUEST['k'] ?? '' ) ) );
		// phpcs:enable
		$name  = __( 'Owner requests summary', 'riviantrackr-requests' );
		$texts = [
			'off'    => [ __( 'Stop the Owner requests summary?', 'riviantrackr-requests' ), __( 'Stop these emails', 'riviantrackr-requests' ), __( 'Done. You won’t get the summary any more.', 'riviantrackr-requests' ) ],
			'daily'  => [ __( 'Get the Owner requests summary every day instead of every week?', 'riviantrackr-requests' ), __( 'Switch to daily', 'riviantrackr-requests' ), __( 'Done. You’ll get the summary daily, at 8 AM ET.', 'riviantrackr-requests' ) ],
			'weekly' => [ __( 'Get the Owner requests summary every week instead of every day?', 'riviantrackr-requests' ), __( 'Switch to weekly', 'riviantrackr-requests' ), __( 'Done. You’ll get the summary weekly, Mondays at 8 AM ET.', 'riviantrackr-requests' ) ],
		];
		nocache_headers();
		if ( ! isset( $texts[ $to ] ) || ! hash_equals( self::key( $uid, $to ), $key ) || ! get_userdata( $uid ) ) {
			login_header( $name, '', new \WP_Error( 'rtr_summary', esc_html__( 'This link doesn’t work. It may have been copied only in part.', 'riviantrackr-requests' ) ) );
			login_footer();
			exit;
		}
		if ( 'POST' === strtoupper( sanitize_text_field( wp_unslash( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ) ) ) {
			self::set_choice( $uid, $to );
			login_header( $name, '<p class="message">' . esc_html( $texts[ $to ][2] ) . '</p>' );
			echo '<p id="nav"><a href="' . esc_url( Notifier::prefs_url() ) . '">' . esc_html__( 'Change it in My account', 'riviantrackr-requests' ) . '</a></p>';
			login_footer();
			exit;
		}
		login_header( $name, '<p class="message">' . esc_html( $texts[ $to ][0] ) . '</p>' );
		echo '<form method="post" action="' . esc_url( self::link( $uid, $to ) ) . '"><p class="submit"><button type="submit" class="button button-primary button-large">' . esc_html( $texts[ $to ][1] ) . '</button></p></form>';
		login_footer();
		exit;
	}
}
