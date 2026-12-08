<?php
/**
 * Member Access Stripe client.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only calls to the print Stripe account, with the site's restricted read key.
 */
final class Stripe_Api {
	/**
	 * Stripe API version; the webhook endpoint uses the same one.
	 */
	const API_VERSION = '2026-08-26.dahlia';

	/**
	 * Subscription statuses the reconciliation lists.
	 */
	const OPEN_STATUSES = [ 'active', 'trialing', 'past_due', 'unpaid', 'paused' ];

	/**
	 * Client for the saved key.
	 *
	 * @return \Stripe\StripeClient
	 *
	 * @throws \RuntimeException When no key is saved.
	 */
	private static function get_client(): \Stripe\StripeClient {
		$key = (string) Settings::get( 'stripe_key' );
		if ( '' === $key ) {
			throw new \RuntimeException( esc_html__( 'No Stripe key is saved.', 'chicago-reader' ) );
		}
		// No max_network_retries: the older StripeClient the WooCommerce gateway loads rejects it.
		return new \Stripe\StripeClient(
			[
				'api_key'        => $key,
				'stripe_version' => self::API_VERSION,
			]
		);
	}

	/**
	 * Verify a webhook payload against each accepted signing secret.
	 *
	 * @param string $payload   Raw request body.
	 * @param string $signature Stripe-Signature header.
	 *
	 * @return array The event.
	 *
	 * @throws \UnexpectedValueException When no secret verifies it.
	 */
	public static function verify_event( string $payload, string $signature ): array {
		foreach ( Settings::get_webhook_secrets() as $secret ) {
			try {
				return \Stripe\Webhook::constructEvent( $payload, $signature, $secret )->toArray();
			} catch ( \Stripe\Exception\SignatureVerificationException $e ) {
				continue;
			}
		}
		throw new \UnexpectedValueException( 'Signature did not verify.' );
	}

	/**
	 * Retrieve a Subscription.
	 *
	 * @param string $subscription_id Subscription ID.
	 *
	 * @return array
	 */
	public static function get_subscription( string $subscription_id ): array {
		return self::get_client()->subscriptions->retrieve( $subscription_id )->toArray();
	}

	/**
	 * Retrieve a Customer. A deleted Customer comes back with `deleted` set.
	 *
	 * @param string $customer_id Customer ID.
	 *
	 * @return array
	 */
	public static function get_customer( string $customer_id ): array {
		return self::get_client()->customers->retrieve( $customer_id )->toArray();
	}

	/**
	 * Retrieve a Checkout Session.
	 *
	 * @param string $session_id Checkout Session ID.
	 *
	 * @return array
	 */
	public static function get_checkout_session( string $session_id ): array {
		return self::get_client()->checkout->sessions->retrieve( $session_id )->toArray();
	}

	/**
	 * The Checkout Session that created a Subscription, if there is one.
	 *
	 * @param string $subscription_id Subscription ID.
	 *
	 * @return array|null
	 */
	public static function get_checkout_session_for_subscription( string $subscription_id ): ?array {
		$sessions = self::get_client()->checkout->sessions->all(
			[
				'subscription' => $subscription_id,
				'limit'        => 1,
			]
		);
		return empty( $sessions->data ) ? null : $sessions->data[0]->toArray();
	}

	/**
	 * Check that the saved key can see a Price, without the Prices permission.
	 *
	 * @param string $price_id Price ID.
	 *
	 * @throws \Stripe\Exception\ApiErrorException When the key cannot see the Price.
	 */
	public static function check_price_visible( string $price_id ): void {
		self::get_client()->subscriptions->all(
			[
				'price'  => $price_id,
				'status' => 'all',
				'limit'  => 1,
			]
		);
	}

	/**
	 * Whether the saved key is a live-mode key, from its prefix: sk_live_ or rk_live_.
	 *
	 * @return bool
	 */
	public static function is_live_key(): bool {
		return 1 === preg_match( '/^(sk|rk)_live_/', (string) Settings::get( 'stripe_key' ) );
	}

	/**
	 * One page of a Price's Subscriptions in one status.
	 *
	 * @param string $price_id       Price ID.
	 * @param string $status         One of OPEN_STATUSES.
	 * @param string $starting_after Last Subscription ID of the previous page, or empty.
	 * @param int    $limit          Page size.
	 *
	 * @return array data: Subscriptions as arrays; has_more: whether another page follows.
	 */
	public static function get_subscriptions_page( string $price_id, string $status, string $starting_after, int $limit ): array {
		$params = [
			'price'  => $price_id,
			'status' => $status,
			'limit'  => $limit,
		];
		if ( '' !== $starting_after ) {
			$params['starting_after'] = $starting_after;
		}
		$page = self::get_client()->subscriptions->all( $params );
		return [
			'data'     => array_map(
				function ( $subscription ) {
					return $subscription->toArray();
				},
				$page->data
			),
			'has_more' => (bool) $page->has_more,
		];
	}
}
