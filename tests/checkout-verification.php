<?php
/**
 * Self-check of the checkout with the real cart, session and checkout classes, no WordPress needed.
 * Run: php tests/checkout-verification.php
 */
if ( PHP_SAPI !== 'cli' ) {
	exit;
}
define( 'ABSPATH', __DIR__ );
define( 'HOUR_IN_SECONDS', 3600 );

// Error, so the checkout does not catch it: the real wp_send_json() exits
class Json_Sent extends Error {}
class DN_Helpper {
	public static function DN_sanitize_params_submitted( $value ) {
		return is_array( $value ) ? array_map( array( __CLASS__, __FUNCTION__ ), $value ) : ( is_string( $value ) ? trim( $value ) : $value );
	}
}
class DN_Product_Campaign {}
class DN_Campaign {
	public $type = 'flexible';
	public $id;
	public static function instance( $post ) {
		$campaign     = new self();
		$campaign->id = $post->ID;
		return $campaign;
	}
}
class DN_Donor {
	public static function instance() {
		return new self();
	}
	public function create_donor() {
		return 3;
	}
}
class DN_Donate {
	public static $all = array();
	public $id;
	public $total;
	public $type;
	public $items = array();
	public static function instance( $id = null ) {
		return $id ? self::$all[ $id ] : new self();
	}
	public function create_donate() {
		$this->id               = 100 + count( self::$all );
		$this->total            = FP()->cart->cart_total;
		self::$all[ $this->id ] = $this;
		return $this->id;
	}
	public function update_meta( $key, $value ) {
		$this->$key = $value;
	}
	public function add_donate_item( $campaign_id, $title, $total ) {
		$this->items[ $campaign_id ] = $total;
	}
}
class Gateway_Stub {
	public function process( $donate ) {
		return array( 'status' => 'success', 'donate' => $donate );
	}
}
class Settings_Stub {
	public function get( $key, $default = null ) {
		return 'term_condition' === $key ? 'no' : $default;
	}
}

$deleted = array();
$notices = array();
function FP() {
	static $fp;
	return $fp ??= (object) array( 'settings' => (object) array( 'checkout' => new Settings_Stub() ) );
}
function __( $text ) {
	return $text; }
function add_action() {}
function do_action() {}
function apply_filters( $hook, $value ) {
	return $value; }
function sanitize_text_field( $s ) {
	return trim( $s ); }
function wp_unslash( $value ) {
	return stripslashes( $value ); }
function wp_salt() {
	return 'salt'; }
function wp_json_encode( $data ) {
	return json_encode( $data ); }
function wp_parse_args( $args, $defaults ) {
	return array_merge( $defaults, $args ); }
function wp_verify_nonce() {
	return true; }
function is_wp_error() {
	return false; }
function is_email() {
	return true; }
function get_the_title() {
	return ''; }
function get_post( $id ) {
	return in_array( (int) $id, $GLOBALS['deleted'], true ) ? null : (object) array( 'ID' => (int) $id, 'post_type' => 'dn_campaign' ); }
function donate_get_currency() {
	return 'USD'; }
function donate_campaign_is_allow_donate() {
	return true; }
function donate_redirect_url() {
	return ''; }
function fundpress_payments_enable() {
	return array( 'stub' => new Gateway_Stub() ); }
function fundpress_is_ajax_request() {
	return true; }
function donate_add_notice( $type, $message ) {
	$GLOBALS['notices'][] = $message; }
function donate_has_notice() {
	return (bool) $GLOBALS['notices']; }
function fundpress_print_notices() {}
function wp_send_json( $data ) {
	$GLOBALS['sent'] = $data;
	throw new Json_Sent();
}
function donate_setcookie( $name, $value, $expire ) {
	if ( $expire < time() ) {
		unset( $GLOBALS['browser'][ $name ] );
	} else {
		$GLOBALS['browser'][ $name ] = $value;
	}
}

require __DIR__ . '/../inc/class-dn-sessions.php';
require __DIR__ . '/../inc/class-dn-cart.php';
require __DIR__ . '/../inc/class-dn-checkout.php';

