<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The board summary: one email a day or a week with what was added, planned,
 * put in early access or shipped.
 *
 * Every member gets it weekly until they pick Off, Daily or Weekly on
 * My account → Notifications (passkeys 1.20.0 and later). At 8 AM site time a cron job
 * covers the day before, and on Mondays the week before. Votes and comments
 * are not activity, so a day with nothing else sends nothing. The links in
 * the footer are signed, so changing or stopping it needs no sign-in.
 */
final class Summary {

	/** User meta: 'daily', 'weekly' or 'off'. Missing means DEFAULT. */
	public const META = 'riviantrackr_requests_summary';
	/** What members get until they choose. */
	public const DEFAULT = 'weekly';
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
		if ( '' === $value ) {
			// Someone who turned off emails about their requests doesn't start with this one.
			return '' === (string) get_user_meta( $user_id, Notifier::OPT_OUT_META, true ) ? self::DEFAULT : 'off';
		}
		return isset( self::SHOWN[ $value ] ) ? $value : 'off';
	}

	/** Save Off, Daily or Weekly for a member. */
	public static function set_choice( int $user_id, string $value ): bool {
		update_user_meta( $user_id, self::META, isset( self::SHOWN[ $value ] ) ? $value : 'off' );
		return true;
	}

	/**
	 * Members after $after who get this period, by choice or by default.
	 *
	 * @return array<int,int>
	 */
	public static function recipients( string $period, int $after, int $limit ): array {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WP_User_Query can't page by ID.
				$wpdb->prepare(
					"SELECT DISTINCT u.ID FROM {$wpdb->users} u
					LEFT JOIN {$wpdb->usermeta} c ON c.user_id = u.ID AND c.meta_key = %s
					LEFT JOIN {$wpdb->usermeta} o ON o.user_id = u.ID AND o.meta_key = %s AND o.meta_value <> ''
					WHERE u.ID > %d AND ( c.meta_value = %s OR ( %s = %s AND COALESCE( c.meta_value, '' ) = '' AND o.umeta_id IS NULL ) )
					ORDER BY u.ID LIMIT %d",
					self::META,
					Notifier::OPT_OUT_META,
					$after,
					$period,
					$period,
					self::DEFAULT,
					$limit
				)
			)
		);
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

	/** One batch: members after $after who get this period, then book the next batch. */
	public function send( string $period, int $start, int $end, int $after ): void {
		$ids = self::recipients( $period, $after, self::BATCH );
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
	 * @return array<string,array{title:string,note:string,count:int,rows:array<int,array{title:string,url:string,line:string,votes:string}>,more:string,more_url:string}>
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
			// One release for all of them goes under the heading, several go on the rows.
			$versions = array_unique( array_column( $views, 'version' ) );
			$one      = in_array( $key, [ 'shipped', 'early' ], true ) && 1 === count( $versions ) ? (string) reset( $versions ) : '';
			$rows     = [];
			foreach ( array_slice( $views, 0, $shown ) as $v ) {
				$votes  = (int) $v['votes'];
				$rows[] = [
					'title' => html_entity_decode( (string) $v['title'], ENT_QUOTES, 'UTF-8' ),
					'url'   => (string) $v['url'],
					'line'  => match ( true ) {
						'planned' === $key => Requests::excerpt( (string) ( $v['source_label'] ?? '' ), 100 ),
						/* translators: %s: software version, like 2026.42 */
						'new' !== $key && '' === $one && '' !== $v['version'] => sprintf( __( 'In software %s', 'riviantrackr-requests' ), $v['version'] ),
						default => '',
					},
					/* translators: %s: number of votes */
					'votes' => 'new' === $key ? sprintf( _n( '%s vote', '%s votes', $votes, 'riviantrackr-requests' ), number_format_i18n( $votes ) ) : '',
				];
			}
			$rest = $count - count( $rows );
			$more = match ( $key ) {
				/* translators: %s: number of requests */
				'shipped' => _n( 'See %s more shipped request', 'See %s more shipped requests', $rest, 'riviantrackr-requests' ),
				/* translators: %s: number of requests */
				'early'   => _n( 'See %s more in early access', 'See %s more in early access', $rest, 'riviantrackr-requests' ),
				/* translators: %s: number of requests */
				'planned' => _n( 'See %s more planned request', 'See %s more planned requests', $rest, 'riviantrackr-requests' ),
				default   => '', // The button under the last section covers these.
			};
			// Early access sits under the board's Planned tab.
			$tab         = 'early' === $key ? 'planned' : $key;
			$out[ $key ] = [
				'title'    => match ( $key ) {
					'shipped' => __( 'Shipped', 'riviantrackr-requests' ),
					'early'   => __( 'Early access', 'riviantrackr-requests' ),
					'planned' => __( 'Planned', 'riviantrackr-requests' ),
					'new'     => __( 'New', 'riviantrackr-requests' ),
				},
				'note'     => self::note( $key, $one, $count, $rest > 0 ? count( $rows ) : 0 ),
				'count'    => $count,
				'rows'     => $rows,
				'more'     => $rest > 0 && '' !== $more ? sprintf( $more, number_format_i18n( $rest ) ) : '',
				'more_url' => $board_url . ( str_contains( $board_url, '?' ) ? '&' : '?' ) . 'tab=' . $tab,
			];
		}
		return $out;
	}

	/** The line under a section's heading that says what it means. Pure apart from translation. */
	private static function note( string $key, string $version, int $count, int $top ): string {
		if ( 'shipped' === $key ) {
			/* translators: %s: software version, like 2026.42 */
			return '' !== $version ? sprintf( __( 'Out now in software %s.', 'riviantrackr-requests' ), $version ) : __( 'Out now.', 'riviantrackr-requests' );
		}
		if ( 'early' === $key ) {
			/* translators: %s: software version, like 2026.42 */
			return '' !== $version ? sprintf( __( 'Some owners already have software %s.', 'riviantrackr-requests' ), $version ) : __( 'Some owners already have this software.', 'riviantrackr-requests' );
		}
		if ( 'planned' === $key ) {
			return _n( 'Rivian says this is coming.', 'Rivian says these are coming.', $count, 'riviantrackr-requests' );
		}
		return $top > 0
			/* translators: %s: how many requests are listed */
			? sprintf( __( 'The %s with the most votes.', 'riviantrackr-requests' ), number_format_i18n( $top ) )
			: __( 'Vote for what you want Rivian to build.', 'riviantrackr-requests' );
	}

	/* ───────────────────────── The email ───────────────────────── */

	/**
	 * The headline and subject: the biggest news in one plain sentence, like
	 * "3 owner requests shipped last week". Pure apart from translation.
	 *
	 * @param array<string,array{count:int}> $sections sections().
	 */
	public static function subject( array $sections, string $period ): string {
		$key   = (string) array_key_first( $sections );
		$count = (int) ( $sections[ $key ]['count'] ?? 0 );
		$when  = 'weekly' === $period ? __( 'last week', 'riviantrackr-requests' ) : __( 'yesterday', 'riviantrackr-requests' );
		$text  = match ( $key ) {
			/* translators: 1: number of requests, 2: "last week" or "yesterday" */
			'shipped' => _n( '%1$s owner request shipped %2$s', '%1$s owner requests shipped %2$s', $count, 'riviantrackr-requests' ),
			/* translators: 1: number of requests, 2: "last week" or "yesterday" */
			'early'   => _n( '%1$s owner request reached early access %2$s', '%1$s owner requests reached early access %2$s', $count, 'riviantrackr-requests' ),
			/* translators: 1: number of requests */
			'planned' => _n( '%1$s owner request is now planned', '%1$s owner requests are now planned', $count, 'riviantrackr-requests' ),
			/* translators: 1: number of requests, 2: "last week" or "yesterday" */
			default   => _n( '%1$s new owner request %2$s', '%1$s new owner requests %2$s', $count, 'riviantrackr-requests' ),
		};
		return sprintf( $text, number_format_i18n( $count ), $when );
	}

	/**
	 * The sentence under the headline with everything else that happened:
	 * "Another 6 are now planned, and owners posted 111 new ones." Pure apart
	 * from translation.
	 *
	 * @param array<string,array{count:int}> $sections sections().
	 */
	public static function intro( array $sections ): string {
		$lead = (string) array_key_first( $sections );
		if ( 'new' === $lead ) {
			return __( 'Vote for what you want Rivian to build.', 'riviantrackr-requests' );
		}
		$parts = [];
		foreach ( array_slice( $sections, 1, null, true ) as $key => $s ) {
			$count = (int) $s['count'];
			$text  = match ( $key ) {
				/* translators: %s: number of requests */
				'early'   => _n( '%s more reached early access', '%s more reached early access', $count, 'riviantrackr-requests' ),
				/* translators: %s: number of requests */
				'planned' => _n( '%s more is now planned', '%s more are now planned', $count, 'riviantrackr-requests' ),
				/* translators: %s: number of requests */
				default   => _n( 'owners posted %s new one', 'owners posted %s new ones', $count, 'riviantrackr-requests' ),
			};
			$parts[] = sprintf( $text, number_format_i18n( $count ) );
		}
		if ( [] === $parts ) {
			return '';
		}
		$last = array_pop( $parts );
		/* translators: 1: what happened, 2: the last thing that happened */
		$line = [] === $parts ? $last : sprintf( __( '%1$s, and %2$s', 'riviantrackr-requests' ), implode( ', ', $parts ), $last );
		return ucfirst( $line ) . '.';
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
		$board  = ( new Settings() )->board_url();
		$intro  = self::intro( $sections );
		$name   = __( 'RivianTrackr Owner requests board', 'riviantrackr-requests' );
		$new    = [ 'new' ] === array_keys( $sections ) ? $sections['new'] : null;
		$all    = null !== $new && $new['count'] > count( $new['rows'] );
		return [
			'subject'     => self::subject( $sections, $period ),
			'kicker'      => $name,
			'dateline'    => $dates,
			'body'        => $name . "\n" . $dates . "\n\n" . ( '' !== $intro ? $intro . "\n\n" : '' ) . self::text( $sections ),
			'body_html'   => static fn( array $c ): string => self::html( $sections, $intro, $c ),
			'link'        => $all ? $new['more_url'] : $board,
			/* translators: %s: number of requests */
			'button'      => $all ? sprintf( __( 'See all %s new requests', 'riviantrackr-requests' ), number_format_i18n( $new['count'] ) ) : __( 'See all requests', 'riviantrackr-requests' ),
			'fallback'    => false, // Every title is a link already.
			'footer'      => $weekly
				? __( 'You get this on Mondays because you have a RivianTrackr account. Quiet weeks are skipped.', 'riviantrackr-requests' )
				: __( 'Sent daily from the RivianTrackr Owner requests board. Quiet days are skipped.', 'riviantrackr-requests' ),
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
			$lines = [ $s['title'] . ': ' . $s['note'] ];
			foreach ( $s['rows'] as $row ) {
				$extra   = '' !== $row['line'] ? $row['line'] : $row['votes'];
				$lines[] = $row['title'] . ( '' !== $extra ? ' (' . $extra . ')' : '' ) . "\n" . $row['url'];
			}
			if ( '' !== $s['more'] ) {
				$lines[] = $s['more'] . ': ' . $s['more_url'];
			}
			$blocks[] = implode( "\n", $lines );
		}
		return implode( "\n\n", $blocks );
	}

	/**
	 * The intro and sections as email HTML, in the passkeys palette. Its
	 * rtpk- classes let the template switch the colors in dark mode. New
	 * requests on their own need no section heading: the headline says it.
	 *
	 * @param array<string,array<string,mixed>> $sections sections().
	 * @param array<string,string>              $c        InviteService::palette().
	 */
	public static function html( array $sections, string $intro, array $c ): string {
		$html  = '' !== $intro ? '<p class="rtpk-t" style="margin:0;font-size:15px;line-height:1.6;color:' . $c['text'] . ';">' . esc_html( $intro ) . '</p>' : '';
		$table = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"';
		$alone = [ 'new' ] === array_keys( $sections );
		foreach ( $sections as $s ) {
			if ( ! $alone ) {
				$html .= $table . ' style="margin-top:24px;"><tr><td class="rtpk-line" style="padding-top:24px;border-top:1px solid ' . $c['border'] . ';">'
					. '<h2 class="rtpk-h" style="margin:0;font-size:18px;font-weight:700;line-height:1.3;color:' . $c['heading'] . ';">' . esc_html( $s['title'] ) . '</h2>'
					. '<p class="rtpk-s" style="margin:2px 0 0;font-size:14px;line-height:1.45;color:' . $c['secondary'] . ';">' . esc_html( $s['note'] ) . '</p></td></tr></table>';
			}
			$html .= $table . ' style="margin-top:8px;">';
			foreach ( $s['rows'] as $row ) {
				$html .= '<tr><td valign="top" style="padding:6px 0;">'
					. '<a href="' . esc_url( $row['url'] ) . '" class="rtpk-h" style="font-size:15px;font-weight:600;line-height:1.4;color:' . $c['heading'] . ';text-decoration:none;">' . esc_html( $row['title'] ) . '</a>'
					. ( '' !== $row['line'] ? '<div class="rtpk-s" style="margin-top:2px;font-size:14px;line-height:1.45;color:' . $c['secondary'] . ';">' . esc_html( $row['line'] ) . '</div>' : '' )
					. '</td>'
					. ( '' !== $row['votes'] ? '<td valign="top" align="right" class="rtpk-s" style="padding:6px 0 6px 16px;font-size:14px;line-height:1.5;white-space:nowrap;color:' . $c['secondary'] . ';">' . esc_html( $row['votes'] ) . '</td>' : '' )
					. '</tr>';
			}
			$html .= '</table>';
			if ( '' !== $s['more'] ) {
				$html .= '<p style="margin:6px 0 0;font-size:14px;font-weight:500;line-height:1.45;"><a href="' . esc_url( $s['more_url'] ) . '" class="rtpk-l" style="color:' . $c['link'] . ';">' . esc_html( $s['more'] ) . '</a></p>';
			}
		}
		return $html . '<div style="height:12px;line-height:12px;font-size:0;">&nbsp;</div>';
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
