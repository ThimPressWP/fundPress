<?php
/**
 * Self-check of Stripe/PayPal/Authorize.Net paid amount verification, no WordPress needed.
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
	function wp_json_encode( $data ) {
		return json_encode( $data ); }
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
	function wp_unslash( $value ) {
		return array_map( 'stripslashes', $value ); }
	function donate_add_notice() {}
	function wp_redirect() {
		throw new Exception( 'redirect' ); }
	function wp_remote_retrieve_response_code() {
		return 200; }
	function wp_remote_retrieve_body( $response ) {
		return $response; }
	function wp_safe_remote_post( $url, $params ) {
		if ( strpos( $url, 'authorize.net' ) ) {
			global $captured;
			$request = json_decode( $params['body'], true )['getTransactionDetailsRequest'];
			return "\xEF\xBB\xBF" . json_encode( 'tk' === $request['merchantAuthentication']['transactionKey'] ? array( 'transaction' => $captured ) : array( 'messages' => array( 'resultCode' => 'Error' ) ) );
		}
		// like PayPal: only the environment that sent the message verifies it
		$sandbox = ! empty( $params['body']['test_ipn'] );
		return $params['body']['cmd'] === '_notify-validate' && $sandbox === ( strpos( $url, 'sandbox' ) !== false ) ? 'VERIFIED' : 'INVALID';
	}

	require __DIR__ . '/../inc/abstracts/class-dn-abstract-payments.php';
	require __DIR__ . '/../inc/gateways/paypal/class-dn-payment-paypal.php';
	require __DIR__ . '/../inc/gateways/authorize-net/class-dn-payment-authorize-net.php';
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
	check( 'stripe zero-decimal rounds up', 2, $stripe->calculate_amount( 1.99, 'JPY' ) );
	check( 'stripe special case rounds up', 200, $stripe->calculate_amount( 1.99, 'TWD' ) );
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

	$wpdb->used = array();

	// Authorize.Net
	$key      = str_repeat( 'AB01', 32 );
	$checkout = FP()->settings->checkout;
	function authorize_return( $args = array(), $tamper = array(), $status = 'pending' ) {
		global $key;
		DN_Donate::$current         = new DN_Donate();
		DN_Donate::$current->status = $status;
		// order of table 18 in the SIM Developer Guide
		$fields = array_fill_keys( explode( ' ', 'x_trans_id x_test_request x_response_code x_auth_code x_cvv2_resp_code x_cavv_response x_avs_code x_method x_account_number x_amount x_company x_first_name x_last_name x_address x_city x_state x_zip x_country x_phone x_fax x_email x_ship_to_company x_ship_to_first_name x_ship_to_last_name x_ship_to_address x_ship_to_city x_ship_to_state x_ship_to_zip x_ship_to_country x_invoice_num' ), '' );
		$fields = array_merge( $fields, array( 'x_trans_id' => '103', 'x_test_request' => 'false', 'x_response_code' => '1', 'x_last_name' => "O'Neil", 'x_amount' => '10000.00', 'x_invoice_num' => '7' ), $args );
		$hash   = strtoupper( hash_hmac( 'sha512', '^' . implode( '^', $fields ) . '^', hex2bin( $key ) ) );
		$_POST  = array_map( 'addslashes', array_merge( $fields, array( 'x_SHA2_Hash' => $hash ), $tamper ) );
		$level  = ob_get_level();
		try {
			( new DN_Payment_Authorize_Net() )->verify();
		} catch ( Exception $e ) {
			// redirected
		}
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
		return DN_Donate::$current->status;
	}
	$captured = array( 'transactionStatus' => 'capturedPendingSettlement', 'settleAmount' => 10000 );
	$checkout->values['authorize_transaction_key'] = 'tk';
	check( 'authorize without signature key', 'pending', authorize_return() );
	check( 'authorize checkout without signature key', 'failed', ( new DN_Payment_Authorize_Net() )->process( new DN_Donate() )['status'] );
	$checkout->values['authorize_signature_key'] = $key;
	check( 'authorize full payment', 'completed', authorize_return() );
	check( 'authorize transaction stored', '103', DN_Donate::$current->meta['transaction_id'] );
	check( 'authorize forged', 'pending', authorize_return( array(), array( 'x_SHA2_Hash' => '' ) ) );
	check( 'authorize tampered amount', 'pending', authorize_return( array( 'x_amount' => '1.00' ), array( 'x_amount' => '10000.00' ) ) );
	$captured['transactionStatus'] = 'authorizedPendingCapture';
	check( 'authorize only authorized, not captured', 'processing', authorize_return() );
	$captured = array( 'transactionStatus' => 'settledSuccessfully', 'settleAmount' => 1 );
	check( 'authorize captured less', 'processing', authorize_return() );
	$captured['settleAmount'] = 10000;
	check( 'authorize settled', 'completed', authorize_return() );
	$checkout->values['authorize_transaction_key'] = 'wrong';
	check( 'authorize API error', 'processing', authorize_return() );
	$checkout->values['authorize_transaction_key'] = 'tk';
	check( 'authorize confirmed after API error', 'completed', authorize_return( array(), array(), 'processing' ) );
	check( 'authorize underpaid', 'processing', authorize_return( array( 'x_amount' => '1.00' ) ) );
	check( 'authorize declined', 'pending', authorize_return( array( 'x_response_code' => '2' ) ) );
	check( 'authorize declined keeps completed', 'completed', authorize_return( array( 'x_response_code' => '2' ), array(), 'completed' ) );
	check( 'authorize test request on production', 'pending', authorize_return( array( 'x_test_request' => 'true', 'x_trans_id' => '0' ) ) );
	check( 'authorize caret shift', 'pending', authorize_return( array( 'x_company' => 'a^b' ) ) );
	$wpdb->used = array( '103' );
	check( 'authorize used transaction', 'pending', authorize_return() );
	$checkout->values['environment'] = 'test';
	check( 'authorize test request on test', 'completed', authorize_return( array( 'x_test_request' => 'true', 'x_trans_id' => '0' ) ) );

	exit( $failed ? 1 : 0 );
}
