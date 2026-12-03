<?php
/**
 * POST /wp-json/chicago-reader/v1/stripe: verify, record, queue, answer.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Webhook receiver. The work happens in Worker, in the background.
 */
class Webhook {

	const NS    = 'chicago-reader/v1';
	const ROUTE = '/stripe';

	/** Events this endpoint acts on. */
	const EVENTS = array(
		'checkout.session.completed',
		'customer.subscription.created',
		'customer.subscription.updated',
		'customer.subscription.deleted',
		'customer.subscription.paused',
		'customer.subscription.resumed',
		'invoice.paid',
		'invoice.payment_failed',
		'customer.updated',
	);

	/**
	 * Register the route.
	 *
	 * @return void
	 */
	public static function register() {
		register_rest_route(
			self::NS,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				// Authentication is the Stripe signature, checked in handle().
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Handle a delivery.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function handle( $request ) {
		if ( ! Settings::is_ready() ) {
			return new \WP_REST_Response( array( 'error' => 'not_configured' ), 503 );
		}
		$payload   = (string) $request->get_body();
		$signature = (string) $request->get_header( 'stripe_signature' );
		try {
			$event = Stripe_Api::verify_event( $payload, $signature );
		} catch ( \Throwable $e ) {
			return new \WP_REST_Response( array( 'error' => 'invalid_signature' ), 400 );
		}

		$live = 'live' === Settings::get( 'mode' );
		if ( (bool) ( $event['livemode'] ?? false ) !== $live || ! in_array( $event['type'] ?? '', self::EVENTS, true ) ) {
			return new \WP_REST_Response(
				array(
					'received' => true,
					'ignored' => true,
				),
				200 
			);
		}

		$object    = $event['data']['object'] ?? array();
		$object_id = (string) ( $object['id'] ?? '' );
		if ( 0 === strpos( $event['type'], 'invoice.' ) ) {
			// Keep the Subscription ID from the verified payload; the worker re-reads
			// the Subscription itself, so the site key needs no invoice access.
			$sub_id    = $object['parent']['subscription_details']['subscription'] ?? ( $object['subscription'] ?? '' );
			$object_id = is_array( $sub_id ) ? (string) ( $sub_id['id'] ?? '' ) : (string) $sub_id;
			if ( '' === $object_id ) {
				return new \WP_REST_Response(
					array(
						'received' => true,
						'ignored' => true,
					),
					200 
				);
			}
		}
		$action    = Store::receive_event( $event['id'], $event['type'], $object_id );
		if ( 'skip' !== $action ) {
			Worker::enqueue( $event['id'] );
		}
		return new \WP_REST_Response( array( 'received' => true ), 200 );
	}

	/**
	 * Password Protected: turn protection off for this one route, POST only.
	 * Matches the exact REST path (pretty or ?rest_route=) with no extra path.
	 *
	 * @param bool $is_active Whether Password Protected is active.
	 * @return bool
	 */
	public static function password_protected_bypass( $is_active ) {
		if ( ! $is_active ) {
			return $is_active;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$prefix = function_exists( 'rest_get_url_prefix' ) ? rest_get_url_prefix() : 'wp-json';
		return self::is_webhook_request( $method, $uri, $prefix, wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ) ? false : $is_active;
	}

	/**
	 * Pure check, for tests.
	 *
	 * @param string      $method    HTTP method.
	 * @param string      $uri       Request URI.
	 * @param string      $prefix    REST prefix.
	 * @param string|null $home_path Site path, usually "/".
	 * @return bool
	 */
	public static function is_webhook_request( $method, $uri, $prefix = 'wp-json', $home_path = '/' ) {
		if ( 'POST' !== $method ) {
			return false;
		}
		$route = '/' . self::NS . self::ROUTE;
		$path  = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		$base  = rtrim( (string) $home_path, '/' );
		if ( $path === $base . '/' . $prefix . $route && '' === $query ) {
			return true;
		}
		if ( ( $path === $base . '/' || $path === $base . '/index.php' ) && '' !== $query ) {
			parse_str( $query, $args );
			return array( 'rest_route' => $route ) === $args;
		}
		return false;
	}
}
