<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Requests → Tidy up. Claude reads the open and held requests and suggests
 * a clearer title and description for the ones that need it. The editor
 * can change the copy, then apply or skip. The owner's original wording is
 * kept on the request so a cleanup can be undone. The scan runs from cron
 * because it can take longer than a page load is allowed to.
 */
final class Tidy {

	public const SCAN_OPTION   = 'riviantrackr_requests_tidy_scan';
	public const SKIP_OPTION   = 'riviantrackr_requests_tidy_skip';
	public const SCAN_EVENT    = 'riviantrackr_requests_tidy_scan';
	public const META_ORIGINAL = '_rtr_original';
	public const META_TIDIED   = '_rtr_tidied';
	private const CAP          = 'edit_others_posts';

	public static function url(): string {
		return admin_url( 'edit.php?post_type=' . PostType::TYPE . '&page=rtr-tidy' );
	}

	public function register_hooks(): void {
		add_action( 'admin_menu', [ $this, 'menu' ], 11 );
		add_action( 'admin_post_rtr_tidy_scan', [ $this, 'start' ] );
		add_action( 'admin_post_rtr_tidy_apply', [ $this, 'apply' ] );
		add_action( 'admin_post_rtr_tidy_skip', [ $this, 'skip' ] );
		add_action( 'admin_post_rtr_tidy_restore', [ $this, 'restore' ] );
		add_action( self::SCAN_EVENT, [ $this, 'scan' ] );
	}

	/** A fingerprint of a request's wording, so a skip or cleanup lasts until the text changes. Pure. */
	public static function hash( string $title, string $content ): string {
		return md5( trim( $title ) . "\n" . trim( $content ) );
	}

	private static function post_hash( int $id ): string {
		return self::hash( (string) get_post_field( 'post_title', $id, 'raw' ), (string) get_post_field( 'post_content', $id, 'raw' ) );
	}

	/** @return array{state:string,time:int,items:array<int,array<string,mixed>>,error:string} */
	public static function state(): array {
		$s = get_option( self::SCAN_OPTION, [] );
		$s = is_array( $s ) ? $s : [];
		return [
			'state' => (string) ( $s['state'] ?? '' ),
			'time'  => (int) ( $s['time'] ?? 0 ),
			'items' => array_values( (array) ( $s['items'] ?? [] ) ),
			'error' => (string) ( $s['error'] ?? '' ),
		];
	}

	private static function save( array $state ): void {
		update_option( self::SCAN_OPTION, $state, false );
	}

	/** @return array<int,string> Request ID => wording hash when it was skipped. */
	private static function skipped(): array {
		$skip = get_option( self::SKIP_OPTION, [] );
		return is_array( $skip ) ? $skip : [];
	}

	/** Open and held requests, minus ones skipped or tidied whose wording hasn't changed since. */
	private static function candidates(): array {
		$skip = self::skipped();
		$out  = [];
		foreach ( get_posts(
			[
				'post_type'      => PostType::TYPE,
				'post_status'    => [ 'publish', 'pending' ],
				'posts_per_page' => 500,
				'no_found_rows'  => true,
			]
		) as $post ) {
			$id = (int) $post->ID;
			if ( 'closed' === Requests::status( $id ) ) {
				continue;
			}
			$hash = self::hash( (string) $post->post_title, (string) $post->post_content );
			if ( ( $skip[ $id ] ?? '' ) === $hash || (string) get_post_meta( $id, self::META_TIDIED, true ) === $hash ) {
				continue;
			}
			$out[ $id ] = [
				'title'   => (string) $post->post_title,
				'details' => mb_substr( trim( wp_strip_all_tags( (string) $post->post_content ) ), 0, 2000 ),
				'hash'    => $hash,
			];
		}
		return $out;
	}

	/** Suggestions still worth showing: the request is still there and unchanged since the scan. */
	private static function live_items( array $items ): array {
		return array_values(
			array_filter(
				$items,
				static function ( array $item ): bool {
					$id = (int) $item['id'];
					return in_array( get_post_status( $id ), [ 'publish', 'pending' ], true )
						&& 'closed' !== Requests::status( $id )
						&& self::post_hash( $id ) === (string) ( $item['hash'] ?? '' );
				}
			)
		);
	}

