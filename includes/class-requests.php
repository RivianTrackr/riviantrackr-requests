<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What a request is: its type, status, vote count and links, and the one
 * place statuses change. Static helpers marked pure are tested.
 */
final class Requests {

	public const META_TYPE      = '_rtr_type';
	public const META_STATUS    = '_rtr_status';
	public const META_VOTES     = '_rtr_votes';
	public const META_VEHICLE   = '_rtr_vehicle';
	public const META_UPDATE    = '_rtr_update_id';
	public const META_SRC_URL   = '_rtr_source_url';
	public const META_SRC_LABEL = '_rtr_source_label';
	public const META_DUPE_OF   = '_rtr_duplicate_of';
	public const META_CHECK     = '_rtr_check';
	public const META_REPORTS   = '_rtr_reports';
	/** Why each member reported: list of {user, reason, note, time}. */
	public const META_REPORT_WHY = '_rtr_report_why';
	public const REPORT_NOTE_MAX = 280;

	/** Report reasons. The first three only apply to requests, not comments. */
	public const REPORT_REASONS = [
		'duplicate' => 'Duplicate',
		'exists'    => 'Already in the software',
		'hardware'  => 'Hardware, not software',
		'spam'      => 'Spam or an ad',
		'rude'      => 'Rude or offensive',
		'other'     => 'Something else',
	];
	public const REPORT_REQUEST_ONLY = [ 'duplicate', 'exists', 'hardware' ];
	public const META_OUTSIDE   = '_rtr_votes_outside';

	public const META_CLOSED_NOTE = '_rtr_closed_note';
	/** When a request first became Planned or In early access (Unix time), for the history line. */
	public const META_PLANNED_AT = '_rtr_planned_at';
	/** When a request last reached each step: status => Unix time, for the history line. */
	public const META_HISTORY = '_rtr_history';
	/** The steps the history line shows, in order. */
	public const STEPS = [
		'planned' => 'Planned',
		'early'   => 'Early access',
		'shipped' => 'Shipped',
	];
	/** A reply from RivianTrackr, shown on the request page. */
	public const META_OFFICIAL = '_rtr_official';
	public const OFFICIAL_MAX  = 600;
	/** Members who follow a request without voting (post meta), and what a member follows (user meta). */
	public const META_FOLLOWERS = '_rtr_followers';
	public const META_FOLLOWING = '_rtr_following';
	public const CLOSED_NOTE_MAX  = 280;

	public const INDEX_TRANSIENT = 'rtr_index';

	public const TYPES = [
		'bug'  => 'Bug',
		'wish' => 'Wish',
	];

	/** Models a request can name, in display order. */
	public const VEHICLES = [ 'R1T', 'R1S', 'R2' ];

	/**
	 * Picked models as stored: known models only, in display order, joined
	 * with ", ". Takes a list or a stored string. Pure.
	 *
	 * @param string|string[] $input
	 */
	public static function vehicles( string|array $input ): string {
		$picked = is_array( $input ) ? $input : explode( ',', $input );
		$picked = array_map( static fn( $v ): string => strtoupper( trim( (string) $v ) ), $picked );
		return implode( ', ', array_values( array_intersect( self::VEHICLES, $picked ) ) );
	}

	/** A known reason for this kind, or ''. Pure. */
	public static function report_reason( string $reason, string $kind ): string {
		$reason = sanitize_key( $reason );
		if ( ! isset( self::REPORT_REASONS[ $reason ] ) ) {
			return '';
		}
		return 'comment' === $kind && in_array( $reason, self::REPORT_REQUEST_ONLY, true ) ? '' : $reason;
	}

