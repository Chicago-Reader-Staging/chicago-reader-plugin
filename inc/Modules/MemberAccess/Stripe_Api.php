<?php
/**
 * Read-only Stripe calls for the print-subscription account.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper over stripe-php with the site's restricted read key.
 */
class Stripe_Api {

	/** Webhook API version the endpoint is pinned to. */
	const API_VERSION = '2026-08-26.dahlia'; // stripe-php 21.3.1 ApiVersion::CURRENT; the webhook endpoint uses the same version.

	/**
	 * Client instance.
	 *
	 * @return \Stripe\StripeClient
	 * @throws \RuntimeException When no key is saved.
	 */
	private static function client() {
		$key = (string) Settings::get( 'stripe_key' );
		if ( '' === $key ) {
			throw new \RuntimeException( 'No Stripe key saved.' );
		}
		return new \Stripe\StripeClient(
			array(
				'api_key'        => $key,
				'stripe_version' => self::API_VERSION,
				'max_network_retries' => 2,
			)
		);
	}

	/**
	 * Verify a webhook payload against the current and next secrets.
	 *
	 * @param string $payload   Raw body.
	 * @param string $signature Stripe-Signature header.
	 * @return array Event as an array.
	 * @throws \UnexpectedValueException When no secret verifies it.
	 */
	public static function verify_event( $payload, $signature ) {
		foreach ( Settings::webhook_secrets() as $secret ) {
			try {
				$event = \Stripe\Webhook::constructEvent( $payload, $signature, $secret );
				return $event->toArray();
			} catch ( \Stripe\Exception\SignatureVerificationException $e ) {
				continue;
			}
		}
		throw new \UnexpectedValueException( 'Signature did not verify.' );
	}

	/**
	 * Retrieve a Subscription with its items.
	 *
	 * @param string $id Subscription ID.
	 * @return array
	 */
	public static function subscription( $id ) {
		return self::client()->subscriptions->retrieve( $id )->toArray();
	}

	/**
	 * Retrieve a Customer. Deleted Customers come back with deleted=true.
	 *
	 * @param string $id Customer ID.
	 * @return array
	 */
	public static function customer( $id ) {
		return self::client()->customers->retrieve( $id )->toArray();
	}

	/**
	 * Retrieve a Checkout Session.
	 *
	 * @param string $id Session ID.
	 * @return array
	 */
	public static function checkout_session( $id ) {
		return self::client()->checkout->sessions->retrieve( $id )->toArray();
	}

	/**
	 * Every Subscription for a Price, any status, following pagination.
	 *
	 * @param string $price_id Price ID.
	 * @return array[]
	 */
	public static function subscriptions_for_price( $price_id ) {
		$out  = array();
		$list = self::client()->subscriptions->all(
			array(
				'price'  => $price_id,
				'status' => 'all',
				'limit'  => 100,
			)
		);
		foreach ( $list->autoPagingIterator() as $sub ) {
			$out[] = $sub->toArray();
		}
		return $out;
	}

	/**
	 * Every Subscription for a Customer, any status.
	 *
	 * @param string $customer_id Customer ID.
	 * @return array[]
	 */
	public static function subscriptions_for_customer( $customer_id ) {
		$out  = array();
		$list = self::client()->subscriptions->all(
			array(
				'customer' => $customer_id,
				'status'   => 'all',
				'limit'    => 100,
			)
		);
		foreach ( $list->autoPagingIterator() as $sub ) {
			$out[] = $sub->toArray();
		}
		return $out;
	}
}
