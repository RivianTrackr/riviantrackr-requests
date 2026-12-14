<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A Requests tab on the passkeys account page: what the member posted, what
 * they voted for, and the one email setting. Does nothing when that plugin
 * is inactive.
 */
final class AccountTab {

	public function __construct( private Settings $settings ) {}

	public function register_hooks(): void {
		add_filter( 'riviantrackr_passkeys_account_tabs', [ $this, 'add_tab' ], 20, 2 );
		add_action( 'admin_post_rtr_email_pref', [ $this, 'save_pref' ] );
	}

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
		$email_on   = ! get_user_meta( $user->ID, Notifier::OPT_OUT_META, true );

		ob_start();
		?>
		<h3 class="rtpk-account__title"><?php esc_html_e( 'Owner requests', 'riviantrackr-requests' ); ?></h3>
		<p class="rtpk-account__desc">
			<?php esc_html_e( 'What you posted and voted for on the board.', 'riviantrackr-requests' ); ?>
			<a href="<?php echo esc_url( $this->settings->board_url() ); ?>"><?php esc_html_e( 'Open the board', 'riviantrackr-requests' ); ?></a>
		</p>

		<div class="rtr rtpk-account__block rtpk-account__card">
			<h4 class="rtpk-account__subtitle"><?php esc_html_e( 'You posted', 'riviantrackr-requests' ); ?></h4>
			<?php echo self::list( $posted_ids, __( 'Nothing yet.', 'riviantrackr-requests' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>
		</div>

		<div class="rtr rtpk-account__block rtpk-account__card">
			<h4 class="rtpk-account__subtitle"><?php esc_html_e( 'You voted for', 'riviantrackr-requests' ); ?></h4>
			<?php echo self::list( $voted, __( 'No votes yet.', 'riviantrackr-requests' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?>
		</div>

		<form class="rtr rtpk-account__block rtpk-account__card" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="rtr_email_pref">
			<?php wp_nonce_field( 'rtr_email_pref' ); ?>
			<label class="rtr-check" style="border:0;padding:0">
				<input type="checkbox" name="email_on" value="1"<?php checked( $email_on ); ?>>
				<span><?php esc_html_e( 'Email me once when something I posted or voted for ships', 'riviantrackr-requests' ); ?></span>
			</label>
			<div class="rtr-actions"><button type="submit" class="rtr-btn rtr-btn--ghost"><?php esc_html_e( 'Save', 'riviantrackr-requests' ); ?></button></div>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/** @param int[] $ids Request IDs. */
	private static function list( array $ids, string $empty ): string {
		if ( [] === $ids ) {
			return '<p class="rtr-small">' . esc_html( $empty ) . '</p>';
		}
		$html = '<ul class="rtr-acct-list">';
		foreach ( $ids as $id ) {
			$v       = Requests::view( $id );
			$pending = 'pending' === get_post_status( $id );
			$html   .= '<li>';
			$html   .= $pending ? '<span>' . esc_html( $v['title'] ) . '</span>' : '<a href="' . esc_url( $v['url'] ) . '">' . esc_html( $v['title'] ) . '</a>';
			$html   .= '<span class="rtr-meta" style="margin:0">';
			$html   .= $pending ? '<span class="rtr-tag">' . esc_html__( 'Waiting for a look', 'riviantrackr-requests' ) . '</span>' : Board::tags( $v );
			/* translators: %d: number of votes */
			$html .= '<span>' . esc_html( sprintf( _n( '%d vote', '%d votes', $v['votes'], 'riviantrackr-requests' ), $v['votes'] ) ) . '</span>';
			$html .= '</span></li>';
		}
		return $html . '</ul>';
	}

	public function save_pref(): void {
		if ( ! is_user_logged_in() || ! check_admin_referer( 'rtr_email_pref' ) ) {
			wp_die( esc_html__( 'Sign in first.', 'riviantrackr-requests' ), 403 );
		}
		$user_id = get_current_user_id();
		if ( empty( $_POST['email_on'] ) ) {
			update_user_meta( $user_id, Notifier::OPT_OUT_META, 1 );
		} else {
			delete_user_meta( $user_id, Notifier::OPT_OUT_META );
		}
		wp_safe_redirect( Settings::account_url() . '#requests' );
		exit;
	}
}
