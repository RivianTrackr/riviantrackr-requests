<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use RivianTrackr\Requests\Summary;

final class SummaryTest extends TestCase {

	private static function at( string $time ): DateTimeImmutable {
		return new DateTimeImmutable( $time, new DateTimeZone( 'America/New_York' ) );
	}

	/** @return array<string,mixed> */
	private static function view( string $title, int $votes, array $more = [] ): array {
		return $more + [
			'title'        => $title,
			'url'          => 'https://riviantrackr.test/requests/' . md5( $title ) . '/',
			'votes'        => $votes,
			'type_label'   => 'Wish',
			'vehicle'      => 'All models',
			'version'      => '',
			'source_label' => '',
		];
	}

	public function test_runs_at_8_am_across_clock_changes(): void {
		$this->assertSame( '2026-12-21 08:00', Summary::next_run( self::at( '2026-12-21 07:59' ) )->format( 'Y-m-d H:i' ) );
		$this->assertSame( '2026-12-22 08:00', Summary::next_run( self::at( '2026-12-21 08:00' ) )->format( 'Y-m-d H:i' ) );
		$spring = Summary::next_run( self::at( '2027-03-13 08:00' ) );
		$this->assertSame( '2027-03-14 08:00 -04:00', $spring->format( 'Y-m-d H:i P' ) );
	}

	public function test_window_covers_yesterday_or_last_monday_to_sunday(): void {
		$range = static fn( array $w ): string => $w[0]->format( 'Y-m-d H:i' ) . ' > ' . $w[1]->format( 'Y-m-d H:i' );
		$this->assertSame( '2026-12-20 00:00 > 2026-12-21 00:00', $range( Summary::window( 'daily', self::at( '2026-12-21 08:00' ) ) ) );
		$this->assertSame( '2026-12-14 00:00 > 2026-12-21 00:00', $range( Summary::window( 'weekly', self::at( '2026-12-21 08:00' ) ) ) );
		$this->assertSame( '2026-12-14 00:00 > 2026-12-21 00:00', $range( Summary::window( 'weekly', self::at( '2026-12-23 10:00' ) ) ), 'a late run still covers the same week' );
	}

	public function test_dates(): void {
		$dates = static function ( string $period, string $now ): string {
			[ $start, $end ] = Summary::window( $period, self::at( $now ) );
			return Summary::dates( $period, $start->getTimestamp(), $end->getTimestamp() );
		};
		$this->assertSame( 'Monday, Dec 21, 2026', $dates( 'daily', '2026-12-22 08:00' ) );
		$this->assertSame( 'Dec 14 to 20, 2026', $dates( 'weekly', '2026-12-21 08:00' ) );
		$this->assertSame( 'Nov 30 to Dec 6, 2026', $dates( 'weekly', '2026-12-07 08:00' ) );
		$this->assertSame( 'Dec 28, 2026 to Jan 3, 2027', $dates( 'weekly', '2027-01-04 08:00' ) );
	}

	public function test_a_quiet_day_has_no_sections(): void {
		$this->assertSame( [], Summary::sections( [ 'shipped' => [], 'early' => [], 'planned' => [], 'new' => [] ], 'daily', 'https://riviantrackr.test/requests/' ) );
	}

