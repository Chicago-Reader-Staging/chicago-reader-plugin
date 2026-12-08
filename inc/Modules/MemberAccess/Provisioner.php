<?php
/**
 * Member Access provisioner.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Brings the site in line with one Stripe Subscription's current state.
 * Changes for one Stripe Customer run under that Customer's lock.
 */
final class Provisioner {
	/**
	 * Sync one Stripe Subscription.
	 * Creates only when active with an approved Price; a linked one follows Stripe's status.
	 *
	 * @param string     $subscription_id Stripe Subscription ID.
	 * @param array|null $session         Checkout Session, for checkout.session.completed.
	 * @param string     $source          Event ID or `reconcile`, for the log.
	 * @param array|null $subscription    The Subscription, when the caller just listed it from Stripe.
	 *
	 * @return string Outcome: ignored, no_change, created or updated.
	 *
	 * @throws Lock_Exception     When another job holds the Stripe Customer's lock.
	 * @throws Conflict_Exception When a person has to resolve the case.
	 */
	public static function sync( string $subscription_id, ?array $session = null, string $source = '', ?array $subscription = null ): string {
		$subscription = $subscription ?? Stripe_Api::get_subscription( $subscription_id );
		$quiet        = 'reconcile' === $source;
		$customer_id  = is_array( $subscription['customer'] ) ? $subscription['customer']['id'] : (string) $subscription['customer'];
		$context      = [
			'source'          => $source,
			'subscription_id' => $subscription_id,
			'customer_id'     => $customer_id,
		];

		if ( (bool) ( $subscription['livemode'] ?? false ) !== ( 'live' === Settings::get( 'mode' ) ) ) {
			if ( ! $quiet ) {
				Store::log( 'ignored', $context + [ 'detail' => 'Wrong mode.' ] );
			}
			return 'ignored';
		}

		$target   = Status_Map::site_status( $subscription );
		$existing = Member_Subscription::find( $subscription_id );
		if ( ! $existing ) {
			if ( ! Status_Map::has_approved_price( $subscription, (array) Settings::get( 'approved_prices' ) ) ) {
				if ( ! $quiet ) {
					Store::log( 'ignored', $context + [ 'detail' => 'No approved Price.' ] );
				}
				return 'ignored';
			}
			if ( Status_Map::ACTIVE !== $target ) {
				if ( ! $quiet ) {
					Store::log( 'no_change', $context + [ 'detail' => 'Stripe status ' . $subscription['status'] ] );
				}
				return 'no_change';
			}
		}

		$lock_key   = 'customer:' . $customer_id;
		$lock_token = Store::lock( $lock_key );
		if ( null === $lock_token ) {
			throw new Lock_Exception( 'Another job holds the lock for this Stripe Customer.' );
		}

		try {
			// Read both again under the lock; the earlier reads may be stale.
			$existing     = Member_Subscription::find( $subscription_id );
			$subscription = Stripe_Api::get_subscription( $subscription_id );
			$target       = Status_Map::site_status( $subscription );
			if ( ! $existing && ( Status_Map::ACTIVE !== $target || ! Status_Map::has_approved_price( $subscription, (array) Settings::get( 'approved_prices' ) ) ) ) {
				return 'no_change';
			}
			if ( $existing ) {
				$target = Status_Map::linked_site_status( $subscription, (array) Settings::get( 'approved_prices' ) );
			}

			$customer = Stripe_Api::get_customer( $customer_id );
			if ( ! empty( $customer['deleted'] ) ) {
				$customer = [
					'id'    => $customer_id,
					'email' => '',
				];
			}

			// Fetch the checkout session so its email and name are used to match the account.
			if ( ! $session && ! $existing ) {
				$session = Stripe_Api::get_checkout_session_for_subscription( $subscription_id );
			}

			// Write nothing unless the lock still holds.
			self::renew_lock_or_fail( $lock_key, $lock_token );

			if ( $existing ) {
				$user_id = (int) $existing->get_customer_id();
				Store::map_customer( $customer_id, $user_id );
			} else {
				$details = [];
				if ( $session ) {
					$details = [
						'email' => $session['customer_details']['email'] ?? '',
						'name'  => $session['customer_details']['name'] ?? '',
					];
				}
				try {
					$user_id = Accounts::find_or_create( $customer, $details );
				} catch ( Conflict_Exception $e ) {
					throw $e->with_context( $context );
				}
			}
			$context['user_id'] = $user_id;

			if ( $session ) {
				$shipping = $session['collected_information']['shipping_details'] ?? ( $session['shipping_details'] ?? null );
				if ( $shipping ) {
					Accounts::maybe_copy_shipping( $user_id, $shipping, $context );
				}
			}

			// Cancelled on the site but active in Stripe: retire it and create a new one.
			if ( $existing && Status_Map::ACTIVE === $target && in_array( $existing->get_status(), [ 'cancelled', 'expired' ], true ) && Status_Map::has_approved_price( $subscription, (array) Settings::get( 'approved_prices' ) ) ) {
				Member_Subscription::retire( $existing );
				$existing = null;
			}

			self::renew_lock_or_fail( $lock_key, $lock_token );

			$outcome = 'no_change';
			if ( ! $existing ) {
				if ( Status_Map::ACTIVE === $target ) {
					$created = Member_Subscription::create( $user_id, $subscription_id, (int) ( $subscription['start_date'] ?? time() ) );
					$outcome = 'created';
					Store::log( 'created', $context + [ 'detail' => 'Site subscription ' . $created->get_id() ] );
				}
			} elseif ( Member_Subscription::apply_status( $existing, $target ) ) {
				$outcome = 'updated';
				Store::log( 'updated', $context + [ 'detail' => 'Now ' . $existing->get_status() ] );
			}

			if ( ! empty( $customer['email'] ) ) {
				Accounts::check_email( $user_id, $customer );
			}
			return $outcome;
		} finally {
			Store::unlock( $lock_key, $lock_token );
		}
	}

