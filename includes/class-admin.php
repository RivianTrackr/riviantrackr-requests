<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * wp-admin: the request box on the edit screen, list columns with the
 * duplicate hint and Merge, the Release matches queue, and settings. Plain
 * WordPress admin styles.
 */
final class Admin {

	public function __construct( private Settings $settings ) {}

	public static function matches_url(): string {
		return admin_url( 'edit.php?post_type=' . PostType::TYPE . '&page=rtr-matches' );
	}

	public function register_hooks(): void {
		add_action( 'add_meta_boxes_' . PostType::TYPE, [ $this, 'meta_box' ] );
		add_action( 'save_post_' . PostType::TYPE, [ $this, 'save' ], 10, 2 );
		add_filter( 'manage_' . PostType::TYPE . '_posts_columns', [ $this, 'columns' ] );
		add_action( 'manage_' . PostType::TYPE . '_posts_custom_column', [ $this, 'column' ], 10, 2 );
		add_filter( 'manage_edit-' . PostType::TYPE . '_sortable_columns', [ $this, 'sortable' ] );
		add_action( 'pre_get_posts', [ $this, 'sort_by_votes' ] );
		add_action( 'admin_menu', [ $this, 'menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
		add_action( 'admin_post_rtr_merge', [ $this, 'merge' ] );
		add_action( 'admin_post_rtr_decide', [ $this, 'decide' ] );
		add_action( 'admin_post_rtr_settings', [ $this, 'save_settings' ] );
		add_action( 'admin_notices', [ $this, 'notices' ] );
	}

	/* ───────────────────────── Edit screen ───────────────────────── */

	public function meta_box(): void {
		add_meta_box( 'rtr-request', __( 'Request', 'riviantrackr-requests' ), [ $this, 'render_box' ], PostType::TYPE, 'side', 'high' );
	}

	public function render_box( \WP_Post $post ): void {
		$id      = (int) $post->ID;
		$status  = Requests::status( $id );
		$source  = Requests::source( $id );
		$reason  = (string) get_post_meta( $id, '_rtr_closed_reason', true );
		$update  = Requests::update_id( $id );
		$reports = (array) get_post_meta( $id, Requests::META_REPORTS, true );
		wp_nonce_field( 'rtr_box', 'rtr_box_nonce' );
		?>
		<p><label for="rtr-type"><strong><?php esc_html_e( 'Type', 'riviantrackr-requests' ); ?></strong></label><br>
			<select id="rtr-type" name="rtr_type" class="widefat">
				<?php foreach ( Requests::TYPES as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>"<?php selected( Requests::type( $id ), $key ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select></p>
		<p><label for="rtr-status"><strong><?php esc_html_e( 'Status', 'riviantrackr-requests' ); ?></strong></label><br>
			<select id="rtr-status" name="rtr_status" class="widefat">
				<?php foreach ( Requests::STATUSES as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>"<?php selected( $status, $key ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select></p>
		<p><label for="rtr-src"><strong><?php esc_html_e( 'Source', 'riviantrackr-requests' ); ?></strong></label><br>
			<input id="rtr-src" type="url" name="rtr_source_url" class="widefat" value="<?php echo esc_attr( $source['url'] ); ?>" placeholder="https://">
			<input type="text" name="rtr_source_label" class="widefat" value="<?php echo esc_attr( $source['label'] ); ?>" placeholder="<?php esc_attr_e( 'Where it came from, like RJ on X', 'riviantrackr-requests' ); ?>" style="margin-top:4px">
			<span class="description"><?php esc_html_e( 'Required for Planned, and for Shipped hardware with no release. Shown on the request.', 'riviantrackr-requests' ); ?></span></p>
		<p><label for="rtr-update"><strong><?php esc_html_e( 'Release', 'riviantrackr-requests' ); ?></strong></label><br>
			<select id="rtr-update" name="rtr_update_id" class="widefat">
				<option value="0"><?php esc_html_e( 'None', 'riviantrackr-requests' ); ?></option>
				<?php foreach ( self::recent_updates( $update ) as $uid ) : ?>
					<option value="<?php echo esc_attr( (string) $uid ); ?>"<?php selected( $update, $uid ); ?>><?php echo esc_html( get_the_title( $uid ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<span class="description"><?php esc_html_e( 'For In early access and Shipped.', 'riviantrackr-requests' ); ?></span></p>
		<p><label for="rtr-reason"><strong><?php esc_html_e( 'Closed because', 'riviantrackr-requests' ); ?></strong></label><br>
			<select id="rtr-reason" name="rtr_closed_reason" class="widefat">
				<option value=""><?php esc_html_e( 'No reason shown', 'riviantrackr-requests' ); ?></option>
				<option value="duplicate"<?php selected( $reason, 'duplicate' ); ?>><?php esc_html_e( 'Duplicate (use Merge)', 'riviantrackr-requests' ); ?></option>
				<option value="fixed"<?php selected( $reason, 'fixed' ); ?>><?php esc_html_e( 'Fixed another way', 'riviantrackr-requests' ); ?></option>
				<option value="off_topic"<?php selected( $reason, 'off_topic' ); ?>><?php esc_html_e( 'Off topic', 'riviantrackr-requests' ); ?></option>
			</select></p>
		<p><label for="rtr-vehicle"><strong><?php esc_html_e( 'Vehicle', 'riviantrackr-requests' ); ?></strong></label><br>
			<input id="rtr-vehicle" type="text" name="rtr_vehicle" class="widefat" value="<?php echo esc_attr( (string) get_post_meta( $id, Requests::META_VEHICLE, true ) ); ?>"><br><span class="description"><?php esc_html_e( 'Any of R1T, R1S, R2, R3, separated by commas.', 'riviantrackr-requests' ); ?></span></p>
		<p>
		<?php
		/* translators: %d: number of votes */
		echo esc_html( sprintf( _n( '%d vote', '%d votes', Requests::votes( $id ), 'riviantrackr-requests' ), Requests::votes( $id ) ) );
		if ( 'spam' === get_post_meta( $id, '_rtr_akismet', true ) ) {
			echo '<br><strong>' . esc_html__( 'Akismet flagged this as possible spam.', 'riviantrackr-requests' ) . '</strong>';
		}
		?>
		</p>
		<?php echo $this->check_html( $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>
		<?php if ( [] !== array_filter( $reports ) ) : ?>
			<p><label><input type="checkbox" name="rtr_clear_reports" value="1">
			<?php
			/* translators: %d: number of reports */
			echo esc_html( sprintf( _n( 'Clear %d report', 'Clear %d reports', count( array_filter( $reports ) ), 'riviantrackr-requests' ), count( array_filter( $reports ) ) ) );
			?>
			</label></p>
		<?php endif; ?>
		<?php
	}

	/** @return int[] The last 30 update posts, plus the linked one. */
	private static function recent_updates( int $current ): array {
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
		return '<hr><p><strong>' . esc_html( $by ) . '</strong></p>' . $html;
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
		update_post_meta( $id, Requests::META_VEHICLE, Requests::vehicles( sanitize_text_field( wp_unslash( $_POST['rtr_vehicle'] ?? '' ) ) ) );

		$url   = esc_url_raw( wp_unslash( $_POST['rtr_source_url'] ?? '' ) );
		$label = sanitize_text_field( wp_unslash( $_POST['rtr_source_label'] ?? '' ) );
		'' !== $url ? update_post_meta( $id, Requests::META_SRC_URL, $url ) : delete_post_meta( $id, Requests::META_SRC_URL );
		'' !== $label ? update_post_meta( $id, Requests::META_SRC_LABEL, $label ) : delete_post_meta( $id, Requests::META_SRC_LABEL );

		$reason = sanitize_key( wp_unslash( $_POST['rtr_closed_reason'] ?? '' ) );
		in_array( $reason, [ 'duplicate', 'fixed', 'off_topic' ], true ) ? update_post_meta( $id, '_rtr_closed_reason', $reason ) : delete_post_meta( $id, '_rtr_closed_reason' );

		if ( ! empty( $_POST['rtr_clear_reports'] ) ) {
			delete_post_meta( $id, Requests::META_REPORTS );
		}

		$status = sanitize_key( wp_unslash( $_POST['rtr_status'] ?? 'open' ) );
		$update = absint( $_POST['rtr_update_id'] ?? 0 );
		$error  = self::status_error( $status, $url, $update, isset( Requests::TYPES[ $type ] ) ? $type : 'wish' );
		if ( '' !== $error ) {
			set_transient( 'rtr_notice_' . get_current_user_id(), $error, MINUTE_IN_SECONDS );
			return;
		}
		Requests::set_status( $id, $status, in_array( $status, [ 'early', 'shipped' ], true ) ? $update : 0 );
	}

	/** Why a status can't be saved, or "". Pure apart from translation. */
	public static function status_error( string $status, string $source_url, int $update_id, string $type = 'wish' ): string {
		if ( ! isset( Requests::STATUSES[ $status ] ) ) {
			return __( 'Unknown status.', 'riviantrackr-requests' );
		}
		if ( 'planned' === $status && '' === $source_url ) {
			return __( 'Planned needs a source link. The status was not changed.', 'riviantrackr-requests' );
		}
		if ( 'shipped' === $status && 'hardware' === $type && $update_id <= 0 && '' === $source_url ) {
			return __( 'Shipped hardware needs a release or a source link. The status was not changed.', 'riviantrackr-requests' );
		}
		if ( in_array( $status, [ 'early', 'shipped' ], true ) && $update_id <= 0 && ! ( 'shipped' === $status && 'hardware' === $type ) ) {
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
		if ( isset( $_GET['rtr_merged'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Merged. Votes moved and the duplicate is closed.', 'riviantrackr-requests' ) . '</p></div>';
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
				$out['rtr_votes']  = __( 'Votes', 'riviantrackr-requests' );
				$out['rtr_status'] = __( 'Status', 'riviantrackr-requests' );
				$out['rtr_check']  = __( 'Duplicate check', 'riviantrackr-requests' );
			}
		}
		return $out;
	}

	public function column( $col, $post_id ): void {
		$id = (int) $post_id;
		if ( 'rtr_votes' === $col ) {
			echo esc_html( (string) Requests::votes( $id ) );
		} elseif ( 'rtr_status' === $col ) {
			$v = Requests::view( $id );
			echo esc_html( $v['type_label'] . ' · ' . $v['status_label'] );
			$reports = count( array_filter( (array) get_post_meta( $id, Requests::META_REPORTS, true ) ) );
			if ( $reports > 0 ) {
				/* translators: %d: number of reports */
				echo '<br><strong>' . esc_html( sprintf( _n( '%d report', '%d reports', $reports, 'riviantrackr-requests' ), $reports ) ) . '</strong>';
			}
		} elseif ( 'rtr_check' === $col ) {
			echo $this->check_html( $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside.
		}
	}

	/**
	 * @param array<string,string> $cols Sortable columns.
	 * @return array<string,string>
	 */
	public function sortable( $cols ): array {
		$cols['rtr_votes'] = 'rtr_votes';
		return (array) $cols;
	}

	public function sort_by_votes( \WP_Query $query ): void {
		if ( is_admin() && $query->is_main_query() && 'rtr_votes' === $query->get( 'orderby' ) ) {
			$query->set( 'meta_key', Requests::META_VOTES );
			$query->set( 'orderby', 'meta_value_num' );
		}
	}

	public function merge(): void {
		$from = absint( $_GET['from'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		$to   = absint( $_GET['to'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( 'rtr_merge_' . $from . '_' . $to );
		if ( $from === $to || ! current_user_can( 'edit_post', $from ) || ! current_user_can( 'edit_post', $to ) || PostType::TYPE !== get_post_type( $to ) ) {
			wp_die( esc_html__( 'Those requests can’t be merged.', 'riviantrackr-requests' ), 403 );
		}
		Votes::move( $from, $to );
		update_post_meta( $from, Requests::META_DUPE_OF, $to );
		update_post_meta( $from, '_rtr_closed_reason', 'duplicate' );
		Requests::set_status( $from, 'closed' );
		if ( 'pending' === get_post_status( $from ) ) {
			wp_update_post(
				[
					'ID'          => $from,
					'post_status' => 'publish',
				]
			);
		}
		wp_safe_redirect( add_query_arg( 'rtr_merged', 1, admin_url( 'edit.php?post_type=' . PostType::TYPE ) ) );
		exit;
	}

	/* ───────────────────────── Release matches and settings ───────────────────────── */

	public function menu(): void {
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

	/** The light admin theme the passkeys settings use, on this plugin's two screens. */
	public function enqueue( string $hook ): void {
		if ( ! str_ends_with( $hook, '_page_rtr-settings' ) && ! str_ends_with( $hook, '_page_rtr-matches' ) ) {
			return;
		}
		wp_enqueue_style( 'rtr-admin', RTR_URL . 'assets/requests-admin.css', [], RTR_VERSION . '.' . (string) (int) @filemtime( RTR_DIR . 'assets/requests-admin.css' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing file falls back to 0.
	}

	/** @return array<int,array<int,array{id:int,quote:string,reason:string,state:string}>> Update ID => pending suggestions. */
	private static function pending_matches(): array {
		$ids = get_posts(
			[
				'post_type'      => 'post',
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
				<p><?php esc_html_e( 'When an update post gets an Early access or Released date, Claude reads its notes against open requests and quotes the line it matched. Approve to move the request to In early access or Shipped for that release. Voters get an email when it ships.', 'riviantrackr-requests' ); ?></p>
			</div>
			<?php if ( [] === $pending ) : ?>
				<div class="rtra-section"><p class="rtra-empty"><?php esc_html_e( 'Nothing waiting.', 'riviantrackr-requests' ); ?></p></div>
			<?php endif; ?>
			<?php foreach ( $pending as $uid => $items ) : ?>
				<?php $phase = ReleaseCheck::phase( $uid ); ?>
				<div class="rtra-section">
					<div class="rtra-section-header">
						<h2><a href="<?php echo esc_url( (string) get_edit_post_link( $uid ) ); ?>"><?php echo esc_html( get_the_title( $uid ) ); ?></a></h2>
						<p><?php echo esc_html( 'shipped' === $phase ? __( 'Released', 'riviantrackr-requests' ) : __( 'Early access', 'riviantrackr-requests' ) ); ?></p>
					</div>
					<table class="rtra-table">
						<thead><tr><th><?php esc_html_e( 'Request', 'riviantrackr-requests' ); ?></th><th><?php esc_html_e( 'From the notes', 'riviantrackr-requests' ); ?></th><th><span class="screen-reader-text"><?php esc_html_e( 'Decision', 'riviantrackr-requests' ); ?></span></th></tr></thead>
						<tbody>
						<?php foreach ( $items as $sug ) : ?>
							<tr>
								<td><a href="<?php echo esc_url( (string) get_permalink( (int) $sug['id'] ) ); ?>"><?php echo esc_html( get_the_title( (int) $sug['id'] ) ); ?></a>
									<p class="rtra-field-description"><?php echo esc_html( Requests::status_label( Requests::status( (int) $sug['id'] ) ) . ' · ' . Requests::votes( (int) $sug['id'] ) . ' ' . __( 'votes', 'riviantrackr-requests' ) ); ?></p></td>
								<td>“<?php echo esc_html( $sug['quote'] ); ?>”
									<p class="rtra-field-description"><?php echo esc_html( $sug['reason'] ); ?></p></td>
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
				<p><?php esc_html_e( 'The public board where owners post and vote on Rivian bugs, wishes and hardware changes.', 'riviantrackr-requests' ); ?></p>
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
						<p><?php esc_html_e( 'Held requests, reports and release matches are emailed here.', 'riviantrackr-requests' ); ?></p>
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
