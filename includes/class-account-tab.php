<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A Requests tab on the passkeys account page: what the member posted, what
 * they voted for or follow, and whether their name shows. The email setting
 * is a switch on the Notifications tab (passkeys 1.16.0 and later), or a
 * form here on older versions. Does nothing when that plugin is inactive.
 */
final class AccountTab {

	public function __construct( private Settings $settings ) {}

	public function register_hooks(): void {
		add_filter( 'riviantrackr_passkeys_account_tabs', [ $this, 'add_tab' ], 20, 2 );
		add_action( 'admin_post_rtr_email_pref', [ $this, 'save_pref' ] );
		add_filter( 'riviantrackr_passkeys_notifications', [ $this, 'add_notification' ], 10, 2 );
	}

	/**
	 * Whether the passkeys plugin has a Notifications tab (1.16.0 and later),
	 * where the email setting lives instead of this tab.
	 */
	public static function has_notifications_tab(): bool {
		return class_exists( '\\RivianTrackr\\Passkeys\\Notifications' );
	}

	/**
	 * The Owner requests switch on the Notifications tab.
	 *
	 * @param array<int,array<string,mixed>> $items Notification items.
	 * @param \WP_User|null                  $user  The member.
	 * @return array<int,array<string,mixed>>
	 */
	public function add_notification( $items, $user = null ): array {
		$items = is_array( $items ) ? $items : [];
		if ( ! $user instanceof \WP_User ) {
			return $items;
		}
		$items[] = [
			'id'    => 'requests',
			'label' => __( 'Owner requests', 'riviantrackr-requests' ),
			'desc'  => __( 'When a request you posted, voted for or follow is approved, closed or ships.', 'riviantrackr-requests' ),
			'on'    => ! get_user_meta( $user->ID, Notifier::OPT_OUT_META, true ),
			'set'   => [ self::class, 'set_email' ],
			'order' => 20,
		];
		return $items;
	}

	/**
	 * Turn request emails on or off for a member.
	 */
	public static function set_email( int $user_id, bool $on ): bool {
		if ( $on ) {
			delete_user_meta( $user_id, Notifier::OPT_OUT_META );
		} else {
			update_user_meta( $user_id, Notifier::OPT_OUT_META, 1 );
		}
		return true;
	}

	/** Rows shown per section before "Show all". */
	private const SHOWN = 3;

	/**
	 * @param array<int,array<string,mixed>> $tabs Tabs in display order.
	 * @param \WP_User|null                  $user The member.
	 * @return array<int,array<string,mixed>>
	 */
	public function add_tab( $tabs, $user = null ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Filter signature.
		$tabs = is_array( $tabs ) ? $tabs : [];
		$tab  = [
			'id'     => 'requests',
			'label'  => __( 'Requests', 'riviantrackr-requests' ),
			'icon'   => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 15 6-6 6 6"/><rect x="3" y="3" width="18" height="18" rx="3"/></svg>',
			'render' => [ $this, 'render' ],
		];
		foreach ( array_values( $tabs ) as $i => $existing ) {
			if ( ( $existing['id'] ?? '' ) === 'data' ) {
				array_splice( $tabs, $i, 0, [ $tab ] );
				return array_values( $tabs );
			}
		}
		$tabs[] = $tab;
		return array_values( $tabs );
	}

