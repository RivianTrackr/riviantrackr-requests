<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use RivianTrackr\Requests\Candidates;

final class CandidatesTest extends TestCase {

	private function items(): array {
		return [
			[ 'id' => 1, 'title' => 'Set a charge limit for each saved location', 'excerpt' => 'Home at 70 and work at 90.', 'status' => 'open' ],
			[ 'id' => 2, 'title' => 'Apple CarPlay', 'excerpt' => 'Please add CarPlay.', 'status' => 'open' ],
			[ 'id' => 3, 'title' => 'Bird’s eye camera while driving', 'excerpt' => 'Show cameras at low speed.', 'status' => 'planned' ],
			[ 'id' => 4, 'title' => 'Charging screen shows wrong time', 'excerpt' => 'Time to full charge is off.', 'status' => 'early' ],
		];
	}

	public function test_tokens_drop_filler_and_plurals(): void {
		$this->assertSame( [ 'charge', 'limit', 'location' ], Candidates::tokens( 'Please add charge limits for the locations' ) );
	}

	public function test_score_prefers_title_words(): void {
		$scores = Candidates::score( 'different charge limit at work', $this->items() );
		$this->assertSame( 1, array_key_first( $scores ) );
		$this->assertArrayNotHasKey( 2, $scores );
	}

	public function test_shortlist_always_includes_planned_and_early(): void {
		$this->assertSame( [ 2, 3, 4 ], array_column( Candidates::shortlist( 'carplay', $this->items(), 4 ), 'id' ) );
		// The cap is 1.5 times the limit, so a tiny limit trims the extras.
		$this->assertSame( [ 2, 3 ], array_column( Candidates::shortlist( 'carplay', $this->items(), 1 ), 'id' ) );
	}

	public function test_keyword_fallback_needs_a_real_overlap(): void {
		$this->assertSame( [ 1 ], Candidates::keyword_matches( 'Charge limit by location', $this->items() ) );
		$this->assertSame( [], Candidates::keyword_matches( 'charging', $this->items() ) );
	}
}
