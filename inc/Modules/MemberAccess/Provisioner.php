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
 *
 * The webhook worker and the daily reconciliation both call sync(), so a missed event and a
 * delivered one end in the same place. Only Subscriptions in the configured mode that carry an
 * approved Price are acted on; anything else on the print Stripe account is ignored.
 *
 * Changes for one Stripe Customer run under that Customer's lock, so a webhook and the
 * reconciliation cannot both create a subscription for the same member.
 */
final class Provisioner {
	/**
	 * Sync one Stripe Subscription.
	 *
	 * A Subscription with no site subscription yet is created only when it carries an approved
	 * Price and Stripe counts it as active. A linked one follows Stripe's status whatever its
	 * Price, so a Price change in the Dashboard can never keep access after Stripe ends it.
	 *
	 * Stripe and WooCommerce failures surface as exceptions for the worker to retry, and a
	 * conflict surfaces as Conflict_Exception with the Stripe Customer and Subscription.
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
		$account      = (string) Settings::get( 'stripe_account' );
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
			// Read both again under the lock: a job that held it may have just created or cancelled
			// the site subscription, and the Subscription read above, or listed by the
			// reconciliation, may be minutes old.
			$existing     = Member_Subscription::find( $subscription_id );
			$subscription = Stripe_Api::get_subscription( $subscription_id );
			$target       = Status_Map::site_status( $subscription );
			if ( ! $existing && ( Status_Map::ACTIVE !== $target || ! Status_Map::has_approved_price( $subscription, (array) Settings::get( 'approved_prices' ) ) ) ) {
				return 'no_change';
			}

			$customer = Stripe_Api::get_customer( $customer_id );
			if ( ! empty( $customer['deleted'] ) ) {
				$customer = [
					'id'    => $customer_id,
					'email' => '',
				];
			}

			// A checkout event can arrive before the Subscription is active, and the event that
			// creates the site subscription then carries no session: read it from Stripe, before
			// the account is matched, so the checkout's email and name are used.
			if ( ! $session && ! $existing ) {
				$session = Stripe_Api::get_checkout_session_for_subscription( $subscription_id );
			}

			// The Stripe reads above can be slow; nothing is written unless the lock still holds.
			self::renew_lock_or_fail( $lock_key, $lock_token );

			if ( $existing ) {
				$user_id = (int) $existing->get_customer_id();
				Store::map_customer( $account, $customer_id, $user_id );
			} else {
				$details = [];
				if ( $session ) {
					$details = [
						'email' => $session['customer_details']['email'] ?? '',
						'name'  => $session['customer_details']['name'] ?? '',
					];
				}
				try {
					$user_id = Accounts::find_or_create( $account, $customer, $details );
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

			// Cancelled by hand while Stripe still bills: WooCommerce Subscriptions cannot reactivate
			// it, so it is retired and a new one created, for an approved Price only.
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
	 * Handle customer.updated: copy the shipping address and check the email.
	 *
	 * @param array  $customer Stripe Customer, as read from Stripe.
	 * @param string $source   Event ID.
	 *
	 * Runs under the same Customer lock as sync(), which writes the same shipping address.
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
		$account = (string) Settings::get( 'stripe_account' );
		$user_id = Store::get_user_for_customer( $account, $customer['id'] );
		if ( ! $user_id ) {
			return 'no_change';
		}
		if ( ! get_userdata( $user_id ) ) {
			Store::unmap_customer( $account, $customer['id'] );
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
