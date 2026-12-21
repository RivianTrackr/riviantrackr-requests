<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use RivianTrackr\Requests\Admin;
use RivianTrackr\Requests\NewsCheck;
use RivianTrackr\Requests\Notifier;
use RivianTrackr\Requests\RateLimit;
use RivianTrackr\Requests\ReleaseCheck;
use RivianTrackr\Requests\Votes;
use RivianTrackr\Requests\Requests;
use RivianTrackr\Requests\Rest;
use RivianTrackr\Requests\WhatsNew;

final class RequestsTest extends TestCase {

	public function test_version_and_status_labels(): void {
		$this->assertSame( '2026.42', Requests::version_label( 'Rivian Software Update 2026.42' ) );
		$this->assertSame( '2026.42.1', Requests::version_label( '2026.42.1' ) );
		$this->assertSame( 'Shipped in 2026.42', Requests::status_label( 'shipped', '2026.42' ) );
		$this->assertSame( 'In early access in 2026.42', Requests::status_label( 'early', '2026.42' ) );
		$this->assertSame( 'Shipped', Requests::status_label( 'shipped' ) );
		$this->assertSame( 'Open', Requests::status_label( 'nonsense' ) );
	}

	public function test_done_and_indexable(): void {
		$this->assertTrue( Requests::is_done( 'shipped' ) );
		$this->assertTrue( Requests::is_done( 'closed' ) );
		$this->assertFalse( Requests::is_done( 'early' ) );
		$this->assertTrue( Requests::indexable( 'publish', 'open', 10, 10 ) );
		$this->assertFalse( Requests::indexable( 'publish', 'open', 9, 10 ) );
		$this->assertFalse( Requests::indexable( 'publish', 'closed', 500, 10 ) );
		$this->assertFalse( Requests::indexable( 'pending', 'open', 500, 10 ) );
	}

	public function test_excerpt_cuts_at_a_word(): void {
		$this->assertSame( 'Short.', Requests::excerpt( "Short.\n", 20 ) );
		$this->assertSame( 'Home at 70 and…', Requests::excerpt( 'Home at 70 and work at 90 please', 16 ) );
	}

	public function test_validate_cleans_and_checks_lengths(): void {
		$ok = Rest::validate( 'bug', "  Phone   key <b>fails</b> often ", 'It takes three tries every morning.' );
		$this->assertSame( [ 'type' => 'bug', 'title' => 'Phone key fails often', 'details' => 'It takes three tries every morning.' ], $ok );
		$this->assertSame( 'wish', Rest::validate( 'hack', 'Long enough title', 'And long enough details here.' )['type'] );
		$this->assertSame( 'wish', Rest::validate( 'hardware', 'Long enough title', 'And long enough details here.' )['type'] );
		$this->assertInstanceOf( WP_Error::class, Rest::validate( 'wish', 'Short', 'And long enough details here.' ) );
		$this->assertInstanceOf( WP_Error::class, Rest::validate( 'wish', 'Long enough title', 'Too short' ) );
	}

	public function test_rate_limit_window(): void {
		$now = 10_000;
		$this->assertSame( [ 9_500, 9_999 ], RateLimit::prune( [ 1_000, 9_500, 9_999, 20_000 ], $now, 3_600 ) );
		$this->assertTrue( RateLimit::allowed( [ 9_500, 9_999 ], $now, 3_600, 3 ) );
		$this->assertFalse( RateLimit::allowed( [ 9_000, 9_500, 9_999 ], $now, 3_600, 3 ) );
	}

	public function test_release_phase(): void {
		$this->assertSame( 'shipped', ReleaseCheck::phase_for( '2026-11-01', '2026-11-20' ) );
		$this->assertSame( 'shipped', ReleaseCheck::phase_for( '', '2026-11-20' ) );
		$this->assertSame( 'early', ReleaseCheck::phase_for( '2026-11-01', '' ) );
		$this->assertSame( '', ReleaseCheck::phase_for( '', ' ' ) );
	}

