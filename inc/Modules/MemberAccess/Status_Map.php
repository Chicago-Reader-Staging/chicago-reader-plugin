<?php
/**
 * Maps a Stripe Subscription's current state to the site subscription status.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * The status table from the plan, Phase 4.
 */
class Status_Map {

	/** No site subscription should exist yet. */
	const NONE = 'none';

	/** Site subscription active: member access. */
	const ACTIVE = 'active';

	/** Site subscription on hold: no access. Newspack grants none without a WCS payment retry. */
	const ON_HOLD = 'on-hold';

	/** Site subscription cancelled: no access. */
	const CANCELLED = 'cancelled';

	/**
	 * Site status for a Stripe Subscription.
	 *
	 * A scheduled cancellation (cancel_at_period_end or cancel_at) and paused
	 * collection keep the Subscription "active" in Stripe, so access stays
	 * until Stripe cancels it.
	 *
	 * @param array $subscription Stripe Subscription as an array.
	 * @return string One of the class constants.
	 */
	public static function site_status( array $subscription ) {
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
			case 'incomplete':
			default:
				return self::NONE;
		}
	}

	/**
	 * Salesforce-facing label for the same state, kept here so both sides use one table.
	 *
	 * @param array $subscription Stripe Subscription as an array.
	 * @return string Active, Lapsed, Ended or Pending.
	 */
	public static function membership_status( array $subscription ) {
		$map = array(
			self::ACTIVE    => 'Active',
			self::ON_HOLD   => 'Lapsed',
			self::CANCELLED => 'Ended',
			self::NONE      => 'Pending',
		);
		return $map[ self::site_status( $subscription ) ];
	}

	/**
	 * Whether a Subscription carries at least one approved Price.
	 *
	 * @param array    $subscription    Stripe Subscription as an array.
	 * @param string[] $approved_prices Approved Price IDs.
	 * @return bool
	 */
	public static function has_approved_price( array $subscription, array $approved_prices ) {
		if ( empty( $approved_prices ) ) {
			return false;
		}
		foreach ( $subscription['items']['data'] ?? array() as $item ) {
			$price_id = $item['price']['id'] ?? ( $item['price'] ?? '' );
			if ( is_string( $price_id ) && in_array( $price_id, $approved_prices, true ) ) {
				return true;
			}
		}
		return false;
	}
}
