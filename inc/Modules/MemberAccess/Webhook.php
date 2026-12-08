<?php
/**
 * Member Access webhook.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Receives Stripe events at POST /wp-json/chicago-reader/v1/stripe.
 *
 * The permission callback verifies Stripe's signature against the raw body, so an unsigned
 * request never reaches the handler; this is a signature-verified machine endpoint, the shape
 * Newspack uses for its Salesforce webhook. The handler only records the event and queues the
 * worker, then answers 200 at once: Stripe waits a few seconds at most, and the work (Stripe
 * reads, account creation) runs in the background.
 *
 * Staging sits behind Password Protected, which refuses REST requests from anyone not logged
 * in. The bypass below turns it off for POST to this exact route only.
 */
final class Webhook {
	/**
	 * REST namespace.
	 */
	const API_NAMESPACE = 'chicago-reader/v1';

	/**
	 * REST route.
	 */
	const ROUTE = '/stripe';

	/**
	 * Stripe events the endpoint acts on. Any other type is answered and ignored.
	 */
	const EVENT_TYPES = [
		'checkout.session.completed',
		'customer.subscription.created',
		'customer.subscription.updated',
		'customer.subscription.deleted',
		'customer.subscription.paused',
		'customer.subscription.resumed',
		'invoice.paid',
		'invoice.payment_failed',
		'customer.updated',
	];

	/**
	 * The event verified by the permission callback, for the handler.
	 *
	 * @var array|null
	 */
	private static $verified_event = null;

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
		add_filter( 'password_protected_is_active', [ __CLASS__, 'filter_password_protected_is_active' ] );
	}

	/**
	 * Register the route.
	 */
	public static function register_routes(): void {
		register_rest_route(
			self::API_NAMESPACE,
			self::ROUTE,
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'api_receive_event' ],
				'permission_callback' => [ __CLASS__, 'api_validate_webhook' ],
				'args'                => [],
			]
		);
	}

	/**
	 * Verify the Stripe signature before the handler runs.
	 *
	 * Fails closed: with no signing secret saved, nothing verifies.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return true|\WP_Error
	 */
	public static function api_validate_webhook( \WP_REST_Request $request ) {
		if ( ! Settings::is_ready() ) {
			return new \WP_Error( 'chicago_reader_member_access_not_configured', esc_html__( 'Member Access is not configured.', 'chicago-reader' ), [ 'status' => 503 ] );
		}
		try {
			self::$verified_event = Stripe_Api::verify_event( (string) $request->get_body(), (string) $request->get_header( 'stripe_signature' ) );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'chicago_reader_member_access_invalid_signature', esc_html__( 'Invalid signature.', 'chicago-reader' ), [ 'status' => 400 ] );
		}
		return true;
	}

	/**
	 * Record the verified event and queue the worker.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response
	 */
	public static function api_receive_event( \WP_REST_Request $request ): \WP_REST_Response {
		$event                = self::$verified_event;
		self::$verified_event = null;
		$ignored              = new \WP_REST_Response(
			[
				'received' => true,
				'ignored'  => true,
			]
		);

		if ( ! $event || (bool) ( $event['livemode'] ?? false ) !== ( 'live' === Settings::get( 'mode' ) ) || ! in_array( $event['type'] ?? '', self::EVENT_TYPES, true ) ) {
			return $ignored;
		}

		$object    = $event['data']['object'] ?? [];
		$object_id = (string) ( $object['id'] ?? '' );
		if ( 0 === strpos( $event['type'], 'invoice.' ) ) {
			// The worker acts on the invoice's Subscription, read fresh from Stripe, so the site's
			// key needs no invoice access. The ID comes from the verified payload.
			$subscription_id = $object['parent']['subscription_details']['subscription'] ?? ( $object['subscription'] ?? '' );
			$object_id       = is_array( $subscription_id ) ? (string) ( $subscription_id['id'] ?? '' ) : (string) $subscription_id;
			if ( '' === $object_id ) {
				return $ignored;
			}
		}

		try {
			$action = Store::receive_event( $event['id'], $event['type'], $object_id );
		} catch ( \RuntimeException $e ) {
			// Not a 2xx, so Stripe sends the event again.
			return new \WP_REST_Response( [ 'error' => 'not_recorded' ], 500 );
		}
		$queued = true;
		if ( 'queue' === $action ) {
			$queued = Worker::enqueue( $event['id'] );
		} elseif ( 'requeue' === $action ) {
			$queued = Worker::ensure_queued( $event['id'] );
		} elseif ( 'run_now' === $action ) {
			$queued = Worker::run_now( $event['id'] );
		}
		if ( ! $queued ) {
			// Recorded but not queued: not a 2xx, so Stripe sends it again and the next delivery
			// queues it.
			return new \WP_REST_Response( [ 'error' => 'not_queued' ], 500 );
		}
		return new \WP_REST_Response( [ 'received' => true ] );
	}

	/**
	 * Turn Password Protected off for POST to this route only.
	 *
	 * @param bool $is_active Whether Password Protected is active.
	 *
	 * @return bool
	 */
	public static function filter_password_protected_is_active( $is_active ): bool {
		if ( ! $is_active ) {
			return false;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return ! self::is_webhook_request( $method, $uri, rest_get_url_prefix(), (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
	}

	/**
	 * Whether a request is a POST to exactly this route, as a pretty REST URL or `?rest_route=`.
	 *
	 * @param string $method    HTTP method.
	 * @param string $uri       Request URI.
	 * @param string $prefix    REST URL prefix.
	 * @param string $home_path Path of the site's home URL, usually `/`.
	 *
	 * @return bool
	 */
	public static function is_webhook_request( string $method, string $uri, string $prefix = 'wp-json', string $home_path = '/' ): bool {
		if ( 'POST' !== $method ) {
			return false;
		}
		$route = '/' . self::API_NAMESPACE . self::ROUTE;
		$path  = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		$base  = rtrim( $home_path, '/' );

		if ( $base . '/' . $prefix . $route === $path && '' === $query ) {
			return true;
		}
		if ( ( $base . '/' === $path || $base . '/index.php' === $path ) && '' !== $query ) {
			parse_str( $query, $args );
			return [ 'rest_route' => $route ] === $args;
		}
		return false;
	}
}