	public function test_release_notes_become_unique_lines(): void {
		$html = '<h3>Charging</h3><ul><li>Per-location charge limits.</li><li>Faster &amp; quieter.</li></ul><p>Per-location charge limits.</p>';
		$this->assertSame( "Charging\nPer-location charge limits.\nFaster & quieter.", ReleaseCheck::html_to_lines( $html, 1000 ) );
	}

	public function test_planned_needs_a_source_and_shipped_a_release(): void {
		$this->assertSame( '', Admin::status_error( 'planned', '', 0 ) );
		$this->assertSame( '', Admin::status_error( 'planned', 'https://x.com/rj/status/1', 0 ) );
		$this->assertNotSame( '', Admin::status_error( 'shipped', '', 0 ) );
		$this->assertSame( '', Admin::status_error( 'early', '', 123 ) );
		$this->assertSame( '', Admin::status_error( 'open', '', 0 ) );
		$this->assertNotSame( '', Admin::status_error( 'shipped', 'https://rivian.com/news/1', 0 ) );
		$this->assertNotSame( '', Admin::status_error( 'early', 'https://rivian.com/news/1', 0 ) );
	}

	public function test_closed_note_is_trimmed(): void {
		$this->assertSame( 'Rivian said no.', Requests::clean_closed_note( '  Rivian said no.  ' ) );
		$this->assertSame( Requests::CLOSED_NOTE_MAX, mb_strlen( Requests::clean_closed_note( str_repeat( 'a', 400 ) ) ) );
	}

	public function test_vehicles(): void {
		$this->assertSame( 'R1T, R2', Requests::vehicles( [ 'r2', 'R1T', 'Model Y' ] ) );
		$this->assertSame( 'R1S', Requests::vehicles( ' r1s , ' ) );
		$this->assertSame( '', Requests::vehicles( [] ) );
	}

	public function test_board_counts(): void {
		$this->assertSame(
			[ 'requests' => 5, 'planned' => 2, 'shipped' => 1 ],
			\RivianTrackr\Requests\Board::counts( [ 'open', 'open', 'planned', 'early', 'shipped', 'closed' ] )
		);
	}


	public function test_status_link(): void {
		$v = [ 'status' => 'shipped', 'update_url' => '', 'source_url' => 'https://rivian.com/news/1' ];
		$this->assertSame( 'https://rivian.com/news/1', Requests::status_link( $v ) );
		$this->assertSame( 'https://riviantrackr.com/u/1', Requests::status_link( [ 'update_url' => 'https://riviantrackr.com/u/1' ] + $v ) );
		$this->assertSame( '', Requests::status_link( [ 'status' => 'planned' ] + $v ) );
		$this->assertSame( '', Requests::status_link( [ 'status' => 'early' ] + $v ) );
	}

	public function test_ship_email_goes_once_each_minus_opt_outs(): void {
		$GLOBALS['rtr_test_user_meta'][3][ Notifier::OPT_OUT_META ] = 1;
		$this->assertSame( [ 1, 2, 4 ], Notifier::recipients( 1, [ 2, 1, 3, 4, 2 ] ) );
		$body = Notifier::shipped_body(
			[ 'title' => 'Charge limit per location', 'status_label' => 'Shipped in 2026.42', 'update_url' => 'https://riviantrackr.com/x/', 'url' => 'https://riviantrackr.com/requests/charge/' ],
			true,
			'https://riviantrackr.com/account/#requests'
		);
		$this->assertStringContainsString( 'Your request "Charge limit per location" is now marked Shipped in 2026.42.', $body );
		$this->assertStringContainsString( 'https://riviantrackr.com/account/#requests', $body );
		$this->assertStringNotContainsString( '—', $body );

		$mail = Notifier::shipped_mail(
			[ 'title' => 'Bigger frunk', 'status_label' => 'Shipped', 'update_url' => '', 'source_url' => 'https://rivian.com/news/1', 'url' => 'https://riviantrackr.com/requests/frunk/' ],
			false,
			'https://riviantrackr.com/account/#requests'
		);
		$this->assertSame( 'https://riviantrackr.com/requests/frunk/', $mail['link'] );
		$this->assertSame( 'https://riviantrackr.com/account/#requests', $mail['unsubscribe'] );
		$this->assertStringContainsString( 'https://rivian.com/news/1', $mail['body'] );
		$this->assertStringContainsString( 'View request: https://riviantrackr.com/requests/frunk/', Notifier::plain( $mail ) );
	}

