<?php
/**
 * Brings the site in line with one Stripe Subscription's current state.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Used by the webhook worker and by reconciliation, so both give the same result.
 */
class Provisioner {

	/**
	 * Sync one Stripe Subscription.
	 *
	 * @param string     $subscription_id Stripe Subscription ID.
	 * @param array|null $session         Checkout Session for checkout.session.completed.
	 * @param string     $source          Event ID or "reconcile", for the log.
	 * @return string Outcome code.
	 * @throws \RuntimeException On failures to retry. Conflict_Exception, from Accounts, on conflicts.
	 */
	public static function sync( $subscription_id, $session = null, $source = '' ) {
		$account = (string) Settings::get( 'stripe_account' );
		$sub     = Stripe_Api::subscription( $subscription_id );

		// Only this account, this mode, approved Prices.
		$live = 'live' === Settings::get( 'mode' );
		if ( (bool) ( $sub['livemode'] ?? false ) !== $live ) {
			Store::log(
				'ignored',
				array(
					'source' => $source,
					'subscription_id' => $subscription_id,
					'detail' => 'Wrong mode.',
				) 
			);
			return 'ignored';
		}
		if ( ! Status_Map::has_approved_price( $sub, (array) Settings::get( 'approved_prices' ) ) ) {
			Store::log(
				'ignored',
				array(
					'source' => $source,
					'subscription_id' => $subscription_id,
					'detail' => 'No approved Price.',
				) 
			);
			return 'ignored';
		}

		$target      = Status_Map::site_status( $sub );
		$customer_id = is_array( $sub['customer'] ) ? $sub['customer']['id'] : (string) $sub['customer'];
		$existing    = Member_Subscription::find( $subscription_id );

		// Nothing to create, and nothing exists.
		if ( ! $existing && Status_Map::ACTIVE !== $target ) {
			Store::log(
				'no_change',
				array(
					'source' => $source,
					'customer_id' => $customer_id,
					'subscription_id' => $subscription_id,
					'detail' => 'Stripe status ' . $sub['status'],
				) 
			);
			return 'no_change';
		}

		$lock = 'customer:' . $customer_id;
		if ( ! Store::lock( $lock ) ) {
			throw new \RuntimeException( 'Another job holds the lock for this Customer.' );
		}
		try {
			$customer = Stripe_Api::customer( $customer_id );
			if ( ! empty( $customer['deleted'] ) ) {
				$customer = array(
					'id'    => $customer_id,
					'email' => '',
				);
			}
			$details = array();
			if ( $session ) {
				$details = array(
					'email' => $session['customer_details']['email'] ?? '',
					'name'  => $session['customer_details']['name'] ?? '',
				);
			}

			if ( $existing ) {
				$user_id = (int) $existing->get_customer_id();
				Store::map_customer( $account, $customer_id, $user_id );
			} else {
				$user_id = Accounts::find_or_create( $account, $customer, $details );
			}

			if ( $session ) {
				$shipping = $session['collected_information']['shipping_details'] ?? ( $session['shipping_details'] ?? null );
				if ( $shipping ) {
					Accounts::copy_shipping( $user_id, $shipping );
				}
			}

			$outcome = 'no_change';
			if ( $existing && in_array( $existing->get_status(), array( 'cancelled', 'expired' ), true ) && Status_Map::ACTIVE === $target ) {
				// Cancelled by hand while Stripe still bills: WCS can't reactivate, so retire
				// the old link and create a new subscription. Stripe decides access.
				$existing->delete_meta_data( Member_Subscription::META );
				$existing->update_meta_data( Member_Subscription::META . '_retired', $subscription_id );
				$existing->save();
				$existing = null;
			}
			if ( ! $existing ) {
				$new     = Member_Subscription::create( $user_id, $subscription_id, (int) ( $sub['start_date'] ?? time() ) );
				$outcome = 'created';
				Store::log(
					'created',
					array(
						'source' => $source,
						'customer_id' => $customer_id,
						'subscription_id' => $subscription_id,
						'user_id' => $user_id,
						'detail' => 'Site subscription ' . $new->get_id(),
					) 
				);
			} elseif ( Member_Subscription::apply( $existing, $target ) ) {
				$outcome = 'updated';
				Store::log(
					'updated',
					array(
						'source' => $source,
						'customer_id' => $customer_id,
						'subscription_id' => $subscription_id,
						'user_id' => $user_id,
						'detail' => 'Now ' . $existing->get_status(),
					) 
				);
			}

			if ( ! empty( $customer['email'] ) ) {
				Accounts::check_email( $user_id, $customer );
			}
			return $outcome;
		} finally {
			Store::unlock( $lock );
		}
	}

	/**
	 * Handle customer.updated: copy the shipping address and check the email for every
	 * mapped user. Never changes the login email.
	 *
	 * @param array  $customer Customer from the event, re-read from Stripe by the caller.
	 * @param string $source   Event ID.
	 * @return string
	 */
	public static function customer_updated( array $customer, $source ) {
		$user_id = Store::user_for_customer( (string) Settings::get( 'stripe_account' ), $customer['id'] );
		if ( ! $user_id ) {
			return 'no_change';
		}
		if ( ! empty( $customer['shipping'] ) ) {
			Accounts::copy_shipping( $user_id, $customer['shipping'] );
		}
		Accounts::check_email( $user_id, $customer );
		Store::log(
			'customer_updated',
			array(
				'source' => $source,
				'customer_id' => $customer['id'],
				'user_id' => $user_id,
			) 
		);
		return 'updated';
	}
}
