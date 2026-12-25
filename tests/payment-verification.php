<?php
/**
 * Self-check of Stripe/PayPal paid amount verification, no WordPress needed.
 * Run: php tests/payment-verification.php
 */
namespace Stripe {
	class StripeClient {
		public static $session;
		public static $created;
		public $checkout;

		public function __construct() {
			$this->checkout = (object) array( 'sessions' => $this );
		}

		public function create( $args ) {
			self::$created = $args;
			return (object) array( 'url' => 'https://stripe.test' );
		}

		public function retrieve() {
			return self::$session;
		}
	}
}

namespace {
	if ( PHP_SAPI !== 'cli' ) {
		exit;
	}
	define( 'ABSPATH', __DIR__ );
	define( 'TP_DONATE_META_DONATE', 'thimpress_donate_' );

	class Settings_Stub {
		public $values = array(
			'environment'             => 'production',
			'paypal_email'            => 'Shop@example.com',
			'stripe_live_secret_key'  => 'sk',
			'stripe_live_publish_key' => 'pk',
		);
		public function get( $key, $default = null ) {
			return $this->values[ $key ] ?? $default;
		}
	}
	class Cart_Stub {
		public function remove_cart() {}
	}
	class DN_Helpper {
		public static function DN_sanitize_params_submitted( $value ) {
			return $value;
		}
	}
	class DN_Donate {
		public static $current;
		public $id       = 7;
		public $total    = '10000';
		public $currency = 'USD';
		public $status   = 'pending';
		public $meta     = array();
		public static function instance() {
			return self::$current;
		}
		public function has_status( $status ) {
			return $this->status === $status;
		}
		public function update_status( $status ) {
			$this->status = str_replace( 'donate-', '', $status );
		}
		public function update_meta( $key, $value ) {
			$this->meta[ $key ] = $value;
		}
	}
	class Wpdb_Stub {
		public $postmeta = 'postmeta';
		public $used     = array();
		public function prepare( $sql, $key, $value ) {
			return $value;
		}
		public function get_var( $value ) {
			return in_array( $value, $this->used, true ) ? 1 : null;
		}
	}

	function FP() {
		static $fp;
		return $fp ??= (object) array(
			'settings' => (object) array( 'checkout' => new Settings_Stub() ),
			'cart'     => new Cart_Stub(),
		);
	}
	function __( $text ) {
		return $text; }
	function add_action() {}
	function add_filter() {}
	function is_admin() {
		return true; }
	function absint( $n ) {
		return abs( (int) $n ); }
	function sanitize_text_field( $s ) {
		return trim( $s ); }
	function wp_parse_args( $args, $defaults ) {
		return array_merge( $defaults, $args ); }
	function get_post_type( $id ) {
		return 7 === (int) $id ? 'dn_donate' : false; }
	function donate_get_currency() {
		return 'USD'; }
	function donate_get_thankyou_link() {
		return ''; }
	function donate_checkout_url() {
		return ''; }
	function add_query_arg() {
		return ''; }
	function is_wp_error() {
		return false; }
	function wp_remote_retrieve_response_code() {
		return 200; }
	function wp_remote_retrieve_body( $response ) {
		return $response; }
	function wp_safe_remote_post( $url, $params ) {
		// like PayPal: only the environment that sent the message verifies it
		$sandbox = ! empty( $params['body']['test_ipn'] );
		return $params['body']['cmd'] === '_notify-validate' && $sandbox === ( strpos( $url, 'sandbox' ) !== false ) ? 'VERIFIED' : 'INVALID';
	}

	require __DIR__ . '/../inc/abstracts/class-dn-abstract-payments.php';
	require __DIR__ . '/../inc/gateways/paypal/class-dn-payment-paypal.php';
	require __DIR__ . '/../inc/gateways/stripe/class-dn-payment-stripe.php';

	$wpdb   = new Wpdb_Stub();
	$failed = 0;
	function check( $name, $expected, $actual ) {
		global $failed;
		$ok      = $expected === $actual;
		$failed += $ok ? 0 : 1;
		echo ( $ok ? 'ok   ' : 'FAIL ' ) . $name . ( $ok ? '' : ': ' . var_export( $actual, true ) ) . "\n";
	}