	public static function report_reason_label( string $reason ): string {
		return isset( self::REPORT_REASONS[ $reason ] ) ? __( self::REPORT_REASONS[ $reason ], 'riviantrackr-requests' ) : __( 'No reason given', 'riviantrackr-requests' ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- Fixed set.
	}

	/**
	 * Adds or replaces one member's reason in the stored list, keeping the
	 * last 50. Pure.
	 *
	 * @param mixed $stored
	 * @return array<int,array{user:int,reason:string,note:string,time:int}>
	 */
	public static function add_report_why( $stored, int $user_id, string $reason, string $note, int $time ): array {
		$list = [];
		foreach ( is_array( $stored ) ? $stored : [] as $row ) {
			if ( is_array( $row ) && (int) ( $row['user'] ?? 0 ) > 0 && (int) $row['user'] !== $user_id ) {
				$list[] = [
					'user'   => (int) $row['user'],
					'reason' => (string) ( $row['reason'] ?? '' ),
					'note'   => (string) ( $row['note'] ?? '' ),
					'time'   => (int) ( $row['time'] ?? 0 ),
				];
			}
		}
		$list[] = [ 'user' => $user_id, 'reason' => $reason, 'note' => $note, 'time' => $time ];
		return array_slice( $list, -50 );
	}

	/**
	 * "Duplicate (2), Spam or an ad" for a stored list. Pure.
	 *
	 * @param mixed $stored
	 */
	public static function report_summary( $stored ): string {
		$counts = [];
		foreach ( is_array( $stored ) ? $stored : [] as $row ) {
			$label            = self::report_reason_label( is_array( $row ) ? (string) ( $row['reason'] ?? '' ) : '' );
			$counts[ $label ] = ( $counts[ $label ] ?? 0 ) + 1;
		}
		arsort( $counts );
		$parts = [];
		foreach ( $counts as $label => $n ) {
			$parts[] = $n > 1 ? $label . ' (' . $n . ')' : $label;
		}
		return implode( ', ', $parts );
	}

	/** What a request shows for its models: none picked, or every one, reads All models. Pure. */
	public static function vehicle_label( string $stored ): string {
		$picked = self::vehicles( $stored );
		if ( '' === $picked || count( explode( ', ', $picked ) ) === count( self::VEHICLES ) ) {
			return __( 'All models', 'riviantrackr-requests' );
		}
		return $picked;
	}

	/** The vehicle checkboxes for the post and edit forms. */
	public static function vehicle_field( string $stored = '' ): string {
		$on  = '' === $stored ? [] : explode( ', ', $stored );
		$out = '<fieldset class="rtr-pick rtr-pick--multi"><legend>' . esc_html__( 'Vehicle', 'riviantrackr-requests' ) . ' <span class="rtr-pick__hint">' . esc_html__( 'Leave blank for all models', 'riviantrackr-requests' ) . '</span></legend><div class="rtr-pick__opts">';
		foreach ( self::VEHICLES as $model ) {
			$out .= '<label><input type="checkbox" name="vehicle" value="' . esc_attr( $model ) . '"' . checked( in_array( $model, $on, true ), true, false ) . '> <span>' . esc_html( $model ) . '</span></label>';
		}
		return $out . '</div></fieldset>';
	}

	public const STATUSES = [
		'open'    => 'Open',
		'planned' => 'Planned',
		'early'   => 'In early access',
		'shipped' => 'Shipped',
		'closed'  => 'Closed',
	];

	public static function type( int $id ): string {
		$type = (string) get_post_meta( $id, self::META_TYPE, true );
		return isset( self::TYPES[ $type ] ) ? $type : 'wish';
	}

	public static function status( int $id ): string {
		$status = (string) get_post_meta( $id, self::META_STATUS, true );
		return isset( self::STATUSES[ $status ] ) ? $status : 'open';
	}

	public static function votes( int $id ): int {
		return (int) get_post_meta( $id, self::META_VOTES, true );
	}

	public static function update_id( int $id ): int {
		return (int) get_post_meta( $id, self::META_UPDATE, true );
	}

	/** @return array{url:string,label:string} */
	public static function source( int $id ): array {
		return [
			'url'   => (string) get_post_meta( $id, self::META_SRC_URL, true ),
			'label' => (string) get_post_meta( $id, self::META_SRC_LABEL, true ),
		];
	}

	/** The reply from RivianTrackr: plain text, paragraphs kept, trimmed to OFFICIAL_MAX. Pure apart from sanitizing. */
	public static function clean_official( string $text ): string {
		$text = (string) preg_replace( "/\n{3,}/", "\n\n", str_replace( "\r", '', sanitize_textarea_field( $text ) ) );
		return trim( mb_substr( trim( $text ), 0, self::OFFICIAL_MAX ) );
	}

	/**
	 * The reply as escaped HTML with its http and https addresses as links, before paragraphs. Pure.
	 * Links to $site_host (with or without www.) open in the same tab, others in a new one.
	 */
	public static function official_html( string $text, string $site_host ): string {
		$site  = self::bare_host( $site_host );
		$parts = preg_split( '~(https?://[^\s<>"\']+)~i', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$html  = '';
		foreach ( (array) $parts as $i => $part ) {
			if ( 0 === $i % 2 ) {
				$html .= esc_html( $part );
				continue;
			}
			$url  = rtrim( $part, '.,;:!?\'"' );
			$tail = substr( $part, strlen( $url ) );
			while ( str_ends_with( $url, ')' ) && substr_count( $url, '(' ) < substr_count( $url, ')' ) ) {
				$url  = substr( $url, 0, -1 );
				$tail = ')' . $tail;
			}
			$host = self::bare_host( (string) parse_url( $url, PHP_URL_HOST ) );
			if ( '' === $host ) {
				$html .= esc_html( $part );
				continue;
			}
			$attrs = ( '' !== $site && $host === $site ) ? '' : ' target="_blank" rel="noopener"';
			$html .= '<a href="' . esc_attr( $url ) . '"' . $attrs . '>' . esc_html( $url ) . '</a>' . esc_html( $tail );
		}
		return $html;
	}

	private static function bare_host( string $host ): string {
		$host = strtolower( $host );
		return str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	public static function set_official( int $id, string $text ): void {
		$text = self::clean_official( $text );
		'' !== $text ? update_post_meta( $id, self::META_OFFICIAL, $text ) : delete_post_meta( $id, self::META_OFFICIAL );
	}

	/**
	 * A list of user IDs with one added or taken away, unique and positive. Pure.
	 *
	 * @param mixed $list
	 * @return int[]
	 */
	public static function toggle_id( $list, int $id, bool $on ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', is_array( $list ) ? $list : [] ), static fn( int $i ): bool => $i > 0 ) ) );
		$ids = array_values( array_diff( $ids, [ $id ] ) );
		if ( $on && $id > 0 ) {
			$ids[] = $id;
		}
		return $ids;
	}

	/** Follow or unfollow: kept on the request and on the member, so either side is one read. */
	public static function set_follow( int $id, int $user_id, bool $on ): void {
		update_post_meta( $id, self::META_FOLLOWERS, self::toggle_id( get_post_meta( $id, self::META_FOLLOWERS, true ), $user_id, $on ) );
		update_user_meta( $user_id, self::META_FOLLOWING, self::toggle_id( get_user_meta( $user_id, self::META_FOLLOWING, true ), $id, $on ) );
	}

	/** @return int[] */
	public static function followers( int $id ): array {
		return self::toggle_id( get_post_meta( $id, self::META_FOLLOWERS, true ), 0, false );
	}

	/** @return int[] */
	public static function following( int $user_id ): array {
		return self::toggle_id( get_user_meta( $user_id, self::META_FOLLOWING, true ), 0, false );
	}

	/** A one-line note shown on a closed request, trimmed to CLOSED_NOTE_MAX. Pure apart from sanitizing. */
	public static function clean_closed_note( string $note ): string {
		return trim( mb_substr( sanitize_text_field( $note ), 0, self::CLOSED_NOTE_MAX ) );
	}

	/** Saves the closed note, or removes it when empty. */
	public static function set_closed_note( int $id, string $note ): void {
		$note = self::clean_closed_note( $note );
		'' !== $note ? update_post_meta( $id, self::META_CLOSED_NOTE, $note ) : delete_post_meta( $id, self::META_CLOSED_NOTE );
	}

	/** Shipped and closed requests leave the main list for the Shipped and Closed tabs. Pure. */
	public static function is_done( string $status ): bool {
		return in_array( $status, [ 'shipped', 'closed' ], true );
	}

	/**
	 * "Rivian Software Update 2026.42" → "2026.42". Titles without the
	 * prefix come back unchanged, like the updates plugin's widget. Pure.
	 */
	public static function version_label( string $title ): string {
		$stripped = preg_replace( '/^\s*rivian\s+software\s+update\s+/i', '', $title );
		return trim( null !== $stripped && '' !== trim( $stripped ) ? $stripped : $title );
	}

	/**
	 * Where a status tag links: the release, or the source when a shipped
	 * request has no release. Pure.
	 *
	 * @param array<string,mixed> $v Requests::view().
	 */
	public static function status_link( array $v ): string {
		if ( ! in_array( $v['status'], [ 'early', 'shipped' ], true ) ) {
			return '';
		}
		if ( '' !== $v['update_url'] ) {
			return (string) $v['update_url'];
		}
		return 'shipped' === $v['status'] ? (string) ( $v['source_url'] ?? '' ) : '';
	}

	/** "Shipped in 2026.42", "In early access" and so on. Pure. */
	public static function status_label( string $status, string $version = '' ): string {
		if ( 'shipped' === $status && '' !== $version ) {
			/* translators: %s: software version, like 2026.42 */
			return sprintf( __( 'Shipped in %s', 'riviantrackr-requests' ), $version );
		}
		if ( 'early' === $status && '' !== $version ) {
			/* translators: %s: software version, like 2026.42 */
			return sprintf( __( 'In early access in %s', 'riviantrackr-requests' ), $version );
		}
		return __( self::STATUSES[ $status ] ?? self::STATUSES['open'], 'riviantrackr-requests' ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- Fixed set above.
	}

	/**
	 * Whether search engines should index a request page. Thin requests stay
	 * out of Google until they earn some votes. Pure.
	 */
	public static function indexable( string $post_status, string $status, int $votes, int $threshold ): bool {
		return 'publish' === $post_status && 'closed' !== $status && $votes >= max( 0, $threshold );
	}

	/** First $max characters of plain text, cut at a word. Pure. */
	public static function excerpt( string $text, int $max ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$cut   = mb_substr( $text, 0, $max );
		$space = mb_strrpos( $cut, ' ' );
		return rtrim( false !== $space ? mb_substr( $cut, 0, $space ) : $cut, " ,.;:" ) . '…';
	}

	/**
	 * Change a request's status. The one way statuses move, so watchers
	 * (voter emails, cache purge) hear about every change.
	 */
	public static function set_status( int $id, string $status, int $update_id = 0 ): void {
		if ( ! isset( self::STATUSES[ $status ] ) ) {
			return;
		}
		$old = self::status( $id );
		update_post_meta( $id, self::META_STATUS, $status );
		if ( in_array( $status, [ 'planned', 'early' ], true ) && ! get_post_meta( $id, self::META_PLANNED_AT, true ) ) {
			update_post_meta( $id, self::META_PLANNED_AT, time() );
		}
		if ( $old !== $status && isset( self::STEPS[ $status ] ) ) {
			$history            = get_post_meta( $id, self::META_HISTORY, true );
			$history            = is_array( $history ) ? $history : [];
			$history[ $status ] = time();
			update_post_meta( $id, self::META_HISTORY, $history );
		}
		if ( $update_id > 0 ) {
			update_post_meta( $id, self::META_UPDATE, $update_id );
		} elseif ( in_array( $status, [ 'open', 'planned' ], true ) ) {
			delete_post_meta( $id, self::META_UPDATE );
		}
		self::flush_index();
		if ( $old !== $status ) {
			/**
			 * A request moved to a new status.
			 *
			 * @param int    $id     Request ID.
			 * @param string $status New status.
			 * @param string $old    Previous status.
			 */
			do_action( 'riviantrackr_requests_status_changed', $id, $status, $old );
		}
	}

	/**
	 * The steps a request went through up to where it is now, oldest first:
	 * "Planned Dec 17 · Early access Dec 19 · Shipped Jan 4". Earlier steps
	 * come from the recorded history only; the current step falls back to
	 * $current_time (from before history was kept). Open and closed
	 * requests have none. Pure.
	 *
	 * @param mixed $history Stored status => time map.
	 * @return array<int,array{status:string,time:int}>
	 */
	public static function timeline( $history, string $status, int $current_time = 0 ): array {
		$keys = array_keys( self::STEPS );
		$at   = array_search( $status, $keys, true );
		if ( false === $at ) {
			return [];
		}
		$history = is_array( $history ) ? $history : [];
		$out     = [];
		foreach ( array_slice( $keys, 0, $at + 1 ) as $step ) {
			$time = (int) ( $history[ $step ] ?? 0 );
			if ( $step === $status && $time <= 0 ) {
				$time = $current_time;
			}
			if ( $time > 0 ) {
				$out[] = [
					'status' => $step,
					'time'   => $time,
				];
			}
		}
		return $out;
	}

	/** One request's timeline, with the release's dates or the Planned time for requests from before history was kept. */
	public static function history( int $id ): array {
		$status = self::status( $id );
		$update = self::update_id( $id );
		$time   = 0;
		if ( 'planned' === $status ) {
			$time = (int) get_post_meta( $id, self::META_PLANNED_AT, true );
		} elseif ( $update > 0 ) {
			$date = (string) get_post_meta( $update, 'shipped' === $status ? '_rsu_date_released' : '_rsu_date_noticed', true );
			$time = '' !== $date ? (int) strtotime( $date . ' 12:00 UTC' ) : 0;
		}
		return self::timeline( get_post_meta( $id, self::META_HISTORY, true ), $status, $time );
	}

	/** Everything the board and the account tab show for one request. */
	public static function view( int $id ): array {
		$status    = self::status( $id );
		$update_id = self::update_id( $id );
		$version   = $update_id > 0 ? self::version_label( (string) get_the_title( $update_id ) ) : '';
		$post      = get_post( $id );
		return [
			'id'           => $id,
			'title'        => (string) get_the_title( $id ),
			'url'          => (string) get_permalink( $id ),
			'type'         => self::type( $id ),
			'type_label'   => __( self::TYPES[ self::type( $id ) ], 'riviantrackr-requests' ), // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- Fixed set above.
			'status'       => $status,
			'status_label' => self::status_label( $status, $version ),
			'votes'        => self::votes( $id ),
			'comments'     => (int) get_comments_number( $id ),
			'date'         => $post instanceof \WP_Post ? (string) $post->post_date_gmt : '',
			'vehicle'      => self::vehicle_label( (string) get_post_meta( $id, self::META_VEHICLE, true ) ),
			'update_url'   => $update_id > 0 ? (string) get_permalink( $update_id ) : '',
			'source_url'   => (string) get_post_meta( $id, self::META_SRC_URL, true ),
			'source_label' => (string) get_post_meta( $id, self::META_SRC_LABEL, true ),
			'version'      => $version,
		];
	}

	/**
	 * Published requests the duplicate check can compare against: id,
	 * title, a short excerpt and status. Cached until a request changes.
	 *
	 * @return array<int,array{id:int,title:string,excerpt:string,status:string}>
	 */
	public static function index(): array {
		$cached = get_transient( self::INDEX_TRANSIENT );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$out = [];
		foreach ( get_posts(
			[
				'post_type'      => PostType::TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 2000,
				'no_found_rows'  => true,
			]
		) as $post ) {
			$status = self::status( (int) $post->ID );
			if ( 'closed' === $status ) {
				continue;
			}
			$out[] = [
				'id'      => (int) $post->ID,
				'title'   => (string) $post->post_title,
				'excerpt' => self::excerpt( (string) $post->post_content, 200 ),
				'status'  => $status,
				'type'    => self::type( (int) $post->ID ),
			];
		}
		set_transient( self::INDEX_TRANSIENT, $out, DAY_IN_SECONDS );
		return $out;
	}

	/**
	 * Fold one request into another: its votes move over (members who voted
	 * for both keep one vote), and it closes as a duplicate that links there.
	 */
	public static function merge( int $from, int $to ): void {
		Votes::move( $from, $to );
		update_post_meta( $from, self::META_DUPE_OF, $to );
		update_post_meta( $from, '_rtr_closed_reason', 'duplicate' );
		self::set_status( $from, 'closed' );
		if ( 'pending' === get_post_status( $from ) ) {
			wp_update_post(
				[
					'ID'          => $from,
					'post_status' => 'publish',
				]
			);
		}
	}

	public static function flush_index(): void {
		delete_transient( self::INDEX_TRANSIENT );
	}
}
