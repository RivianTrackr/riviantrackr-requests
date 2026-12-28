<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use RivianTrackr\Requests\Notifier;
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
		$this->assertSame( [ 'Shipped', 'Out now in software 2026.46.' ], [ $weekly['shipped']['title'], $weekly['shipped']['note'] ] );
		$this->assertSame( 'Dog & cat mode', $weekly['shipped']['rows'][0]['title'] );
		$this->assertSame( [ '', '' ], [ $weekly['shipped']['rows'][0]['line'], $weekly['shipped']['rows'][0]['votes'] ] );
		$this->assertSame( 'Rivian says this is coming.', $weekly['planned']['note'] );
		$this->assertSame( 'Coming in Q1, per Wassym Bensaid.', $weekly['planned']['rows'][0]['line'] );
		$this->assertSame( '', $weekly['planned']['rows'][0]['votes'], 'votes only where they help people decide' );
		$this->assertCount( 3, $weekly['new']['rows'] );
		$this->assertSame( 'The 3 with the most votes.', $weekly['new']['note'] );
		$this->assertSame( '5 votes', $weekly['new']['rows'][1]['votes'] );
		$this->assertSame( '', $weekly['new']['more'], 'the button covers new requests' );

		$daily = Summary::sections( $found, 'daily', 'https://riviantrackr.test/requests/' );
		$this->assertCount( 4, $daily['new']['rows'] );
		$this->assertSame( 'Vote for what you want Rivian to build.', $daily['new']['note'] );

		$two = Summary::sections( [ 'shipped' => [ self::view( 'A', 2, [ 'version' => '2026.46' ] ), self::view( 'B', 1, [ 'version' => '2026.42' ] ) ] ], 'weekly', 'x' );
		$this->assertSame( 'Out now.', $two['shipped']['note'], 'several releases go on the rows' );
		$this->assertSame( 'In software 2026.42', $two['shipped']['rows'][1]['line'] );

		$many = Summary::sections( [ 'planned' => array_fill( 0, 6, self::view( 'A', 2 ) ) ], 'weekly', 'x' );
		$this->assertSame( [ 'See 3 more planned requests', 'x?tab=planned' ], [ $many['planned']['more'], $many['planned']['more_url'] ] );
	}

	public function test_headline_and_intro(): void {
		$say = static function ( array $counts, string $period ): array {
			$s = array_map( static fn( int $n ): array => [ 'count' => $n ], $counts );
			return [ Summary::subject( $s, $period ), Summary::intro( $s ) ];
		};
		$this->assertSame( [ '3 owner requests shipped last week', '6 more are now planned, and owners posted 111 new ones.' ], $say( [ 'shipped' => 3, 'planned' => 6, 'new' => 111 ], 'weekly' ) );
		$this->assertSame( [ '1 owner request shipped yesterday', '2 more reached early access, 1 more is now planned, and owners posted 1 new one.' ], $say( [ 'shipped' => 1, 'early' => 2, 'planned' => 1, 'new' => 1 ], 'daily' ) );
		$this->assertSame( [ '1 owner request is now planned', 'Owners posted 4 new ones.' ], $say( [ 'planned' => 1, 'new' => 4 ], 'daily' ) );
		$this->assertSame( [ '2 owner requests reached early access yesterday', '' ], $say( [ 'early' => 2 ], 'daily' ) );
		$this->assertSame( [ '9 new owner requests yesterday', 'Vote for what you want Rivian to build.' ], $say( [ 'new' => 9 ], 'daily' ) );
		$this->assertSame( '1 new owner request yesterday', $say( [ 'new' => 1 ], 'daily' )[0] );
	}

	public function test_mail_escapes_titles_and_carries_both_footer_links(): void {
		$sections = Summary::sections( [ 'new' => [ self::view( '<b>Bold</b> & "quoted"', 3 ) ] ], 'daily', 'https://riviantrackr.test/requests/' );
		$mail     = Summary::mail( $sections, 'daily', 'Monday, Dec 21, 2026', 'https://riviantrackr.test/switch', 'https://riviantrackr.test/stop' );
		$html     = ( $mail['body_html'] )( [ 'heading' => '#111', 'border' => '#222', 'secondary' => '#333', 'link' => '#444', 'text' => '#555' ] );
		$this->assertStringContainsString( '&lt;b&gt;Bold&lt;/b&gt; &amp; &quot;quoted&quot;', $html );
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringNotContainsString( '<h2', $html, 'new requests alone need no section heading' );
		$this->assertStringContainsString( '(3 votes)', $mail['body'] );
		$this->assertStringStartsWith( 'RivianTrackr Owner requests board', $mail['body'] );
		$this->assertSame( 'RivianTrackr Owner requests board', $mail['kicker'] );
		$this->assertStringContainsString( 'RivianTrackr Owner requests board', $mail['footer'] );
		$this->assertSame( 'See all requests', $mail['button'] );
		$this->assertSame( 'Switch to weekly', $mail['manage'] );
		$this->assertContains( 'List-Unsubscribe: <https://riviantrackr.test/stop>', $mail['headers'] );
	}

	public function test_weekly_until_chosen_and_off_sticks(): void {
		$GLOBALS['rtr_test_user_meta'] = [];
		$this->assertSame( 'weekly', Summary::choice( 7 ) );
		Summary::set_choice( 7, 'daily' );
		$this->assertSame( 'daily', Summary::choice( 7 ) );
		Summary::set_choice( 7, 'off' );
		$this->assertSame( 'off', Summary::choice( 7 ), 'off is saved, not the same as never choosing' );
		Summary::set_choice( 7, 'hourly' );
		$this->assertSame( 'off', Summary::choice( 7 ), 'anything unknown is off' );
	}

	public function test_request_emails_off_means_no_summary_by_default(): void {
		$GLOBALS['rtr_test_user_meta'] = [ 7 => [ Notifier::OPT_OUT_META => '1' ] ];
		$this->assertSame( 'off', Summary::choice( 7 ) );
		Summary::set_choice( 7, 'weekly' );
		$this->assertSame( 'weekly', Summary::choice( 7 ), 'their own choice wins' );
	}

	public function test_weekly_footer_says_why(): void {
		$sections = Summary::sections( [ 'new' => [ self::view( 'A', 3 ) ] ], 'weekly', 'x' );
		$mail     = Summary::mail( $sections, 'weekly', 'Dec 28, 2026 to Jan 3, 2027', 'switch', 'stop' );
		$this->assertStringContainsString( 'because you have a RivianTrackr account', $mail['footer'] );
		$this->assertSame( 'Switch to daily', $mail['manage'] );
	}
}
