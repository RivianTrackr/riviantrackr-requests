<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Share card: a 1200×630 PNG per request (title, votes, status) used as the
 * og:image and twitter:image, so links on X and Threads show the request.
 * Drawn with GD into uploads/rtr-cards/, named by a hash of what it shows,
 * so a new vote count or status makes a new file and old ones are removed.
 */
final class Card {

	public const W = 1200;
	public const H = 630;

	/** The card's URL, drawing it first if needed. '' when GD or fonts are missing. */
	public static function url( int $id ): string {
		$v    = Requests::view( $id );
		$hash = substr( md5( $v['title'] . '|' . $v['votes'] . '|' . $v['status_label'] . '|' . RTR_VERSION ), 0, 10 );
		$dir  = wp_upload_dir();
		if ( ! empty( $dir['error'] ) ) {
			return '';
		}
		$base = trailingslashit( $dir['basedir'] ) . 'rtr-cards/';
		$name = $id . '-' . $hash . '.png';
		if ( ! file_exists( $base . $name ) ) {
			if ( ! wp_mkdir_p( $base ) || ! self::draw( $v, $base . $name ) ) {
				return '';
			}
			foreach ( (array) glob( $base . $id . '-*.png' ) as $old ) {
				if ( basename( (string) $old ) !== $name ) {
					wp_delete_file( (string) $old );
				}
			}
		}
		return trailingslashit( $dir['baseurl'] ) . 'rtr-cards/' . $name;
	}

	/** @return array{bold:string,regular:string}|null */
	private static function fonts(): ?array {
		$bold    = (string) apply_filters( 'riviantrackr_requests_card_font_bold', '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf' );
		$regular = (string) apply_filters( 'riviantrackr_requests_card_font', '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf' );
		return is_readable( $bold ) && is_readable( $regular ) ? [ 'bold' => $bold, 'regular' => $regular ] : null;
	}

	/**
	 * Words into lines that fit $width at $size, at most $max lines (the last
	 * one ends in … if cut). Pure apart from GD's measuring.
	 *
	 * @return string[]
	 */
	public static function wrap( string $text, string $font, float $size, int $width, int $max ): array {
		$lines = [];
		$line  = '';
		$words = preg_split( '/\s+/u', trim( $text ) ) ?: [];
		foreach ( $words as $i => $word ) {
			$try = '' === $line ? $word : $line . ' ' . $word;
			if ( '' !== $line && self::width( $try, $font, $size ) > $width ) {
				$lines[] = $line;
				$line    = $word;
				if ( count( $lines ) === $max ) {
					$last = $lines[ $max - 1 ];
					while ( '' !== $last && self::width( $last . '…', $font, $size ) > $width ) {
						$last = (string) preg_replace( '/\s*\S+$/u', '', $last );
					}
					$lines[ $max - 1 ] = rtrim( $last, ' ,.;:' ) . '…';
					return $lines;
				}
			} else {
				$line = $try;
			}
			unset( $i );
		}
		if ( '' !== $line ) {
			$lines[] = $line;
		}
		return $lines;
	}

	private static function width( string $text, string $font, float $size ): int {
		$box = imagettfbbox( $size, 0, $font, $text );
		return false === $box ? 0 : (int) ( $box[2] - $box[0] );
	}

	/** @param array<string,mixed> $v Requests::view(). */
	private static function draw( array $v, string $path ): bool {
		$fonts = self::fonts();
		if ( null === $fonts || ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagettftext' ) ) {
			return false;
		}
		$img = imagecreatetruecolor( self::W, self::H );
		if ( false === $img ) {
			return false;
		}
		$hex  = static function ( string $h ) use ( $img ): int {
			return (int) imagecolorallocate( $img, (int) hexdec( substr( $h, 1, 2 ) ), (int) hexdec( substr( $h, 3, 2 ) ), (int) hexdec( substr( $h, 5, 2 ) ) );
		};
		$page    = $hex( '#f6f5f2' );
		$card    = $hex( '#ffffff' );
		$line    = $hex( '#e3e0d9' );
		$heading = $hex( '#121316' );
		$muted   = $hex( '#686b71' );
		$gold    = $hex( '#fba919' );
		$on_gold = $hex( '#15130e' );
		$brass   = $hex( '#8a5800' );

		imagefilledrectangle( $img, 0, 0, self::W, self::H, $page );
		self::round_rect( $img, 40, 40, self::W - 40, self::H - 40, 24, $line );
		self::round_rect( $img, 41, 41, self::W - 41, self::H - 41, 23, $card );

		$x = 96;
		imagettftext( $img, 22, 0, $x, 128, $muted, $fonts['regular'], 'RivianTrackr  ·  Owner requests' );

		$size  = 54.0;
		$lines = self::wrap( (string) $v['title'], $fonts['bold'], $size, self::W - 2 * $x, 3 );
		if ( count( $lines ) === 3 ) {
			$size  = 46.0;
			$lines = self::wrap( (string) $v['title'], $fonts['bold'], $size, self::W - 2 * $x, 3 );
		}
		$y = 220;
		foreach ( $lines as $text ) {
			imagettftext( $img, $size, 0, $x, $y, $heading, $fonts['bold'], $text );
			$y += (int) round( $size * 1.6 );
		}

		// Votes in a gold pill, then the status in brass.
		$votes = (int) $v['votes'];
		/* translators: %s: number of votes */
		$label = sprintf( _n( '%s vote', '%s votes', $votes, 'riviantrackr-requests' ), number_format_i18n( $votes ) );
		$pw    = self::width( $label, $fonts['bold'], 26 ) + 56;
		$py    = self::H - 150;
		self::round_rect( $img, $x, $py, $x + $pw, $py + 64, 32, $gold );
		imagettftext( $img, 26, 0, $x + 28, $py + 44, $on_gold, $fonts['bold'], $label );
		imagettftext( $img, 26, 0, $x + $pw + 28, $py + 44, $brass, $fonts['bold'], (string) $v['status_label'] );

		$site = 'riviantrackr.com/requests';
		imagettftext( $img, 22, 0, self::W - $x - self::width( $site, $fonts['regular'], 22 ), $py + 42, $muted, $fonts['regular'], $site );

		$ok = imagepng( $img, $path, 9 );
		imagedestroy( $img );
		return $ok;
	}

	/** A filled rectangle with round corners. */
	private static function round_rect( \GdImage $img, int $x1, int $y1, int $x2, int $y2, int $r, int $color ): void {
		imagefilledrectangle( $img, $x1 + $r, $y1, $x2 - $r, $y2, $color );
		imagefilledrectangle( $img, $x1, $y1 + $r, $x2, $y2 - $r, $color );
		$d = 2 * $r;
		imagefilledellipse( $img, $x1 + $r, $y1 + $r, $d, $d, $color );
		imagefilledellipse( $img, $x2 - $r, $y1 + $r, $d, $d, $color );
		imagefilledellipse( $img, $x1 + $r, $y2 - $r, $d, $d, $color );
		imagefilledellipse( $img, $x2 - $r, $y2 - $r, $d, $d, $color );
	}
}
