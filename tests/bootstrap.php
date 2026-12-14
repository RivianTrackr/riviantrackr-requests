<?php
/**
 * Minimal WordPress stubs so the pure parts of the plugin run without a
 * WordPress install.
 */

declare(strict_types=1);

define( 'ABSPATH', '/tmp/wp/' );
define( 'RTR_VERSION', '0.0.0-test' );
define( 'RTR_DIR', dirname( __DIR__ ) . '/' );
define( 'RTR_URL', 'https://riviantrackr.test/wp-content/plugins/riviantrackr-requests/' );
define( 'RTR_DB_VERSION', '1' );
define( 'RTR_REST_NAMESPACE', 'riviantrackr-requests/v1' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/includes/class-autoloader.php';
RivianTrackr\Requests\Autoloader::register( dirname( __DIR__ ) . '/includes' );

$GLOBALS['rtr_test_user_meta'] = [];

function __( $text, $domain = '' ) {
	return $text;
}
function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function _n( $single, $plural, $number, $domain = '' ) {
	return 1 === (int) $number ? $single : $plural;
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_html__( $text, $domain = '' ) {
	return esc_html( $text );
}
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function wp_strip_all_tags( $text ) {
	return trim( strip_tags( (string) $text ) );
}
function sanitize_text_field( $text ) {
	return trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $text ) ) );
}
function sanitize_textarea_field( $text ) {
	return trim( strip_tags( (string) $text ) );
}
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}
function get_user_meta( $user_id, $key = '', $single = false ) {
	return $GLOBALS['rtr_test_user_meta'][ $user_id ][ $key ] ?? '';
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( public string $code = '', public string $message = '', public $data = null ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
	}
}
