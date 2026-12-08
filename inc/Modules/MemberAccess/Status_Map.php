<?php
/**
 * Member Access status table.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Maps a Stripe Subscription's current state to the status of the member's site subscription.
 *
 * Stripe decides access and the site follows it, so this table is the whole of the access
 * rule. Newspack counts only `active` and `pending-cancel` as access
 * (WooCommerce_Connection::ACTIVE_SUBSCRIPTION_STATUSES); `on-hold` grants access only while
 * WooCommerce Subscriptions has a payment retry scheduled, which a $0 subscription never has.
 * So `on-hold` here means no access until Stripe collects again.
 *
 * A scheduled cancellation (`cancel_at_period_end` or `cancel_at`) and paused collection both
 * leave the Stripe Subscription `active`, so the member keeps access until Stripe ends it.
 */
final class Status_Map {
	/**
	 * No site subscription should exist yet: the first payment has not gone through.
	 */
	const NONE = 'none';

	/**
	 * The site subscription is active: member access.
	 */
	const ACTIVE = 'active';

	/**
	 * The site subscription is on hold: no access while Stripe retries the payment.
	 */
	const ON_HOLD = 'on-hold';

	/**
	 * The site subscription is cancelled: no access.
	 */
	const CANCELLED = 'cancelled';

	/**
	 * Site status for a Stripe Subscription.
	 *
	 * @param array $subscription Stripe Subscription as an array.
	 *
	 * @return string One of the class constants.
	 */
	public static function site_status( array $subscription ): string {
		switch ( $subscription['status'] ?? '' ) {
			case 'active':
			case 'trialing':
				return self::ACTIVE;
			case 'past_due':
			case 'unpaid':
			case 'paused':
				return self::ON_HOLD;
			case 'canceled':
			case 'incomplete_expired':
				return self::CANCELLED;
			default:
				// `incomplete`: the first payment is still open, and Stripe expires it after 23 hours.
				return self::NONE;
		}
	}

	/**
	 * Site status for a linked site subscription, with the approved Price rule applied.
	 *
	 * Access follows the print Price, the way Stripe Entitlements follow a Subscription's
	 * products: a Subscription that is still billing but no longer carries an approved Price,
	 * because the Price was swapped or removed, is not a print membership, so its site
	 * subscription goes on hold and grants no access. On hold rather than cancelled, because
	 * WooCommerce Subscriptions can reactivate an on-hold subscription: if an approved Price is
	 * put back, the next sync makes it active again.
	 *
	 * @param array    $subscription    Stripe Subscription as an array.
	 * @param string[] $approved_prices Approved Price IDs.
	 *
	 * @return string One of the class constants.
	 */
	public static function linked_site_status( array $subscription, array $approved_prices ): string {
		$status = self::site_status( $subscription );
		if ( self::ACTIVE === $status && ! self::has_approved_price( $subscription, $approved_prices ) ) {
			return self::ON_HOLD;
		}
		return $status;
	}

	/**
	 * Membership status label for the same state, so the site and Salesforce read from one table.
	 *
	 * @param array $subscription Stripe Subscription as an array.
	 *
	 * @return string Active, Lapsed, Ended or Pending.
	 */
	public static function membership_status( array $subscription ): string {
		$labels = [
			self::ACTIVE    => 'Active',
			self::ON_HOLD   => 'Lapsed',
			self::CANCELLED => 'Ended',
			self::NONE      => 'Pending',
		];
		return $labels[ self::site_status( $subscription ) ];
	}

	/**
	 * Whether a Stripe Subscription carries at least one approved Price.
	 *
	 * The approved Price list is what tells a print subscription apart from anything else on the
	 * same Stripe account. Metadata is not used: anyone with Dashboard access can edit it.
	 *
	 * @param array    $subscription    Stripe Subscription as an array.
	 * @param string[] $approved_prices Approved Price IDs.
	 *
	 * @return bool
	 */
	public static function has_approved_price( array $subscription, array $approved_prices ): bool {
		if ( empty( $approved_prices ) ) {
			return false;
		}
		foreach ( $subscription['items']['data'] ?? [] as $item ) {
			$price_id = $item['price']['id'] ?? ( $item['price'] ?? '' );
			if ( is_string( $price_id ) && in_array( $price_id, $approved_prices, true ) ) {
				return true;
			}
		}
		return false;
	}
}
