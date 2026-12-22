<?php
/**
 * REST API controller.
 *
 * Exposes a token-protected trigger so external schedulers (GitHub Actions,
 * EasyCron, a supplier's ERP) can drive synchronisation without WP-Cron.
 *
 * @package Devopiax_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Devopiax_Sync_REST
 */
class Devopiax_Sync_REST {

	/**
	 * REST namespace.
	 */
	const NAMESPACE_V1 = 'devopiax-sync/v1';

	/**
	 * Header carrying the shared secret.
	 */
	const TOKEN_HEADER = 'X-Devopiax-Token';

	/**
	 * Failed-auth attempts allowed per fingerprint before a short lockout.
	 */
	const MAX_AUTH_FAILURES = 10;

	/**
	 * Lockout window after MAX_AUTH_FAILURES is reached.
	 */
	const AUTH_LOCKOUT_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Singleton instance.
	 *
	 * @var Devopiax_Sync_REST|null
	 */
	protected static $instance = null;

	/**
	 * Retrieve the singleton instance.
	 *
	 * @return Devopiax_Sync_REST
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor: wire the hooks.
	 */
	protected function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the plugin's routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/trigger',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE, // POST only.
					'callback'            => array( $this, 'handle_trigger' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'token'   => array(
							'type'              => 'string',
							'required'          => false,
							'description'       => __( 'Shared secret, when not supplied as a header.', 'devopiax-update-sheet' ),
							'sanitize_callback' => 'sanitize_text_field',
						),
						'url'     => array(
							'type'              => 'string',
							'required'          => false,
							'description'       => __( 'One-off CSV URL override. Requires a logged-in admin session — ignored for token-only requests to prevent the endpoint being used to fetch arbitrary URLs.', 'devopiax-update-sheet' ),
							'sanitize_callback' => 'esc_url_raw',
						),
						'force'   => array(
							'type'        => 'boolean',
							'required'    => false,
							'default'     => false,
							'description' => __( 'Bypass the running lock. Requires a logged-in admin session — ignored for token-only requests.', 'devopiax-update-sheet' ),
						),
						'dry_run' => array(
							'type'        => 'boolean',
							'required'    => false,
							'default'     => false,
							'description' => __( 'Match and report without writing.', 'devopiax-update-sheet' ),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/status',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'handle_status' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
			)
		);
	}

	/**
	 * Validate the shared secret.
	 *
	 * Accepts the header first, then a query/body parameter for schedulers that
	 * cannot set custom headers. Users with `manage_woocommerce` are allowed
	 * through so the endpoint is testable from a logged-in session.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 *
	 * @return true|WP_Error
	 */
	public function check_permission( $request ) {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}

		$expected = (string) Devopiax_Sync_Settings::get( 'rest_token', '' );

		if ( '' === $expected ) {
			return new WP_Error(
				'devopiax_sync_no_token',
				__( 'The REST endpoint is disabled: no secret token has been configured.', 'devopiax-update-sheet' ),
				array( 'status' => 403 )
			);
		}

		// get_header() canonicalises the name, so the documented casing works as-is.
		// Clamped to a sane length: nothing legitimate needs a multi-kilobyte token.
		$provided = substr( (string) $request->get_header( self::TOKEN_HEADER ), 0, 512 );

		if ( '' === $provided ) {
			$provided = substr( (string) $request->get_param( 'token' ), 0, 512 );
		}

		// The right token always works: behind a proxy every caller can share one
		// address, and somebody else's failures must not lock the real one out.
		if ( '' !== $provided && hash_equals( $expected, $provided ) ) {
			return true;
		}

		$client = $this->rate_limit_key();

		if ( $this->is_locked_out( $client ) ) {
			return new WP_Error(
				'devopiax_sync_rate_limited',
				__( 'Too many failed attempts. Try again in a few minutes.', 'devopiax-update-sheet' ),
				array( 'status' => 429 )
			);
		}

		$this->register_auth_failure( $client );

		Devopiax_Sync_Logger::instance()->error(
			'REST authentication failed from ' . $this->client_fingerprint() . '.'
		);

		return new WP_Error(
			'devopiax_sync_forbidden',
			__( 'Invalid or missing token.', 'devopiax-update-sheet' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Identify the caller for rate limiting.
	 *
	 * Uses only the address of the actual connection. Forwarding headers can be
	 * set to anything by the caller, which would reset the limit — and add a
	 * database row — on every request.
	 *
	 * @return string
	 */
	protected function rate_limit_key() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		return substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 12 );
	}

	/**
	 * Whether a caller is currently locked out after repeated failures.
	 *
	 * @param string $client Rate limit key.
	 *
	 * @return bool
	 */
	protected function is_locked_out( $client ) {
		$count = (int) get_transient( 'devopiax_sync_auth_fail_' . $client );

		return $count >= self::MAX_AUTH_FAILURES;
	}

	/**
	 * Record a failed authentication attempt, extending the lockout window.
	 *
	 * @param string $client Rate limit key.
	 *
	 * @return void
	 */
	protected function register_auth_failure( $client ) {
		$key   = 'devopiax_sync_auth_fail_' . $client;
		$count = (int) get_transient( $key );

		set_transient( $key, $count + 1, self::AUTH_LOCKOUT_TTL );
	}

	/**
	 * Handle POST /devopiax-sync/v1/trigger.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_trigger( $request ) {
		$force      = (bool) $request->get_param( 'force' );
		$url        = (string) $request->get_param( 'url' );
		$is_trusted = current_user_can( 'manage_woocommerce' );

		/*
		 * `force` bypasses the concurrency lock — that's fine for an admin
		 * clearing a stuck run from the dashboard, but a token is often
		 * shared with an external scheduler that may retry aggressively.
		 * Letting a bare token force concurrent full-catalogue syncs is a
		 * server-load risk, so only a capability-authenticated request may
		 * use it over REST.
		 */
		if ( $force && ! $is_trusted ) {
			$force = false;
			Devopiax_Sync_Logger::instance()->debug( 'REST trigger requested force=true but the caller lacked manage_woocommerce; ignored.' );
		}

		/*
		 * A `url` override lets the caller redirect the server's outbound
		 * fetch anywhere, including internal network addresses — a classic
		 * SSRF pivot if the token alone is ever leaked. Only a
		 * capability-authenticated request may point the sync at a URL
		 * other than the one configured in Settings.
		 */
		if ( '' !== $url && ! $is_trusted ) {
			$url = '';
			Devopiax_Sync_Logger::instance()->debug( 'REST trigger requested a url override but the caller lacked manage_woocommerce; using the configured feed instead.' );
		}

		$args = array(
			'source'  => 'rest',
			'url'     => $url,
			'force'   => $force,
			'dry_run' => (bool) $request->get_param( 'dry_run' ),
		);

		Devopiax_Sync_Logger::instance()->info( 'REST trigger accepted from ' . $this->client_fingerprint() . '.' );

		$result = Devopiax_Sync_Engine::instance()->run( $args );

		if ( is_wp_error( $result ) ) {
			$status = 'devopiax_sync_locked' === $result->get_error_code() ? 409 : 500;

			return new WP_Error(
				$result->get_error_code(),
				$result->get_error_message(),
				array( 'status' => $status )
			);
		}

		return new WP_REST_Response(
			array(
				'success' => true,
				'stats'   => $result,
			),
			200
		);
	}

	/**
	 * Handle GET /devopiax-sync/v1/status.
	 *
	 * @return WP_REST_Response
	 */
	public function handle_status() {
		$next = Devopiax_Sync_Cron::next_run();

		return new WP_REST_Response(
			array(
				'success'  => true,
				'version'  => DEVOPIAX_SYNC_VERSION,
				'running'  => Devopiax_Sync_Engine::instance()->is_locked(),
				'next_run' => $next ? gmdate( 'c', $next ) : null,
				'last_run' => Devopiax_Sync_Settings::get_last_run(),
			),
			200
		);
	}

	/**
	 * A non-reversible identifier for the calling client.
	 *
	 * An IP address is personal data under the GDPR, so the raw value is never
	 * written to the log. Instead it is hashed with a site-specific salt,
	 * producing a short token that lets you tell repeated attempts apart
	 * without storing anything that identifies a person.
	 *
	 * @return string
	 */
	protected function client_fingerprint() {
		$ip = '';

		if ( class_exists( 'WC_Geolocation' ) ) {
			$ip = (string) WC_Geolocation::get_ip_address();
		}

		if ( '' === $ip && isset( $_SERVER['REMOTE_ADDR'] ) ) {
			$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
		}

		if ( '' === $ip ) {
			return 'client:unknown';
		}

		/**
		 * Filter the client identifier written to the log.
		 *
		 * Return the raw IP here if your jurisdiction and privacy policy allow
		 * it and you need it for abuse investigation.
		 *
		 * @since 1.0.0
		 *
		 * @param string $fingerprint Hashed identifier.
		 * @param string $ip          The raw IP address.
		 */
		return apply_filters(
			'devopiax_sync_client_fingerprint',
			'client:' . substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 12 ),
			$ip
		);
	}

	/**
	 * Absolute URL of the trigger endpoint, for display in the admin UI.
	 *
	 * @return string
	 */
	public static function trigger_url() {
		return rest_url( self::NAMESPACE_V1 . '/trigger' );
	}
}
