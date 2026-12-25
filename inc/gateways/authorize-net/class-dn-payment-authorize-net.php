<?php
/**
 * Fundpress Authorize.Net payment gateway class.
 *
 * @version     2.0
 * @package     Class
 * @author      Thimpress, leehld
 */

/**
 * Prevent loading this file directly
 */
defined( 'ABSPATH' ) || exit();

if ( ! class_exists( 'DN_Payment_Authorize_Net' ) ) {
	/**
	 * Class DN_Payment_Authorize_Net.
	 */
	class DN_Payment_Authorize_Net extends DN_Payment_Base {

		/**
		 * @var string
		 */
		public $id = 'authorize';

		/**
		 * @var null
		 */
		protected $_api_login_id = null;

		/**
		 * @var null
		 */
		protected $_transaction_key = null;

		/**
		 * @var null
		 */
		protected $_signature_key = null;

		/**
		 * api endpoint
		 *
		 * @var string
		 */
		protected $api_endpoint = 'https://test.authorize.net/gateway/transact.dll';

		/**
		 * @var array|null
		 */
		public $_messages = null;

		/**
		 * @var null|string|void
		 */
		public $_title = null;

		/**
		 * DN_Payment_Authorize_Net constructor.
		 */
		public function __construct() {
			$this->_title = __( 'AuthorizeNet', 'fundpress' );

			$checkout               = FP()->settings->checkout;
			$this->_api_login_id    = $checkout->get( 'authorize_api_login_id' );
			$this->_transaction_key = $checkout->get( 'authorize_transaction_key' );
			$this->_signature_key   = trim( (string) $checkout->get( 'authorize_signature_key' ) );
			$this->icon             = 'icon-text-color';

			// production environment
			if ( $checkout->get( 'environment' ) === 'production' ) {
				$this->api_endpoint = 'https://secure.authorize.net/gateway/transact.dll';
			}
			parent::__construct();

			$this->_messages = array(
				1 => __( 'This transaction has been approved.', 'fundpress' ),
				2 => __( 'This transaction has been declined.', 'fundpress' ),
				3 => __( 'There has been an error processing this transaction.', 'fundpress' ),
				4 => __( ' This transaction is being held for review.', 'fundpress' )
			);

			add_action( 'init', array( $this, 'verify' ), 99 );
		}

		/**
		 * Verify payment.
		 */
		public function verify() {
			ob_start();
			if ( ! isset( $_POST ) ) {
				return;
			}

			if ( ! isset( $_POST['x_response_code'] ) ) {
				return;
			}

			// only read values from this array: it is what the signature covers
			$response = $this->get_signed_response( wp_unslash( $_POST ) );
			if ( ! $response ) {
				donate_add_notice( 'error', __( 'Could not verify the Authorize.Net response.', 'fundpress' ) );
				return;
			}

			$id = absint( $response['x_invoice_num'] );
			if ( get_post_type( $id ) !== 'dn_donate' ) {
				return;
			}
			$donate = DN_Donate::instance( $id );

			$code = (int) $response['x_response_code'];
			if ( $code !== 1 && isset( $this->_messages[ $code ] ) ) {
				donate_add_notice( 'error', $this->_messages[ $code ] );
			}

			// skip the API call when the customer reloads the page
			if ( $code === 1 && ! $donate->has_status( 'completed' ) ) {
				$this->process_approved( $donate, $response );
			}

			FP()->cart->remove_cart();
			ob_end_clean();

			// redirect
			wp_redirect( donate_get_thankyou_link( $donate->id ) );
			exit();
		}

		/**
		 * Get the response fields if the signature is valid.
		 * Field order: SIM Developer Guide, "Using the HMAC SHA-512 Hash Feature".
		 *
		 * @param array $posted
		 *
		 * @return array|false
		 */
		protected function get_signed_response( $posted ) {
			$fields = array(
				'x_trans_id', 'x_test_request', 'x_response_code', 'x_auth_code', 'x_cvv2_resp_code', 'x_cavv_response',
				'x_avs_code', 'x_method', 'x_account_number', 'x_amount', 'x_company', 'x_first_name', 'x_last_name',
				'x_address', 'x_city', 'x_state', 'x_zip', 'x_country', 'x_phone', 'x_fax', 'x_email',
				'x_ship_to_company', 'x_ship_to_first_name', 'x_ship_to_last_name', 'x_ship_to_address', 'x_ship_to_city',
				'x_ship_to_state', 'x_ship_to_zip', 'x_ship_to_country', 'x_invoice_num',
			);

			$response = array();
			foreach ( $fields as $field ) {
				$response[ $field ] = isset( $posted[ $field ] ) && is_string( $posted[ $field ] ) ? $posted[ $field ] : '';
				// a caret inside a value could shift signed values to other fields
				if ( strpos( $response[ $field ], '^' ) !== false ) {
					return false;
				}
			}

			$hash = isset( $posted['x_SHA2_Hash'] ) && is_string( $posted['x_SHA2_Hash'] ) ? strtolower( $posted['x_SHA2_Hash'] ) : '';
			if ( ! $this->has_signature_key() || ! hash_equals( $this->sign( '^' . implode( '^', $response ) . '^' ), $hash ) ) {
				return false;
			}

			return $response;
		}

		/**
		 * Update donate by a signed and approved response.
		 *
		 * @param DN_Donate $donate
		 * @param array $response
		 */
		protected function process_approved( $donate, $response ) {
			// the customer can switch x_test_request on in the payment form, a test transaction has no money and ID 0
			$is_test = strtolower( $response['x_test_request'] ) === 'true' || ! (int) $response['x_trans_id'];
			if ( $is_test && FP()->settings->checkout->get( 'environment' ) === 'production' ) {
				return;
			}

			$total   = round( (float) $donate->total, 2 );
			$is_paid = $total > 0
				&& (float) $response['x_amount'] >= $total
				&& ( $is_test || $this->get_captured_amount( $response['x_trans_id'] ) >= $total );

			$this->complete_donate( $donate, $is_test ? '' : $response['x_trans_id'], $is_paid );
		}

		/**
		 * Ask Authorize.Net how much money was captured.
		 * The customer can change x_type to AUTH_ONLY in the payment form and no signature covers it.
		 *
		 * @param string $transaction_id
		 *
		 * @return float 0 when it is only authorized or can not be checked.
		 */
		protected function get_captured_amount( $transaction_id ) {
			$is_live  = FP()->settings->checkout->get( 'environment' ) === 'production';
			$response = wp_safe_remote_post(
				$is_live ? 'https://api.authorize.net/xml/v1/request.api' : 'https://apitest.authorize.net/xml/v1/request.api',
				array(
					'timeout' => 30,
					'headers' => array( 'Content-Type' => 'application/json' ),
					// the API requires this order of elements
					'body'    => wp_json_encode(
						array(
							'getTransactionDetailsRequest' => array(
								'merchantAuthentication' => array(
									'name'           => $this->_api_login_id,
									'transactionKey' => $this->_transaction_key,
								),
								'transId'                => $transaction_id,
							),
						)
					),
				)
			);
			if ( is_wp_error( $response ) ) {
				return 0.0;
			}

			// the API puts a UTF-8 BOM before the JSON
			$body        = json_decode( trim( wp_remote_retrieve_body( $response ), "\xEF\xBB\xBF" ), true );
			$transaction = isset( $body['transaction'] ) ? $body['transaction'] : array();
			if ( ! isset( $transaction['transactionStatus'], $transaction['settleAmount'] )
				|| ! in_array( $transaction['transactionStatus'], array( 'capturedPendingSettlement', 'settledSuccessfully' ), true ) ) {
				return 0.0;
			}

			return (float) $transaction['settleAmount'];
		}

		/**
		 * Check the signature key is set and is a hex string.
		 *
		 * @return bool
		 */
		protected function has_signature_key() {
			return ctype_xdigit( $this->_signature_key ) && strlen( $this->_signature_key ) % 2 === 0;
		}

		/**
		 * HMAC-SHA512 with the signature key.
		 *
		 * @param string $text
		 *
		 * @return string
		 */
		protected function sign( $text ) {
			return hash_hmac( 'sha512', $text, hex2bin( $this->_signature_key ) );
		}

		/**
		 * Payment setting fields.
		 *
		 * @return array
		 */
		public function fields() {
			return array(
				'title'  => $this->_title,
				'fields' => array(
					'fields' => array(
						array(
							'type'    => 'select',
							'label'   => __( 'Enable', 'fundpress' ),
							'desc'    => __( 'This controls enable payment method', 'fundpress' ),
							'atts'    => array(
								'id'    => 'authorize_enable',
								'class' => 'authorize_enable'
							),
							'name'    => 'authorize_enable',
							'options' => array(
								'no'  => __( 'No', 'fundpress' ),
								'yes' => __( 'Yes', 'fundpress' )
							)
						),
						array(
							'type'  => 'input',
							'label' => __( 'Api Login ID', 'fundpress' ),
							'desc'  => __( 'Api login id', 'fundpress' ),
							'atts'  => array(
								'id'    => 'authorize_api_login_id',
								'class' => 'authorize_api_login_id',
								'type'  => 'text'
							),
							'name'  => 'authorize_api_login_id'
						),
						array(
							'type'  => 'input',
							'label' => __( 'Transaction Key', 'fundpress' ),
							'desc'  => __( 'Required. Transaction Details API must be enabled in Authorize.Net to confirm payments.', 'fundpress' ),
							'atts'  => array(
								'id'    => 'authorize_transaction_key',
								'class' => 'authorize_transaction_key',
								'type'  => 'text'
							),
							'name'  => 'authorize_transaction_key'
						),
						array(
							'type'  => 'input',
							'label' => __( 'Signature Key', 'fundpress' ),
							'desc'  => __( 'Required. Create it in Authorize.Net: Account > Settings > API Credentials & Keys', 'fundpress' ),
							'atts'  => array(
								'id'    => 'authorize_signature_key',
								'class' => 'authorize_signature_key',
								'type'  => 'text'
							),
							'name'  => 'authorize_signature_key'
						)
					)
				)
			);
		}

		/**
		 * Checkout args.
		 *
		 * @param null  $donate
		 * @param array $posted
		 *
		 * @return array|mixed
		 */
		public function checkout_args( $donate = null, $posted = array() ) {
			$donor = DN_Donor::instance( $donate->donor_id );

			$total = $donate->total;

			$time = time();
			$fingerprint = $this->sign( $this->_api_login_id . '^' . $donate->id . '^' . $time . '^' . $total . '^' . donate_get_currency() );

			$nonce = wp_create_nonce( 'donate-authorize-net-nonce' );

			// 4007000000027
			$authorize_args = array(
				'x_login'               => $this->_api_login_id,
				'x_amount'              => $total,
				'x_currency_code'       => donate_get_currency(),
				'x_invoice_num'         => $donate->id,
				'x_relay_response'      => 'FALSE',
				'x_relay_url'           => donate_checkout_url(),
				'x_fp_sequence'         => $donate->id,
				'x_fp_hash'             => $fingerprint,
				'x_show_form'           => 'PAYMENT_FORM',
				'x_version'             => '3.1',
				'x_fp_timestamp'        => $time,
				'x_first_name'          => $donor->first_name,
				'x_last_name'           => $donor->last_name,
				'x_address'             => $donor->address,
				'x_phone'               => $donor->phone,
				'x_email'               => $donor->email,
				'x_type'                => 'AUTH_CAPTURE',
				'x_cancel_url'          => donate_checkout_url(),
				'x_email_customer'      => 'TRUE',
				'x_cancel_url_text'     => __( 'Cancel', 'fundpress' ),
				'x_receipt_link_method' => 'POST',
				'x_receipt_link_text'   => __( 'Click here to return our homepage.', 'fundpress' ),
				'x_receipt_link_URL'    => add_query_arg( array(
					'donate-authorize-net-status' => 'completed',
					'donate-authorize-net-nonce'  => $nonce
				), donate_checkout_url() ),
			);

			if ( FP()->settings->checkout->get( 'environment' ) === 'production' ) {
				$authorize_args['x_test_request'] = 'FALSE';
			} else {
				$authorize_args['x_test_request'] = 'TRUE';
			}

			$authorize_args = apply_filters( 'donate_payment_authorize_net_args', $authorize_args );

			return $authorize_args;
		}

		/**
		 * Checkout process.
		 *
		 * @param null  $donate
		 * @param array $posted
		 *
		 * @return array|null
		 */
		public function process( $donate = null, $posted = array() ) {
			if ( ! $this->_transaction_key || ! $this->has_signature_key() ) {
				return array(
					'status'  => 'failed',
					'message' => __( 'Authorize.Net Transaction Key or Signature Key is invalid. Please contact administrator to setup Authorize.Net payment.', 'fundpress' ),
				);
			}

			return array(
				'status'      => 'success',
				'form'        => true,
				'submit_text' => __( 'Redirect to Authorize.Net', 'fundpress' ),
				'redirect'    => $this->api_endpoint,
				'args'        => $this->checkout_args( $donate, $posted )
			);
		}
	}
}