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

	/** Pixels to GD points (GD sets type at 96 dpi). */
	private static function pt( float $px ): float {
		return $px * 0.75;
	}

	/**
	 * Draws the card like a row on the board: the vote box on the left, the
	 * title on the right, the logo and status above and below it.
	 *
	 * @param array<string,mixed> $v Requests::view().
	 */
	private static function draw( array $v, string $path ): bool {
		$fonts = self::fonts();
		if ( null === $fonts || ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagettftext' ) ) {
			return false;
		}
		// Drawn at twice the size and scaled down, so GD's corners and thick lines come out smooth.
		$k   = 2;
		$img = imagecreatetruecolor( self::W * $k, self::H * $k );
		if ( false === $img ) {
			return false;
		}
		imagealphablending( $img, true );
		$hex  = static function ( string $h ) use ( $img ): int {
			return (int) imagecolorallocate( $img, (int) hexdec( substr( $h, 1, 2 ) ), (int) hexdec( substr( $h, 3, 2 ) ), (int) hexdec( substr( $h, 5, 2 ) ) );
		};
		$page    = $hex( '#f6f5f2' );
		$card    = $hex( '#ffffff' );
		$line    = $hex( '#e3e0d9' );
		$heading = $hex( '#121316' );
		$muted   = $hex( '#686b71' );
		$gold    = $hex( '#fba919' );
		$brass   = $hex( '#8a5800' );
		$bold    = $fonts['bold'];
		$regular = $fonts['regular'];
		// Text at x, baseline y and size in card pixels.
		$text  = static function ( float $px, float $x, float $y, int $color, string $font, string $str ) use ( $img, $k ): void {
			imagettftext( $img, self::pt( $px * $k ), 0, (int) round( $x * $k ), (int) round( $y * $k ), $color, $font, $str );
		};
		$w     = static fn( string $str, string $font, float $px ): float => self::width( $str, $font, self::pt( $px * $k ) ) / $k;

		imagefilledrectangle( $img, 0, 0, self::W * $k, self::H * $k, $page );

		// Vote box: 220 × 250, a gold chevron, the count and "votes".
		$bx = 80;
		$by = 190;
		$cx = $bx + 110;
		self::round_rect( $img, $bx * $k, $by * $k, ( $bx + 220 ) * $k, ( $by + 250 ) * $k, 20 * $k, $line );
		self::round_rect( $img, ( $bx + 2 ) * $k, ( $by + 2 ) * $k, ( $bx + 218 ) * $k, ( $by + 248 ) * $k, 18 * $k, $card );
		$chev = [ [ $cx - 22, $by + 62 ], [ $cx, $by + 45 ], [ $cx + 22, $by + 62 ] ];
		imagesetthickness( $img, 6 * $k );
		imageline( $img, $chev[0][0] * $k, $chev[0][1] * $k, $chev[1][0] * $k, $chev[1][1] * $k, $gold );
		imageline( $img, $chev[1][0] * $k, $chev[1][1] * $k, $chev[2][0] * $k, $chev[2][1] * $k, $gold );
		imagesetthickness( $img, 1 );
		foreach ( $chev as [ $px, $py ] ) {
			imagefilledellipse( $img, $px * $k, $py * $k, 6 * $k, 6 * $k, $gold );
		}
		$votes = (int) $v['votes'];
		$count = number_format_i18n( $votes );
		$size  = 96;
		while ( $size > 40 && $w( $count, $bold, $size ) > 190 ) {
			$size -= 2;
		}
		$text( $size, $cx - $w( $count, $bold, $size ) / 2, $by + 160, $heading, $bold, $count );
		$word = _n( 'vote', 'votes', $votes, 'riviantrackr-requests' );
		$text( 26, $cx - $w( $word, $regular, 26 ) / 2, $by + 207, $muted, $regular, $word );

		// Right column: logo and name, title, status and address.
		$x     = 356;
		$width = self::W - 80 - $x;
		$logo  = RTR_DIR . 'assets/card-logo.png';
		$mark  = is_readable( $logo ) && function_exists( 'imagecreatefrompng' ) ? imagecreatefrompng( $logo ) : false;
		$nx    = $x;
		if ( false !== $mark ) {
			imagecopyresampled( $img, $mark, $x * $k, 72 * $k, 0, 0, 44 * $k, 44 * $k, imagesx( $mark ), imagesy( $mark ) );
			imagedestroy( $mark );
			$nx = $x + 58;
		}
		$text( 26, $nx, 103, $heading, $bold, 'RivianTrackr' );
		$text( 26, $nx + $w( 'RivianTrackr', $bold, 26 ) + 14, 103, $muted, $regular, __( 'Owner requests', 'riviantrackr-requests' ) );

		// Two lines at 64px, or three at 50px when it doesn't fit.
		$px    = 64;
		$lines = self::wrap( (string) $v['title'], $bold, self::pt( $px * $k ), $width * $k, 2 );
		if ( str_ends_with( (string) end( $lines ), '…' ) ) {
			$px    = 50;
			$lines = self::wrap( (string) $v['title'], $bold, self::pt( $px * $k ), $width * $k, 3 );
		}
		$lh  = $px * 1.15;
		$top = 315 - count( $lines ) * $lh / 2;
		foreach ( $lines as $i => $str ) {
			$text( $px, $x, $top + $i * $lh + 0.92 * $px, $heading, $bold, $str );
		}

		$text( 24, $x, 552, $brass, $bold, (string) $v['status_label'] );
		$site = 'riviantrackr.com/requests';
		$text( 24, self::W - 80 - $w( $site, $regular, 24 ), 552, $muted, $regular, $site );

		$out = imagecreatetruecolor( self::W, self::H );
		if ( false === $out ) {
			imagedestroy( $img );
			return false;
		}
		imagecopyresampled( $out, $img, 0, 0, 0, 0, self::W, self::H, self::W * $k, self::H * $k );
		imagedestroy( $img );
		$ok = imagepng( $out, $path, 9 );
		imagedestroy( $out );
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
