<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wiring. Each part registers its own hooks.
 */
final class Plugin {

	private static ?Plugin $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function boot(): void {
		Installer::maybe_upgrade();

		$settings = new Settings();
		$notifier = new Notifier( $settings );

		( new PostType() )->register_hooks();
		( new Cache( $settings ) )->register_hooks();
		$notifier->register_hooks();
		( new Board( $settings ) )->register_hooks();
		( new Single( $settings ) )->register_hooks();
		( new Rest( $settings, $notifier ) )->register_hooks();
		( new ReleaseCheck( $notifier ) )->register_hooks();
		( new NewsCheck( $notifier ) )->register_hooks();
		( new Seo() )->register_hooks();
		( new AccountTab( $settings ) )->register_hooks();
		( new WhatsNew() )->register_hooks();
		( new Duplicates( $notifier ) )->register_hooks(); // Its scan runs from cron, so not admin only.
		( new Tidy() )->register_hooks(); // Same.
		( new Summary() )->register_hooks();
		( new Digest() )->register_hooks(); // The newsletter builds its draft from cron.

		if ( is_admin() ) {
			( new Admin( $settings ) )->register_hooks();
			( new Insights() )->register_hooks();
		}
	}
}
