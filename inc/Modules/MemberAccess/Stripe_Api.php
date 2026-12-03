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
 *
 * The worker re-reads every object from Stripe instead of trusting an event's copy: events
 * arrive out of order and can be resent days later, so only the object's current state is
 * acted on. This client never writes to Stripe.
 */
final class Stripe_Api {
	/**
	 * Stripe API version, matching stripe-php 21.3.1's ApiVersion::CURRENT. The webhook endpoint
	 * is created on the same version, so event payloads and API reads have one shape.
	 */
	const API_VERSION = '2026-08-26.dahlia';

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
		return new \Stripe\StripeClient(
			[
				'api_key'             => $key,
				'stripe_version'      => self::API_VERSION,
				'max_network_retries' => 2,
			]
		);
	}

	/**
	 * Verify a webhook payload against each accepted signing secret.
	 *
	 * Stripe's signature covers the raw body and a timestamp, and constructEvent() rejects a
	 * timestamp more than five minutes old, which limits replays.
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
	 * Retrieve a Price.
	 *
	 * @param string $price_id Price ID.
	 *
	 * @return array
	 */
	public static function get_price( string $price_id ): array {
		return self::get_client()->prices->retrieve( $price_id )->toArray();
	}

	/**
	 * Every Subscription for a Price, in any status, across all pages.
	 *
	 * @param string $price_id Price ID.
	 *
	 * @return array[]
	 */
	public static function get_subscriptions_for_price( string $price_id ): array {
		$subscriptions = [];
		$list          = self::get_client()->subscriptions->all(
			[
				'price'  => $price_id,
				'status' => 'all',
				'limit'  => 100,
			]
		);
		foreach ( $list->autoPagingIterator() as $subscription ) {
			$subscriptions[] = $subscription->toArray();
		}
		return $subscriptions;
	}
}
