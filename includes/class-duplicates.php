<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Requests → Duplicates. Claude reads every open request and suggests
 * groups to merge, each with a rewritten title and description for the
 * request that stays. The editor can change the copy, then merge or keep
 * them apart. The scan runs from cron because it can take longer than a
 * page load is allowed to.
 */
final class Duplicates {

	public const SCAN_OPTION  = 'riviantrackr_requests_dupe_scan';
	public const APART_OPTION = 'riviantrackr_requests_dupe_apart';
	public const SCAN_EVENT   = 'riviantrackr_requests_dupe_scan';
	public const DAILY_EVENT  = 'riviantrackr_requests_dupe_daily';
	public const SENT_OPTION  = 'riviantrackr_requests_dupe_sent';
	private const CAP         = 'edit_others_posts';

	public function __construct( private Notifier $notifier ) {}

	public static function url(): string {
		return admin_url( 'edit.php?post_type=' . PostType::TYPE . '&page=rtr-duplicates' );
	}

	public function register_hooks(): void {
		add_action( 'admin_menu', [ $this, 'menu' ], 11 );
		add_action( 'admin_post_rtr_dupe_scan', [ $this, 'start' ] );
		add_action( 'admin_post_rtr_dupe_merge', [ $this, 'merge' ] );
		add_action( 'admin_post_rtr_dupe_apart', [ $this, 'apart' ] );
		add_action( self::SCAN_EVENT, [ $this, 'scan' ] );
		add_action( self::DAILY_EVENT, [ $this, 'daily' ] );
		add_action( 'init', [ $this, 'schedule' ] );
	}

	/** Every morning at 8 (site time zone). */
	public function schedule(): void {
		if ( ! wp_next_scheduled( self::DAILY_EVENT ) ) {
			$next = new \DateTimeImmutable( 'tomorrow 08:00', wp_timezone() );
			wp_schedule_event( $next->getTimestamp(), 'daily', self::DAILY_EVENT );
		}
	}

	/** One key per group, so the same suggestion is only emailed once. Pure. */
	public static function key( array $group ): string {
		$ids = array_map( 'intval', (array) $group['merge'] );
		sort( $ids );
		return (int) $group['keep'] . ':' . implode( ',', $ids );
	}

	/** Cron, daily: scan, and email the owner about groups not mailed before. */
	public function daily(): void {
		if ( ! Claude::available() ) {
			return;
		}
		$this->scan();
		$state = self::state();
		if ( 'done' !== $state['state'] ) {
			return;
		}
		$sent = get_option( self::SENT_OPTION, [] );
		$sent = is_array( $sent ) ? $sent : [];
		$new  = array_values( array_filter( $state['groups'], static fn( array $g ): bool => ! in_array( self::key( $g ), $sent, true ) ) );
		if ( [] === $new ) {
			return;
		}
		$this->notifier->duplicates( $new );
		update_option( self::SENT_OPTION, array_slice( array_merge( $sent, array_map( [ self::class, 'key' ], $new ) ), -300 ), false );
	}

	/** @return array{state:string,time:int,groups:array<int,array<string,mixed>>,error:string} */
	public static function state(): array {
		$s = get_option( self::SCAN_OPTION, [] );
		$s = is_array( $s ) ? $s : [];
		return [
			'state'  => (string) ( $s['state'] ?? '' ),
			'time'   => (int) ( $s['time'] ?? 0 ),
			'groups' => array_values( (array) ( $s['groups'] ?? [] ) ),
			'error'  => (string) ( $s['error'] ?? '' ),
		];
	}

	private static function save( array $state ): void {
		update_option( self::SCAN_OPTION, $state, false );
	}

	/** @return array<int,array{0:int,1:int}> */
	public static function apart_pairs(): array {
		$pairs = get_option( self::APART_OPTION, [] );
		return is_array( $pairs ) ? array_values( $pairs ) : [];
	}

	/** Groups still worth showing: every request in them is open and on the board. */
	private static function live_groups( array $groups ): array {
		$open = array_column( Requests::index(), 'id' );
		return array_values(
			array_filter(
				$groups,
				static function ( array $g ) use ( $open ): bool {
					foreach ( array_merge( [ (int) $g['keep'] ], array_map( 'intval', (array) $g['merge'] ) ) as $id ) {
						if ( ! in_array( $id, $open, true ) ) {
							return false;
						}
					}
					return true;
				}
			)
		);
	}

