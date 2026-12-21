<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Everything the board does after the page loads. Pages are the same for
 * everyone (Cloudflare caches them), so who is signed in, their votes and
 * fresh counts come from one uncached admin-ajax call, rtr_state, which
 * also hands out the REST nonce the POSTs below need.
 *
 * POST riviantrackr-requests/v1/vote     {id, on, note?}
 * POST riviantrackr-requests/v1/check    {type, title, details}
 * POST riviantrackr-requests/v1/submit   {type, title, details, vehicle[]}
 * POST riviantrackr-requests/v1/report   {kind, id}
 * POST riviantrackr-requests/v1/edit     {id, type, title, details}
 */
final class Rest {

	public const TITLE_MIN   = 10;
	public const TITLE_MAX   = 120;
	public const DETAILS_MIN = 20;
	public const DETAILS_MAX = 4000;

	public function __construct( private Settings $settings, private Notifier $notifier ) {}

	public function register_hooks(): void {
		add_action( 'rest_api_init', [ $this, 'routes' ] );
		add_action( 'wp_ajax_rtr_state', [ $this, 'state' ] );
		add_action( 'wp_ajax_nopriv_rtr_state', [ $this, 'state' ] );
		add_action( 'wp_ajax_rtr_mod_form', [ $this, 'mod_form' ] );
	}

