<?php
/**
 * Plugin Name: RivianTrackr Owner Requests
 * Plugin URI: https://riviantrackr.com/requests/
 * Description: A board where members post Rivian software bugs and feature wishes and upvote them. Claude checks new requests for duplicates and matches release notes to requests, and voters hear when something ships.
 * Version: 1.4.1
 * Author: RivianTrackr
 * Author URI: https://github.com/RivianTrackr/
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * Text Domain: riviantrackr-requests
 *
 * @package RivianTrackr_Requests
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'RTR_VERSION', '1.4.1' );
define( 'RTR_FILE', __FILE__ );
define( 'RTR_DIR', plugin_dir_path( __FILE__ ) );
define( 'RTR_URL', plugin_dir_url( __FILE__ ) );
define( 'RTR_DB_VERSION', '1' );
define( 'RTR_REST_NAMESPACE', 'riviantrackr-requests/v1' );

require_once RTR_DIR . 'includes/class-autoloader.php';
RivianTrackr\Requests\Autoloader::register( RTR_DIR . 'includes' );

register_activation_hook( __FILE__, [ RivianTrackr\Requests\Installer::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ RivianTrackr\Requests\Installer::class, 'deactivate' ] );

add_action(
	'plugins_loaded',
	static function (): void {
		RivianTrackr\Requests\Plugin::instance()->boot();
	}
);
