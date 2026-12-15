<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Owner requests → Insights: how the board is used. Totals, who votes and
 * how much, what's growing, the top and bottom of the list, and the split by
 * status, type and model. Read-only, admins only, cached for ten minutes.
 */
final class Insights {

	public const CAP       = 'edit_others_posts';
	public const SLUG      = 'rtr-insights';
	private const CACHE    = 'rtr_insights';
	private const DAYS     = 30;
	/** Votes-per-voter buckets: label => [min, max]. */
	public const BUCKETS = [
		'1'      => [ 1, 1 ],
		'2–5'    => [ 2, 5 ],
		'6–10'   => [ 6, 10 ],
		'11–25'  => [ 11, 25 ],
		'26+'    => [ 26, PHP_INT_MAX ],
	];

	public function register_hooks(): void {
		add_action( 'admin_menu', [ $this, 'menu' ], 20 );
		foreach ( [ 'riviantrackr_requests_status_changed', 'save_post_' . PostType::TYPE ] as $hook ) {
			add_action( $hook, [ self::class, 'flush' ] );
		}
	}

	public static function flush(): void {
		delete_transient( self::CACHE );
	}

	public function menu(): void {
		// Right after All requests and the review queues.
		add_submenu_page( 'edit.php?post_type=' . PostType::TYPE, __( 'Insights', 'riviantrackr-requests' ), __( 'Insights', 'riviantrackr-requests' ), self::CAP, self::SLUG, [ $this, 'render' ], 3 );
	}

	/* ───────────────────────── Pure helpers ───────────────────────── */

	/**
	 * Median of a list of counts. Pure.
	 *
	 * @param int[] $counts
	 */
	public static function median( array $counts ): float {
		if ( [] === $counts ) {
			return 0.0;
		}
		sort( $counts );
		$n   = count( $counts );
		$mid = intdiv( $n, 2 );
		return 0 === $n % 2 ? ( $counts[ $mid - 1 ] + $counts[ $mid ] ) / 2 : (float) $counts[ $mid ];
	}