	public function test_sections_order_limit_and_labels(): void {
		$found = [
			'new'     => [ self::view( 'A', 9 ), self::view( 'B', 5, [ 'vehicle' => 'R2' ] ), self::view( 'C', 2 ), self::view( 'D', 1 ) ],
			'planned' => [ self::view( 'Climate Hold', 87, [ 'source_label' => 'Coming in Q1, per Wassym Bensaid.' ] ) ],
			'shipped' => [ self::view( 'Dog &amp; cat mode', 1, [ 'version' => '2026.46' ] ) ],
		];
		$weekly = Summary::sections( $found, 'weekly', 'https://riviantrackr.test/requests/' );
		$this->assertSame( [ 'shipped', 'planned', 'new' ], array_keys( $weekly ) );
		$this->assertSame( 'Shipped in 2026.46', $weekly['shipped']['title'] );
		$this->assertSame( [ 'Dog & cat mode', '1 vote' ], [ $weekly['shipped']['rows'][0]['title'], $weekly['shipped']['rows'][0]['meta'] ] );
		$this->assertSame( 'Coming in Q1, per Wassym Bensaid · 87 votes', $weekly['planned']['rows'][0]['meta'] );
		$this->assertCount( 3, $weekly['new']['rows'] );
		$this->assertSame( 'Top new requests', $weekly['new']['title'] );
		$this->assertSame( 'Wish · R2 · 5 votes', $weekly['new']['rows'][1]['meta'] );
		$this->assertSame( 'See all 4 new requests', $weekly['new']['more'] );
		$this->assertSame( 'https://riviantrackr.test/requests/?tab=new', $weekly['new']['more_url'] );

		$daily = Summary::sections( $found, 'daily', 'https://riviantrackr.test/requests/' );
		$this->assertCount( 4, $daily['new']['rows'] );
		$this->assertSame( '', $daily['new']['more'] );

		$two = Summary::sections( [ 'shipped' => [ self::view( 'A', 2, [ 'version' => '2026.46' ] ), self::view( 'B', 1, [ 'version' => '2026.42' ] ) ] ], 'weekly', 'x' );
		$this->assertSame( 'Shipped', $two['shipped']['title'], 'several releases go on the rows' );
		$this->assertSame( '2026.42 · 1 vote', $two['shipped']['rows'][1]['meta'] );
	}

	public function test_subject(): void {
		$this->assertSame( '1 new request on the board', Summary::subject( [ 'new' => [ 'count' => 1 ] ], 'daily' ) );
		$this->assertSame( '9 new requests on the board', Summary::subject( [ 'new' => [ 'count' => 9 ] ], 'daily' ) );
		$moved = [ 'shipped' => [ 'count' => 3 ], 'planned' => [ 'count' => 6 ], 'new' => [ 'count' => 111 ] ];
		$this->assertSame( 'Last week on the board: 3 shipped, 6 planned', Summary::subject( $moved, 'weekly' ) );
		$this->assertSame( 'Yesterday on the board: 3 shipped, 6 planned', Summary::subject( $moved, 'daily' ) );
	}

	public function test_mail_escapes_titles_and_carries_both_footer_links(): void {
		$sections = Summary::sections( [ 'new' => [ self::view( '<b>Bold</b> & "quoted"', 3 ) ] ], 'daily', 'https://riviantrackr.test/requests/' );
		$mail     = Summary::mail( $sections, 'daily', 'Monday, Dec 21, 2026', 'https://riviantrackr.test/switch', 'https://riviantrackr.test/stop' );
		$html     = ( $mail['body_html'] )( [ 'heading' => '#111', 'border' => '#222', 'secondary' => '#333', 'link' => '#444' ] );
		$this->assertStringContainsString( '&lt;b&gt;Bold&lt;/b&gt; &amp; &quot;quoted&quot;', $html );
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringContainsString( 'Wish · 3 votes', $mail['body'] );
		$this->assertSame( 'Switch to weekly', $mail['manage'] );
		$this->assertContains( 'List-Unsubscribe: <https://riviantrackr.test/stop>', $mail['headers'] );
	}

	public function test_off_until_chosen(): void {
		$GLOBALS['rtr_test_user_meta'] = [];
		$this->assertSame( 'off', Summary::choice( 7 ) );
		Summary::set_choice( 7, 'weekly' );
		$this->assertSame( 'weekly', Summary::choice( 7 ) );
		Summary::set_choice( 7, 'hourly' );
		$this->assertSame( 'off', Summary::choice( 7 ), 'anything unknown is off' );
	}
}