	/** The moderator fields for the edit dialog, never part of the cached page. */
	public function mod_form(): void {
		nocache_headers();
		$id = absint( $_GET['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only, capability checked.
		if ( ! current_user_can( 'edit_others_posts' ) || ! self::is_live( $id ) ) {
			wp_send_json_error( null, 403 );
		}
		wp_send_json_success( [ 'html' => Single::mod_fields( $id ) ] );
	}

	public function routes(): void {
		$member = static fn(): bool => is_user_logged_in();
		foreach ( [ 'vote', 'check', 'submit', 'report', 'edit', 'delete', 'follow' ] as $route ) {
			register_rest_route(
				RTR_REST_NAMESPACE,
				'/' . $route,
				[
					'methods'             => 'POST',
					'callback'            => [ $this, $route ],
					'permission_callback' => $member,
				]
			);
		}
	}

	/* ───────────────────────── State ───────────────────────── */

	public function state(): void {
		nocache_headers();
		$user_id = get_current_user_id();
		$out     = [
			'signedIn' => $user_id > 0,
			'counts'   => self::counts(),
			'votes'    => [],
		];
		if ( $user_id > 0 ) {
			$out['nonce']    = wp_create_nonce( 'wp_rest' );
			$out['votes']    = Votes::mine( $user_id );
			$out['follows']  = Requests::following( $user_id );
			$out['userId']   = $user_id;
			$out['moderator'] = current_user_can( 'edit_others_posts' );
		}
		wp_send_json_success( $out );
	}

	/** @return array<int,int> Request ID => votes, for every published request. */
	private static function counts(): array {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT p.ID, m.meta_value FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = %s AND p.post_status = 'publish'",
				Requests::META_VOTES,
				PostType::TYPE
			)
		);
		$out = [];
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->ID ] = (int) $row->meta_value;
		}
		return $out;
	}

	/* ───────────────────────── Vote ───────────────────────── */

	public function vote( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id   = (int) $request->get_param( 'id' );
		$on   = (bool) $request->get_param( 'on' );
		$user = wp_get_current_user();
		if ( ! self::is_live( $id ) ) {
			return new \WP_Error( 'rtr_missing', __( 'That request is gone.', 'riviantrackr-requests' ), [ 'status' => 404 ] );
		}
		if ( $on && Requests::is_done( Requests::status( $id ) ) ) {
			return new \WP_Error( 'rtr_done', __( 'Voting is closed on this one.', 'riviantrackr-requests' ), [ 'status' => 409 ] );
		}
		if ( ! RateLimit::hit( $user->ID, 'vote', MINUTE_IN_SECONDS, 30 ) ) {
			return self::slow_down();
		}
		$count = $on ? Votes::add( $id, $user->ID ) : Votes::remove( $id, $user->ID );
		Cache::purge_post( $id ); // The page names recent voters.

		$note      = trim( sanitize_textarea_field( (string) $request->get_param( 'note' ) ) );
		$commented = false;
		if ( $on && '' !== $note && comments_open( $id ) ) {
			$comment   = wp_new_comment(
				[
					'comment_post_ID'      => $id,
					'comment_content'      => mb_substr( $note, 0, self::DETAILS_MAX ),
					'user_id'              => $user->ID,
					'comment_author'       => $user->display_name,
					'comment_author_email' => $user->user_email,
					'comment_author_url'   => '',
					'comment_type'         => 'comment',
				],
				true
			);
			$commented = ! is_wp_error( $comment ) && $comment > 0;
		}

		return new \WP_REST_Response(
			[
				'id'        => $id,
				'on'        => $on,
				'votes'     => $count,
				'commented' => $commented,
			]
		);
	}

	/* ───────────────────────── Duplicate check ───────────────────────── */

	public function check( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$draft = self::draft( $request );
		if ( is_wp_error( $draft ) ) {
			return $draft;
		}
		$key    = self::check_key( $draft );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return new \WP_REST_Response( self::present( $cached ) );
		}

		$user_id = get_current_user_id();
		$items   = Requests::index();
		$result  = [
			'source'  => 'keywords',
			'matches' => [],
		];

		if ( [] !== $items && $this->settings->claude_on() && RateLimit::hit( $user_id, 'check', HOUR_IN_SECONDS, 10 ) ) {
			$shortlist = Candidates::shortlist( $draft['title'] . ' ' . $draft['details'], $items );
			$allowed   = array_map( static fn( array $i ): int => (int) $i['id'], $shortlist );
			$response  = [] === $shortlist ? new \WP_Error( 'rtr_empty', '' ) : Claude::send( Claude::duplicate_body( $draft, $shortlist ), 8 );
			$parsed    = is_wp_error( $response ) ? $response : Claude::parse_duplicates( $response, $allowed );
			if ( ! is_wp_error( $parsed ) ) {
				$result = [
					'source'  => 'claude',
					'matches' => $parsed,
				];
			}
		}
		if ( 'keywords' === $result['source'] ) {
			foreach ( Candidates::keyword_matches( $draft['title'] . ' ' . $draft['details'], $items ) as $id ) {
				$result['matches'][] = [
					'id'       => $id,
					'relation' => 'related',
					'reason'   => '',
				];
			}
		}

		set_transient( $key, $result, HOUR_IN_SECONDS );
		return new \WP_REST_Response( self::present( $result ) );
	}

	/** Same text, same answer, for an hour. */
	private static function check_key( array $draft ): string {
		return 'rtr_chk_' . md5( strtolower( $draft['type'] . '|' . $draft['title'] . '|' . $draft['details'] ) );
	}

	/** A check result with the details the form shows. */
	private static function present( array $result ): array {
		$matches = [];
		foreach ( $result['matches'] as $match ) {
			if ( ! self::is_live( (int) $match['id'] ) ) {
				continue;
			}
			$matches[] = Requests::view( (int) $match['id'] ) + [
				'relation' => $match['relation'],
				'reason'   => $match['reason'],
			];
		}
		return [
			'source'  => $result['source'],
			'matches' => $matches,
		];
	}

	/* ───────────────────────── Submit ───────────────────────── */

	public function submit( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$draft = self::draft( $request );
		if ( is_wp_error( $draft ) ) {
			return $draft;
		}
		$user = wp_get_current_user();
		if ( self::posted_today( $user->ID ) >= 3 ) {
			return new \WP_Error( 'rtr_daily', __( 'That’s three requests today. Post more tomorrow.', 'riviantrackr-requests' ), [ 'status' => 429 ] );
		}

		// Every member's request waits for an editor's approval. Editors' own go live.
		$trusted = user_can( $user, 'edit_others_posts' );
		$spam    = ! $trusted && Spam::is_spam( $user, $draft['title'], $draft['details'] );
		$status  = $trusted ? 'publish' : 'pending';

		$id = wp_insert_post(
			[
				'post_type'      => PostType::TYPE,
				'post_status'    => $status,
				'post_title'     => $draft['title'],
				'post_content'   => $draft['details'],
				'post_author'    => $user->ID,
				'comment_status' => 'open',
			],
			true
		);
		if ( is_wp_error( $id ) ) {
			return new \WP_Error( 'rtr_save', __( 'That didn’t save. Try again in a minute.', 'riviantrackr-requests' ), [ 'status' => 500 ] );
		}

		update_post_meta( $id, Requests::META_TYPE, $draft['type'] );
		update_post_meta( $id, Requests::META_STATUS, 'open' );
		$vehicle = self::picked_vehicles( $request );
		if ( '' !== $vehicle ) {
			update_post_meta( $id, Requests::META_VEHICLE, $vehicle );
		}
		if ( $spam ) {
			update_post_meta( $id, '_rtr_akismet', 'spam' );
		}
		$check = get_transient( self::check_key( $draft ) );
		if ( is_array( $check ) && [] !== $check['matches'] ) {
			update_post_meta( $id, Requests::META_CHECK, $check );
		}
		Votes::add( $id, $user->ID );
		Requests::flush_index();

		if ( 'pending' === $status ) {
			$this->notifier->held( $id, $spam );
		} elseif ( ! $trusted ) {
			$this->notifier->posted( $id );
		}

		return new \WP_REST_Response(
			[
				'id'     => $id,
				'status' => $status,
				'url'    => 'publish' === $status ? get_permalink( $id ) : '',
			]
		);
	}


	/** A moderator moves a request to the trash from its page. It can be restored in wp-admin. */
	public function delete( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = absint( $request->get_param( 'id' ) );
		if ( ! current_user_can( 'delete_others_posts' ) || ! self::is_live( $id ) ) {
			return new \WP_Error( 'rtr_forbidden', __( 'You can’t delete this request.', 'riviantrackr-requests' ), [ 'status' => 403 ] );
		}
		Cache::purge_post( $id ); // Its page and the board, while the URL still resolves.
		if ( ! wp_trash_post( $id ) ) {
			return new \WP_Error( 'rtr_delete', __( 'That request couldn’t be deleted. Try again.', 'riviantrackr-requests' ), [ 'status' => 500 ] );
		}
		Requests::flush_index();
		return new \WP_REST_Response( [ 'url' => $this->settings->board_url() ] );
	}

	/**
	 * Moderators only: members can't edit a request once posted, so an
	 * approved request can't be rewritten unseen. Moderators edit any
	 * request at any status, and also send status,
	 * update_id, source_url, source_label, closed_reason and closed_note. Votes,
	 * comments and the slug stay.
	 */
	public function edit( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id   = absint( $request->get_param( 'id' ) );
		$user = wp_get_current_user();
		$mod  = user_can( $user, 'edit_others_posts' );
		if ( ! $mod ) {
			return new \WP_Error( 'rtr_no_edit', __( 'Requests can’t be edited once posted.', 'riviantrackr-requests' ), [ 'status' => 403 ] );
		}
		if ( ! self::is_live( $id ) ) {
			return new \WP_Error( 'rtr_missing', __( 'That request is gone.', 'riviantrackr-requests' ), [ 'status' => 404 ] );
		}
		$draft = self::draft( $request );
		if ( is_wp_error( $draft ) ) {
			return $draft;
		}
		if ( ! RateLimit::hit( $user->ID, 'edit', HOUR_IN_SECONDS, 10 ) ) {
			return self::slow_down();
		}
		$moderate = $mod && null !== $request->get_param( 'status' );
		if ( $moderate ) {
			$status = sanitize_key( (string) $request->get_param( 'status' ) );
			$update = absint( $request->get_param( 'update_id' ) );
			$url    = esc_url_raw( (string) $request->get_param( 'source_url' ) );
			$label  = sanitize_text_field( (string) $request->get_param( 'source_label' ) );
			$reason = sanitize_key( (string) $request->get_param( 'closed_reason' ) );
			$error  = isset( Requests::STATUSES[ $status ] ) ? Admin::status_error( $status, $url, $update ) : __( 'Pick a status.', 'riviantrackr-requests' );
			if ( '' !== $error ) {
				return new \WP_Error( 'rtr_status', $error, [ 'status' => 400 ] );
			}
			'' !== $url ? update_post_meta( $id, Requests::META_SRC_URL, $url ) : delete_post_meta( $id, Requests::META_SRC_URL );
			'' !== $label ? update_post_meta( $id, Requests::META_SRC_LABEL, $label ) : delete_post_meta( $id, Requests::META_SRC_LABEL );
			in_array( $reason, [ 'duplicate', 'fixed', 'off_topic', 'hardware' ], true ) ? update_post_meta( $id, '_rtr_closed_reason', $reason ) : delete_post_meta( $id, '_rtr_closed_reason' );
			Requests::set_closed_note( $id, (string) $request->get_param( 'closed_note' ) );
			Requests::set_official( $id, (string) $request->get_param( 'official' ) );
		}
		$saved = wp_update_post(
			[
				'ID'           => $id,
				'post_title'   => $draft['title'],
				'post_content' => $draft['details'],
			],
			true
		);
		if ( is_wp_error( $saved ) ) {
			return new \WP_Error( 'rtr_save', __( 'That didn’t save. Try again in a minute.', 'riviantrackr-requests' ), [ 'status' => 500 ] );
		}
		update_post_meta( $id, Requests::META_TYPE, $draft['type'] );
		$vehicle = self::picked_vehicles( $request );
		if ( '' === $vehicle ) {
			delete_post_meta( $id, Requests::META_VEHICLE );
		} else {
			update_post_meta( $id, Requests::META_VEHICLE, $vehicle );
		}
		if ( $moderate ) {
			Requests::set_status( $id, $status, in_array( $status, [ 'early', 'shipped' ], true ) ? $update : 0 );
		} else {
			update_post_meta( $id, '_rtr_edited', time() );
		}
		Requests::flush_index();
		return new \WP_REST_Response( [ 'url' => (string) get_permalink( $id ) ] );
	}

	private static function posted_today( int $user_id ): int {
		$query = new \WP_Query(
			[
				'post_type'      => PostType::TYPE,
				'post_status'    => [ 'publish', 'pending', 'draft', 'trash' ],
				'author'         => $user_id,
				'date_query'     => [ [ 'after' => '24 hours ago' ] ],
				'fields'         => 'ids',
				'posts_per_page' => 5,
				'no_found_rows'  => true,
			]
		);
		return count( $query->posts );
	}

	private static function picked_vehicles( \WP_REST_Request $request ): string {
		$raw = $request->get_param( 'vehicle' );
		return Requests::vehicles( is_array( $raw ) ? array_map( 'strval', $raw ) : (string) $raw );
	}

	/* ───────────────────────── Follow ───────────────────────── */

	/** Follow a request to hear when it's planned or ships, without voting. */
	public function follow( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = (int) $request->get_param( 'id' );
		if ( ! self::is_live( $id ) ) {
			return new \WP_Error( 'rtr_missing', __( 'That request is gone.', 'riviantrackr-requests' ), [ 'status' => 404 ] );
		}
		if ( ! RateLimit::hit( get_current_user_id(), 'follow', MINUTE_IN_SECONDS, 30 ) ) {
			return self::slow_down();
		}
		Requests::set_follow( $id, get_current_user_id(), (bool) $request->get_param( 'on' ) );
		return new \WP_REST_Response( [ 'ok' => true ] );
	}

	/* ───────────────────────── Report ───────────────────────── */

	public function report( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$kind    = 'comment' === $request->get_param( 'kind' ) ? 'comment' : 'request';
		$id      = (int) $request->get_param( 'id' );
		$user_id = get_current_user_id();
		if ( 'comment' === $kind ) {
			$comment = get_comment( $id );
			if ( ! $comment instanceof \WP_Comment || PostType::TYPE !== get_post_type( (int) $comment->comment_post_ID ) ) {
				return new \WP_Error( 'rtr_missing', __( 'That comment is gone.', 'riviantrackr-requests' ), [ 'status' => 404 ] );
			}
			$reports = (array) get_comment_meta( $id, Requests::META_REPORTS, true );
		} else {
			if ( ! self::is_live( $id ) ) {
				return new \WP_Error( 'rtr_missing', __( 'That request is gone.', 'riviantrackr-requests' ), [ 'status' => 404 ] );
			}
			$reports = (array) get_post_meta( $id, Requests::META_REPORTS, true );
		}
		$reason = Requests::report_reason( (string) $request->get_param( 'reason' ), $kind );
		if ( '' === $reason ) {
			return new \WP_Error( 'rtr_reason', __( 'Pick a reason.', 'riviantrackr-requests' ), [ 'status' => 400 ] );
		}
		$note = mb_substr( trim( sanitize_textarea_field( (string) $request->get_param( 'note' ) ) ), 0, Requests::REPORT_NOTE_MAX );
		if ( ! RateLimit::hit( $user_id, 'report', HOUR_IN_SECONDS, 10 ) ) {
			return self::slow_down();
		}
		$reports = array_values( array_filter( array_map( 'intval', $reports ) ) );
		$first   = ! in_array( $user_id, $reports, true );
		if ( $first ) {
			$reports[] = $user_id;
		}
		$get = 'comment' === $kind ? 'get_comment_meta' : 'get_post_meta';
		$set = 'comment' === $kind ? 'update_comment_meta' : 'update_post_meta';
		$set( $id, Requests::META_REPORTS, $reports );
		$set( $id, Requests::META_REPORT_WHY, Requests::add_report_why( $get( $id, Requests::META_REPORT_WHY, true ), $user_id, $reason, $note, time() ) );
		if ( $first ) {
			$this->notifier->reported( $kind, $id, count( $reports ), $reason, $note );
		}
		return new \WP_REST_Response( [ 'ok' => true ] );
	}

	/* ───────────────────────── Shared ───────────────────────── */

	/**
	 * Clean and validate a draft request.
	 *
	 * @return array{type:string,title:string,details:string}|\WP_Error
	 */
	public static function draft( \WP_REST_Request $request ): array|\WP_Error {
		return self::validate(
			(string) $request->get_param( 'type' ),
			(string) $request->get_param( 'title' ),
			(string) $request->get_param( 'details' )
		);
	}

	/**
	 * Pure validation, shared with tests.
	 *
	 * @return array{type:string,title:string,details:string}|\WP_Error
	 */
	public static function validate( string $type, string $title, string $details ): array|\WP_Error {
		$type    = isset( Requests::TYPES[ $type ] ) ? $type : 'wish';
		$title   = trim( (string) preg_replace( '/\s+/u', ' ', sanitize_text_field( $title ) ) );
		$details = trim( sanitize_textarea_field( $details ) );
		if ( mb_strlen( $title ) < self::TITLE_MIN || mb_strlen( $title ) > self::TITLE_MAX ) {
			/* translators: 1: minimum characters, 2: maximum characters */
			return new \WP_Error( 'rtr_title', sprintf( __( 'Give it a title between %1$d and %2$d characters.', 'riviantrackr-requests' ), self::TITLE_MIN, self::TITLE_MAX ), [ 'status' => 400 ] );
		}
		if ( mb_strlen( $details ) < self::DETAILS_MIN ) {
			return new \WP_Error( 'rtr_details', __( 'Add a sentence or two so others know what you mean.', 'riviantrackr-requests' ), [ 'status' => 400 ] );
		}
		return [
			'type'    => $type,
			'title'   => $title,
			'details' => mb_substr( $details, 0, self::DETAILS_MAX ),
		];
	}

	private static function is_live( int $id ): bool {
		return $id > 0 && PostType::TYPE === get_post_type( $id ) && 'publish' === get_post_status( $id );
	}

	private static function slow_down(): \WP_Error {
		return new \WP_Error( 'rtr_slow', __( 'Slow down a little and try again shortly.', 'riviantrackr-requests' ), [ 'status' => 429 ] );
	}
}