	/**
	 * How many voters fall in each BUCKETS range. Pure.
	 *
	 * @param int[] $counts Votes per voter.
	 * @return array<string,int>
	 */
	public static function buckets( array $counts ): array {
		$out = array_fill_keys( array_keys( self::BUCKETS ), 0 );
		foreach ( $counts as $n ) {
			foreach ( self::BUCKETS as $label => [ $min, $max ] ) {
				if ( $n >= $min && $n <= $max ) {
					++$out[ $label ];
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Change between two periods as a whole percent, or null when there was
	 * nothing before. Pure.
	 */
	public static function change( int $now, int $before ): ?int {
		return $before > 0 ? (int) round( ( $now - $before ) / $before * 100 ) : null;
	}

	/**
	 * Every day in the window, oldest first, with zero where nothing happened. Pure.
	 *
	 * @param array<string,int> $by_day Y-m-d => votes.
	 * @return array<string,int>
	 */
	public static function fill_days( array $by_day, string $today, int $days ): array {
		$out = [];
		$end = new \DateTimeImmutable( $today );
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$day         = $end->modify( '-' . $i . ' days' )->format( 'Y-m-d' );
			$out[ $day ] = (int) ( $by_day[ $day ] ?? 0 );
		}
		return $out;
	}

	/* ───────────────────────── Data ───────────────────────── */

	/** @return array<string,mixed> */
	public static function data(): array {
		$cached = get_transient( self::CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		$votes  = Votes::table();
		$posts  = $wpdb->posts;
		$type   = PostType::TYPE;
		$now    = time();
		$week   = gmdate( 'Y-m-d H:i:s', $now - WEEK_IN_SECONDS );
		$week2  = gmdate( 'Y-m-d H:i:s', $now - 2 * WEEK_IN_SECONDS );
		$live   = "JOIN {$posts} p ON p.ID = v.request_id AND p.post_type = '{$type}' AND p.post_status = 'publish'";
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table names and a constant post type; values go through prepare.

		$per_voter = array_map( 'intval', (array) $wpdb->get_col( "SELECT COUNT(*) FROM {$votes} v {$live} GROUP BY v.user_id" ) );
		$member    = array_sum( $per_voter );
		$this_week = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$votes} v {$live} WHERE v.created >= %s", $week ) );
		$last_week = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$votes} v {$live} WHERE v.created >= %s AND v.created < %s", $week2, $week ) );
		$new_voters = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM (SELECT v.user_id FROM {$votes} v {$live} GROUP BY v.user_id HAVING MIN(v.created) >= %s) t", $week ) );

		// Votes per day in the site's time zone.
		$offset = (int) ( wp_timezone()->getOffset( new \DateTimeImmutable( 'now', wp_timezone() ) ) );
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT DATE(DATE_ADD(v.created, INTERVAL %d SECOND)) AS d, COUNT(*) AS n FROM {$votes} v {$live} WHERE v.created >= %s GROUP BY d", $offset, gmdate( 'Y-m-d H:i:s', $now - ( self::DAYS + 1 ) * DAY_IN_SECONDS ) ) );
		$by_day = [];
		foreach ( $rows as $r ) {
			$by_day[ (string) $r->d ] = (int) $r->n;
		}
		// The chart starts at the first vote: at least a week, at most DAYS.
		$first = (string) $wpdb->get_var( $wpdb->prepare( "SELECT DATE(DATE_ADD(MIN(v.created), INTERVAL %d SECOND)) FROM {$votes} v {$live}", $offset ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$span  = '' !== $first ? (int) ( new \DateTimeImmutable( $first ) )->diff( new \DateTimeImmutable( wp_date( 'Y-m-d' ) ) )->days + 1 : self::DAYS;
		$span  = max( 7, min( self::DAYS, $span ) );

		// Growth: member votes per request this week and last.
		$grow_now  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT v.request_id AS id, COUNT(*) AS n FROM {$votes} v {$live} WHERE v.created >= %s GROUP BY v.request_id ORDER BY n DESC LIMIT 5", $week ) );
		$growth    = [];
		foreach ( $grow_now as $r ) {
			$before   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$votes} WHERE request_id = %d AND created >= %s AND created < %s", (int) $r->id, $week2, $week ) );
			$growth[] = [ 'id' => (int) $r->id, 'now' => (int) $r->n, 'before' => $before ];
		}

		// Most active voters.
		$active = [];
		foreach ( (array) $wpdb->get_results( "SELECT v.user_id AS u, COUNT(*) AS n FROM {$votes} v {$live} GROUP BY v.user_id ORDER BY n DESC LIMIT 5" ) as $r ) {
			$user     = get_userdata( (int) $r->u );
			$active[] = [ 'id' => (int) $r->u, 'name' => $user ? $user->display_name : '#' . (int) $r->u, 'votes' => (int) $r->n ];
		}
		// phpcs:enable

		// Every published request with what the lists need.
		$ids  = get_posts( [ 'post_type' => $type, 'post_status' => 'publish', 'posts_per_page' => -1, 'fields' => 'ids', 'no_found_rows' => true ] );
		$reqs = [];
		$outside = 0;
		$follows = 0;
		$posters = [];
		$status  = array_fill_keys( array_keys( Requests::STATUSES ), [ 'count' => 0, 'votes' => 0 ] );
		$types   = array_fill_keys( array_keys( Requests::TYPES ), [ 'count' => 0, 'votes' => 0 ] );
		$models  = array_fill_keys( array_merge( Requests::VEHICLES, [ 'all' ] ), [ 'count' => 0, 'votes' => 0 ] );
		foreach ( array_map( 'intval', $ids ) as $id ) {
			$v  = Requests::votes( $id );
			$st = Requests::status( $id );
			$tp = Requests::type( $id );
			$outside += Votes::outside( $id );
			$follows += count( Requests::followers( $id ) );
			$posters[ (int) get_post_field( 'post_author', $id ) ] = true;
			if ( isset( $status[ $st ] ) ) {
				++$status[ $st ]['count'];
				$status[ $st ]['votes'] += $v;
			}
			if ( isset( $types[ $tp ] ) ) {
				++$types[ $tp ]['count'];
				$types[ $tp ]['votes'] += $v;
			}
			$picked = array_filter( explode( ', ', Requests::vehicles( (string) get_post_meta( $id, Requests::META_VEHICLE, true ) ) ) );
			foreach ( [] === $picked ? [ 'all' ] : $picked as $m ) {
				++$models[ $m ]['count'];
				$models[ $m ]['votes'] += $v;
			}
			$reqs[] = [ 'id' => $id, 'votes' => $v, 'status' => $st, 'age' => $now - (int) get_post_time( 'U', true, $id ) ];
		}

		$open = array_values( array_filter( $reqs, static fn( array $r ): bool => 'closed' !== $r['status'] ) );
		usort( $open, static fn( array $a, array $b ): int => $b['votes'] <=> $a['votes'] ?: $a['age'] <=> $b['age'] );
		$top = array_slice( $open, 0, 5 );
		// Bottom: open ones with the fewest votes, the longest on the board first.
		$waiting = array_values( array_filter( $open, static fn( array $r ): bool => 'open' === $r['status'] ) );
		usort( $waiting, static fn( array $a, array $b ): int => $a['votes'] <=> $b['votes'] ?: $b['age'] <=> $a['age'] );
		$bottom = array_slice( $waiting, 0, 5 );

		$voters = count( $per_voter );
		$data   = [
			'time'        => $now,
			'member'      => $member,
			'outside'     => $outside,
			'voters'      => $voters,
			'new_voters'  => $new_voters,
			'this_week'   => $this_week,
			'last_week'   => $last_week,
			'average'     => $voters > 0 ? round( $member / $voters, 1 ) : 0,
			'median'      => self::median( $per_voter ),
			'buckets'     => self::buckets( $per_voter ),
			'requests'    => count( $reqs ),
			'per_request' => count( $reqs ) > 0 ? round( ( $member + $outside ) / count( $reqs ), 1 ) : 0,
			'posters'     => count( $posters ),
			'follows'     => $follows,
			'days'        => self::fill_days( $by_day, wp_date( 'Y-m-d' ), $span ),
			'growth'      => $growth,
			'active'      => $active,
			'top'         => $top,
			'bottom'      => $bottom,
			'status'      => $status,
			'types'       => $types,
			'models'      => $models,
			'held'        => (int) ( wp_count_posts( $type )->pending ?? 0 ),
		];
		set_transient( self::CACHE, $data, 10 * MINUTE_IN_SECONDS );
		return $data;
	}

	/* ───────────────────────── Page ───────────────────────── */

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'riviantrackr-requests' ), 403 );
		}
		$d      = self::data();
		$n      = static fn( $v ): string => number_format_i18n( (float) $v, is_float( $v ) && floor( $v ) !== $v ? 1 : 0 );
		$change = self::change( (int) $d['this_week'], (int) $d['last_week'] );
		?>
		<div class="wrap rtra-settings-wrap rtra-insights">
			<div class="rtra-header">
				<h1><?php esc_html_e( 'Insights', 'riviantrackr-requests' ); ?></h1>
				<p>
					<?php
					/* translators: %s: time, like "4:05 pm" */
					echo esc_html( sprintf( __( 'How owners use the board. Published requests only. Updated %s, refreshes every 10 minutes.', 'riviantrackr-requests' ), wp_date( (string) get_option( 'time_format' ), (int) $d['time'] ) ) );
					?>
				</p>
			</div>

