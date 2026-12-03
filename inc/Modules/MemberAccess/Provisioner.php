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
	 * Stripe and WooCommerce failures surface as exceptions for the worker to retry, and
	 * Accounts throws Conflict_Exception for a conflict.
	 *
	 * @param string     $subscription_id Stripe Subscription ID.
	 * @param array|null $session         Checkout Session, for checkout.session.completed.
	 * @param string     $source          Event ID or `reconcile`, for the log.
	 * @param array|null $subscription    The Subscription, when the caller just listed it from Stripe.
	 *
	 * @return string Outcome: ignored, no_change, created or updated.
	 *
	 * @throws Lock_Exception When another job holds the Stripe Customer's lock.
	 */
	public static function sync( string $subscription_id, ?array $session = null, string $source = '', ?array $subscription = null ): string {
		$account      = (string) Settings::get( 'stripe_account' );
		$subscription = $subscription ?? Stripe_Api::get_subscription( $subscription_id );
		$quiet        = 'reconcile' === $source;
		$context      = [
			'source'          => $source,
			'subscription_id' => $subscription_id,
		];

		if ( (bool) ( $subscription['livemode'] ?? false ) !== ( 'live' === Settings::get( 'mode' ) ) ) {
			if ( ! $quiet ) {
				Store::log( 'ignored', $context + [ 'detail' => 'Wrong mode.' ] );
			}
			return 'ignored';
		}
		if ( ! Status_Map::has_approved_price( $subscription, (array) Settings::get( 'approved_prices' ) ) ) {
			if ( ! $quiet ) {
				Store::log( 'ignored', $context + [ 'detail' => 'No approved Price.' ] );
			}
			return 'ignored';
		}

		$target                 = Status_Map::site_status( $subscription );
		$customer_id            = is_array( $subscription['customer'] ) ? $subscription['customer']['id'] : (string) $subscription['customer'];
		$context['customer_id'] = $customer_id;
		$existing               = Member_Subscription::find( $subscription_id );

		if ( ! $existing && Status_Map::ACTIVE !== $target ) {
			if ( ! $quiet ) {
				Store::log( 'no_change', $context + [ 'detail' => 'Stripe status ' . $subscription['status'] ] );
			}
			return 'no_change';
		}

		$lock_key = 'customer:' . $customer_id;
		if ( ! Store::lock( $lock_key ) ) {
			throw new Lock_Exception( 'Another job holds the lock for this Stripe Customer.' );
		}

		try {
			// Look again under the lock: a job that held it may have just created the subscription.
			$existing = Member_Subscription::find( $subscription_id );

			$customer = Stripe_Api::get_customer( $customer_id );
			if ( ! empty( $customer['deleted'] ) ) {
				$customer = [
					'id'    => $customer_id,
					'email' => '',
				];
			}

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
				$user_id = Accounts::find_or_create( $account, $customer, $details );
			}
			$context['user_id'] = $user_id;

			if ( $session ) {
				$shipping = $session['collected_information']['shipping_details'] ?? ( $session['shipping_details'] ?? null );
				if ( $shipping ) {
					Accounts::copy_shipping( $user_id, $shipping );
				}
			}

			if ( $existing && Status_Map::ACTIVE === $target && in_array( $existing->get_status(), [ 'cancelled', 'expired' ], true ) ) {
				Member_Subscription::retire( $existing );
				$existing = null;
			}

			$outcome = 'no_change';
			if ( ! $existing ) {
				$created = Member_Subscription::create( $user_id, $subscription_id, (int) ( $subscription['start_date'] ?? time() ) );
				$outcome = 'created';
				Store::log( 'created', $context + [ 'detail' => 'Site subscription ' . $created->get_id() ] );
			} elseif ( Member_Subscription::apply_status( $existing, $target ) ) {
				$outcome = 'updated';
				Store::log( 'updated', $context + [ 'detail' => 'Now ' . $existing->get_status() ] );
			}

			if ( ! empty( $customer['email'] ) ) {
				Accounts::check_email( $user_id, $customer );
			}
			return $outcome;
		} finally {
			Store::unlock( $lock_key );
		}
	}

	/**
	 * Handle customer.updated: copy the shipping address and check the email.
	 *
	 * @param array  $customer Stripe Customer, as read from Stripe.
	 * @param string $source   Event ID.
	 *
	 * @return string Outcome: no_change or updated.
	 */
	public static function sync_customer( array $customer, string $source ): string {
		$user_id = Store::get_user_for_customer( (string) Settings::get( 'stripe_account' ), $customer['id'] );
		if ( ! $user_id ) {
			return 'no_change';
		}
		if ( ! empty( $customer['shipping'] ) ) {
			Accounts::copy_shipping( $user_id, $customer['shipping'] );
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
}
