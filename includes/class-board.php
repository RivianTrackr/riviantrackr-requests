<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * [riviantrackr_requests]: the board. Every published request is in the
 * HTML, so search, tabs and chips work without another request and the
 * page caches whole. Votes, "my votes" and the post form's vehicle list
 * arrive after load from rtr_state.
 */
final class Board {

	public const HANDLE = 'riviantrackr-requests';

	public function __construct( private Settings $settings ) {}

	public function register_hooks(): void {
		add_shortcode( 'riviantrackr_requests', [ $this, 'render' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'register_assets' ] );
		add_filter( 'blocksy:hero:custom-source', [ $this, 'no_hero' ] );
	}

	/** The board prints its own header, so the theme's page title goes. */
	public function no_hero( $source ) {
		$post = get_post();
		if ( is_page() && $post instanceof \WP_Post && has_shortcode( (string) $post->post_content, 'riviantrackr_requests' ) ) {
			return false;
		}
		return $source;
	}

	/**
	 * Header counts: open requests (everything but closed), planned
	 * (Planned or in early access) and shipped. Pure.
	 *
	 * @param string[] $statuses One status per published request.
	 * @return array{requests:int,planned:int,shipped:int}
	 */
	public static function counts( array $statuses ): array {
		$out = [
			'requests' => 0,
			'planned'  => 0,
			'shipped'  => 0,
		];
		foreach ( $statuses as $status ) {
			if ( 'closed' !== $status ) {
				++$out['requests'];
			}
			if ( in_array( $status, [ 'planned', 'early' ], true ) ) {
				++$out['planned'];
			} elseif ( 'shipped' === $status ) {
				++$out['shipped'];
			}
		}
		return $out;
	}