	public function test_planned_and_early_access_emails(): void {
		$view = [ 'title' => 'Climate Hold on the R2', 'status' => 'planned', 'status_label' => 'Planned', 'update_url' => '', 'source_url' => 'https://riviantrackr.com/news/wassym/', 'source_label' => 'According to Wassym Bensaid', 'url' => 'https://riviantrackr.com/requests/climate-hold/' ];
		$mail = Notifier::shipped_mail( $view, false, 'https://riviantrackr.com/account/#notifications' );
		$this->assertSame( 'Planned: Climate Hold on the R2', $mail['subject'] );
		$this->assertSame( "Good news. \"Climate Hold on the R2\", which you voted for, is now marked Planned.\n\nAccording to Wassym Bensaid: https://riviantrackr.com/news/wassym/", $mail['body'] );
		$this->assertStringContainsString( 'is planned or ships', $mail['footnote'] );

		$mail = Notifier::shipped_mail( [ 'source_url' => '', 'source_label' => 'Rivian said so on a call' ] + $view, true, '' );
		$this->assertStringEndsWith( "\n\nRivian said so on a call.", $mail['body'] );

		$mail = Notifier::shipped_mail( [ 'status' => 'early', 'status_label' => 'In early access in 2026.50', 'update_url' => 'https://riviantrackr.com/u/50/' ] + $view, false, '', true );
		$this->assertSame( 'In early access: Climate Hold on the R2', $mail['subject'] );
		$this->assertStringContainsString( 'which you follow, is now marked In early access in 2026.50.', $mail['body'] );
		$this->assertStringContainsString( 'Release notes: https://riviantrackr.com/u/50/', $mail['body'] );
	}

	public function test_history_timeline(): void {
		$this->assertSame( [], Requests::timeline( [ 'planned' => 10 ], 'open', 5 ) );
		$this->assertSame( [], Requests::timeline( [ 'planned' => 10 ], 'closed', 5 ) );
		$this->assertSame( [ [ 'status' => 'planned', 'time' => 7 ] ], Requests::timeline( '', 'planned', 7 ) );
		$this->assertSame(
			[ [ 'status' => 'planned', 'time' => 10 ], [ 'status' => 'early', 'time' => 20 ], [ 'status' => 'shipped', 'time' => 30 ] ],
			Requests::timeline( [ 'shipped' => 30, 'planned' => 10, 'early' => 20 ], 'shipped', 99 )
		);
		// Skipped steps stay out, a later step from an old round is ignored, and the current step falls back.
		$this->assertSame(
			[ [ 'status' => 'early', 'time' => 40 ] ],
			Requests::timeline( [ 'shipped' => 30 ], 'early', 40 )
		);
		$this->assertSame( [], Requests::timeline( [], 'shipped', 0 ) );
	}

	public function test_news_check_reads_new_articles_once(): void {
		$now = 1_800_000_000;
		$this->assertTrue( NewsCheck::due( $now - 60, $now, false, false ) );
		$this->assertFalse( NewsCheck::due( $now - 60, $now, true, false ) );
		$this->assertFalse( NewsCheck::due( $now - 60, $now, false, true ) );
		$this->assertFalse( NewsCheck::due( $now - 15 * DAY_IN_SECONDS, $now, false, false ) );
		$this->assertFalse( NewsCheck::due( 0, $now, false, false ) );
	}

