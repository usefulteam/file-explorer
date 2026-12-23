<?php
/**
 * Simplified stand-ins for WP core `WP_REST_Request` and `WP_REST_Response`.
 *
 * Only what the controllers use: params (no query/body/URL precedence, no schema validation
 * or sanitization; set params already sanitized), file params, method, headers, and the response
 * data/status/headers.
 *
 * No `strict_types` on purpose: WordPress core runs in coercive mode.
 */

if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		/** @var array<string, mixed> */
		protected $params = array();

		/** @var array<string, mixed> */
		protected $files = array();

		/** @var string */
		protected $method = '';

		/** @var array<string, string> */
		protected $headers = array();

		/**
		 * @param string               $method HTTP method.
		 * @param string               $route  Route (unused).
		 * @param array<string, mixed> $params Simplified: initial params (not a WP core argument).
		 */
		public function __construct( $method = '', $route = '', $params = array() ) {
			$this->method = strtoupper( $method );
			$this->params = $params;
		}

		public function get_method() {
			return $this->method;
		}

		public function get_header( $key ) {
			return $this->headers[ str_replace( '-', '_', strtolower( $key ) ) ] ?? null;
		}

		public function set_header( $key, $value ) {
			$this->headers[ str_replace( '-', '_', strtolower( $key ) ) ] = $value;
		}

		public function get_param( $key ) {
			return $this->params[ $key ] ?? null;
		}

		public function set_param( $key, $value ) {
			$this->params[ $key ] = $value;
		}

		public function get_file_params() {
			return $this->files;
		}

		public function set_file_params( $params ) {
			$this->files = $params;
		}
	}
}

if ( ! class_exists( 'WP_REST_Server' ) ) {
	/**
	 * Only the HTTP method constants of WP core `WP_REST_Server`.
	 */
	class WP_REST_Server {
		const READABLE  = 'GET';
		const CREATABLE = 'POST';
		const EDITABLE  = 'POST, PUT, PATCH';
		const DELETABLE = 'DELETE';
		const ALLMETHODS = 'GET, POST, PUT, PATCH, DELETE';
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		/** @var mixed */
		public $data;

		/** @var int */
		public $status;

		/** @var array<string, string> */
		public $headers;

		public function __construct( $data = null, $status = 200, $headers = array() ) {
			$this->data   = $data;
			$this->status = $status;
			$this->headers = $headers;
		}

		public function get_data() {
			return $this->data;
		}

		public function get_headers() {
			return $this->headers;
		}

		public function get_status() {
			return $this->status;
		}
	}
}