	/**
	 * @param \WP_User            $user    The member.
	 * @param array<string,mixed> $context Account page context.
	 */
	public function render( \WP_User $user, array $context = [] ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Tab renderer signature.
		Board::enqueue();
		$posted = get_posts(
			[
				'post_type'      => PostType::TYPE,
				'post_status'    => [ 'publish', 'pending' ],
				'author'         => $user->ID,
				'posts_per_page' => 100,
				'no_found_rows'  => true,
			]
		);
		$posted_ids = array_map( static fn( \WP_Post $p ): int => (int) $p->ID, $posted );
		$voted      = array_values( array_diff( Votes::mine( $user->ID ), $posted_ids ) );
		$voted      = array_values( array_filter( $voted, static fn( int $id ): bool => 'publish' === get_post_status( $id ) ) );
		// Everything they follow that is still open, newest follow first.
		$following  = array_values(
			array_filter(
				array_reverse( Requests::following( $user->ID ) ),
				static fn( int $id ): bool => 'publish' === get_post_status( $id ) && ! Requests::is_done( Requests::status( $id ) )
			)
		);
		$email_on   = ! get_user_meta( $user->ID, Notifier::OPT_OUT_META, true );
		$name_on    = ! get_user_meta( $user->ID, Votes::HIDE_NAME_META, true );

		ob_start();
		?>
		<h3 class="rtpk-account__title"><?php esc_html_e( 'Your requests', 'riviantrackr-requests' ); ?></h3>
		<p class="rtpk-account__desc">
			<?php esc_html_e( 'What you posted and voted for on the Owner requests board.', 'riviantrackr-requests' ); ?>
			<a href="<?php echo esc_url( $this->settings->board_url() ); ?>"><?php esc_html_e( 'Open the board', 'riviantrackr-requests' ); ?></a>
		</p>

		<div class="rtpk-account__block rtr-acct-section">
			<h4 class="rtpk-account__subtitle"><?php esc_html_e( 'You posted', 'riviantrackr-requests' ); ?></h4>
			<?php echo self::list( $posted_ids, __( 'You have not posted a request yet.', 'riviantrackr-requests' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>
		</div>

		<div class="rtpk-account__block rtr-acct-section">
			<h4 class="rtpk-account__subtitle"><?php esc_html_e( 'You voted for', 'riviantrackr-requests' ); ?></h4>
			<?php echo self::list( $voted, __( 'You have not voted for anyone else’s request yet.', 'riviantrackr-requests' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>
		</div>

		<?php if ( [] !== $following ) : ?>
			<div class="rtpk-account__block rtr-acct-section" data-rtr-following data-rest="<?php echo esc_url( rest_url( 'riviantrackr-requests/v1/follow' ) ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>">
				<h4 class="rtpk-account__subtitle"><?php esc_html_e( 'You follow', 'riviantrackr-requests' ); ?></h4>
				<?php echo self::list( $following, '', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>
				<p class="rtpk-account__empty" data-rtr-following-empty hidden><?php esc_html_e( 'You don’t follow any requests now.', 'riviantrackr-requests' ); ?></p>
			</div>
		<?php endif; ?>

		<?php if ( self::has_notifications_tab() ) : ?>
			<?php echo \RivianTrackr\Passkeys\Notifications::manage_line( __( 'Email updates', 'riviantrackr-requests' ), $email_on ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>
		<?php else : ?>
		<form class="rtpk-account__block rtr-acct-section rtr-acct-email" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="rtr_email_pref">
			<?php wp_nonce_field( 'rtr_email_pref' ); ?>
			<h4 class="rtpk-account__subtitle"><?php esc_html_e( 'Email updates', 'riviantrackr-requests' ); ?></h4>
			<p class="rtpk-account__desc"><?php esc_html_e( 'When a request you posted is approved or closed, and when one you posted, voted for or follow ships. Nothing else.', 'riviantrackr-requests' ); ?></p>
			<label class="rtpk-garage__check rtr-acct-check">
				<input type="checkbox" name="email_on" value="1"<?php checked( $email_on ); ?>>
				<span><?php esc_html_e( 'Email me about requests I posted, voted for or follow', 'riviantrackr-requests' ); ?></span>
			</label>
			<div class="rtpk-account__actions">
				<button type="submit" class="rtpk-btn rtpk-btn--primary"><?php esc_html_e( 'Save', 'riviantrackr-requests' ); ?></button>
			</div>
		</form>
		<?php endif; ?>

		<form class="rtpk-account__block rtr-acct-section rtr-acct-email" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="rtr_email_pref">
			<input type="hidden" name="pref" value="name">
			<?php wp_nonce_field( 'rtr_email_pref' ); ?>
			<h4 class="rtpk-account__subtitle"><?php esc_html_e( 'Your name on requests', 'riviantrackr-requests' ); ?></h4>
			<p class="rtpk-account__desc"><?php esc_html_e( 'A request page names a few of the members who voted for it most recently, by first name. Turn this off and your vote still counts, without your name.', 'riviantrackr-requests' ); ?></p>
			<label class="rtpk-garage__check rtr-acct-check">
				<input type="checkbox" name="name_on" value="1"<?php checked( $name_on ); ?>>
				<span><?php esc_html_e( 'Show my first name on requests I vote for', 'riviantrackr-requests' ); ?></span>
			</label>
			<div class="rtpk-account__actions">
				<button type="submit" class="rtpk-btn rtpk-btn--primary"><?php esc_html_e( 'Save', 'riviantrackr-requests' ); ?></button>
			</div>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * One compact card of rows, each a single tap target: the vote count,
	 * the title, then status, type and models on one line.
	 *
	 * @param int[] $ids Request IDs.
	 */
	private static function list( array $ids, string $empty, bool $unfollow = false ): string {
		if ( [] === $ids ) {
			return '<p class="rtpk-account__empty">' . esc_html( $empty ) . '</p>';
		}
		$html = '<ul class="rtr-acct-list' . ( $unfollow ? ' rtr-acct-list--follow' : '' ) . '">';
		foreach ( $ids as $i => $id ) {
			$v       = Requests::view( $id );
			$pending = 'pending' === get_post_status( $id );
			$tone    = $pending ? '' : match ( $v['status'] ) {
				'shipped'        => ' rtr-acct-status--done',
				'planned', 'early' => ' rtr-acct-status--on',
				default          => '',
			};
			$meta = [ $v['type_label'] ];
			if ( __( 'All models', 'riviantrackr-requests' ) !== $v['vehicle'] ) {
				$meta[] = $v['vehicle'];
			}
			$tag   = $pending ? 'div' : 'a';
			$href  = $pending ? '' : ' href="' . esc_url( $v['url'] ) . '"';
			$html .= '<li' . ( $i >= self::SHOWN ? ' data-rtr-extra hidden' : '' ) . '><' . $tag . ' class="rtr-acct-row"' . $href . '>';
			/* translators: %d: number of votes */
			$html .= '<span class="rtr-acct-row__votes" aria-label="' . esc_attr( sprintf( _n( '%d vote', '%d votes', $v['votes'], 'riviantrackr-requests' ), $v['votes'] ) ) . '"><strong aria-hidden="true">' . esc_html( number_format_i18n( $v['votes'] ) ) . '</strong><span aria-hidden="true">' . esc_html( _n( 'vote', 'votes', $v['votes'], 'riviantrackr-requests' ) ) . '</span></span>';
			$html .= '<span class="rtr-acct-row__body"><span class="rtr-acct-row__title">' . esc_html( $v['title'] ) . '</span>';
			$html .= '<span class="rtr-acct-row__meta"><span class="rtr-acct-status' . $tone . '">' . esc_html( $pending ? __( 'Waiting for a look', 'riviantrackr-requests' ) : $v['status_label'] ) . '</span> · ' . esc_html( implode( ' · ', $meta ) ) . '</span></span>';
			if ( ! $pending ) {
				$html .= '<svg class="rtr-acct-row__go" viewBox="0 0 20 20" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m8 5 5 5-5 5"/></svg>';
			}
			$html .= '</' . $tag . '>';
			if ( $unfollow ) {
				/* translators: %s: request title */
				$html .= '<button type="button" class="rtr-acct-unfollow" data-rtr-unfollow="' . esc_attr( (string) $id ) . '" aria-label="' . esc_attr( sprintf( __( 'Unfollow %s', 'riviantrackr-requests' ), $v['title'] ) ) . '">' . esc_html__( 'Unfollow', 'riviantrackr-requests' ) . '</button>';
			}
			$html .= '</li>';
		}
		$html .= '</ul>';
		if ( count( $ids ) > self::SHOWN ) {
			$html .= '<button type="button" class="rtr-acct-more" data-rtr-more data-less="' . esc_attr__( 'Show fewer', 'riviantrackr-requests' ) . '" aria-expanded="false">'
				/* translators: %d: number of requests */
				. esc_html( sprintf( __( 'Show all %d', 'riviantrackr-requests' ), count( $ids ) ) ) . '</button>';
		}
		return $html;
	}

	public function save_pref(): void {
		if ( ! is_user_logged_in() || ! check_admin_referer( 'rtr_email_pref' ) ) {
			wp_die( esc_html__( 'Sign in first.', 'riviantrackr-requests' ), 403 );
		}
		$user_id = get_current_user_id();
		if ( 'name' === sanitize_key( wp_unslash( $_POST['pref'] ?? '' ) ) ) {
			// Purge the pages that name them now or will once this is saved.
			$voted  = Votes::mine( $user_id );
			$shown  = static fn(): array => array_filter( $voted, static fn( int $id ): bool => isset( Votes::named( $id )[ $user_id ] ) );
			$before = $shown();
			if ( empty( $_POST['name_on'] ) ) {
				update_user_meta( $user_id, Votes::HIDE_NAME_META, 1 );
			} else {
				delete_user_meta( $user_id, Votes::HIDE_NAME_META );
			}
			foreach ( array_unique( array_merge( $before, $shown() ) ) as $id ) {
				Cache::purge_post( (int) $id );
			}
		} elseif ( empty( $_POST['email_on'] ) ) {
			update_user_meta( $user_id, Notifier::OPT_OUT_META, 1 );
		} else {
			delete_user_meta( $user_id, Notifier::OPT_OUT_META );
		}
		wp_safe_redirect( Settings::account_url() . '#requests' );
		exit;
	}
}