	public function test_approved_and_closed_emails(): void {
		$view = [ 'title' => 'Bigger frunk', 'url' => 'https://riviantrackr.com/requests/frunk/' ];
		$mail = Notifier::approved_mail( $view, 'https://riviantrackr.com/account/#requests' );
		$this->assertSame( 'Your request is live: Bigger frunk', $mail['subject'] );
		$this->assertSame( 'https://riviantrackr.com/requests/frunk/', $mail['link'] );
		$mail = Notifier::closed_mail( $view, 'Merged into “Frunk space”.', 'https://riviantrackr.com/account/#requests' );
		$this->assertSame( "Your request \"Bigger frunk\" was closed.\n\nMerged into “Frunk space”.", $mail['body'] );
		$this->assertSame( 'https://riviantrackr.com/account/#requests', $mail['unsubscribe'] );
		$this->assertStringNotContainsString( '—', Notifier::plain( $mail ) );
	}

	public function test_whats_new_file_parses(): void {
		$releases = WhatsNew::parse( (string) file_get_contents( RTR_DIR . 'WHATS-NEW.md' ) );
		$this->assertNotEmpty( $releases );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+\.\d+$/', $releases[0]['version'] );
		$this->assertNotEmpty( $releases[0]['items'] );
		$parsed = WhatsNew::parse( "# Notes\n\n## 1.2.0 - 2027-01-02\n\n- **Lead.** Detail\n  continues.\n- Plain\n" );
		$this->assertSame( [ [ 'lead' => 'Lead.', 'detail' => 'Detail continues.' ], [ 'lead' => 'Plain', 'detail' => '' ] ], $parsed[0]['items'] );
	}

	public function test_voter_sentence(): void {
		$this->assertSame( '', Votes::sentence( [], 4, 2 ) );
		$this->assertSame( '<strong>Dana</strong> voted for this.', Votes::sentence( [ 'Dana' ], 0, 0 ) );
		$this->assertSame( '<strong>Dana and Marcus</strong> voted for this, with 1 other member.', Votes::sentence( [ 'Dana', 'Marcus' ], 1, 0 ) );
		$this->assertSame( '<strong>Carmine, Dana and Marcus</strong> voted for this, with 8 other members and 11 owners on X and Threads.', Votes::sentence( [ 'Carmine', 'Dana', 'Marcus' ], 8, 11 ) );
		$this->assertSame( '<strong>Dana</strong> voted for this, with 1 owner on X and Threads.', Votes::sentence( [ 'Dana' ], 0, 1 ) );
		$this->assertSame( '<strong>&lt;b&gt;</strong> voted for this.', Votes::sentence( [ '<b>' ], 0, 0 ) );
	}

	public function test_follow_list_and_official_reply(): void {
		$this->assertSame( [ 3, 5 ], Requests::toggle_id( [ 3, '5', 0, -2, 3 ], 0, false ) );
		$this->assertSame( [ 3, 5, 9 ], Requests::toggle_id( [ 3, 5 ], 9, true ) );
		$this->assertSame( [ 5, 3 ], Requests::toggle_id( [ 3, 5 ], 3, true ) );
		$this->assertSame( [ 5 ], Requests::toggle_id( [ 3, 5 ], 3, false ) );
		$this->assertSame( [], Requests::toggle_id( 'junk', 0, false ) );
		$this->assertSame( "One\n\nTwo", Requests::clean_official( "  One\r\n\n\n\nTwo  " ) );
		$this->assertSame( Requests::OFFICIAL_MAX, mb_strlen( Requests::clean_official( str_repeat( 'a', 900 ) ) ) );
	}

