<?php
declare(strict_types=1);

namespace RivianTrackr\Requests;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Votes table, and two draft pages on first activation: the board at
 * /requests/ and its What's new page. They stay drafts until you publish
 * them, so the board can be seeded first.
 */
final class Installer {

	public const DB_OPTION = 'riviantrackr_requests_db_version';

	public static function activate(): void {
		self::install_table();
		self::create_pages();
		( new PostType() )->register();
		PostType::add_rewrites();
		flush_rewrite_rules();
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( ReleaseCheck::EVENT );
		wp_clear_scheduled_hook( NewsCheck::EVENT );
		wp_clear_scheduled_hook( Summary::EVENT );
		wp_unschedule_hook( Summary::SEND ); // Booked with arguments.
		wp_clear_scheduled_hook( Notifier::PLANNED_EVENT );
		wp_clear_scheduled_hook( Notifier::SHIPPED_EVENT );
		wp_clear_scheduled_hook( Duplicates::DAILY_EVENT );
		flush_rewrite_rules();
	}

	public static function maybe_upgrade(): void {
		if ( get_option( self::DB_OPTION ) !== RTR_DB_VERSION ) {
			self::install_table();
		}
	}

	public static function install_table(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = Votes::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				request_id bigint(20) unsigned NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				created datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY request_user (request_id,user_id),
				KEY user_id (user_id)
			) {$charset};"
		);
		update_option( self::DB_OPTION, RTR_DB_VERSION );
	}

	private static function create_pages(): void {
		$settings = new Settings();
		$board    = (int) $settings->get( 'board_page_id' );
		if ( $board <= 0 || ! get_post( $board ) ) {
			$board = (int) wp_insert_post(
				[
					'post_type'    => 'page',
					'post_status'  => 'draft',
					'post_title'   => 'Owner requests',
					'post_name'    => PostType::SLUG,
					'post_content' => '<!-- wp:shortcode -->[riviantrackr_requests]<!-- /wp:shortcode -->',
				]
			);
		}
		$whats_new = (int) $settings->get( 'whats_new_page_id' );
		if ( $board > 0 && ( $whats_new <= 0 || ! get_post( $whats_new ) ) ) {
			$whats_new = (int) wp_insert_post(
				[
					'post_type'    => 'page',
					'post_status'  => 'draft',
					'post_title'   => 'What’s new in Owner requests',
					'post_name'    => WhatsNew::SLUG,
					'post_parent'  => $board,
					'post_content' => '<!-- wp:shortcode -->[riviantrackr_requests_whats_new]<!-- /wp:shortcode -->',
				]
			);
		}
		$settings->update(
			[
				'board_page_id'     => $board,
				'whats_new_page_id' => $whats_new,
			]
		);
	}
}