			<div class="rtra-stats">
				<?php
				self::stat( $n( $d['member'] + $d['outside'] ), __( 'Total votes', 'riviantrackr-requests' ), $d['outside'] > 0 ? sprintf( /* translators: %s: number */ __( '%s from X and Threads', 'riviantrackr-requests' ), $n( $d['outside'] ) ) : '' );
				self::stat( $n( $d['voters'] ), __( 'Members who voted', 'riviantrackr-requests' ), sprintf( /* translators: %s: number */ __( '%s new this week', 'riviantrackr-requests' ), $n( $d['new_voters'] ) ) );
				self::stat( $n( $d['average'] ), __( 'Votes per voter', 'riviantrackr-requests' ), sprintf( /* translators: %s: number */ __( 'Median %s', 'riviantrackr-requests' ), $n( $d['median'] ) ) );
				self::stat( $n( $d['this_week'] ), __( 'Votes this week', 'riviantrackr-requests' ), null === $change ? __( 'Nothing the week before', 'riviantrackr-requests' ) : sprintf( /* translators: 1: percent change, 2: votes the week before */ __( '%1$s%% vs %2$s the week before', 'riviantrackr-requests' ), ( $change > 0 ? '+' : '' ) . $change, $n( $d['last_week'] ) ) );
				self::stat( $n( $d['requests'] ), __( 'Requests', 'riviantrackr-requests' ), sprintf( /* translators: %s: number */ __( '%s votes each on average', 'riviantrackr-requests' ), $n( $d['per_request'] ) ) );
				self::stat( $n( $d['posters'] ), __( 'Members who posted', 'riviantrackr-requests' ), sprintf( /* translators: %s: number */ __( '%s held for a look', 'riviantrackr-requests' ), $n( $d['held'] ) ) );
				self::stat( $n( $d['follows'] ), __( 'Follows', 'riviantrackr-requests' ), __( 'Without voting', 'riviantrackr-requests' ) );
				?>
			</div>