	/** Suggestions waiting on the Duplicates screen. */
	public static function count(): int {
		return count( self::live_groups( self::state()['groups'] ) );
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
			'edit.php?post_type=' . PostType::TYPE,
			__( 'Duplicates', 'riviantrackr-requests' ),
			__( 'Duplicates', 'riviantrackr-requests' ) . ( $count > 0 ? ' <span class="awaiting-mod">' . (int) $count . '</span>' : '' ),
			self::CAP,
			'rtr-duplicates',
			[ $this, 'render' ],
			$position
		);
	}

	/* ───────────────────────── Scan ───────────────────────── */

	public function start(): void {
		check_admin_referer( 'rtr_dupe_scan' );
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

	/** Cron: ask Claude, keep the groups. */
	public function scan(): void {
		$items = [];
		foreach ( Requests::index() as $row ) {
			$post    = get_post( (int) $row['id'] );
			$items[] = [
				'id'      => (int) $row['id'],
				'title'   => (string) $row['title'],
				'details' => Requests::excerpt( $post ? (string) $post->post_content : '', 500 ),
				'votes'   => Requests::votes( (int) $row['id'] ),
			];
		}
		$apart    = self::apart_pairs();
		$response = Claude::send( Claude::board_body( $items, $apart ), 280 );
		$groups   = is_wp_error( $response ) ? $response : Claude::parse_board( $response, array_column( $items, 'id' ), $apart );
		self::save(
			is_wp_error( $groups )
				? [ 'state' => 'error', 'time' => time(), 'groups' => [], 'error' => $groups->get_error_message() ]
				: [ 'state' => 'done', 'time' => time(), 'groups' => $groups, 'error' => '' ]
		);
	}

	/* ───────────────────────── Decisions ───────────────────────── */

	/** The scanned group the form names, or null when it no longer matches. */
	private static function posted_group(): ?array {
		$keep   = absint( $_POST['keep'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- Checked by the caller.
		$groups = self::state()['groups'];
		foreach ( $groups as $g ) {
			if ( (int) $g['keep'] === $keep ) {
				return $g;
			}
		}
		return null;
	}

	private static function drop_group( int $keep ): void {
		$state           = self::state();
		$state['groups'] = array_values( array_filter( $state['groups'], static fn( array $g ): bool => (int) $g['keep'] !== $keep ) );
		self::save( $state );
	}

	public function merge(): void {
		check_admin_referer( 'rtr_dupe' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'riviantrackr-requests' ), 403 );
		}
		$group = self::posted_group();
		if ( null === $group ) {
			wp_safe_redirect( self::url() );
			exit;
		}
		$keep   = (int) $group['keep'];
		$chosen = array_map( 'absint', (array) wp_unslash( $_POST['merge'] ?? [] ) );
		$merge  = array_values( array_intersect( array_map( 'intval', (array) $group['merge'] ), $chosen ) );
		if ( [] === $merge || ! current_user_can( 'edit_post', $keep ) ) {
			wp_safe_redirect( self::url() );
			exit;
		}
		foreach ( $merge as $from ) {
			if ( current_user_can( 'edit_post', $from ) ) {
				Requests::merge( $from, $keep );
			}
		}
		$title   = sanitize_text_field( wp_unslash( (string) ( $_POST['title'] ?? '' ) ) );
		$details = trim( sanitize_textarea_field( wp_unslash( (string) ( $_POST['details'] ?? '' ) ) ) );
		$update  = [ 'ID' => $keep ];
		if ( '' !== $title ) {
			$update['post_title'] = $title;
		}
		if ( '' !== $details ) {
			$update['post_content'] = $details;
		}
		wp_update_post( $update );
		Requests::flush_index();
		Cache::purge_post( $keep );
		self::drop_group( $keep );
		wp_safe_redirect( add_query_arg( 'merged', $keep, self::url() ) );
		exit;
	}

	public function apart(): void {
		check_admin_referer( 'rtr_dupe' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'riviantrackr-requests' ), 403 );
		}
		$group = self::posted_group();
		if ( null !== $group ) {
			$pairs = self::apart_pairs();
			foreach ( (array) $group['merge'] as $id ) {
				$pairs[] = [ min( (int) $id, (int) $group['keep'] ), max( (int) $id, (int) $group['keep'] ) ];
			}
			update_option( self::APART_OPTION, array_values( array_unique( $pairs, SORT_REGULAR ) ), false );
			self::drop_group( (int) $group['keep'] );
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	/* ───────────────────────── Screen ───────────────────────── */

	private static function request_line( int $id ): string {
		$votes = Requests::votes( $id );
		/* translators: %d: number of votes */
		return '<a href="' . esc_url( (string) get_permalink( $id ) ) . '" target="_blank" rel="noopener">' . esc_html( get_the_title( $id ) ) . '</a> <span class="rtra-field-description">' . esc_html( Requests::TYPES[ Requests::type( $id ) ] . ' · ' . sprintf( _n( '%d vote', '%d votes', $votes, 'riviantrackr-requests' ), $votes ) ) . '</span>';
	}

	public function render(): void {
		$state   = self::state();
		$groups  = self::live_groups( $state['groups'] );
		$running = 'running' === $state['state'] && time() - $state['time'] < 15 * MINUTE_IN_SECONDS;
		?>
		<div class="wrap rtra-settings-wrap">
			<?php if ( $running ) : ?>
				<meta http-equiv="refresh" content="20">
			<?php endif; ?>
			<div class="rtra-header">
				<h1><?php esc_html_e( 'Duplicates', 'riviantrackr-requests' ); ?></h1>
				<p><?php esc_html_e( 'Claude reads every open request and suggests ones to merge, with a new title and description for the one that stays. Edit the copy if you like, untick any request that should stay, then merge. Votes move over and the others close as duplicates that link to it. The board is also scanned every morning at 8, with an email when something new turns up.', 'riviantrackr-requests' ); ?></p>
			</div>

			<?php if ( isset( $_GET['merged'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-success is-dismissible"><p>
					<?php esc_html_e( 'Merged.', 'riviantrackr-requests' ); ?>
					<a href="<?php echo esc_url( (string) get_permalink( absint( $_GET['merged'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View request', 'riviantrackr-requests' ); ?></a>
				</p></div>
			<?php endif; ?>

			<div class="rtra-section">
				<div class="rtra-section-body rtra-dupe-scan">
					<p class="rtra-field-description">
						<?php
						if ( ! Claude::available() ) {
							esc_html_e( 'No API key. Define RTR_ANTHROPIC_API_KEY in wp-config.php to scan.', 'riviantrackr-requests' );
						} elseif ( $running ) {
							esc_html_e( 'Scanning the board. This takes a minute or two and the page refreshes by itself.', 'riviantrackr-requests' );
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
						<input type="hidden" name="action" value="rtr_dupe_scan">
						<?php wp_nonce_field( 'rtr_dupe_scan' ); ?>
						<button type="submit" class="button rtra-btn--primary"<?php disabled( $running || ! Claude::available() ); ?>><?php esc_html_e( 'Scan the board', 'riviantrackr-requests' ); ?></button>
					</form>
				</div>
			</div>

			<?php if ( 'done' === $state['state'] && [] === $groups && ! $running ) : ?>
				<div class="rtra-section"><p class="rtra-empty"><?php esc_html_e( 'Nothing to merge.', 'riviantrackr-requests' ); ?></p></div>
			<?php endif; ?>

			<?php foreach ( $groups as $g ) : ?>
				<?php $keep = (int) $g['keep']; ?>
				<form class="rtra-section rtra-dupe" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="keep" value="<?php echo esc_attr( (string) $keep ); ?>">
					<div class="rtra-section-header">
						<h2><?php echo wp_kses_post( self::request_line( $keep ) ); ?></h2>
						<p><?php echo esc_html( (string) $g['reason'] ); ?></p>
					</div>
					<div class="rtra-section-body">
						<div class="rtra-field-row">
							<span class="rtra-field-label"><?php esc_html_e( 'Merge into it', 'riviantrackr-requests' ); ?></span>
							<?php foreach ( (array) $g['merge'] as $id ) : ?>
								<label class="rtra-dupe__from">
									<input type="checkbox" name="merge[]" value="<?php echo esc_attr( (string) (int) $id ); ?>" checked>
									<span><?php echo wp_kses_post( self::request_line( (int) $id ) ); ?></span>
								</label>
							<?php endforeach; ?>
						</div>
						<div class="rtra-field-row">
							<label class="rtra-field-label" for="rtr-dupe-title-<?php echo esc_attr( (string) $keep ); ?>"><?php esc_html_e( 'New title', 'riviantrackr-requests' ); ?></label>
							<input id="rtr-dupe-title-<?php echo esc_attr( (string) $keep ); ?>" type="text" name="title" class="rtra-input rtra-input--wide" value="<?php echo esc_attr( (string) $g['title'] ); ?>">
						</div>
						<div class="rtra-field-row">
							<label class="rtra-field-label" for="rtr-dupe-details-<?php echo esc_attr( (string) $keep ); ?>"><?php esc_html_e( 'New description', 'riviantrackr-requests' ); ?></label>
							<textarea id="rtr-dupe-details-<?php echo esc_attr( (string) $keep ); ?>" name="details" class="rtra-input rtra-input--wide rtra-textarea rtra-textarea--tall" rows="6"><?php echo esc_textarea( (string) $g['details'] ); ?></textarea>
						</div>
						<div class="rtra-field-row rtra-field-row--actions">
							<?php wp_nonce_field( 'rtr_dupe' ); ?>
							<button type="submit" name="action" value="rtr_dupe_merge" class="button rtra-btn--primary"><?php esc_html_e( 'Merge', 'riviantrackr-requests' ); ?></button>
							<button type="submit" name="action" value="rtr_dupe_apart" class="button rtra-btn--secondary" formnovalidate data-rtr-apart><?php esc_html_e( 'Keep apart', 'riviantrackr-requests' ); ?></button>
						</div>
					</div>
				</form>
			<?php endforeach; ?>
		</div>
		<?php
	}
}