	public function test_insights_helpers(): void {
		$this->assertSame( 0.0, \RivianTrackr\Requests\Insights::median( [] ) );
		$this->assertSame( 3.0, \RivianTrackr\Requests\Insights::median( [ 5, 1, 3 ] ) );
		$this->assertSame( 2.5, \RivianTrackr\Requests\Insights::median( [ 4, 1, 2, 3 ] ) );
		$this->assertSame( [ '1' => 2, '2–5' => 1, '6–10' => 0, '11–25' => 1, '26+' => 1 ], \RivianTrackr\Requests\Insights::buckets( [ 1, 1, 4, 12, 40 ] ) );
		$this->assertNull( \RivianTrackr\Requests\Insights::change( 5, 0 ) );
		$this->assertSame( 50, \RivianTrackr\Requests\Insights::change( 15, 10 ) );
		$this->assertSame( -40, \RivianTrackr\Requests\Insights::change( 6, 10 ) );
		$this->assertSame( [ '2026-12-13' => 0, '2026-12-14' => 7, '2026-12-15' => 0 ], \RivianTrackr\Requests\Insights::fill_days( [ '2026-12-14' => 7, '2026-11-01' => 3 ], '2026-12-15', 3 ) );
	}

	public function test_report_reasons(): void {
		$this->assertSame( 'duplicate', Requests::report_reason( 'duplicate', 'request' ) );
		$this->assertSame( '', Requests::report_reason( 'duplicate', 'comment' ) );
		$this->assertSame( 'spam', Requests::report_reason( 'spam', 'comment' ) );
		$this->assertSame( '', Requests::report_reason( 'nope', 'request' ) );
		$list = Requests::add_report_why( [], 3, 'spam', '', 100 );
		$list = Requests::add_report_why( $list, 4, 'duplicate', 'See 12', 200 );
		$list = Requests::add_report_why( $list, 3, 'duplicate', '', 300 );
		$this->assertCount( 2, $list );
		$this->assertSame( 4, $list[0]['user'] );
		$this->assertSame( 'See 12', $list[0]['note'] );
		$this->assertSame( 'Duplicate (2)', Requests::report_summary( $list ) );
		$this->assertSame( '', Requests::report_summary( '' ) );
	}

	public function test_official_html_links_addresses(): void {
		$site = 'riviantrackr.com';
		$this->assertSame(
			'As seen <a href="https://riviantrackr.com/news/a/">https://riviantrackr.com/news/a/</a> but unclear.',
			Requests::official_html( 'As seen https://riviantrackr.com/news/a/ but unclear.', $site )
		);
		$this->assertSame(
			'See <a href="https://www.riviantrackr.com/x">https://www.riviantrackr.com/x</a>.',
			Requests::official_html( 'See https://www.riviantrackr.com/x.', $site )
		);
		$this->assertSame(
			'(<a href="https://rivian.com/r1s" target="_blank" rel="noopener">https://rivian.com/r1s</a>)',
			Requests::official_html( '(https://rivian.com/r1s)', $site )
		);
		$this->assertSame(
			'<a href="https://en.wikipedia.org/wiki/R1_(car)" target="_blank" rel="noopener">https://en.wikipedia.org/wiki/R1_(car)</a>',
			Requests::official_html( 'https://en.wikipedia.org/wiki/R1_(car)', $site )
		);
		$this->assertSame(
			'<a href="https://a.com/?x=1&amp;y=2" target="_blank" rel="noopener">https://a.com/?x=1&amp;y=2</a>',
			Requests::official_html( 'https://a.com/?x=1&y=2', $site )
		);
	}

	public function test_official_html_leaves_other_text_escaped(): void {
		$this->assertSame( 'javascript:alert(1) &lt;b&gt;hi&lt;/b&gt;', Requests::official_html( 'javascript:alert(1) <b>hi</b>', 'riviantrackr.com' ) );
		$this->assertSame( 'ftp://a.com and https:// alone', Requests::official_html( 'ftp://a.com and https:// alone', 'riviantrackr.com' ) );
		$this->assertSame(
			'<a href="https://a.com/" target="_blank" rel="noopener">https://a.com/</a>&quot;onmouseover=x',
			Requests::official_html( 'https://a.com/"onmouseover=x', 'riviantrackr.com' )
		);
	}
}