	/**
	 * Handle customer.updated under the Customer lock: copy the shipping address and check the email.
	 *
	 * @param array  $customer Stripe Customer, as read from Stripe.
	 * @param string $source   Event ID.
	 *
	 * @return string Outcome: no_change or updated.
	 *
	 * @throws Lock_Exception When another job holds the Stripe Customer's lock.
	 */
	public static function sync_customer( array $customer, string $source ): string {
		$lock_key   = 'customer:' . $customer['id'];
		$lock_token = Store::lock( $lock_key );
		if ( null === $lock_token ) {
			throw new Lock_Exception( 'Another job holds the lock for this Stripe Customer.' );
		}
		try {
			return self::sync_customer_locked( $customer, $source );
		} finally {
			Store::unlock( $lock_key, $lock_token );
		}
	}

	/**
	 * The work of sync_customer(), with the lock held.
	 *
	 * @param array  $customer Stripe Customer, as read from Stripe.
	 * @param string $source   Event ID.
	 *
	 * @return string Outcome: no_change or updated.
	 */
	private static function sync_customer_locked( array $customer, string $source ): string {
		$user_id = Store::get_user_for_customer( $customer['id'] );
		if ( ! $user_id ) {
			return 'no_change';
		}
		if ( ! get_userdata( $user_id ) ) {
			Store::unmap_customer( $customer['id'] );
			return 'no_change';
		}
		if ( ! empty( $customer['shipping'] ) ) {
			Accounts::maybe_copy_shipping(
				$user_id,
				$customer['shipping'],
				[
					'source'      => $source,
					'customer_id' => $customer['id'],
					'user_id'     => $user_id,
				]
			);
		}
		Accounts::check_email( $user_id, $customer );
		Store::log(
			'customer_updated',
			[
				'source'      => $source,
				'customer_id' => $customer['id'],
				'user_id'     => $user_id,
			]
		);
		return 'updated';
	}

	/**
	 * Extend the Customer lock, or stop: a job that outlived its lease must not write.
	 *
	 * @param string $lock_key   Lock key.
	 * @param string $lock_token Token Store::lock() returned.
	 *
	 * @throws \RuntimeException When the lock was lost, so the attempt counts.
	 */
	private static function renew_lock_or_fail( string $lock_key, string $lock_token ): void {
		if ( ! Store::renew_lock( $lock_key, $lock_token ) ) {
			throw new \RuntimeException( esc_html__( 'The lock for this Stripe Customer ran out before the write.', 'chicago-reader' ) );
		}
	}
}