	// PayPal
	$paypal = new DN_Payment_Paypal();
	function ipn( $args = array(), $donate = array() ) {
		global $paypal;
		DN_Donate::$current = new DN_Donate();
		foreach ( $donate as $key => $value ) {
			DN_Donate::$current->$key = $value;
		}
		$_POST = array_map(
			'addslashes',
			$args + array(
				'txn_type'       => 'web_accept',
				'txn_id'         => 'T1',
				'payment_status' => 'Completed',
				'custom'         => '{"donate_id":7}',
				'business'       => 'shop@example.com',
				'receiver_email' => 'primary@example.com',
				'mc_gross'       => '10000.00',
				'mc_currency'    => 'USD',
			)
		);
		$paypal->verify();
		return DN_Donate::$current->status;
	}
	check( 'paypal full payment', 'completed', ipn() );
	check( 'paypal transaction stored', 'T1', DN_Donate::$current->meta['transaction_id'] );
	check( 'paypal float total', 'completed', ipn( array( 'mc_gross' => '0.30' ), array( 'total' => 0.1 + 0.2 ) ) );
	check( 'paypal underpaid', 'processing', ipn( array( 'mc_gross' => '1.00' ) ) );
	check( 'paypal other currency', 'processing', ipn( array( 'mc_currency' => 'JPY' ) ) );
	check( 'paypal pending', 'processing', ipn( array( 'payment_status' => 'Pending' ) ) );
	check( 'paypal pending then completed', 'completed', ipn( array(), array( 'status' => 'processing' ) ) );
	check( 'paypal other receiver', 'pending', ipn( array( 'business' => 'evil@example.com', 'receiver_email' => 'evil@example.com' ) ) );
	check( 'paypal sandbox IPN on production', 'pending', ipn( array( 'test_ipn' => '1' ) ) );
	check( 'paypal cmd override', 'completed', ipn( array( 'cmd' => 'x' ) ) );
	check( 'paypal not a donation', 'pending', ipn( array( 'custom' => '{"donate_id":8}' ) ) );
	check( 'paypal invalid custom', 'pending', ipn( array( 'custom' => 'x' ) ) );
	$wpdb->used = array( 'T1' );
	check( 'paypal used transaction', 'pending', ipn() );
	$wpdb->used = array();

	// Stripe
	$stripe = new DN_Payment_Stripe();
	DN_Donate::$current = new DN_Donate();
	$stripe->process( DN_Donate::$current, array( 'amount' => '1' ) );
	check( 'stripe ignores posted amount', 1000000, \Stripe\StripeClient::$created['line_items'][0]['price_data']['unit_amount'] );
	check( 'stripe integer cents', 1999, $stripe->calculate_amount( 19.99 ) );
	check( 'stripe zero-decimal', 500, $stripe->calculate_amount( 500.0, 'JPY' ) );
	check( 'stripe three-decimal', 1230, $stripe->calculate_amount( 1.23, 'KWD' ) );

	function stripe_return( $amount_total, $currency = 'usd', $payment_status = 'paid' ) {
		global $stripe;
		DN_Donate::$current            = new DN_Donate();
		$_REQUEST                      = array( 'fp_stripe_session_id' => 'cs', 'donate-id' => 7 );
		\Stripe\StripeClient::$session = (object) array(
			'payment_status' => $payment_status,
			'metadata'       => (object) array( 'fp_donate_id' => 7 ),
			'payment_intent' => 'pi_1',
			'amount_total'   => $amount_total,
			'currency'       => $currency,
		);
		$stripe->verify_payment();
		return DN_Donate::$current->status;
	}
	check( 'stripe full payment', 'completed', stripe_return( 1000000 ) );
	check( 'stripe underpaid', 'processing', stripe_return( 100 ) );
	check( 'stripe other currency', 'processing', stripe_return( 1000000, 'jpy' ) );
	check( 'stripe unpaid', 'pending', stripe_return( 1000000, 'usd', 'unpaid' ) );
	$wpdb->used = array( 'pi_1' );
	check( 'stripe used transaction', 'pending', stripe_return( 1000000 ) );

	exit( $failed ? 1 : 0 );
}