$browser = array();
$failed  = 0;
function check( $name, $expected, $actual ) {
	global $failed;
	$ok      = $expected === $actual;
	$failed += $ok ? 0 : 1;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $name . ( $ok ? '' : ': ' . var_export( $actual, true ) ) . "\n";
}
// a new page load: only the browser cookies survive, WordPress adds slashes to them
function new_request() {
	global $browser, $notices;
	$_SESSION                = array();
	$_COOKIE                 = array_map( 'addslashes', $browser );
	$notices                 = array();
	DN_Sessions::$_instance  = null;
	FP()->cart               = new DN_Cart();
}
function submit( $post ) {
	global $sent;
	new_request();
	$_POST = $post + array( 'thimpress_donate_nonce' => 'x' );
	$sent  = null;
	try {
		( new DN_Checkout() )->process_checkout();
	} catch ( Json_Sent $e ) {
		// response sent
	}
	return $sent;
}
$pay = array( 'payment_process' => 1, 'payment_method' => 'stub', 'first_name' => 'a', 'last_name' => 'b', 'email' => 'a@b.c', 'phone' => '1', 'address' => 'x' );

submit( array( 'campaign_id' => 1, 'donate_input_amount' => '10' ) );
new_request();
check( 'cart survives a page load', 10.0, FP()->cart->cart_total );

submit( array( 'campaign_id' => 2, 'donate_input_amount' => '5' ) );
$first = submit( $pay )['donate'];
check( 'cart checkout total', 15.0, $first->total );
check( 'cart checkout items', array( 1 => 10.0, 2 => 5.0 ), $first->items );

$second = submit( $pay )['donate'];
check( 'second checkout makes a new donation', true, $second->id !== $first->id );

submit( array( 'campaign_id' => 1, 'donate_input_amount' => '10000' ) );
submit( $pay );
check( 'first donation keeps its total', 15.0, $first->total );

$lightbox = submit( $pay + array( 'campaign_id' => 3, 'donate_input_amount' => '7' ) )['donate'];
check( 'lightbox pays only for itself', array( 3 => 7.0 ), $lightbox->items );
check( 'lightbox total', 7.0, $lightbox->total );
check( 'donate system total', 9.0, submit( $pay + array( 'donate_system' => 1, 'donate_input_amount' => '9' ) )['donate']->total );

foreach ( array( '-5', '0', 'abc', '' ) as $amount ) {
	check( "amount '$amount' rejected", 'failed', submit( $pay + array( 'campaign_id' => 1, 'donate_input_amount' => $amount ) )['status'] );
	check( "system amount '$amount' rejected", 'failed', submit( $pay + array( 'donate_system' => 1, 'donate_input_amount' => $amount ) )['status'] );
}

// negative item that is already in the cart
new_request();
FP()->cart->add_to_cart( 1, array(), 1, 10000 );
FP()->cart->add_to_cart( 2, array(), 1, -9999 );
check( 'negative cart item rejected', 'failed', submit( $pay )['status'] );

// one removed item keeps the others
new_request();
FP()->cart->remove_cart_item( array_keys( FP()->cart->cart_contents )[1] );
new_request();
check( 'removed item keeps the others', 10000.0, FP()->cart->cart_total );

$good = $browser;
$browser['thimpress_donate_cart'] = str_replace( '10000', '99999', $browser['thimpress_donate_cart'] );
new_request();
check( 'changed cookie ignored', true, FP()->cart->is_empty() );
$browser = array( 'thimpress_donate_cart' => '{"a":{"campaign_id":1,"amount":5}}' );
new_request();
check( 'unsigned cookie ignored', true, FP()->cart->is_empty() );

$browser = $good;
$deleted = array( 1 );
new_request();
check( 'deleted campaign skipped', true, FP()->cart->is_empty() );
$deleted = array();

new_request();
FP()->cart->remove_cart();
check( 'cart empty after remove', true, FP()->cart->is_empty() );
new_request();
check( 'cart empty on next page', true, FP()->cart->is_empty() );

exit( $failed ? 1 : 0 );
