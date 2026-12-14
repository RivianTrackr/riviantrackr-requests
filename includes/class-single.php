<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A request's own page. The theme's post header (hero, author, date) is
 * turned off and this draws its own in the same narrow column as the
 * comments below it: back link, vote button beside the title, type and
 * status, vehicle, who posted it and when, the Planned source or release
 * link, the body and a Report link. Comments on requests get a Report link too.
 */
final class Single {

	public function __construct( private Settings $settings ) {}

	public function register_hooks(): void {
		add_filter( 'the_content', [ $this, 'neutralise' ], 7 );
		add_filter( 'the_content', [ $this, 'wrap' ], 20 );
		add_filter( 'comment_reply_link', [ $this, 'report_comment' ], 10, 4 );
		add_filter( 'blocksy:hero:custom-source', [ $this, 'no_hero' ] );
	}

	/** Blocksy: no page header on request pages, the title is drawn in wrap(). */
	public function no_hero( $source ) {
		return is_singular( PostType::TYPE ) ? false : $source;
	}

	private function is_request_page(): bool {
		return is_singular( PostType::TYPE ) && in_the_loop() && is_main_query();
	}

	/** Member text never runs shortcodes. */
	public function neutralise( $content ): string {
		if ( PostType::TYPE !== get_post_type() ) {
			return (string) $content;
		}
		return str_replace( [ '[', ']' ], [ '&#91;', '&#93;' ], (string) $content );
	}

	public function wrap( $content ): string {
		if ( ! $this->is_request_page() ) {
			return (string) $content;
		}
		Board::enqueue();
		$id      = (int) get_the_ID();
		$v       = Requests::view( $id );
		$done    = Requests::is_done( $v['status'] );
		$source  = Requests::source( $id );
		$dupe_of = (int) get_post_meta( $id, Requests::META_DUPE_OF, true );
		$reason  = (string) get_post_meta( $id, '_rtr_closed_reason', true );
		$board   = new Board( $this->settings );

		ob_start();
		?>
		<div class="rtr rtr-single" data-rtr-single<?php echo $board->config_attrs(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>>
			<a class="rtr-back" href="<?php echo esc_url( $this->settings->board_url() ); ?>"><?php esc_html_e( 'Owner requests', 'riviantrackr-requests' ); ?></a>
			<div class="rtr-single__head">
				<?php echo Board::vote_button( $id, $v['title'], $v['votes'], $done, 'rtr-vote--lg' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>
				<div class="rtr-single__titles">
					<h1 class="rtr-single__title"><?php echo esc_html( $v['title'] ); ?></h1>
					<div class="rtr-meta">
						<?php echo Board::tags( $v ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>
						<?php if ( '' !== $v['vehicle'] ) : ?>
							<span><?php echo esc_html( $v['vehicle'] ); ?></span>
						<?php endif; ?>
						<span>
						<?php
						/* translators: %s: member's display name */
						echo esc_html( sprintf( __( 'Posted by %s', 'riviantrackr-requests' ), get_the_author_meta( 'display_name', (int) get_post_field( 'post_author', $id ) ) ) );
						?>
						</span>
						<time datetime="<?php echo esc_attr( (string) get_the_date( 'Y-m-d', $id ) ); ?>"><?php echo esc_html( (string) get_the_date( 'M j, Y', $id ) ); ?></time>
					</div>
				</div>
			</div>

			<?php if ( '' !== $source['url'] && ( 'planned' === $v['status'] || ( 'shipped' === $v['status'] && '' === $v['update_url'] ) ) ) : ?>
				<p class="rtr-note">
					<?php 'planned' === $v['status'] ? esc_html_e( 'Planned, according to', 'riviantrackr-requests' ) : esc_html_e( 'Shipped, according to', 'riviantrackr-requests' ); ?>
					<a href="<?php echo esc_url( $source['url'] ); ?>" rel="nofollow noopener"><?php echo esc_html( '' !== $source['label'] ? $source['label'] : wp_parse_url( $source['url'], PHP_URL_HOST ) ); ?></a>.
				</p>
			<?php elseif ( 'closed' === $v['status'] ) : ?>
				<p class="rtr-note">
					<?php
					if ( $dupe_of > 0 && 'publish' === get_post_status( $dupe_of ) ) {
						esc_html_e( 'Closed as a duplicate of', 'riviantrackr-requests' );
						echo ' <a href="' . esc_url( (string) get_permalink( $dupe_of ) ) . '">' . esc_html( get_the_title( $dupe_of ) ) . '</a>. ';
						esc_html_e( 'Votes moved there.', 'riviantrackr-requests' );
					} else {
						echo esc_html( self::closed_text( $reason ) );
					}
					?>
				</p>
			<?php endif; ?>

			<div class="rtr-single__body"><?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Filtered post content. ?></div>

			<div class="rtr-single__foot">
				<button type="button" class="rtr-link" data-rtr-report="request" data-id="<?php echo esc_attr( (string) $id ); ?>"><?php esc_html_e( 'Report', 'riviantrackr-requests' ); ?></button>
			</div>
			<?php echo Board::sign_in_dialog(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>
			<p class="rtr-toast" role="status" aria-live="polite" data-rtr-toast hidden></p>
			<template data-rtr-t="reported"><?php esc_html_e( 'Thanks. It’s been sent for a look.', 'riviantrackr-requests' ); ?></template>
			<template data-rtr-t="report-title"><?php esc_html_e( 'Sign in to report', 'riviantrackr-requests' ); ?></template>
			<template data-rtr-t="error"><?php esc_html_e( 'Something went wrong. Try again in a minute.', 'riviantrackr-requests' ); ?></template>
		</div>
		<?php
		if ( apply_filters( 'riviantrackr_requests_no_ads', true ) ) {
			// Mediavine reads this marker and skips every ad unit on the page, as on the board page.
			echo '<div id="mediavine-settings" data-blocklist-all="1"></div>';
		}
		return (string) ob_get_clean();
	}

	public static function closed_text( string $reason ): string {
		return match ( $reason ) {
			'fixed'     => __( 'Closed. Rivian solved this another way.', 'riviantrackr-requests' ),
			'off_topic' => __( 'Closed as off topic for this board.', 'riviantrackr-requests' ),
			default     => __( 'Closed.', 'riviantrackr-requests' ),
		};
	}

	/**
	 * Report link beside Reply on comments under a request.
	 *
	 * @param string      $link    Reply link HTML.
	 * @param array       $args    Link args.
	 * @param \WP_Comment $comment The comment.
	 * @param \WP_Post    $post    The post.
	 */
	public function report_comment( $link, $args, $comment, $post ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Filter signature.
		if ( ! $post instanceof \WP_Post || PostType::TYPE !== $post->post_type || ! $comment instanceof \WP_Comment ) {
			return (string) $link;
		}
		return (string) $link . '<button type="button" class="rtr-link rtr-link--comment" data-rtr-report="comment" data-id="' . esc_attr( (string) $comment->comment_ID ) . '">' . esc_html__( 'Report', 'riviantrackr-requests' ) . '</button>';
	}
}
