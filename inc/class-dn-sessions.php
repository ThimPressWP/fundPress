<?php
/**
 * Fundpress Sessions class.
 *
 * @version     2.0
 * @package     Class
 * @author      Thimpress, leehld
 */

/**
 * Prevent loading this file directly
 */
defined( 'ABSPATH' ) || exit();

if ( ! class_exists( 'DN_Sessions' ) ) {
	/**
	 * Class DN_Sessions.
	 */
	class DN_Sessions {

		/**
		 * @var null
		 */
		static $_instance = null;

		/**
		 * @var array|mixed|null
		 */
		public $session = null;

		/**
		 * @var float|int|null
		 */
		private $live_item = null;

		/**
		 * @var bool
		 */
		private $remember = false;

		/**
		 * @var null|string
		 */
		public $prefix = null;

		/**
		 * DN_Sessions constructor.
		 *
		 * @param string $prefix
		 * @param bool $remember
		 */
		public function __construct( $prefix = '', $remember = true ) {
			if ( ! $prefix ) {
				return;
			}
			$this->prefix    = $prefix;
			$this->remember  = $remember;
			$this->live_item = 12 * HOUR_IN_SECONDS;
			// get all
			$this->session = $this->load();
		}

		/**
		 * Load all with prefix.
		 *
		 * @return array|mixed
		 */
		public function load() {
			/**
			 * Only start to prevent request-timeout when
			 * wp try to call a test to a rest-api for site-health feature.
			 */
			try {
				if ( isset( $_SESSION[ $this->prefix ] ) ) {
					return $_SESSION[ $this->prefix ];
				} elseif ( $this->remember && isset( $_COOKIE[ $this->prefix ] ) ) {
					// WordPress adds slashes to cookies
					$cookie = explode( '|', wp_unslash( $_COOKIE[ $this->prefix ] ), 2 );
					if ( count( $cookie ) !== 2 || ! hash_equals( $this->sign( $cookie[1] ), $cookie[0] ) ) {
						return array();
					}
					$_SESSION[ $this->prefix ] = (array) json_decode( $cookie[1], true );

					return $_SESSION[ $this->prefix ];
				}
			} catch ( Throwable $e ) {
			}

			return array();
		}

		/**
		 * Sign cookie data, so the visitor can not change it.
		 *
		 * @param string $data
		 *
		 * @return string
		 */
		private function sign( $data ) {
			return hash_hmac( 'sha256', $this->prefix . $data, wp_salt() );
		}

		/**
		 * Remove session.
		 */
		public function remove() {
			$this->session = array();
			if ( isset( $_SESSION[ $this->prefix ] ) ) {
				unset( $_SESSION[ $this->prefix ] );
			}

			if ( $this->remember && isset( $_COOKIE[ $this->prefix ] ) ) {
				donate_setcookie( $this->prefix, '', time() - $this->live_item );
				unset( $_COOKIE[ $this->prefix ] );
			}
		}

		/**
		 * Set key.
		 *
		 * @param string $name
		 * @param null $value
		 */
		public function set( $name = '', $value = null ) {
			if ( ! $name ) {
				return;
			}

			$name  = sanitize_text_field( $name );
			$value = DN_Helpper::DN_sanitize_params_submitted( $value );

			if ( ! $value ) {
				unset( $this->session[ $name ] );
			} else {
				$this->session[ $name ] = $value;
			}
			// one removed key must not expire the others
			$time = $this->session ? time() + $this->live_item : time() - $this->live_item;

			// save session
			$_SESSION[ $this->prefix ] = $this->session;
			// save cookie
			$data = wp_json_encode( $this->session );
			donate_setcookie( $this->prefix, $this->sign( $data ) . '|' . $data, $time );
		}

		/**
		 * Get value.
		 *
		 * @param null $name
		 * @param null $default
		 *
		 * @return mixed|null
		 */
		public function get( $name = null, $default = null ) {
			if ( ! $name ) {
				return $default;
			}

			if ( isset( $this->session[ $name ] ) ) {
				return $this->session[ $name ];
			}

			return false;
		}

		/**
		 * Instance.
		 *
		 * @param string $prefix
		 *
		 * @return DN_Sessions
		 */
		static function instance( $prefix = '' ) {
			if ( ! empty( self::$_instance[ $prefix ] ) ) {
				return self::$_instance[ $prefix ];
			}

			return self::$_instance[ $prefix ] = new self( $prefix );
		}
	}
}