	public function register_assets(): void {
		// The file time keeps browsers and Cloudflare from serving old assets after a fix within one version.
		$ver = static fn( string $file ): string => RTR_VERSION . '.' . (string) (int) @filemtime( RTR_DIR . 'assets/' . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing file falls back to 0.
		wp_register_style( self::HANDLE, RTR_URL . 'assets/requests.css', [], $ver( 'requests.css' ) );
		wp_register_script( self::HANDLE, RTR_URL . 'assets/requests.js', [], $ver( 'requests.js' ), [ 'in_footer' => true, 'strategy' => 'defer' ] );
	}

	public static function enqueue(): void {
		wp_enqueue_style( self::HANDLE );
		wp_enqueue_script( self::HANDLE );
	}

	/** Attributes the script reads, the same for every visitor. */
	public function config_attrs(): string {
		$attrs = [
			'data-rtr-ajax'   => admin_url( 'admin-ajax.php' ),
			'data-rtr-rest'   => rest_url( RTR_REST_NAMESPACE . '/' ),
			'data-rtr-login'  => wp_login_url(),
			'data-rtr-signup' => (string) wp_registration_url(),
		];
		$out = '';
		foreach ( $attrs as $name => $value ) {
			$out .= ' ' . $name . '="' . esc_url( $value ) . '"';
		}
		return $out;
	}

	/** @return \WP_Post[] */
	private static function published(): array {
		return get_posts(
			[
				'post_type'      => PostType::TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1000,
				'no_found_rows'  => true,
				'meta_key'       => Requests::META_VOTES, // phpcs:ignore WordPress.DB.SlowDBQuery
				'orderby'        => [
					'meta_value_num' => 'DESC',
					'date'           => 'DESC',
				],
			]
		);
	}

	public function render(): string {
		self::enqueue();
		$posts  = self::published();
		$recent = Votes::recent( time() - self::TRENDING_DAYS * DAY_IN_SECONDS );
		$counts = self::counts( array_map( static fn( \WP_Post $p ): string => Requests::status( (int) $p->ID ), $posts ) );
		$labels = [
			/* translators: %s: number of requests */
			'requests' => _n( 'request', 'requests', $counts['requests'], 'riviantrackr-requests' ),
			'planned'  => __( 'planned', 'riviantrackr-requests' ),
			'shipped'  => __( 'shipped', 'riviantrackr-requests' ),
		];
		ob_start();
		?>
		<div class="rtr rtr-page" data-rtr-board<?php echo $this->config_attrs(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?>>
			<header class="rtr-hero">
				<div class="rtr-hero__text">
					<h1 class="rtr-hero__title"><?php esc_html_e( 'Owner requests', 'riviantrackr-requests' ); ?></h1>
					<p class="rtr-hero__lede"><?php esc_html_e( 'Vote on the Rivian fixes and features owners want most. We check every release against this list.', 'riviantrackr-requests' ); ?></p>
					<p class="rtr-hero__stats">
						<?php foreach ( $counts as $key => $n ) : ?>
							<span><strong><?php echo esc_html( number_format_i18n( $n ) ); ?></strong> <?php echo esc_html( $labels[ $key ] ); ?></span>
						<?php endforeach; ?>
					</p>
				</div>
				<button type="button" class="rtr-btn" data-rtr-open><?php esc_html_e( 'Post a request', 'riviantrackr-requests' ); ?></button>
			</header>

			<?php echo $this->form(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>

			<div class="rtr-board">

			<div class="rtr-search">
				<label class="rtr-vh" for="rtr-q"><?php esc_html_e( 'Search requests', 'riviantrackr-requests' ); ?></label>
				<input type="search" id="rtr-q" class="rtr-field" placeholder="<?php esc_attr_e( 'Search requests', 'riviantrackr-requests' ); ?>" autocomplete="off" data-rtr-q>
			</div>
			<div class="rtr-bar">
				<div class="rtr-seg" role="group" aria-label="<?php esc_attr_e( 'Show', 'riviantrackr-requests' ); ?>">
					<button type="button" aria-pressed="true" data-rtr-tab="top"><?php esc_html_e( 'Top', 'riviantrackr-requests' ); ?></button>
					<button type="button" aria-pressed="false" data-rtr-tab="trending"><?php esc_html_e( 'Trending', 'riviantrackr-requests' ); ?></button>
					<button type="button" aria-pressed="false" data-rtr-tab="new"><?php esc_html_e( 'New', 'riviantrackr-requests' ); ?></button>
					<button type="button" aria-pressed="false" data-rtr-tab="planned"><?php esc_html_e( 'Planned', 'riviantrackr-requests' ); ?></button>
					<button type="button" aria-pressed="false" data-rtr-tab="shipped"><?php esc_html_e( 'Shipped', 'riviantrackr-requests' ); ?></button>
				</div>
				<div class="rtr-chips" role="group" aria-label="<?php esc_attr_e( 'Type', 'riviantrackr-requests' ); ?>">
					<button type="button" aria-pressed="false" data-rtr-type="bug"><?php esc_html_e( 'Bugs', 'riviantrackr-requests' ); ?></button>
					<button type="button" aria-pressed="false" data-rtr-type="wish"><?php esc_html_e( 'Wishes', 'riviantrackr-requests' ); ?></button>
					<span class="rtr-vsel">
						<select data-rtr-vehicle aria-label="<?php esc_attr_e( 'Vehicle', 'riviantrackr-requests' ); ?>">
							<option value=""><?php esc_html_e( 'All vehicles', 'riviantrackr-requests' ); ?></option>
							<?php foreach ( Requests::VEHICLES as $model ) : ?>
								<option value="<?php echo esc_attr( $model ); ?>"><?php echo esc_html( $model ); ?></option>
							<?php endforeach; ?>
						</select>
					</span>
				</div>
			</div>

			<ol class="rtr-rows" data-rtr-rows>
				<?php
				foreach ( $posts as $post ) {
					if ( 'closed' === Requests::status( (int) $post->ID ) ) {
						continue; // Closed requests keep their page, which says why, but leave the board.
					}
					echo self::row( (int) $post->ID, $recent[ (int) $post->ID ] ?? 0 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside.
				}
				?>
			</ol>
			<div class="rtr-more" data-rtr-more hidden>
				<?php /* translators: %d: how many more requests the button shows */ ?>
				<button type="button" data-label="<?php esc_attr_e( 'Show %d more', 'riviantrackr-requests' ); ?>"><?php esc_html_e( 'Show more', 'riviantrackr-requests' ); ?></button>
			</div>
			<p class="rtr-empty" data-rtr-empty<?php echo [] === $posts ? '' : ' hidden'; ?>>
				<span data-rtr-empty-for="open"><?php esc_html_e( 'Nothing here yet. Be the first to post one.', 'riviantrackr-requests' ); ?></span>
				<span data-rtr-empty-for="shipped" hidden><?php esc_html_e( 'Nothing has shipped yet. Requests show here once a release brings them.', 'riviantrackr-requests' ); ?></span>
				<span data-rtr-empty-for="trending" hidden><?php esc_html_e( 'Nothing has picked up votes lately.', 'riviantrackr-requests' ); ?></span>
				<span data-rtr-empty-for="planned" hidden><?php esc_html_e( 'Nothing is planned yet. Requests show here once Rivian says they’re coming.', 'riviantrackr-requests' ); ?></span>
			</p>

			<div class="rtr-foot">
				<span><?php esc_html_e( 'Not affiliated with Rivian. Planned shows its source when we have one.', 'riviantrackr-requests' ); ?></span>
				<a href="<?php echo esc_url( $this->settings->whats_new_url() ); ?>" data-rtr-wn data-version="<?php echo esc_attr( WhatsNew::latest_version() ); ?>"><?php esc_html_e( 'What’s new', 'riviantrackr-requests' ); ?><span class="rtr-wn-dot" hidden><span class="rtr-sr"><?php esc_html_e( 'New updates', 'riviantrackr-requests' ); ?></span></span></a>
			</div>

			</div>

			<?php echo WhatsNew::dialog_html( $this->settings->whats_new_url() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>

			<?php echo self::sign_in_dialog(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>
			<p class="rtr-toast" role="status" aria-live="polite" data-rtr-toast hidden></p>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/** Trending counts member votes from the last this many days. */
	public const TRENDING_DAYS = 21;

	/** One row of the list. $trend is its votes in the last TRENDING_DAYS. */
	public static function row( int $id, int $trend = 0 ): string {
		$v    = Requests::view( $id );
		$done = Requests::is_done( $v['status'] );
		// A closed row says why (merged into another request, or the reason) in place of its details.
		$desc = 'closed' === $v['status'] ? Single::closed_summary( $id ) : Requests::excerpt( (string) get_post_field( 'post_content', $id ), 160 );
		$text = mb_strtolower( $v['title'] . ' ' . Requests::excerpt( (string) get_post_field( 'post_content', $id ), 400 ) );
		ob_start();
		?>
		<li class="rtr-row" data-id="<?php echo esc_attr( (string) $id ); ?>" data-type="<?php echo esc_attr( $v['type'] ); ?>" data-vehicle="<?php echo esc_attr( str_replace( ', ', ' ', Requests::vehicles( (string) get_post_meta( $id, Requests::META_VEHICLE, true ) ) ) ); ?>" data-status="<?php echo esc_attr( $v['status'] ); ?>" data-votes="<?php echo esc_attr( (string) $v['votes'] ); ?>" data-trend="<?php echo esc_attr( (string) $trend ); ?>" data-date="<?php echo esc_attr( $v['date'] ); ?>" data-text="<?php echo esc_attr( $text ); ?>"<?php echo $done ? ' hidden' : ''; ?>>
			<?php echo self::vote_button( $id, $v['title'], $v['votes'], $done ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>
			<div class="rtr-row__main">
				<a class="rtr-row__title" href="<?php echo esc_url( $v['url'] ); ?>"><?php echo esc_html( $v['title'] ); ?></a>
				<?php if ( '' !== $desc ) : ?>
					<p class="rtr-row__desc"><?php echo esc_html( $desc ); ?></p>
				<?php endif; ?>
				<div class="rtr-meta">
					<?php echo self::tags( $v ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>
					<?php if ( __( 'All models', 'riviantrackr-requests' ) !== $v['vehicle'] ) : // Rows name models only when a request is limited to some. ?>
						<span><?php echo esc_html( $v['vehicle'] ); ?></span>
					<?php endif; ?>
					<?php if ( $v['comments'] > 0 ) : ?>
						<?php /* translators: %d: number of comments */ ?>
						<span><?php echo esc_html( sprintf( _n( '%d comment', '%d comments', $v['comments'], 'riviantrackr-requests' ), $v['comments'] ) ); ?></span>
					<?php endif; ?>
				</div>
			</div>
		</li>
		<?php
		return (string) ob_get_clean();
	}

	public static function vote_button( int $id, string $title, int $votes, bool $done, string $extra_class = '' ): string {
		/* translators: %s: request title */
		$label = sprintf( __( 'Vote for %s', 'riviantrackr-requests' ), $title );
		return '<button type="button" class="rtr-vote' . ( '' !== $extra_class ? ' ' . esc_attr( $extra_class ) : '' ) . '" data-rtr-vote="' . esc_attr( (string) $id ) . '" aria-pressed="false" aria-label="' . esc_attr( $label ) . '"' . ( $done ? ' disabled' : '' ) . '>'
			. '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 15 6-6 6 6"/></svg>'
			. '<span data-rtr-count>' . esc_html( (string) $votes ) . '</span></button>';
	}

	/** Type and status tags, with the release link once there is one. */
	public static function tags( array $v ): string {
		$out    = '<span class="rtr-tag">' . esc_html( $v['type_label'] ) . '</span>';
		$status = esc_html( $v['status_label'] );
		$link   = Requests::status_link( $v );
		if ( '' !== $link ) {
			$status = '<a href="' . esc_url( $link ) . '">' . $status . '</a>';
		}
		if ( 'open' !== $v['status'] ) {
			$out .= '<span class="rtr-tag rtr-tag--' . esc_attr( $v['status'] ) . '">' . $status . '</span>';
		}
		return $out;
	}

	/** The post form, in the same sheet as the edit form: a dialog on wide
	 *  screens, a bottom sheet on phones. Opened by Post a request. */
	private function form(): string {
		ob_start();
		?>
		<dialog class="rtr-dialog rtr-sheet" data-rtr-post-dialog aria-labelledby="rtr-post-title">
			<div class="rtr-sheet__head">
				<h2 id="rtr-post-title" class="rtr-sheet__title"><?php esc_html_e( 'Post a request', 'riviantrackr-requests' ); ?></h2>
				<button type="button" class="rtr-sheet__close" data-rtr-close aria-label="<?php esc_attr_e( 'Close', 'riviantrackr-requests' ); ?>"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
			</div>
			<div class="rtr-sheet__body">
		<form class="rtr-form" data-rtr-form novalidate>
			<fieldset class="rtr-pick">
				<legend><?php esc_html_e( 'Type', 'riviantrackr-requests' ); ?></legend>
				<div class="rtr-pick__opts">
					<label><input type="radio" name="type" value="bug"> <span><?php esc_html_e( 'Bug', 'riviantrackr-requests' ); ?></span></label>
					<label><input type="radio" name="type" value="wish" checked> <span><?php esc_html_e( 'Wish', 'riviantrackr-requests' ); ?></span></label>
				</div>
			</fieldset>
			<label for="rtr-title"><?php esc_html_e( 'Title', 'riviantrackr-requests' ); ?></label>
			<input id="rtr-title" name="title" class="rtr-field" maxlength="<?php echo esc_attr( (string) Rest::TITLE_MAX ); ?>" data-min="<?php echo esc_attr( (string) Rest::TITLE_MIN ); ?>" required placeholder="<?php esc_attr_e( 'Set a charge limit for each saved location', 'riviantrackr-requests' ); ?>">
			<label for="rtr-details"><?php esc_html_e( 'Details', 'riviantrackr-requests' ); ?></label>
			<textarea id="rtr-details" name="details" class="rtr-field" rows="4" maxlength="<?php echo esc_attr( (string) Rest::DETAILS_MAX ); ?>" data-min="<?php echo esc_attr( (string) Rest::DETAILS_MIN ); ?>" required placeholder="<?php esc_attr_e( 'What happens, or what you want, and why it matters.', 'riviantrackr-requests' ); ?>"></textarea>
			<?php echo Requests::vehicle_field(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>

			<div class="rtr-sim" data-rtr-sim hidden>
				<p class="rtr-sim__head" data-rtr-sim-head></p>
				<div data-rtr-sim-list></div>
				<div class="rtr-sim__foot">
					<span data-rtr-sim-by></span>
					<button type="button" class="rtr-btn rtr-btn--ghost" data-rtr-different><?php esc_html_e( 'Mine is different', 'riviantrackr-requests' ); ?></button>
				</div>
			</div>

			<p class="rtr-msg" data-rtr-msg role="alert" hidden></p>
			<div class="rtr-actions">
				<button type="submit" class="rtr-btn" data-rtr-submit><?php esc_html_e( 'Continue', 'riviantrackr-requests' ); ?></button>
				<button type="button" class="rtr-btn rtr-btn--ghost" data-rtr-cancel><?php esc_html_e( 'Cancel', 'riviantrackr-requests' ); ?></button>
			</div>
			<p class="rtr-small"><?php esc_html_e( 'Every request is checked by hand before it shows, usually within a day.', 'riviantrackr-requests' ); ?></p>

			<template data-rtr-t="checking"><?php esc_html_e( 'Checking the board…', 'riviantrackr-requests' ); ?></template>
			<template data-rtr-t="same"><?php esc_html_e( 'This looks like a request already on the board', 'riviantrackr-requests' ); ?></template>
			<template data-rtr-t="related"><?php esc_html_e( 'These might be related', 'riviantrackr-requests' ); ?></template>
			<template data-rtr-t="claude"><?php esc_html_e( 'Checked by Claude', 'riviantrackr-requests' ); ?></template>
			<template data-rtr-t="keywords"><?php esc_html_e( 'Matched by wording', 'riviantrackr-requests' ); ?></template>
			<template data-rtr-t="instead"><?php esc_html_e( 'Vote instead', 'riviantrackr-requests' ); ?></template>
			<template data-rtr-t="note"><?php esc_html_e( 'Add your details to it as a comment', 'riviantrackr-requests' ); ?></template>
			<template data-rtr-t="voted"><?php esc_html_e( 'Voted. Thanks.', 'riviantrackr-requests' ); ?></template>
			<template data-rtr-t="held"><?php esc_html_e( 'Thanks. It shows on the board once it’s been looked at, usually within a day.', 'riviantrackr-requests' ); ?></template>
			<template data-rtr-t="short-title"><?php esc_html_e( 'Give it a title of at least 10 characters.', 'riviantrackr-requests' ); ?></template>
			<template data-rtr-t="short-details"><?php esc_html_e( 'Add a sentence or two so others know what you mean.', 'riviantrackr-requests' ); ?></template>
			<template data-rtr-t="error"><?php esc_html_e( 'Something went wrong. Try again in a minute.', 'riviantrackr-requests' ); ?></template>
		</form>
			</div>
		</dialog>
		<?php
		return (string) ob_get_clean();
	}

	/** Shown when a signed-out reader taps Vote or Post. */
	public static function sign_in_dialog(): string {
		ob_start();
		?>
		<dialog class="rtr-dialog" data-rtr-dialog aria-labelledby="rtr-dialog-title">
			<h2 id="rtr-dialog-title" class="rtr-dialog__title" data-rtr-dialog-title><?php esc_html_e( 'Sign in to vote', 'riviantrackr-requests' ); ?></h2>
			<p><?php esc_html_e( 'Voting and posting take a free RivianTrackr account. It keeps the board free of spam, and you’ll hear when something you voted for ships.', 'riviantrackr-requests' ); ?></p>
			<div class="rtr-actions">
				<a class="rtr-btn" href="#" data-rtr-signin><?php esc_html_e( 'Sign in', 'riviantrackr-requests' ); ?></a>
				<a class="rtr-btn rtr-btn--ghost" href="#" data-rtr-join><?php esc_html_e( 'Create a free account', 'riviantrackr-requests' ); ?></a>
			</div>
			<button type="button" class="rtr-dialog__close" data-rtr-close aria-label="<?php esc_attr_e( 'Close', 'riviantrackr-requests' ); ?>">
				<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
			</button>
			<template data-rtr-t="post-title"><?php esc_html_e( 'Sign in to post', 'riviantrackr-requests' ); ?></template>
		</dialog>
		<?php
		return (string) ob_get_clean();
	}
}
