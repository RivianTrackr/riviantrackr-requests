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
					</div>
					<div class="rtr-meta">
						<span>
						<?php
						/* translators: %s: member's display name */
						echo esc_html( sprintf( __( 'Posted by %s', 'riviantrackr-requests' ), get_the_author_meta( 'display_name', (int) get_post_field( 'post_author', $id ) ) ) );
						?>
						</span>
						<time datetime="<?php echo esc_attr( (string) get_the_date( 'Y-m-d', $id ) ); ?>"><?php echo esc_html( (string) get_the_date( 'M j, Y', $id ) ); ?></time>
					</div>
					<?php $history = Requests::history( $id ); ?>
					<?php if ( [] !== $history ) : ?>
						<div class="rtr-history">
							<div class="rtr-meta">
								<?php foreach ( $history as $step ) : ?>
									<span><?php echo esc_html( __( Requests::STEPS[ $step['status'] ], 'riviantrackr-requests' ) ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- Fixed set. ?> <time datetime="<?php echo esc_attr( wp_date( 'Y-m-d', $step['time'] ) ); ?>"><?php echo esc_html( wp_date( wp_date( 'Y', $step['time'] ) === wp_date( 'Y' ) ? 'M j' : 'M j, Y', $step['time'] ) ); ?></time></span>
								<?php endforeach; ?>
							</div>
						</div>
					<?php endif; ?>
				</div>
			</div>

			<?php if ( ( '' !== $source['url'] || '' !== $source['label'] ) && ( 'planned' === $v['status'] || ( 'shipped' === $v['status'] && '' === $v['update_url'] ) ) ) : ?>
				<p class="rtr-note">
					<?php
					// "Planned – your message", then a Source link when there's a link.
					echo esc_html( 'planned' === $v['status'] ? __( 'Planned', 'riviantrackr-requests' ) : __( 'Shipped', 'riviantrackr-requests' ) ) . ' – ';
					if ( '' !== $source['label'] ) {
						echo esc_html( $source['label'] );
						if ( '' !== $source['url'] ) {
							echo ' <a href="' . esc_url( $source['url'] ) . '" rel="nofollow noopener">' . esc_html__( 'Source', 'riviantrackr-requests' ) . '</a>';
						}
					} else {
						echo '<a href="' . esc_url( $source['url'] ) . '" rel="nofollow noopener">' . esc_html( (string) wp_parse_url( $source['url'], PHP_URL_HOST ) ) . '</a>';
					}
					?>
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
					$note = (string) get_post_meta( $id, Requests::META_CLOSED_NOTE, true );
					if ( '' !== $note ) {
						echo ' ' . esc_html( $note );
					}
					?>
				</p>
			<?php endif; ?>

			<div class="rtr-single__body"><?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Filtered post content. ?></div>
			<?php $official = (string) get_post_meta( $id, Requests::META_OFFICIAL, true ); ?>
			<?php if ( '' !== $official ) : ?>
				<div class="rtr-official">
					<span class="rtr-official__label"><?php esc_html_e( 'From RivianTrackr', 'riviantrackr-requests' ); ?></span>
					<?php echo wpautop( Requests::official_html( $official, (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped with http(s) links, then paragraphs. ?>
				</div>
			<?php endif; ?>
			<?php
			$outside = Votes::outside( $id );
			$named   = Votes::named( $id );
			?>
			<?php if ( [] !== $named ) : ?>
				<div class="rtr-voters">
					<div class="rtr-voters__faces" aria-hidden="true">
						<?php foreach ( $named as $name ) : ?>
							<span><?php echo esc_html( mb_strtoupper( mb_substr( $name, 0, 1 ) ) ); ?></span>
						<?php endforeach; ?>
					</div>
					<p class="rtr-voters__text"><?php echo Votes::sentence( $named, max( 0, Votes::members( $id ) - count( $named ) ), $outside ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?></p>
				</div>
			<?php elseif ( $outside > 0 ) : ?>
				<?php /* translators: %d: votes counted from outside the site */ ?>
				<p class="rtr-small rtr-outside"><?php echo esc_html( sprintf( _n( 'Includes %d vote from an owner who asked for this on X and Threads.', 'Includes %d votes from owners who asked for this on X and Threads.', $outside, 'riviantrackr-requests' ), $outside ) ); ?></p>
			<?php endif; ?>

			<div class="rtr-single__foot">
				<?php if ( ! $done ) : ?>
					<button type="button" class="rtr-link rtr-follow" data-rtr-follow="<?php echo esc_attr( (string) $id ); ?>" aria-pressed="false"><span class="rtr-follow__off"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg><?php esc_html_e( 'Follow', 'riviantrackr-requests' ); ?></span><span class="rtr-follow__on"><svg viewBox="0 0 24 24" width="15" height="15" fill="currentColor" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg><?php esc_html_e( 'Following', 'riviantrackr-requests' ); ?></span></button>
				<?php endif; ?>
				<button type="button" class="rtr-link" data-rtr-edit="<?php echo esc_attr( (string) $id ); ?>" hidden><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg><?php esc_html_e( 'Edit', 'riviantrackr-requests' ); ?></button>
				<button type="button" class="rtr-link rtr-report" data-rtr-report="request" data-id="<?php echo esc_attr( (string) $id ); ?>"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><path d="M4 22v-7"/></svg><?php esc_html_e( 'Report', 'riviantrackr-requests' ); ?></button>
			</div>
			<?php
			echo self::edit_dialog( $id, $v['type'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside.
			echo self::report_dialog(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside.
			?>
			<?php echo Board::sign_in_dialog(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>
			<p class="rtr-toast" role="status" aria-live="polite" data-rtr-toast hidden></p>
			<template data-rtr-t="reported"><?php esc_html_e( 'Thanks. It’s been sent for a look.', 'riviantrackr-requests' ); ?></template>
			<template data-rtr-t="report-title"><?php esc_html_e( 'Sign in to report', 'riviantrackr-requests' ); ?></template>
			<template data-rtr-t="follow-title"><?php esc_html_e( 'Sign in to follow', 'riviantrackr-requests' ); ?></template>
			<template data-rtr-t="followed"><?php esc_html_e( 'Following. You’ll get an email when it’s planned or ships.', 'riviantrackr-requests' ); ?></template>
			<template data-rtr-t="unfollowed"><?php esc_html_e( 'You won’t get an email about this one.', 'riviantrackr-requests' ); ?></template>
			<template data-rtr-t="error"><?php esc_html_e( 'Something went wrong. Try again in a minute.', 'riviantrackr-requests' ); ?></template>
		</div>
		<?php
		if ( apply_filters( 'riviantrackr_requests_no_ads', true ) ) {
			// Mediavine reads this marker and skips every ad unit on the page, as on the board page.
			echo '<div id="mediavine-settings" data-blocklist-all="1"></div>';
		}
		return (string) ob_get_clean();
	}

	/** Report: pick a reason, add a note if you like. Comments hide the request-only reasons. */
	private static function report_dialog(): string {
		ob_start();
		?>
		<dialog class="rtr-dialog rtr-sheet" data-rtr-report-dialog aria-labelledby="rtr-report-title">
			<div class="rtr-sheet__head">
				<h2 id="rtr-report-title" class="rtr-sheet__title" data-rtr-report-heading data-request="<?php esc_attr_e( 'Report this request', 'riviantrackr-requests' ); ?>" data-comment="<?php esc_attr_e( 'Report this comment', 'riviantrackr-requests' ); ?>"><?php esc_html_e( 'Report this request', 'riviantrackr-requests' ); ?></h2>
				<button type="button" class="rtr-sheet__close" data-rtr-close aria-label="<?php esc_attr_e( 'Close', 'riviantrackr-requests' ); ?>"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
			</div>
			<div class="rtr-sheet__body">
				<form class="rtr-form" data-rtr-report-form novalidate>
					<fieldset class="rtr-pick rtr-pick--list">
						<legend><?php esc_html_e( 'What’s wrong with it?', 'riviantrackr-requests' ); ?></legend>
						<div class="rtr-pick__opts">
							<?php foreach ( array_keys( Requests::REPORT_REASONS ) as $key ) : ?>
								<label<?php echo in_array( $key, Requests::REPORT_REQUEST_ONLY, true ) ? ' data-rtr-request-only' : ''; ?>><input type="radio" name="reason" value="<?php echo esc_attr( $key ); ?>"> <span><?php echo esc_html( Requests::report_reason_label( $key ) ); ?></span></label>
							<?php endforeach; ?>
						</div>
					</fieldset>
					<label for="rtr-report-note"><?php esc_html_e( 'Anything else?', 'riviantrackr-requests' ); ?> <span class="rtr-pick__hint"><?php esc_html_e( 'Optional', 'riviantrackr-requests' ); ?></span></label>
					<textarea id="rtr-report-note" name="note" class="rtr-field" rows="3" maxlength="<?php echo esc_attr( (string) Requests::REPORT_NOTE_MAX ); ?>" data-duplicate="<?php esc_attr_e( 'Paste a link to the original request', 'riviantrackr-requests' ); ?>"></textarea>
					<p class="rtr-msg" data-rtr-msg role="alert" hidden></p>
					<div class="rtr-actions">
						<button type="submit" class="rtr-btn"><?php esc_html_e( 'Send report', 'riviantrackr-requests' ); ?></button>
						<button type="button" class="rtr-btn rtr-btn--ghost" data-rtr-close><?php esc_html_e( 'Cancel', 'riviantrackr-requests' ); ?></button>
					</div>
				</form>
			</div>
		</dialog>
		<template data-rtr-t="report-pick"><?php esc_html_e( 'Pick a reason.', 'riviantrackr-requests' ); ?></template>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * The edit form, in the same dialog shell as What's new. Shown once
	 * rtr_state says the reader wrote this Open request, or can moderate.
	 * Moderators get status, release, source and closed reason too, loaded
	 * by mod_fields() so none of it sits in the cached page.
	 */
	private static function edit_dialog( int $id, string $type ): string {
		ob_start();
		?>
		<dialog class="rtr-dialog rtr-sheet" data-rtr-edit-dialog aria-labelledby="rtr-edit-title">
			<div class="rtr-sheet__head">
				<h2 id="rtr-edit-title" class="rtr-sheet__title" data-rtr-mod-title="<?php esc_attr_e( 'Edit request', 'riviantrackr-requests' ); ?>"><?php esc_html_e( 'Edit request', 'riviantrackr-requests' ); ?></h2>
				<button type="button" class="rtr-sheet__close" data-rtr-close aria-label="<?php esc_attr_e( 'Close', 'riviantrackr-requests' ); ?>"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
			</div>
			<div class="rtr-sheet__body">
				<form class="rtr-form rtr-form--edit" data-rtr-edit-form data-id="<?php echo esc_attr( (string) $id ); ?>" novalidate>
					<fieldset class="rtr-pick">
						<legend><?php esc_html_e( 'Type', 'riviantrackr-requests' ); ?></legend>
						<div class="rtr-pick__opts">
							<?php foreach ( Requests::TYPES as $key => $label ) : ?>
								<label><input type="radio" name="type" value="<?php echo esc_attr( $key ); ?>"<?php checked( $type, $key ); ?>> <span><?php echo esc_html( __( $label, 'riviantrackr-requests' ) ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- Fixed set. ?></span></label>
							<?php endforeach; ?>
						</div>
					</fieldset>
					<label for="rtr-edit-title-field"><?php esc_html_e( 'Title', 'riviantrackr-requests' ); ?></label>
					<input id="rtr-edit-title-field" name="title" class="rtr-field" maxlength="<?php echo esc_attr( (string) Rest::TITLE_MAX ); ?>" data-min="<?php echo esc_attr( (string) Rest::TITLE_MIN ); ?>" required value="<?php echo esc_attr( (string) get_post_field( 'post_title', $id, 'raw' ) ); ?>">
					<label for="rtr-edit-details"><?php esc_html_e( 'Details', 'riviantrackr-requests' ); ?></label>
					<textarea id="rtr-edit-details" name="details" class="rtr-field" rows="6" maxlength="<?php echo esc_attr( (string) Rest::DETAILS_MAX ); ?>" data-min="<?php echo esc_attr( (string) Rest::DETAILS_MIN ); ?>" required><?php echo esc_textarea( (string) get_post_field( 'post_content', $id, 'raw' ) ); ?></textarea>
					<?php echo Requests::vehicle_field( (string) get_post_meta( $id, Requests::META_VEHICLE, true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>
					<div class="rtr-mod" data-rtr-mod hidden></div>
					<p class="rtr-msg" data-rtr-msg role="alert" hidden></p>
					<div class="rtr-actions">
						<button type="submit" class="rtr-btn"><?php esc_html_e( 'Save changes', 'riviantrackr-requests' ); ?></button>
						<button type="button" class="rtr-btn rtr-btn--ghost" data-rtr-close><?php esc_html_e( 'Cancel', 'riviantrackr-requests' ); ?></button>
					</div>
				</form>
			</div>
		</dialog>
		<?php
		return (string) ob_get_clean();
	}

	/** Status, release, source and closed reason for moderators. Escaped. */
	public static function mod_fields( int $id ): string {
		$select = static function ( string $field, string $name, array $options, string $current ): string {
			$html = '<select id="' . esc_attr( $field ) . '" name="' . esc_attr( $name ) . '" class="rtr-field rtr-select">';
			foreach ( $options as $value => $label ) {
				$html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( $current, (string) $value, false ) . '>' . esc_html( (string) $label ) . '</option>';
			}
			return $html . '</select>';
		};
		$statuses = [];
		foreach ( Requests::STATUSES as $key => $label ) {
			$statuses[ $key ] = __( $label, 'riviantrackr-requests' ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- Fixed set.
		}
		$update  = Requests::update_id( $id );
		$updates = [ '0' => __( 'None', 'riviantrackr-requests' ) ];
		foreach ( Admin::recent_updates( $update ) as $uid ) {
			$updates[ (string) $uid ] = get_the_title( $uid );
		}
		$source = Requests::source( $id );
		$reason = (string) get_post_meta( $id, '_rtr_closed_reason', true );

		return '<label for="rtr-mod-status">' . esc_html__( 'Status', 'riviantrackr-requests' ) . '</label>'
			. $select( 'rtr-mod-status', 'status', $statuses, Requests::status( $id ) )
			. '<label for="rtr-mod-update">' . esc_html__( 'Release', 'riviantrackr-requests' ) . '</label>'
			. $select( 'rtr-mod-update', 'update_id', $updates, (string) $update )
			. '<p class="rtr-small">' . esc_html__( 'Needed for In early access and Shipped.', 'riviantrackr-requests' ) . '</p>'
			. '<label for="rtr-mod-src">' . esc_html__( 'Source link', 'riviantrackr-requests' ) . '</label>'
			. '<input id="rtr-mod-src" type="url" name="source_url" class="rtr-field" value="' . esc_attr( $source['url'] ) . '" placeholder="https://">'
			. '<label for="rtr-mod-label">' . esc_html__( 'Planned message', 'riviantrackr-requests' ) . '</label>'
			. '<input id="rtr-mod-label" type="text" name="source_label" class="rtr-field" value="' . esc_attr( $source['label'] ) . '" placeholder="' . esc_attr__( 'Like Coming with Point to Point, per RJ on X', 'riviantrackr-requests' ) . '">'
			. '<p class="rtr-small">' . esc_html__( 'Optional. The request says “Planned – your message”, with a Source link when there’s a link.', 'riviantrackr-requests' ) . '</p>'
			. '<label for="rtr-mod-reason">' . esc_html__( 'Closed because', 'riviantrackr-requests' ) . '</label>'
			. $select(
				'rtr-mod-reason',
				'closed_reason',
				[
					''          => __( 'No reason shown', 'riviantrackr-requests' ),
					'duplicate' => __( 'Duplicate', 'riviantrackr-requests' ),
					'fixed'     => __( 'Fixed another way', 'riviantrackr-requests' ),
					'off_topic' => __( 'Off topic', 'riviantrackr-requests' ),
					'hardware'  => __( 'Hardware', 'riviantrackr-requests' ),
				],
				$reason
			)
			. '<label for="rtr-mod-note">' . esc_html__( 'Closed note', 'riviantrackr-requests' ) . '</label>'
			. '<input id="rtr-mod-note" type="text" name="closed_note" class="rtr-field" maxlength="' . esc_attr( (string) Requests::CLOSED_NOTE_MAX ) . '" value="' . esc_attr( (string) get_post_meta( $id, Requests::META_CLOSED_NOTE, true ) ) . '">'
			. '<p class="rtr-small">' . esc_html__( 'Optional. Shown after the reason on a closed request.', 'riviantrackr-requests' ) . '</p>'
			. '<label for="rtr-mod-official">' . esc_html__( 'Reply from RivianTrackr', 'riviantrackr-requests' ) . '</label>'
			. '<textarea id="rtr-mod-official" name="official" class="rtr-field" rows="3" maxlength="' . esc_attr( (string) Requests::OFFICIAL_MAX ) . '">' . esc_textarea( (string) get_post_meta( $id, Requests::META_OFFICIAL, true ) ) . '</textarea>'
			. '<p class="rtr-small">' . esc_html__( 'Optional. Shown under the request as “From RivianTrackr”.', 'riviantrackr-requests' ) . '</p>'
			. ( current_user_can( 'delete_others_posts' )
				? '<div class="rtr-mod__delete"><button type="button" class="rtr-btn rtr-btn--danger" data-rtr-delete="' . esc_attr( (string) $id ) . '" data-confirm="' . esc_attr__( 'Delete this request? Its votes and comments go with it. You can restore it from the trash in wp-admin.', 'riviantrackr-requests' ) . '">' . esc_html__( 'Delete request', 'riviantrackr-requests' ) . '</button></div>'
				: '' );
	}

	/** Why a request was closed, as plain text for its board row: what it was merged into, or the reason, then the note. */
	public static function closed_summary( int $id ): string {
		$dupe_of = (int) get_post_meta( $id, Requests::META_DUPE_OF, true );
		$line    = $dupe_of > 0 && 'publish' === get_post_status( $dupe_of )
			/* translators: %s: title of the request it was merged into */
			? sprintf( __( 'Merged into “%s”.', 'riviantrackr-requests' ), get_the_title( $dupe_of ) )
			: self::closed_text( (string) get_post_meta( $id, '_rtr_closed_reason', true ) );
		$note    = (string) get_post_meta( $id, Requests::META_CLOSED_NOTE, true );
		return '' !== $note ? $line . ' ' . $note : $line;
	}

	public static function closed_text( string $reason ): string {
		return match ( $reason ) {
			'fixed'     => __( 'Closed. Rivian solved this another way.', 'riviantrackr-requests' ),
			'off_topic' => __( 'Closed as off topic for this board.', 'riviantrackr-requests' ),
			'hardware'  => __( 'Closed. This board is for software, and this asks for a hardware change.', 'riviantrackr-requests' ),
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