			<div class="rtra-section">
				<div class="rtra-section-header">
					<h2><?php esc_html_e( 'Votes per day', 'riviantrackr-requests' ); ?></h2>
					<p><?php esc_html_e( 'Member votes per day, up to the last 30 days. Hover a bar for the day.', 'riviantrackr-requests' ); ?></p>
				</div>
				<?php echo self::day_chart( (array) $d['days'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>
			</div>

			<div class="rtra-grid-3">
				<?php
				self::list_section( __( 'Top 5', 'riviantrackr-requests' ), __( 'Most votes, not counting closed ones.', 'riviantrackr-requests' ), (array) $d['top'], static fn( array $r ): string => $n( $r['votes'] ) );
				self::list_section( __( 'Bottom 5', 'riviantrackr-requests' ), __( 'Open requests with the fewest votes, longest on the board first.', 'riviantrackr-requests' ), (array) $d['bottom'], static fn( array $r ): string => $n( $r['votes'] ) );
				self::list_section(
					__( 'Biggest growth', 'riviantrackr-requests' ),
					__( 'Most member votes in the last 7 days, and the 7 days before.', 'riviantrackr-requests' ),
					(array) $d['growth'],
					static fn( array $r ): string => '+' . $n( $r['now'] ) . ' <span class="rtra-muted">' . esc_html( sprintf( /* translators: %s: votes the week before */ __( 'was +%s', 'riviantrackr-requests' ), $n( $r['before'] ) ) ) . '</span>'
				);
				?>
			</div>

			<div class="rtra-grid-2">
				<div class="rtra-section">
					<div class="rtra-section-header">
						<h2><?php esc_html_e( 'Most active voters', 'riviantrackr-requests' ); ?></h2>
						<p><?php esc_html_e( 'Members with the most votes.', 'riviantrackr-requests' ); ?></p>
					</div>
					<?php if ( [] === $d['active'] ) : ?>
						<p class="rtra-empty"><?php esc_html_e( 'No votes yet.', 'riviantrackr-requests' ); ?></p>
					<?php else : ?>
						<table class="rtra-table rtra-table--compact"><tbody>
						<?php foreach ( (array) $d['active'] as $a ) : ?>
							<tr><td><a href="<?php echo esc_url( get_edit_user_link( (int) $a['id'] ) ); ?>"><?php echo esc_html( (string) $a['name'] ); ?></a></td><td class="rtra-num"><?php echo esc_html( $n( $a['votes'] ) ); ?></td></tr>
						<?php endforeach; ?>
						</tbody></table>
					<?php endif; ?>
				</div>
				<div class="rtra-section">
					<div class="rtra-section-header">
						<h2><?php esc_html_e( 'Votes per voter', 'riviantrackr-requests' ); ?></h2>
						<p><?php esc_html_e( 'How many members cast each number of votes.', 'riviantrackr-requests' ); ?></p>
					</div>
					<?php echo self::bars( (array) $d['buckets'], static fn( string $k ): string => sprintf( /* translators: %s: range like 2–5 */ _n( '%s vote', '%s votes', '1' === $k ? 1 : 2, 'riviantrackr-requests' ), $k ), __( 'members', 'riviantrackr-requests' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>
				</div>
			</div>

			<div class="rtra-grid-3">
				<?php
				self::split_section( __( 'By status', 'riviantrackr-requests' ), (array) $d['status'], static fn( string $k ): string => Requests::status_label( $k ) );
				self::split_section( __( 'By type', 'riviantrackr-requests' ), (array) $d['types'], static fn( string $k ): string => Requests::TYPES[ $k ] ?? $k );
				self::split_section( __( 'By model', 'riviantrackr-requests' ), (array) $d['models'], static fn( string $k ): string => 'all' === $k ? __( 'All models', 'riviantrackr-requests' ) : $k );
				?>
			</div>
		</div>
		<?php
	}

	private static function stat( string $value, string $label, string $note = '' ): void {
		echo '<div class="rtra-stat"><span class="rtra-stat__value">' . esc_html( $value ) . '</span><span class="rtra-stat__label">' . esc_html( $label ) . '</span>'
			. ( '' !== $note ? '<span class="rtra-stat__note">' . esc_html( $note ) . '</span>' : '' ) . '</div>';
	}

	/**
	 * @param array<int,array<string,mixed>> $rows Each with 'id'.
	 * @param callable                      $value Row => HTML (escaped).
	 */
	private static function list_section( string $title, string $desc, array $rows, callable $value ): void {
		echo '<div class="rtra-section"><div class="rtra-section-header"><h2>' . esc_html( $title ) . '</h2><p>' . esc_html( $desc ) . '</p></div>';
		if ( [] === $rows ) {
			echo '<p class="rtra-empty">' . esc_html__( 'Nothing yet.', 'riviantrackr-requests' ) . '</p></div>';
			return;
		}
		echo '<table class="rtra-table rtra-table--compact"><tbody>';
		foreach ( $rows as $r ) {
			$id = (int) $r['id'];
			echo '<tr><td><a href="' . esc_url( (string) get_edit_post_link( $id ) ) . '">' . esc_html( get_the_title( $id ) ) . '</a>'
				. '<p class="rtra-field-description">' . esc_html( Requests::status_label( Requests::status( $id ) ) ) . '</p></td>'
				. '<td class="rtra-num">' . $value( $r ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Callers escape.
		}
		echo '</tbody></table></div>';
	}

	/**
	 * @param array<string,array{count:int,votes:int}> $rows
	 */
	private static function split_section( string $title, array $rows, callable $label ): void {
		echo '<div class="rtra-section"><div class="rtra-section-header"><h2>' . esc_html( $title ) . '</h2></div>';
		echo '<table class="rtra-table rtra-table--compact"><thead><tr><th></th><th class="rtra-num">' . esc_html__( 'Requests', 'riviantrackr-requests' ) . '</th><th class="rtra-num">' . esc_html__( 'Votes', 'riviantrackr-requests' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $key => $r ) {
			echo '<tr><td>' . esc_html( $label( (string) $key ) ) . '</td><td class="rtra-num">' . esc_html( number_format_i18n( $r['count'] ) ) . '</td><td class="rtra-num">' . esc_html( number_format_i18n( $r['votes'] ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Votes per day as an SVG bar chart: one series, gold bars from a hairline
	 * baseline, the peak and the latest day labelled, each bar titled for hover.
	 *
	 * @param array<string,int> $days Y-m-d => votes, oldest first.
	 */
	private static function day_chart( array $days ): string {
		$w     = 840;
		$h     = 180;
		$top   = 20;
		$base  = 150;
		$max   = max( 1, ...array_values( $days ) );
		$count = count( $days );
		$slot  = $w / max( 1, $count );
		$bar   = min( 40, max( 4, $slot - 6 ) );
		$peak  = (string) array_search( max( $days ), $days, true );
		$svg   = '<svg class="rtra-chart" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . esc_attr__( 'Member votes per day', 'riviantrackr-requests' ) . '">';
		$svg  .= '<line x1="0" x2="' . $w . '" y1="' . $base . '" y2="' . $base . '" class="rtra-chart__base"/>';
		$i     = 0;
		foreach ( $days as $day => $votes ) {
			$x    = $i * $slot + ( $slot - $bar ) / 2;
			$bh   = $votes > 0 ? max( 2, ( $base - $top ) * $votes / $max ) : 0;
			$date = wp_date( 'M j', (int) strtotime( $day . ' 12:00' ) );
			/* translators: 1: date, 2: votes */
			$tip  = sprintf( _n( '%1$s: %2$s vote', '%1$s: %2$s votes', $votes, 'riviantrackr-requests' ), $date, number_format_i18n( $votes ) );
			$svg .= '<g class="rtra-chart__day"><title>' . esc_html( $tip ) . '</title>'
				. '<rect class="rtra-chart__hit" x="' . round( $i * $slot, 1 ) . '" y="0" width="' . round( $slot, 1 ) . '" height="' . $base . '"/>';
			if ( $bh > 0 ) {
				$y    = $base - $bh;
				$r    = min( 4, $bar / 2, $bh );
				// Rounded top, square foot on the baseline.
				$svg .= '<path class="rtra-chart__bar" d="M' . round( $x, 1 ) . ' ' . $base . 'V' . round( $y + $r, 1 ) . 'Q' . round( $x, 1 ) . ' ' . round( $y, 1 ) . ' ' . round( $x + $r, 1 ) . ' ' . round( $y, 1 ) . 'H' . round( $x + $bar - $r, 1 ) . 'Q' . round( $x + $bar, 1 ) . ' ' . round( $y, 1 ) . ' ' . round( $x + $bar, 1 ) . ' ' . round( $y + $r, 1 ) . 'V' . $base . 'Z"/>';
				if ( $day === $peak || $i === $count - 1 ) {
					$svg .= '<text class="rtra-chart__value" x="' . round( $x + $bar / 2, 1 ) . '" y="' . round( $y - 6, 1 ) . '" text-anchor="middle">' . esc_html( number_format_i18n( $votes ) ) . '</text>';
				}
			}
			// Every 7th day back from today, plus the first day when it isn't crowded.
			$step = $count <= 10 ? 1 : 7;
			if ( 0 === ( $count - 1 - $i ) % $step || ( 0 === $i && ( $count - 1 ) % $step >= 3 ) ) {
				$svg .= '<text class="rtra-chart__axis" x="' . round( $x + $bar / 2, 1 ) . '" y="' . ( $base + 20 ) . '" text-anchor="middle">' . esc_html( $date ) . '</text>';
			}
			$svg .= '</g>';
			++$i;
		}
		return '<div class="rtra-chart-wrap">' . $svg . '</svg></div>';
	}

	/**
	 * Horizontal bars for a few labelled counts.
	 *
	 * @param array<string,int> $rows Label key => count.
	 */
	private static function bars( array $rows, callable $label, string $unit ): string {
		$max  = max( 1, ...array_values( $rows ) );
		$html = '<div class="rtra-hbars">';
		foreach ( $rows as $key => $count ) {
			$html .= '<div class="rtra-hbar"><span class="rtra-hbar__label">' . esc_html( $label( (string) $key ) ) . '</span>'
				. '<span class="rtra-hbar__track"><span class="rtra-hbar__fill" style="width:' . round( 100 * $count / $max, 1 ) . '%"></span></span>'
				. '<span class="rtra-hbar__value">' . esc_html( number_format_i18n( $count ) . ' ' . $unit ) . '</span></div>';
		}
		return $html . '</div>';
	}
}