	/** Suggestions waiting on the Tidy up screen. */
	public static function count(): int {
		return count( self::live_items( self::state()['items'] ) );
	}

	public function menu(): void {
		global $submenu;
		$count    = self::count();
		$parent   = 'edit.php?post_type=' . PostType::TYPE;
		$position = null;
		foreach ( array_values( (array) ( $submenu[ $parent ] ?? [] ) ) as $i => $item ) {
			if ( 'rtr-settings' === ( $item[2] ?? '' ) ) {
				$position = $i;
			}
		}
		add_submenu_page(
			$parent,
			__( 'Tidy up', 'riviantrackr-requests' ),
			__( 'Tidy up', 'riviantrackr-requests' ) . ( $count > 0 ? ' <span class="awaiting-mod">' . (int) $count . '</span>' : '' ),
			self::CAP,
			'rtr-tidy',
			[ $this, 'render' ],
			$position
		);
	}

	/* ───────────────────────── Scan ───────────────────────── */

	public function start(): void {
		check_admin_referer( 'rtr_tidy_scan' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'riviantrackr-requests' ), 403 );
		}
		$state          = self::state();
		$state['state'] = 'running';
		$state['time']  = time();
		$state['error'] = '';
		self::save( $state );
		if ( ! wp_next_scheduled( self::SCAN_EVENT ) ) {
			wp_schedule_single_event( time(), self::SCAN_EVENT );
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	/** Cron: ask Claude, keep the suggestions with the wording they were made for. */
	public function scan(): void {
		$current = self::candidates();
		if ( [] === $current ) {
			self::save( [ 'state' => 'done', 'time' => time(), 'items' => [], 'error' => '' ] );
			return;
		}
		$list = [];
		foreach ( $current as $id => $c ) {
			$list[] = [ 'id' => $id, 'title' => $c['title'], 'details' => $c['details'] ];
		}
		$response = Claude::send( Claude::tidy_body( $list ), 280 );
		$items    = is_wp_error( $response ) ? $response : Claude::parse_tidy( $response, $current );
		if ( is_wp_error( $items ) ) {
			self::save( [ 'state' => 'error', 'time' => time(), 'items' => [], 'error' => $items->get_error_message() ] );
			return;
		}
		foreach ( $items as $i => $item ) {
			$items[ $i ]['hash'] = $current[ $item['id'] ]['hash'];
		}
		self::save( [ 'state' => 'done', 'time' => time(), 'items' => $items, 'error' => '' ] );
	}

	/* ───────────────────────── Decisions ───────────────────────── */

	private static function drop( int $id ): void {
		$state          = self::state();
		$state['items'] = array_values( array_filter( $state['items'], static fn( array $i ): bool => (int) $i['id'] !== $id ) );
		self::save( $state );
	}

	private static function posted_id(): int {
		$id = absint( $_POST['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- Checked by the caller.
		if ( $id <= 0 || PostType::TYPE !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_safe_redirect( self::url() );
			exit;
		}
		return $id;
	}

	public function apply(): void {
		check_admin_referer( 'rtr_tidy' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'riviantrackr-requests' ), 403 );
		}
		$id      = self::posted_id();
		$title   = sanitize_text_field( wp_unslash( (string) ( $_POST['title'] ?? '' ) ) );
		$details = trim( sanitize_textarea_field( wp_unslash( (string) ( $_POST['details'] ?? '' ) ) ) );
		if ( '' === $title || '' === $details ) {
			wp_safe_redirect( self::url() );
			exit;
		}
		// Keep the owner's own words from before the first cleanup, so Restore always goes back to them.
		if ( '' === get_post_meta( $id, self::META_ORIGINAL, true ) ) {
			update_post_meta(
				$id,
				self::META_ORIGINAL,
				[
					'title'   => (string) get_post_field( 'post_title', $id, 'raw' ),
					'content' => (string) get_post_field( 'post_content', $id, 'raw' ),
					'time'    => time(),
				]
			);
		}
		wp_update_post(
			[
				'ID'           => $id,
				'post_title'   => $title,
				'post_content' => $details,
			]
		);
		update_post_meta( $id, self::META_TIDIED, self::post_hash( $id ) );
		Requests::flush_index();
		Cache::purge_post( $id );
		self::drop( $id );
		wp_safe_redirect( add_query_arg( 'tidied', $id, self::url() ) );
		exit;
	}

	public function skip(): void {
		check_admin_referer( 'rtr_tidy' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'riviantrackr-requests' ), 403 );
		}
		$id          = self::posted_id();
		$skip        = self::skipped();
		$skip[ $id ] = self::post_hash( $id );
		update_option( self::SKIP_OPTION, array_slice( $skip, -500, null, true ), false );
		self::drop( $id );
		wp_safe_redirect( self::url() );
		exit;
	}

	/** Put back the owner's original title and description. Linked from the request's edit screen. */
	public function restore(): void {
		$id = absint( $_GET['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- Checked next.
		check_admin_referer( 'rtr_tidy_restore_' . $id );
		if ( ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'Not allowed.', 'riviantrackr-requests' ), 403 );
		}
		$original = get_post_meta( $id, self::META_ORIGINAL, true );
		if ( is_array( $original ) && isset( $original['title'], $original['content'] ) ) {
			wp_update_post(
				[
					'ID'           => $id,
					'post_title'   => (string) $original['title'],
					'post_content' => (string) $original['content'],
				]
			);
			delete_post_meta( $id, self::META_ORIGINAL );
			delete_post_meta( $id, self::META_TIDIED );
			// Restored on purpose, so don't suggest it again until the wording changes.
			$skip        = self::skipped();
			$skip[ $id ] = self::post_hash( $id );
			update_option( self::SKIP_OPTION, array_slice( $skip, -500, null, true ), false );
			Requests::flush_index();
			Cache::purge_post( $id );
		}
		wp_safe_redirect( add_query_arg( 'restored', 1, (string) get_edit_post_link( $id, 'url' ) ) );
		exit;
	}

	/** Link for the request's edit screen, or "" when it was never tidied. */
	public static function restore_url( int $id ): string {
		if ( ! is_array( get_post_meta( $id, self::META_ORIGINAL, true ) ) ) {
			return '';
		}
		return wp_nonce_url( admin_url( 'admin-post.php?action=rtr_tidy_restore&id=' . $id ), 'rtr_tidy_restore_' . $id );
	}

	/* ───────────────────────── Screen ───────────────────────── */

	public function render(): void {
		$state   = self::state();
		$items   = self::live_items( $state['items'] );
		$running = 'running' === $state['state'] && time() - $state['time'] < 15 * MINUTE_IN_SECONDS;
		?>
		<div class="wrap rtra-settings-wrap">
			<?php if ( $running ) : ?>
				<meta http-equiv="refresh" content="20">
			<?php endif; ?>
			<div class="rtra-header">
				<h1><?php esc_html_e( 'Tidy up', 'riviantrackr-requests' ); ?></h1>
				<p><?php esc_html_e( 'Claude reads the open and held requests and suggests a clearer title and description for the ones that need it, keeping the owner’s meaning. Edit the suggestion if you like, then apply or skip. The owner’s original wording is kept, and Restore original on the request puts it back.', 'riviantrackr-requests' ); ?></p>
			</div>

			<?php if ( isset( $_GET['tidied'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-success is-dismissible"><p>
					<?php esc_html_e( 'Applied.', 'riviantrackr-requests' ); ?>
					<a href="<?php echo esc_url( (string) get_permalink( absint( $_GET['tidied'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View request', 'riviantrackr-requests' ); ?></a>
				</p></div>
			<?php endif; ?>

			<div class="rtra-section">
				<div class="rtra-section-body rtra-dupe-scan">
					<p class="rtra-field-description">
						<?php
						if ( ! Claude::available() ) {
							esc_html_e( 'No API key. Define RTR_ANTHROPIC_API_KEY in wp-config.php to scan.', 'riviantrackr-requests' );
						} elseif ( $running ) {
							esc_html_e( 'Reading the requests. This takes a minute or two and the page refreshes by itself.', 'riviantrackr-requests' );
						} elseif ( 'error' === $state['state'] ) {
							/* translators: %s: error message */
							echo esc_html( sprintf( __( 'The last scan failed: %s', 'riviantrackr-requests' ), $state['error'] ) );
						} elseif ( $state['time'] > 0 ) {
							/* translators: %s: time since the scan */
							echo esc_html( sprintf( __( 'Last scanned %s ago.', 'riviantrackr-requests' ), human_time_diff( $state['time'] ) ) );
						} else {
							esc_html_e( 'Not scanned yet.', 'riviantrackr-requests' );
						}
						?>
					</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="rtr_tidy_scan">
						<?php wp_nonce_field( 'rtr_tidy_scan' ); ?>
						<button type="submit" class="button rtra-btn--primary"<?php disabled( $running || ! Claude::available() ); ?>><?php esc_html_e( 'Scan the requests', 'riviantrackr-requests' ); ?></button>
					</form>
				</div>
			</div>

			<?php if ( 'done' === $state['state'] && [] === $items && ! $running ) : ?>
				<div class="rtra-section"><p class="rtra-empty"><?php esc_html_e( 'Everything reads well.', 'riviantrackr-requests' ); ?></p></div>
			<?php endif; ?>

			<?php foreach ( $items as $item ) : ?>
				<?php
				$id      = (int) $item['id'];
				$held    = 'pending' === get_post_status( $id );
				$content = (string) get_post_field( 'post_content', $id, 'raw' );
				?>
				<form class="rtra-section rtra-dupe rtra-tidy" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="id" value="<?php echo esc_attr( (string) $id ); ?>">
					<div class="rtra-section-header">
						<h2>
							<a href="<?php echo esc_url( (string) get_edit_post_link( $id, 'url' ) ); ?>"><?php echo esc_html( get_the_title( $id ) ); ?></a>
							<?php if ( $held ) : ?>
								<span class="rtra-field-description"><?php esc_html_e( 'Held for a look', 'riviantrackr-requests' ); ?></span>
							<?php endif; ?>
						</h2>
						<?php if ( '' !== (string) $item['why'] ) : ?>
							<p><?php echo esc_html( (string) $item['why'] ); ?></p>
						<?php endif; ?>
					</div>
					<div class="rtra-section-body">
						<div class="rtra-field-row">
							<span class="rtra-field-label"><?php esc_html_e( 'Now', 'riviantrackr-requests' ); ?></span>
							<div class="rtra-tidy__now"><?php echo wp_kses_post( wpautop( esc_html( $content ) ) ); ?></div>
						</div>
						<div class="rtra-field-row">
							<label class="rtra-field-label" for="rtr-tidy-title-<?php echo esc_attr( (string) $id ); ?>"><?php esc_html_e( 'New title', 'riviantrackr-requests' ); ?></label>
							<input id="rtr-tidy-title-<?php echo esc_attr( (string) $id ); ?>" type="text" name="title" class="rtra-input rtra-input--wide" value="<?php echo esc_attr( (string) $item['title'] ); ?>" required>
						</div>
						<div class="rtra-field-row">
							<label class="rtra-field-label" for="rtr-tidy-details-<?php echo esc_attr( (string) $id ); ?>"><?php esc_html_e( 'New description', 'riviantrackr-requests' ); ?></label>
							<textarea id="rtr-tidy-details-<?php echo esc_attr( (string) $id ); ?>" name="details" class="rtra-input rtra-input--wide rtra-textarea rtra-textarea--tall" rows="6" required><?php echo esc_textarea( (string) $item['details'] ); ?></textarea>
						</div>
						<div class="rtra-field-row rtra-field-row--actions">
							<?php wp_nonce_field( 'rtr_tidy' ); ?>
							<button type="submit" name="action" value="rtr_tidy_apply" class="button rtra-btn--primary"><?php esc_html_e( 'Apply', 'riviantrackr-requests' ); ?></button>
							<button type="submit" name="action" value="rtr_tidy_skip" class="button rtra-btn--secondary" formnovalidate><?php esc_html_e( 'Skip', 'riviantrackr-requests' ); ?></button>
						</div>
					</div>
				</form>
			<?php endforeach; ?>
		</div>
		<?php
	}
}
