<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * [riviantrackr_requests_whats_new]: the board's changelog for readers, from
 * WHATS-NEW.md, like the tire guide's What's new page. One heading per
 * release (## 0.1.0 - 2026-12-13), then bullets that open with a bold lead.
 */
final class WhatsNew {

	public const SLUG      = 'whats-new';
	public const FILE      = 'WHATS-NEW.md';
	public const TRANSIENT = 'rtr_whats_new';

	public function register_hooks(): void {
		add_shortcode( 'riviantrackr_requests_whats_new', [ $this, 'render' ] );
	}

	/** @return array<int,array{version:string,date:string,items:array<int,array{lead:string,detail:string}>}> */
	public static function releases(): array {
		$path  = RTR_DIR . self::FILE;
		$mtime = file_exists( $path ) ? (int) filemtime( $path ) : 0;
		$key   = RTR_VERSION . ':' . $mtime;
		$saved = get_transient( self::TRANSIENT );
		if ( is_array( $saved ) && ( $saved['key'] ?? '' ) === $key ) {
			return $saved['releases'];
		}
		$releases = $mtime ? self::parse( (string) file_get_contents( $path ) ) : []; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Ships with the plugin.
		set_transient(
			self::TRANSIENT,
			[
				'key'      => $key,
				'releases' => $releases,
			],
			DAY_IN_SECONDS
		);
		return $releases;
	}

	/**
	 * Parse the notes. Pure.
	 *
	 * @return array<int,array{version:string,date:string,items:array<int,array{lead:string,detail:string}>}>
	 */
	public static function parse( string $markdown ): array {
		$releases = [];
		$current  = null;
		foreach ( preg_split( '/\R/u', $markdown ) as $line ) {
			if ( preg_match( '/^##\s+\[?(\d+\.\d+\.\d+)\]?\s*[-\x{2013}\x{2014}]\s*(\d{4}-\d{2}-\d{2})\s*$/u', $line, $m ) ) {
				if ( null !== $current ) {
					$releases[] = $current;
				}
				$current = [
					'version' => $m[1],
					'date'    => $m[2],
					'items'   => [],
				];
				continue;
			}
			if ( null === $current ) {
				continue;
			}
			$trimmed = trim( $line );
			if ( preg_match( '/^[-*]\s+(.*)$/', $trimmed, $m ) ) {
				$current['items'][] = self::split( $m[1] );
			} elseif ( '' !== $trimmed && [] !== $current['items'] && preg_match( '/^\s/', $line ) ) {
				$last                                  = count( $current['items'] ) - 1;
				$current['items'][ $last ]['detail'] = trim( $current['items'][ $last ]['detail'] . ' ' . $trimmed );
			}
		}
		if ( null !== $current ) {
			$releases[] = $current;
		}
		return $releases;
	}

	/** @return array{lead:string,detail:string} */
	private static function split( string $raw ): array {
		if ( preg_match( '/^\*\*(.+?)\*\*\s*(.*)$/su', trim( $raw ), $m ) ) {
			return [
				'lead'   => trim( $m[1] ),
				'detail' => trim( $m[2] ),
			];
		}
		return [
			'lead'   => trim( $raw ),
			'detail' => '',
		];
	}

	public function render(): string {
		Board::enqueue();
		$releases = self::releases();
		if ( [] === $releases ) {
			return '<div class="rtr"><p>' . esc_html__( 'Nothing to report yet.', 'riviantrackr-requests' ) . '</p></div>';
		}
		$html = '<div class="rtr rtr-wn">';
		foreach ( $releases as $r ) {
			$ts    = strtotime( $r['date'] . ' 12:00:00 UTC' );
			$html .= '<article class="rtr-wn-release"><div class="rtr-wn-head">';
			$html .= '<span class="rtr-wn-version">' . esc_html( $r['version'] ) . '</span>';
			$html .= '<time class="rtr-wn-date" datetime="' . esc_attr( $r['date'] ) . '">' . esc_html( $ts ? date_i18n( 'F j, Y', $ts ) : $r['date'] ) . '</time>';
			$html .= '</div><ul class="rtr-wn-list">';
			foreach ( $r['items'] as $item ) {
				$html .= '<li><strong>' . esc_html( $item['lead'] ) . '</strong>' . ( '' !== $item['detail'] ? ' ' . esc_html( $item['detail'] ) : '' ) . '</li>';
			}
			$html .= '</ul></article>';
		}
		return $html . '</div>';
	}
}
