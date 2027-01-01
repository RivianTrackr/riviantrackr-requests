<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * wp-admin: the request box on the edit screen; the list with status
 * views, a type filter, Approve, bulk status changes and Quick Edit for
 * type, status and vehicles; the Release matches queue; and settings.
 */
final class Admin {

	public function __construct( private Settings $settings ) {}

	public static function matches_url(): string {
		return admin_url( 'edit.php?post_type=' . PostType::TYPE . '&page=rtr-matches' );
	}

	public function register_hooks(): void {
		add_action( 'add_meta_boxes_' . PostType::TYPE, [ $this, 'meta_box' ] );
		add_action( 'add_meta_boxes', [ $this, 'drop_seo_boxes' ], PHP_INT_MAX, 1 );
		add_filter( 'wp_insert_post_data', [ $this, 'keep_comments_open' ], 10, 2 );
		add_action( 'save_post_' . PostType::TYPE, [ $this, 'save' ], 10, 2 );
		add_filter( 'manage_' . PostType::TYPE . '_posts_columns', [ $this, 'columns' ] );
		add_action( 'manage_' . PostType::TYPE . '_posts_custom_column', [ $this, 'column' ], 10, 2 );
		add_filter( 'manage_edit-' . PostType::TYPE . '_sortable_columns', [ $this, 'sortable' ] );
		add_action( 'pre_get_posts', [ $this, 'sort_by_votes' ] );
		add_action( 'pre_get_posts', [ $this, 'filter_list' ] );
		add_filter( 'views_edit-' . PostType::TYPE, [ $this, 'views' ], 100 );
		add_filter( 'manage_edit-' . PostType::TYPE . '_columns', [ $this, 'trim_columns' ], PHP_INT_MAX );
		add_action( 'restrict_manage_posts', [ $this, 'type_filter' ] );
		add_filter( 'post_row_actions', [ $this, 'row_actions' ], 10, 2 );
		add_filter( 'bulk_actions-edit-' . PostType::TYPE, [ $this, 'bulk_actions' ] );
		add_filter( 'handle_bulk_actions-edit-' . PostType::TYPE, [ $this, 'handle_bulk' ], 10, 3 );
		add_action( 'quick_edit_custom_box', [ $this, 'quick_edit' ], 10, 2 );
		add_action( 'admin_post_rtr_approve', [ $this, 'approve' ] );
		add_action( 'admin_menu', [ $this, 'menu' ] );
		add_action( 'admin_menu', [ $this, 'bubbles' ], 99 );
		add_filter( 'submenu_file', [ $this, 'submenu_file' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
		add_action( 'admin_post_rtr_merge', [ $this, 'merge' ] );
		add_action( 'admin_post_rtr_decide', [ $this, 'decide' ] );
		add_action( 'admin_post_rtr_settings', [ $this, 'save_settings' ] );
		add_action( 'admin_notices', [ $this, 'notices' ] );
	}

	/* ───────────────────────── Edit screen ───────────────────────── */

	public function meta_box(): void {
		add_meta_box( 'rtr-request', __( 'Request details', 'riviantrackr-requests' ), [ $this, 'render_box' ], PostType::TYPE, 'normal', 'high' );
		// Boxes from other plugins and core that mean nothing for a request.
		foreach ( [ 'aioseo-settings', 'wpseo_meta', 'slugdiv', 'postcustom', 'trackbacksdiv', 'commentstatusdiv' ] as $box ) {
			remove_meta_box( $box, PostType::TYPE, 'normal' );
			remove_meta_box( $box, PostType::TYPE, 'advanced' );
			remove_meta_box( $box, PostType::TYPE, 'side' );
		}
	}

	/** SEO plugins add their boxes late, so sweep them out after everyone else. */
	public function drop_seo_boxes( $post_type ): void {
		global $wp_meta_boxes;
		if ( PostType::TYPE !== $post_type || empty( $wp_meta_boxes[ PostType::TYPE ] ) ) {
			return;
		}
		foreach ( $wp_meta_boxes[ PostType::TYPE ] as $context => $priorities ) {
			foreach ( (array) $priorities as $priority => $boxes ) {
				foreach ( array_keys( (array) $boxes ) as $id ) {
					if ( str_starts_with( (string) $id, 'aioseo' ) || str_starts_with( (string) $id, 'wpseo' ) ) {
						unset( $wp_meta_boxes[ PostType::TYPE ][ $context ][ $priority ][ $id ] );
					}
				}
			}
		}
	}

	/** One field row in the Request details box. */
	private static function row( string $label, string $for, string $field, string $help = '' ): void {
		echo '<div class="rtra-field-row">';
		if ( '' !== $for ) {
			echo '<label class="rtra-field-label" for="' . esc_attr( $for ) . '">' . esc_html( $label ) . '</label>';
		} else {
			echo '<span class="rtra-field-label">' . esc_html( $label ) . '</span>';
		}
		if ( '' !== $help ) {
			echo '<p class="rtra-field-description">' . esc_html( $help ) . '</p>';
		}
		echo $field; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts below.
		echo '</div>';
	}

	/** @param array<string,string> $options Value => label. */
	private static function select( string $id, string $name, array $options, string $current ): string {
		$html = '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" class="rtra-input">';
		foreach ( $options as $value => $label ) {
			$html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( $current, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $html . '</select>';
	}

	/**
	 * The Discussion box is hidden on requests, and wp-admin's edit_post()
	 * treats a missing comment_status field as "closed". Requests always
	 * take comments, so keep them open on every save from the admin.
	 *
	 * @param array<string,mixed> $data    Post data about to be saved.
	 * @param array<string,mixed> $postarr Raw post array.
	 * @return array<string,mixed>
	 */
	public function keep_comments_open( $data, $postarr ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Filter signature.
		if ( PostType::TYPE === ( $data['post_type'] ?? '' ) ) {
			$data['comment_status'] = 'open';
		}
		return $data;
	}

	/**
	 * Who reported and why, newest first. Escaped.
	 *
	 * @param array<int,mixed> $rows
	 */
	private static function report_list( array $rows ): string {
		$items = '';
		foreach ( array_reverse( $rows ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$user   = get_userdata( (int) ( $row['user'] ?? 0 ) );
			$note   = (string) ( $row['note'] ?? '' );
			$items .= '<li><strong>' . esc_html( Requests::report_reason_label( (string) ( $row['reason'] ?? '' ) ) ) . '</strong>'
				. ( '' !== $note ? ' “' . esc_html( $note ) . '”' : '' )
				. ' <span class="rtra-report-who">' . esc_html( ( $user ? $user->display_name : __( 'a member', 'riviantrackr-requests' ) ) . ', ' . human_time_diff( (int) ( $row['time'] ?? 0 ) ) . ' ' . __( 'ago', 'riviantrackr-requests' ) ) . '</span></li>';
		}
		return '' !== $items ? '<ul class="rtra-report-list">' . $items . '</ul>' : '';
	}

	public function render_box( \WP_Post $post ): void {
		$id      = (int) $post->ID;
		$status  = Requests::status( $id );
		$source  = Requests::source( $id );
		$reason  = (string) get_post_meta( $id, '_rtr_closed_reason', true );
		$update  = Requests::update_id( $id );
		$reports = (array) get_post_meta( $id, Requests::META_REPORTS, true );
		wp_nonce_field( 'rtr_box', 'rtr_box_nonce' );

		$updates = [ '0' => __( 'None', 'riviantrackr-requests' ) ];
		foreach ( self::recent_updates( $update ) as $uid ) {
			$updates[ (string) $uid ] = get_the_title( $uid );
		}
		$picked = array_filter( array_map( 'trim', explode( ',', (string) get_post_meta( $id, Requests::META_VEHICLE, true ) ) ) );
		$boxes  = '<div class="rtra-checks">';
		foreach ( Requests::VEHICLES as $model ) {
			$boxes .= '<label class="rtra-check"><input type="checkbox" name="rtr_vehicle[]" value="' . esc_attr( $model ) . '"' . checked( in_array( $model, $picked, true ), true, false ) . '> ' . esc_html( $model ) . '</label>';
		}
		$boxes .= '</div>';
		$reports = count( array_filter( $reports ) );

		echo '<div class="rtra-settings-wrap rtra-box">';
		if ( 'spam' === get_post_meta( $id, '_rtr_akismet', true ) ) {
			echo '<p class="rtra-flag">' . esc_html__( 'Akismet flagged this as possible spam.', 'riviantrackr-requests' ) . '</p>';
		}
		echo '<div class="rtra-grid">';
		self::row( __( 'Type', 'riviantrackr-requests' ), 'rtr-type', self::select( 'rtr-type', 'rtr_type', Requests::TYPES, Requests::type( $id ) ) );
		self::row( __( 'Status', 'riviantrackr-requests' ), 'rtr-status', self::select( 'rtr-status', 'rtr_status', Requests::STATUSES, $status ) );
		echo '</div>';
		self::row( __( 'Vehicle', 'riviantrackr-requests' ), '', $boxes, __( 'Leave all unticked when it applies to every model.', 'riviantrackr-requests' ) );
		self::row(
			__( 'Source', 'riviantrackr-requests' ),
			'rtr-src',
			'<input id="rtr-src" type="url" name="rtr_source_url" class="rtra-input rtra-input--wide" value="' . esc_attr( $source['url'] ) . '" placeholder="https://">'
			. '<input type="text" name="rtr_source_label" class="rtra-input rtra-input--wide rtra-input--after" value="' . esc_attr( $source['label'] ) . '" placeholder="' . esc_attr__( 'Message, like Coming with Point to Point, per RJ on X', 'riviantrackr-requests' ) . '" aria-label="' . esc_attr__( 'Planned message', 'riviantrackr-requests' ) . '">',
			__( 'Optional for Planned. A message, a link, or both: the request says “Planned – your message”, with a Source link when there’s a link.', 'riviantrackr-requests' )
		);
		echo '<div class="rtra-grid">';
		self::row( __( 'Release', 'riviantrackr-requests' ), 'rtr-update', self::select( 'rtr-update', 'rtr_update_id', $updates, (string) $update ), __( 'For In early access and Shipped.', 'riviantrackr-requests' ) );
		self::row(
			__( 'Closed because', 'riviantrackr-requests' ),
			'rtr-reason',
			self::select(
				'rtr-reason',
				'rtr_closed_reason',
				[
					''          => __( 'No reason shown', 'riviantrackr-requests' ),
					'duplicate' => __( 'Duplicate (use Merge)', 'riviantrackr-requests' ),
					'fixed'     => __( 'Fixed another way', 'riviantrackr-requests' ),
					'off_topic' => __( 'Off topic', 'riviantrackr-requests' ),
					'hardware'  => __( 'Hardware (software board only)', 'riviantrackr-requests' ),
				],
				$reason
			)
		);
		echo '</div>';
		self::row(
			__( 'Closed note', 'riviantrackr-requests' ),
			'rtr-closed-note',
			'<input id="rtr-closed-note" type="text" name="rtr_closed_note" class="rtra-input rtra-input--wide" maxlength="' . esc_attr( (string) Requests::CLOSED_NOTE_MAX ) . '" value="' . esc_attr( (string) get_post_meta( $id, Requests::META_CLOSED_NOTE, true ) ) . '">',
			__( 'Optional. Shown on the request page after the reason, like “Rivian said this won’t come to Gen 1.”', 'riviantrackr-requests' )
		);
		self::row(
			__( 'Reply from RivianTrackr', 'riviantrackr-requests' ),
			'rtr-official',
			'<textarea id="rtr-official" name="rtr_official" class="rtra-input rtra-input--wide" rows="3" maxlength="' . esc_attr( (string) Requests::OFFICIAL_MAX ) . '">' . esc_textarea( (string) get_post_meta( $id, Requests::META_OFFICIAL, true ) ) . '</textarea>',
			__( 'Optional. Shown under the request as “From RivianTrackr”, like “Rivian confirmed this at Autonomy Day.”', 'riviantrackr-requests' )
		);
		self::row(
			__( 'Votes from elsewhere', 'riviantrackr-requests' ),
			'rtr-outside',
			'<input id="rtr-outside" type="number" min="0" max="9999" step="1" name="rtr_votes_outside" class="rtra-input" value="' . esc_attr( (string) Votes::outside( $id ) ) . '">',
			__( 'Owners who asked for this outside the site, like replies on X or Threads. Added to the vote count, and the request says how many.', 'riviantrackr-requests' )
		);
		$check = $this->check_html( $id );
		if ( '' !== $check ) {
			echo '<div class="rtra-field-row rtra-check-result">' . $check . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside.
		}
		if ( $reports > 0 ) {
			/* translators: %d: number of reports */
			$label = sprintf( _n( 'Clear %d report', 'Clear %d reports', $reports, 'riviantrackr-requests' ), $reports );
			echo '<div class="rtra-field-row">' . self::report_list( (array) get_post_meta( $id, Requests::META_REPORT_WHY, true ) ) . '<label class="rtra-check rtra-check--report"><input type="checkbox" name="rtr_clear_reports" value="1"> ' . esc_html( $label ) . '</label></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside.
		}
		$restore = Tidy::restore_url( $id );
		if ( '' !== $restore ) {
			echo '<div class="rtra-field-row"><p class="rtra-field-description">' . esc_html__( 'The title and description were tidied up.', 'riviantrackr-requests' )
				. ' <a href="' . esc_url( $restore ) . '">' . esc_html__( 'Restore original', 'riviantrackr-requests' ) . '</a></p></div>';
		}
		echo '</div>';
	}

	/** @return int[] The last 30 update posts, plus the linked one. */
	public static function recent_updates( int $current ): array {
		$ids = get_posts(
			[
				'post_type'      => 'post',
				'post_status'    => [ 'publish', 'future', 'draft' ],
				'posts_per_page' => 30,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => '_rsu_is_update', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery
			]
		);
		$ids = array_map( 'intval', $ids );
		if ( $current > 0 && ! in_array( $current, $ids, true ) ) {
			array_unshift( $ids, $current );
		}
		return $ids;
	}

	/**
	 * The list's short version of the duplicate check: one pill linking to
	 * the edit screen, where the matches and Merge buttons live.
	 */
	private static function check_pill( int $id ): string {
		$check = get_post_meta( $id, Requests::META_CHECK, true );
		if ( ! is_array( $check ) || empty( $check['matches'] ) || 'closed' === Requests::status( $id ) ) {
			return '';
		}
		$same    = 0;
		$related = 0;
		foreach ( $check['matches'] as $match ) {
			if ( 'publish' !== get_post_status( (int) $match['id'] ) ) {
				continue;
			}
			'same' === $match['relation'] ? ++$same : ++$related;
		}
		if ( 0 === $same + $related ) {
			return '';
		}
		$label = $same > 0
			/* translators: %d: number of possible duplicates */
			? sprintf( _n( '%d possible duplicate', '%d possible duplicates', $same, 'riviantrackr-requests' ), $same )
			/* translators: %d: number of related requests */
			: sprintf( _n( '%d related', '%d related', $related, 'riviantrackr-requests' ), $related );
		$link = admin_url( 'post.php?post=' . $id . '&action=edit' ) . '#rtr-request';
		return '<a class="rtra-pill rtra-pill--' . ( $same > 0 ? 'dupe' : 'related' ) . '" href="' . esc_url( $link ) . '">' . esc_html( $label ) . '</a>';
	}

	/** "Looks like #123" with a Merge link for each saved duplicate hint. */
	private function check_html( int $id ): string {
		$check = get_post_meta( $id, Requests::META_CHECK, true );
		if ( ! is_array( $check ) || empty( $check['matches'] ) || 'closed' === Requests::status( $id ) ) {
			return '';
		}
		$html = '';
		foreach ( $check['matches'] as $match ) {
			$other = (int) $match['id'];
			if ( 'publish' !== get_post_status( $other ) ) {
				continue;
			}
			$merge = wp_nonce_url( admin_url( 'admin-post.php?action=rtr_merge&from=' . $id . '&to=' . $other ), 'rtr_merge_' . $id . '_' . $other );
			$html .= '<p>' . esc_html( 'same' === $match['relation'] ? __( 'Looks like', 'riviantrackr-requests' ) : __( 'Related to', 'riviantrackr-requests' ) )
				. ' <a href="' . esc_url( (string) get_edit_post_link( $other ) ) . '">#' . esc_html( (string) $other ) . ' ' . esc_html( get_the_title( $other ) ) . '</a>'
				. ( '' !== (string) $match['reason'] ? '<br><span class="description">' . esc_html( (string) $match['reason'] ) . '</span>' : '' )
				. '<br><a class="button button-small" href="' . esc_url( $merge ) . '" onclick="return confirm(\'' . esc_js( __( 'Move this request’s votes there and close this one as a duplicate?', 'riviantrackr-requests' ) ) . '\')">' . esc_html__( 'Merge into it', 'riviantrackr-requests' ) . '</a></p>';
		}
		if ( '' === $html ) {
			return '';
		}
		$by = 'claude' === ( $check['source'] ?? '' ) ? __( 'Checked by Claude when posted', 'riviantrackr-requests' ) : __( 'Matched by wording when posted', 'riviantrackr-requests' );
		return '<p class="rtra-field-label">' . esc_html( $by ) . '</p>' . $html;
	}

	/**
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 */
	public function save( $post_id, $post ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Hook signature.
		if ( ! isset( $_POST['rtr_box_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['rtr_box_nonce'] ) ), 'rtr_box' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', (int) $post_id ) ) {
			return;
		}
		$id   = (int) $post_id;
		$type = sanitize_key( wp_unslash( $_POST['rtr_type'] ?? 'wish' ) );
		update_post_meta( $id, Requests::META_TYPE, isset( Requests::TYPES[ $type ] ) ? $type : 'wish' );
		$vehicles = wp_unslash( $_POST['rtr_vehicle'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Normalised by Requests::vehicles().
		update_post_meta( $id, Requests::META_VEHICLE, Requests::vehicles( is_array( $vehicles ) ? array_map( 'sanitize_text_field', $vehicles ) : sanitize_text_field( (string) $vehicles ) ) );

		// Quick Edit sends type, vehicles and status only: keep the rest as stored.
		if ( ! empty( $_POST['rtr_quick'] ) ) {
			$status = sanitize_key( wp_unslash( $_POST['rtr_status'] ?? '' ) );
			$this->change_status( $id, $status );
			return;
		}

		$url   = esc_url_raw( wp_unslash( $_POST['rtr_source_url'] ?? '' ) );
		$label = sanitize_text_field( wp_unslash( $_POST['rtr_source_label'] ?? '' ) );
		'' !== $url ? update_post_meta( $id, Requests::META_SRC_URL, $url ) : delete_post_meta( $id, Requests::META_SRC_URL );
		'' !== $label ? update_post_meta( $id, Requests::META_SRC_LABEL, $label ) : delete_post_meta( $id, Requests::META_SRC_LABEL );

		$reason = sanitize_key( wp_unslash( $_POST['rtr_closed_reason'] ?? '' ) );
		in_array( $reason, [ 'duplicate', 'fixed', 'off_topic', 'hardware' ], true ) ? update_post_meta( $id, '_rtr_closed_reason', $reason ) : delete_post_meta( $id, '_rtr_closed_reason' );
		Requests::set_closed_note( $id, wp_unslash( (string) ( $_POST['rtr_closed_note'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized inside.
		Requests::set_official( $id, wp_unslash( (string) ( $_POST['rtr_official'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized inside.

		if ( isset( $_POST['rtr_votes_outside'] ) ) {
			Votes::set_outside( $id, min( 9999, absint( $_POST['rtr_votes_outside'] ) ) );
		}

		if ( ! empty( $_POST['rtr_clear_reports'] ) ) {
			delete_post_meta( $id, Requests::META_REPORTS );
			delete_post_meta( $id, Requests::META_REPORT_WHY );
		}

		$status = sanitize_key( wp_unslash( $_POST['rtr_status'] ?? 'open' ) );
		$update = absint( $_POST['rtr_update_id'] ?? 0 );
		$error  = self::status_error( $status, $url, $update );
		if ( '' !== $error ) {
			set_transient( 'rtr_notice_' . get_current_user_id(), $error, MINUTE_IN_SECONDS );
			return;
		}
		Requests::set_status( $id, $status, in_array( $status, [ 'early', 'shipped' ], true ) ? $update : 0 );
	}

	/**
	 * Move a request to a status using what is already stored for it (source
	 * link, release). Returns the reason it was refused, or "", and leaves
	 * the refusal as an admin notice.
	 */
	private function change_status( int $id, string $status ): string {
		if ( '' === $status || Requests::status( $id ) === $status ) {
			return '';
		}
		$update = Requests::update_id( $id );
		$error  = self::status_error( $status, (string) get_post_meta( $id, Requests::META_SRC_URL, true ), $update );
		if ( '' !== $error ) {
			/* translators: 1: request title, 2: why the status was not changed */
			set_transient( 'rtr_notice_' . get_current_user_id(), sprintf( __( '%1$s: %2$s Open the request to add it.', 'riviantrackr-requests' ), get_the_title( $id ), $error ), MINUTE_IN_SECONDS );
			return $error;
		}
		Requests::set_status( $id, $status, in_array( $status, [ 'early', 'shipped' ], true ) ? $update : 0 );
		return '';
	}

	/** Why a status can't be saved, or "". Pure apart from translation. */
	public static function status_error( string $status, string $source_url, int $update_id ): string {
		if ( ! isset( Requests::STATUSES[ $status ] ) ) {
			return __( 'Unknown status.', 'riviantrackr-requests' );
		}
		if ( in_array( $status, [ 'early', 'shipped' ], true ) && $update_id <= 0 ) {
			return __( 'Pick the release for In early access or Shipped. The status was not changed.', 'riviantrackr-requests' );
		}
		return '';
	}

	public function notices(): void {
		$key    = 'rtr_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( is_string( $notice ) && '' !== $notice ) {
			delete_transient( $key );
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $notice ) . '</p></div>';
		}
		$done = absint( $_GET['rtr_done'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( $done > 0 ) {
			/* translators: %d: number of requests */
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf( _n( '%d request updated.', '%d requests updated.', $done, 'riviantrackr-requests' ), $done ) ) . '</p></div>';
		}
		if ( isset( $_GET['rtr_merged'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Merged. Votes moved and the duplicate is closed.', 'riviantrackr-requests' ) . '</p></div>';
		}
		if ( isset( $_GET['restored'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'The owner’s original title and description are back.', 'riviantrackr-requests' ) . '</p></div>';
		}
	}

	/* ───────────────────────── List ───────────────────────── */

	/**
	 * @param array<string,string> $cols Columns.
	 * @return array<string,string>
	 */
	public function columns( $cols ): array {
		$out = [];
		foreach ( (array) $cols as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'title' === $key ) {
				$out['rtr_votes']   = __( 'Votes', 'riviantrackr-requests' );
				$out['rtr_status']  = __( 'Status', 'riviantrackr-requests' );
				$out['rtr_type']    = __( 'Type', 'riviantrackr-requests' );
				$out['rtr_vehicle'] = __( 'Vehicle', 'riviantrackr-requests' );
				$out['rtr_check']   = __( 'Similar', 'riviantrackr-requests' );
			}
		}
		return $out;
	}

	public function column( $col, $post_id ): void {
		$id = (int) $post_id;
		if ( 'rtr_votes' === $col ) {
			$votes = Requests::votes( $id );
			echo '<strong class="rtra-votes">' . esc_html( number_format_i18n( $votes ) ) . '</strong><span class="rtra-votes-word" aria-hidden="true">' . esc_html( _n( 'vote', 'votes', $votes, 'riviantrackr-requests' ) ) . '</span>';
		} elseif ( 'rtr_status' === $col ) {
			$status = Requests::status( $id );
			if ( 'pending' === get_post_status( $id ) ) {
				echo '<span class="rtra-pill rtra-pill--held">' . esc_html__( 'Held for a look', 'riviantrackr-requests' ) . '</span>';
			} else {
				echo '<span class="rtra-pill rtra-pill--' . esc_attr( $status ) . '">' . esc_html( Requests::status_label( $status ) ) . '</span>';
			}
			$reports = count( array_filter( (array) get_post_meta( $id, Requests::META_REPORTS, true ) ) );
			if ( $reports > 0 ) {
				/* translators: %d: number of reports */
				$why = Requests::report_summary( get_post_meta( $id, Requests::META_REPORT_WHY, true ) );
				echo '<br><span class="rtra-reports">' . esc_html( sprintf( _n( '%d report', '%d reports', $reports, 'riviantrackr-requests' ), $reports ) . ( '' !== $why ? ': ' . $why : '' ) ) . '</span>';
			}
			// Values Quick Edit fills its fields from.
			printf(
				'<div class="hidden" id="rtr-inline-%1$d" data-type="%2$s" data-status="%3$s" data-vehicle="%4$s"></div>',
				(int) $id,
				esc_attr( Requests::type( $id ) ),
				esc_attr( $status ),
				esc_attr( (string) get_post_meta( $id, Requests::META_VEHICLE, true ) )
			);
		} elseif ( 'rtr_type' === $col ) {
			echo esc_html( Requests::TYPES[ Requests::type( $id ) ] );
			// Takes over from the Vehicle column where the list is too narrow for both.
			echo '<span class="rtra-type-vehicle">' . esc_html( Requests::vehicle_label( (string) get_post_meta( $id, Requests::META_VEHICLE, true ) ) ) . '</span>';
		} elseif ( 'rtr_vehicle' === $col ) {
			echo esc_html( Requests::vehicle_label( (string) get_post_meta( $id, Requests::META_VEHICLE, true ) ) );
		} elseif ( 'rtr_check' === $col ) {
			echo self::check_pill( $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside.
		}
	}

	/**
	 * Columns other plugins add that mean nothing for a request (SEO scores,
	 * comment counts), dropped so the list reads like the tire guide's.
	 *
	 * @param array<string,string> $cols Columns.
	 * @return array<string,string>
	 */
	public function trim_columns( $cols ): array {
		$cols = (array) $cols;
		foreach ( array_keys( $cols ) as $key ) {
			if ( 'comments' === $key || str_starts_with( (string) $key, 'aioseo' ) || str_starts_with( (string) $key, 'wpseo' ) ) {
				unset( $cols[ $key ] );
			}
		}
		return $cols;
	}

	/** Status links above the list, after WordPress's own (All, Published, Pending). */
	public function views( $views ): array {
		$views = array_filter(
			(array) $views,
			static fn( $key ): bool => ! str_contains( (string) $key, 'cornerstone' ),
			ARRAY_FILTER_USE_KEY
		);
		$current = sanitize_key( wp_unslash( $_GET['rtr_status'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$base    = admin_url( 'edit.php?post_type=' . PostType::TYPE );
		if ( isset( $views['pending'] ) ) {
			$views['pending'] = str_replace( __( 'Pending' ), __( 'Held for a look', 'riviantrackr-requests' ), $views['pending'] ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- Core string.
		}
		foreach ( [ 'open', 'planned', 'early', 'shipped', 'closed' ] as $status ) {
			$n = self::count_status( $status );
			if ( 0 === $n && $current !== $status ) {
				continue;
			}
			$views[ 'rtr_' . $status ] = sprintf(
				'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
				esc_url( add_query_arg( 'rtr_status', $status, $base ) ),
				$current === $status ? ' class="current" aria-current="page"' : '',
				esc_html( Requests::status_label( $status ) ),
				esc_html( number_format_i18n( $n ) )
			);
		}
		$reported = self::count_reported();
		if ( $reported > 0 || 'reported' === $current ) {
			$views['rtr_reported'] = sprintf(
				'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
				esc_url( add_query_arg( 'rtr_status', 'reported', $base ) ),
				'reported' === $current ? ' class="current" aria-current="page"' : '',
				esc_html__( 'Reported', 'riviantrackr-requests' ),
				esc_html( number_format_i18n( $reported ) )
			);
		}
		return $views;
	}

	private static function count_status( string $status ): int {
		$query = new \WP_Query(
			[
				'post_type'      => PostType::TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => self::status_meta( $status ), // phpcs:ignore WordPress.DB.SlowDBQuery
			]
		);
		return (int) $query->found_posts;
	}

	private static function count_reported(): int {
		$query = new \WP_Query(
			[
				'post_type'      => PostType::TYPE,
				'post_status'    => [ 'publish', 'pending' ],
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => [ [ 'key' => Requests::META_REPORTS, 'compare' => 'EXISTS' ] ], // phpcs:ignore WordPress.DB.SlowDBQuery
			]
		);
		return (int) $query->found_posts;
	}

	/** Open also covers requests saved before the status meta existed. */
	private static function status_meta( string $status ): array {
		if ( 'open' === $status ) {
			return [
				'relation' => 'OR',
				[ 'key' => Requests::META_STATUS, 'value' => 'open' ],
				[ 'key' => Requests::META_STATUS, 'compare' => 'NOT EXISTS' ],
			];
		}
		return [ [ 'key' => Requests::META_STATUS, 'value' => $status ] ];
	}

	public function filter_list( \WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() || PostType::TYPE !== $query->get( 'post_type' ) ) {
			return;
		}
		$status = sanitize_key( wp_unslash( $_GET['rtr_status'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$type   = sanitize_key( wp_unslash( $_GET['rtr_type'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$meta   = [];
		if ( 'reported' === $status ) {
			$meta[] = [ 'key' => Requests::META_REPORTS, 'compare' => 'EXISTS' ];
		} elseif ( isset( Requests::STATUSES[ $status ] ) ) {
			$query->set( 'post_status', 'publish' );
			$meta[] = self::status_meta( $status );
		} elseif ( '' === sanitize_key( wp_unslash( $_GET['post_status'] ?? '' ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			// The plain list leaves closed requests out. The Closed link shows them.
			$meta[] = [
				'relation' => 'OR',
				[
					'key'     => Requests::META_STATUS,
					'value'   => 'closed',
					'compare' => '!=',
				],
				[
					'key'     => Requests::META_STATUS,
					'compare' => 'NOT EXISTS',
				],
			];
		}
		if ( isset( Requests::TYPES[ $type ] ) ) {
			$meta[] = 'wish' === $type
				? [
					'relation' => 'OR',
					[ 'key' => Requests::META_TYPE, 'value' => 'wish' ],
					[ 'key' => Requests::META_TYPE, 'compare' => 'NOT EXISTS' ],
				]
				: [ 'key' => Requests::META_TYPE, 'value' => $type ];
		}
		if ( [] !== $meta ) {
			$query->set( 'meta_query', array_merge( (array) $query->get( 'meta_query' ), $meta ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		}
	}

	public function type_filter( string $post_type ): void {
		if ( PostType::TYPE !== $post_type ) {
			return;
		}
		$current = sanitize_key( wp_unslash( $_GET['rtr_type'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$status  = sanitize_key( wp_unslash( $_GET['rtr_status'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( '' !== $status ) {
			echo '<input type="hidden" name="rtr_status" value="' . esc_attr( $status ) . '">';
		}
		echo '<label class="screen-reader-text" for="rtr-type-filter">' . esc_html__( 'Filter by type', 'riviantrackr-requests' ) . '</label>';
		echo '<select id="rtr-type-filter" name="rtr_type"><option value="">' . esc_html__( 'All types', 'riviantrackr-requests' ) . '</option>';
		foreach ( Requests::TYPES as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $current, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Approve for held requests, then Quick Edit for type, status and vehicles.
	 *
	 * @param array<string,string> $actions Row actions.
	 */
	public function row_actions( $actions, $post ): array {
		$actions = (array) $actions;
		if ( ! $post instanceof \WP_Post || PostType::TYPE !== $post->post_type || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $actions;
		}
		if ( 'pending' === $post->post_status ) {
			$url     = wp_nonce_url( admin_url( 'admin-post.php?action=rtr_approve&id=' . $post->ID ), 'rtr_approve_' . $post->ID );
			$actions = [ 'rtr_approve' => '<a href="' . esc_url( $url ) . '" class="rtra-approve">' . esc_html__( 'Approve', 'riviantrackr-requests' ) . '</a>' ] + $actions;
		}
		if ( isset( $actions['inline hide-if-no-js'] ) ) {
			$actions['inline hide-if-no-js'] = str_replace( __( 'Quick&nbsp;Edit' ), __( 'Quick edit', 'riviantrackr-requests' ), $actions['inline hide-if-no-js'] ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- Core string.
		}
		return $actions;
	}

	public function approve(): void {
		$id = absint( $_GET['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( 'rtr_approve_' . $id );
		if ( PostType::TYPE !== get_post_type( $id ) || ! current_user_can( 'publish_post', $id ) ) {
			wp_die( esc_html__( 'Not allowed.', 'riviantrackr-requests' ), 403 );
		}
		wp_update_post(
			[
				'ID'          => $id,
				'post_status' => 'publish',
			]
		);
		wp_safe_redirect( add_query_arg( 'rtr_done', 1, wp_get_referer() ?: admin_url( 'edit.php?post_type=' . PostType::TYPE ) ) );
		exit;
	}

	/**
	 * @param array<string,string> $actions Bulk actions.
	 * @return array<string,string>
	 */
	public function bulk_actions( $actions ): array {
		$actions = (array) $actions;
		unset( $actions['edit'] );
		$out = [ 'rtr_approve' => __( 'Approve', 'riviantrackr-requests' ) ];
		foreach ( [ 'open', 'planned', 'early', 'shipped', 'closed' ] as $status ) {
			/* translators: %s: status */
			$out[ 'rtr_status_' . $status ] = sprintf( __( 'Set status: %s', 'riviantrackr-requests' ), Requests::status_label( $status ) );
		}
		return $out + $actions;
	}

	/** @param int[] $ids Selected requests. */
	public function handle_bulk( $redirect, $action, $ids ): string {
		$done = 0;
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			if ( PostType::TYPE !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			if ( 'rtr_approve' === $action && 'pending' === get_post_status( $id ) && current_user_can( 'publish_post', $id ) ) {
				wp_update_post(
					[
						'ID'          => $id,
						'post_status' => 'publish',
					]
				);
				++$done;
			} elseif ( str_starts_with( (string) $action, 'rtr_status_' ) ) {
				$status = substr( (string) $action, 11 );
				if ( Requests::status( $id ) !== $status && '' === $this->change_status( $id, $status ) ) {
					++$done;
				}
			}
		}
		return add_query_arg( 'rtr_done', $done, remove_query_arg( 'rtr_done', (string) $redirect ) );
	}

	/** Type, status and vehicles in Quick Edit. Filled from the hidden data in the Status column. */
	public function quick_edit( string $column, string $post_type ): void {
		if ( PostType::TYPE !== $post_type || 'rtr_status' !== $column ) {
			return;
		}
		wp_nonce_field( 'rtr_box', 'rtr_box_nonce' );
		?>
		<fieldset class="inline-edit-col-right rtra-quick">
			<div class="inline-edit-col">
				<input type="hidden" name="rtr_quick" value="1">
				<label class="inline-edit-group">
					<span class="title"><?php esc_html_e( 'Type', 'riviantrackr-requests' ); ?></span>
					<select name="rtr_type">
						<?php foreach ( Requests::TYPES as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label class="inline-edit-group">
					<span class="title"><?php esc_html_e( 'Status', 'riviantrackr-requests' ); ?></span>
					<select name="rtr_status">
						<?php foreach ( Requests::STATUSES as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<div class="inline-edit-group">
					<span class="title"><?php esc_html_e( 'Vehicle', 'riviantrackr-requests' ); ?></span>
					<?php foreach ( Requests::VEHICLES as $model ) : ?>
						<label class="rtra-quick__check"><input type="checkbox" name="rtr_vehicle[]" value="<?php echo esc_attr( $model ); ?>"> <?php echo esc_html( $model ); ?></label>
					<?php endforeach; ?>
				</div>
				<p class="description"><?php esc_html_e( 'In early access and Shipped need a release on the request. Add it on its edit screen.', 'riviantrackr-requests' ); ?></p>
			</div>
		</fieldset>
		<?php
	}

	/**
	 * @param array<string,string> $cols Sortable columns.
	 * @return array<string,string>
	 */
	public function sortable( $cols ): array {
		$cols['rtr_votes'] = 'rtr_votes';
		return (array) $cols;
	}

	/**
	 * Most votes first unless another column was picked. Requests with no
	 * vote count saved yet still show, at the bottom.
	 */
	public function sort_by_votes( \WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() || PostType::TYPE !== $query->get( 'post_type' ) ) {
			return;
		}
		$orderby = (string) $query->get( 'orderby' );
		if ( '' !== $orderby && 'rtr_votes' !== $orderby ) {
			return;
		}
		$order = 'rtr_votes' === $orderby && 'asc' === strtolower( (string) $query->get( 'order' ) ) ? 'ASC' : 'DESC';
		$meta  = (array) $query->get( 'meta_query' );
		$meta[] = [
			'relation'  => 'OR',
			'rtr_votes' => [
				'key'  => Requests::META_VOTES,
				'type' => 'NUMERIC',
			],
			[
				'key'     => Requests::META_VOTES,
				'compare' => 'NOT EXISTS',
			],
		];
		$query->set( 'meta_query', $meta ); // phpcs:ignore WordPress.DB.SlowDBQuery
		$query->set(
			'orderby',
			[
				'rtr_votes' => $order,
				'date'      => 'DESC',
			]
		);
	}

	public function merge(): void {
		$from = absint( $_GET['from'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		$to   = absint( $_GET['to'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( 'rtr_merge_' . $from . '_' . $to );
		if ( $from === $to || ! current_user_can( 'edit_post', $from ) || ! current_user_can( 'edit_post', $to ) || PostType::TYPE !== get_post_type( $to ) ) {
			wp_die( esc_html__( 'Those requests can’t be merged.', 'riviantrackr-requests' ), 403 );
		}
		Requests::merge( $from, $to );
		wp_safe_redirect( add_query_arg( 'rtr_merged', 1, admin_url( 'edit.php?post_type=' . PostType::TYPE ) ) );
		exit;
	}

	/* ───────────────────────── Release matches and settings ───────────────────────── */

	private const HELD_SLUG     = 'edit.php?post_type=' . PostType::TYPE . '&post_status=pending';
	private const REPORTED_SLUG = 'edit.php?post_type=' . PostType::TYPE . '&rtr_status=reported';

	public function menu(): void {
		$parent = 'edit.php?post_type=' . PostType::TYPE;
		$held   = (int) ( wp_count_posts( PostType::TYPE )->pending ?? 0 );
		// Right under All requests, so held ones are one click away.
		add_submenu_page( $parent, __( 'Held for a look', 'riviantrackr-requests' ), __( 'Held for a look', 'riviantrackr-requests' ) . self::bubble( $held ), 'edit_others_posts', self::HELD_SLUG, '', 1 );
		$reported = self::count_reported();
		if ( $reported > 0 ) {
			add_submenu_page( $parent, __( 'Reported', 'riviantrackr-requests' ), __( 'Reported', 'riviantrackr-requests' ) . self::bubble( $reported ), 'edit_others_posts', self::REPORTED_SLUG, '', 2 );
		}
		$pending = self::pending_matches();
		$count   = array_sum( array_map( 'count', $pending ) );
		add_submenu_page(
			'edit.php?post_type=' . PostType::TYPE,
			__( 'Release matches', 'riviantrackr-requests' ),
			__( 'Release matches', 'riviantrackr-requests' ) . ( $count > 0 ? ' <span class="awaiting-mod">' . (int) $count . '</span>' : '' ),
			'edit_others_posts',
			'rtr-matches',
			[ $this, 'render_matches' ]
		);
		add_submenu_page(
			'edit.php?post_type=' . PostType::TYPE,
			__( 'Owner requests settings', 'riviantrackr-requests' ),
			__( 'Settings', 'riviantrackr-requests' ),
			'manage_options',
			'rtr-settings',
			[ $this, 'render_settings' ]
		);
	}

	/** Held and reported requests waiting for a look. */
	public static function review_count(): int {
		$counts = wp_count_posts( PostType::TYPE );
		return (int) ( $counts->pending ?? 0 ) + self::count_reported();
	}

	private static function bubble( int $n ): string {
		return $n > 0 ? ' <span class="awaiting-mod count-' . $n . '"><span class="pending-count">' . number_format_i18n( $n ) . '</span></span>' : '';
	}

	/**
	 * The Owner requests menu shows everything waiting (held, reported,
	 * release matches, duplicates), so it shows while the menu is closed.
	 * Each submenu item carries its own count.
	 */
	public function bubbles(): void {
		global $menu;
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			return;
		}
		$parent = 'edit.php?post_type=' . PostType::TYPE;
		$review = self::review_count();
		$total  = $review + array_sum( array_map( 'count', self::pending_matches() ) ) + Duplicates::count();
		foreach ( (array) $menu as $i => $item ) {
			if ( $parent === ( $item[2] ?? '' ) && $total > 0 ) {
				$menu[ $i ][0] .= self::bubble( $total ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Adding a count.
			}
		}
	}

	/** Highlight Held for a look or Reported, not All requests, on those lists. */
	public function submenu_file( $file ): ?string {
		if ( PostType::TYPE !== ( get_current_screen()->post_type ?? '' ) || 'edit' !== ( get_current_screen()->base ?? '' ) ) {
			return $file;
		}
		if ( 'pending' === sanitize_key( wp_unslash( $_GET['post_status'] ?? '' ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return self::HELD_SLUG;
		}
		if ( 'reported' === sanitize_key( wp_unslash( $_GET['rtr_status'] ?? '' ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return self::REPORTED_SLUG;
		}
		return $file;
	}

	/** The light admin theme the passkeys settings use, on this plugin's two screens. */
	public function enqueue( string $hook ): void {
		$ours = PostType::TYPE === ( get_current_screen()->post_type ?? '' );
		$list = 'edit.php' === $hook && $ours;
		$edit = in_array( $hook, [ 'post.php', 'post-new.php' ], true ) && $ours;
		if ( ! $list && ! $edit && ! str_ends_with( $hook, '_page_rtr-settings' ) && ! str_ends_with( $hook, '_page_rtr-matches' ) && ! str_ends_with( $hook, '_page_rtr-duplicates' ) && ! str_ends_with( $hook, '_page_rtr-tidy' ) && ! str_ends_with( $hook, '_page_rtr-insights' ) ) {
			return;
		}
		if ( $edit ) {
			wp_enqueue_style( 'rtr-admin', RTR_URL . 'assets/requests-admin.css', [], RTR_VERSION . '.' . (string) (int) @filemtime( RTR_DIR . 'assets/requests-admin.css' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing file falls back to 0.
			wp_enqueue_script( 'rtr-admin-list', RTR_URL . 'assets/requests-admin.js', [], RTR_VERSION . '.' . (string) (int) @filemtime( RTR_DIR . 'assets/requests-admin.js' ), true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing file falls back to 0.
			$id       = (int) ( $_GET['post'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
			$subtitle = '';
			if ( $id > 0 && PostType::TYPE === get_post_type( $id ) ) {
				$votes    = Requests::votes( $id );
				/* translators: %d: number of votes */
				$subtitle = Requests::TYPES[ Requests::type( $id ) ] . ' · ' . Requests::status_label( Requests::status( $id ) ) . ' · ' . sprintf( _n( '%d vote', '%d votes', $votes, 'riviantrackr-requests' ), $votes ) . ' · #' . $id;
			}
			$data = [
				'subtitle' => $subtitle,
				'back'     => [ admin_url( 'edit.php?post_type=' . PostType::TYPE ), __( 'All requests', 'riviantrackr-requests' ) ],
				'view'     => $id > 0 && 'publish' === get_post_status( $id ) ? [ (string) get_permalink( $id ), __( 'View request', 'riviantrackr-requests' ) ] : null,
			];
			wp_add_inline_script( 'rtr-admin-list', 'window.rtrAdminScreen = ' . wp_json_encode( $data ) . ';', 'before' );
			return;
		}
		if ( $list ) {
			wp_enqueue_script( 'rtr-admin-list', RTR_URL . 'assets/requests-admin.js', [ 'inline-edit-post' ], RTR_VERSION . '.' . (string) (int) @filemtime( RTR_DIR . 'assets/requests-admin.js' ), true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing file falls back to 0.
			wp_add_inline_script( 'rtr-admin-list', 'window.rtrAdminScreen = ' . wp_json_encode( [ 'subtitle' => __( 'Every request on the board. Filter by status, approve held ones, or select several for a bulk change.', 'riviantrackr-requests' ) ] ) . ';', 'before' );
		}
		wp_enqueue_style( 'rtr-admin', RTR_URL . 'assets/requests-admin.css', [], RTR_VERSION . '.' . (string) (int) @filemtime( RTR_DIR . 'assets/requests-admin.css' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing file falls back to 0.
	}

	/** @return array<int,array<int,array{id:int,quote:string,reason:string,state:string}>> Update ID => pending suggestions. */
	private static function pending_matches(): array {
		$ids = get_posts(
			[
				'post_type'      => array_values( array_unique( array_merge( [ 'post' ], NewsCheck::post_types() ) ) ),
				'post_status'    => 'publish',
				'posts_per_page' => 50,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => ReleaseCheck::META_SUGG, // phpcs:ignore WordPress.DB.SlowDBQuery
			]
		);
		$out = [];
		foreach ( $ids as $uid ) {
			$pending = array_values( array_filter( ReleaseCheck::suggestions( (int) $uid ), static fn( array $s ): bool => 'pending' === $s['state'] && 'publish' === get_post_status( (int) $s['id'] ) ) );
			if ( [] !== $pending ) {
				$out[ (int) $uid ] = $pending;
			}
		}
		return $out;
	}

	public function render_matches(): void {
		$pending = self::pending_matches();
		?>
		<div class="wrap rtra-settings-wrap">
			<div class="rtra-header">
				<h1><?php esc_html_e( 'Release matches', 'riviantrackr-requests' ); ?></h1>
				<p><?php esc_html_e( 'When an update post gets an Early access or Released date, Claude reads its notes against open requests and quotes the line it matched. Approve to move the request to In early access or Shipped for that release. New articles are read once too: approve to mark the request Planned with the article as its source. Voters get an email the first time a request is planned or in early access, and when it ships.', 'riviantrackr-requests' ); ?></p>
			</div>
			<?php if ( [] === $pending ) : ?>
				<div class="rtra-section"><p class="rtra-empty"><?php esc_html_e( 'Nothing waiting.', 'riviantrackr-requests' ); ?></p></div>
			<?php endif; ?>
			<?php foreach ( $pending as $uid => $items ) : ?>
				<?php $phase = ReleaseCheck::phase( $uid ); ?>
				<div class="rtra-section">
					<div class="rtra-section-header">
						<h2><a href="<?php echo esc_url( (string) get_edit_post_link( $uid ) ); ?>"><?php echo esc_html( get_the_title( $uid ) ); ?></a></h2>
						<p><?php echo esc_html( 'shipped' === $phase ? __( 'Released', 'riviantrackr-requests' ) : ( 'early' === $phase ? __( 'Early access', 'riviantrackr-requests' ) : __( 'Article: approve to mark Planned', 'riviantrackr-requests' ) ) ); ?></p>
					</div>
					<table class="rtra-table">
						<thead><tr><th><?php esc_html_e( 'Request', 'riviantrackr-requests' ); ?></th><th><?php echo esc_html( '' === $phase ? __( 'From the article', 'riviantrackr-requests' ) : __( 'From the notes', 'riviantrackr-requests' ) ); ?></th><th><span class="screen-reader-text"><?php esc_html_e( 'Decision', 'riviantrackr-requests' ); ?></span></th></tr></thead>
						<tbody>
						<?php foreach ( $items as $sug ) : ?>
							<tr>
								<td><a href="<?php echo esc_url( (string) get_permalink( (int) $sug['id'] ) ); ?>"><?php echo esc_html( get_the_title( (int) $sug['id'] ) ); ?></a>
									<p class="rtra-field-description"><?php echo esc_html( Requests::status_label( Requests::status( (int) $sug['id'] ) ) . ' · ' . Requests::votes( (int) $sug['id'] ) . ' ' . __( 'votes', 'riviantrackr-requests' ) ); ?></p></td>
								<td>“<?php echo esc_html( $sug['quote'] ); ?>”
									<p class="rtra-field-description"><?php echo esc_html( $sug['reason'] . ( '' !== (string) ( $sug['label'] ?? '' ) ? ' ' . $sug['label'] . '.' : '' ) ); ?></p></td>
								<td>
									<?php foreach ( [ 'skip' => __( 'Skip', 'riviantrackr-requests' ), 'approve' => __( 'Approve', 'riviantrackr-requests' ) ] as $do => $label ) : ?>
										<a class="button <?php echo 'approve' === $do ? 'rtra-btn--primary' : 'rtra-btn--secondary'; ?>" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rtr_decide&update=' . $uid . '&request=' . (int) $sug['id'] . '&do=' . $do ), 'rtr_decide_' . $uid . '_' . (int) $sug['id'] ) ); ?>"><?php echo esc_html( $label ); ?></a>
									<?php endforeach; ?>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	public function decide(): void {
		$uid = absint( $_GET['update'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		$rid = absint( $_GET['request'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( 'rtr_decide_' . $uid . '_' . $rid );
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'riviantrackr-requests' ), 403 );
		}
		ReleaseCheck::decide( $uid, $rid, 'approve' === ( $_GET['do'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		wp_safe_redirect( self::matches_url() );
		exit;
	}

	public function render_settings(): void {
		$s       = $this->settings->all();
		$counts  = wp_count_posts( PostType::TYPE );
		$waiting = array_sum( array_map( 'count', self::pending_matches() ) );
		$stats   = [
			[ (int) ( $counts->publish ?? 0 ), __( 'Live requests', 'riviantrackr-requests' ), '' ],
			[ (int) ( $counts->pending ?? 0 ), __( 'Held for a look', 'riviantrackr-requests' ), admin_url( 'edit.php?post_status=pending&post_type=' . PostType::TYPE ) ],
			[ $waiting, __( 'Release matches waiting', 'riviantrackr-requests' ), self::matches_url() ],
		];
		?>
		<div class="wrap rtra-settings-wrap">
			<div class="rtra-header">
				<h1><?php esc_html_e( 'Owner requests', 'riviantrackr-requests' ); ?></h1>
				<p><?php esc_html_e( 'The public board where owners post and vote on Rivian software bugs and wishes.', 'riviantrackr-requests' ); ?></p>
			</div>

			<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Saved.', 'riviantrackr-requests' ); ?></p></div>
			<?php endif; ?>

			<div class="rtra-stats">
				<?php foreach ( $stats as [ $n, $label, $url ] ) : ?>
					<div class="rtra-stat">
						<span class="rtra-stat__value"><?php echo esc_html( number_format_i18n( $n ) ); ?></span>
						<?php if ( '' !== $url && $n > 0 ) : ?>
							<a class="rtra-stat__label" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $label ); ?></a>
						<?php else : ?>
							<span class="rtra-stat__label"><?php echo esc_html( $label ); ?></span>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="rtr_settings">
				<?php wp_nonce_field( 'rtr_settings' ); ?>

				<div class="rtra-section">
					<div class="rtra-section-header">
						<h2><?php esc_html_e( 'Alerts', 'riviantrackr-requests' ); ?></h2>
						<p><?php esc_html_e( 'Every new request, reports and release matches are emailed here. Your own requests and other editors’ are not.', 'riviantrackr-requests' ); ?></p>
					</div>
					<div class="rtra-section-body">
						<div class="rtra-field-row">
							<label class="rtra-field-label" for="rtr-email"><?php esc_html_e( 'Send alerts to', 'riviantrackr-requests' ); ?></label>
							<input id="rtr-email" type="email" name="notify_email" class="rtra-input" value="<?php echo esc_attr( (string) $s['notify_email'] ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>">
							<p class="rtra-field-description"><?php esc_html_e( 'Blank uses the site admin email.', 'riviantrackr-requests' ); ?></p>
						</div>
					</div>
				</div>

				<div class="rtra-section">
					<div class="rtra-section-header">
						<h2><?php esc_html_e( 'Claude', 'riviantrackr-requests' ); ?></h2>
						<p>
						<?php
						echo esc_html(
							Claude::available()
								? __( 'API key found. Release notes are always checked against open requests while a key is set.', 'riviantrackr-requests' )
								: __( 'No API key. Define RTR_ANTHROPIC_API_KEY in wp-config.php (the tire guide’s RTG_ANTHROPIC_API_KEY also works).', 'riviantrackr-requests' )
						);
						?>
						</p>
					</div>
					<div class="rtra-section-body">
						<div class="rtra-field-row rtra-field-row--toggle">
							<div>
								<span class="rtra-field-label"><?php esc_html_e( 'Duplicate check', 'riviantrackr-requests' ); ?></span>
								<p class="rtra-field-description"><?php esc_html_e( 'Check new requests against open ones with Claude before they post. Off falls back to matching by wording.', 'riviantrackr-requests' ); ?></p>
							</div>
							<label class="rtra-toggle">
								<input type="checkbox" name="claude" value="1"<?php checked( (bool) $s['claude'] ); ?>>
								<span class="rtra-toggle__track"><span class="rtra-toggle__thumb"></span></span>
								<span class="screen-reader-text"><?php esc_html_e( 'Check for duplicates with Claude', 'riviantrackr-requests' ); ?></span>
							</label>
						</div>
					</div>
				</div>

				<div class="rtra-section">
					<div class="rtra-section-header">
						<h2><?php esc_html_e( 'Search engines', 'riviantrackr-requests' ); ?></h2>
						<p><?php esc_html_e( 'The board itself is always indexed.', 'riviantrackr-requests' ); ?></p>
					</div>
					<div class="rtra-section-body">
						<div class="rtra-field-row">
							<label class="rtra-field-label" for="rtr-index"><?php esc_html_e( 'Index a request at', 'riviantrackr-requests' ); ?></label>
							<input id="rtr-index" type="number" min="0" name="index_votes" class="rtra-input rtra-input--short" value="<?php echo esc_attr( (string) $s['index_votes'] ); ?>">
							<p class="rtra-field-description"><?php esc_html_e( 'Votes needed before a request page is open to search engines.', 'riviantrackr-requests' ); ?></p>
						</div>
					</div>
				</div>

				<div class="rtra-section">
					<div class="rtra-section-header">
						<h2><?php esc_html_e( 'Pages', 'riviantrackr-requests' ); ?></h2>
						<p><?php esc_html_e( 'Created as drafts on activation.', 'riviantrackr-requests' ); ?></p>
					</div>
					<div class="rtra-section-body">
						<div class="rtra-field-row rtra-links">
							<a href="<?php echo esc_url( $this->settings->board_url() ); ?>"><?php echo esc_html( $this->settings->board_url() ); ?></a>
							<a href="<?php echo esc_url( $this->settings->whats_new_url() ); ?>"><?php echo esc_html( $this->settings->whats_new_url() ); ?></a>
						</div>
					</div>
				</div>

				<div class="rtra-actions">
					<?php submit_button( __( 'Save changes', 'riviantrackr-requests' ), 'rtra-btn rtra-btn--primary', 'submit', false ); ?>
				</div>
			</form>
		</div>
		<?php
	}

	public function save_settings(): void {
		check_admin_referer( 'rtr_settings' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'riviantrackr-requests' ), 403 );
		}
		$this->settings->update(
			[
				'notify_email' => sanitize_email( wp_unslash( $_POST['notify_email'] ?? '' ) ),
				'claude'       => ! empty( $_POST['claude'] ),
				'index_votes'  => absint( $_POST['index_votes'] ?? 10 ),
			]
		);
		wp_safe_redirect( admin_url( 'edit.php?post_type=' . PostType::TYPE . '&page=rtr-settings&saved=1' ) );
		exit;
	}
}
