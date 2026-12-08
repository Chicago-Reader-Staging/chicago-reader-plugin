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
 * `on-hold` means no access until Stripe collects again.
 */
final class Status_Map {
	/**
	 * No site subscription yet: the first payment has not gone through.
	 */
	const NONE = 'none';

	/**
	 * Active: member access.
	 */
	const ACTIVE = 'active';

	/**
	 * On hold: no access while Stripe retries the payment.
	 */
	const ON_HOLD = 'on-hold';

	/**
	 * Cancelled: no access.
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
				// `incomplete`: the first payment is still open.
				return self::NONE;
		}
	}

	/**
	 * Site status for a linked site subscription, with the approved Price rule applied.
	 * An active Subscription without an approved Price goes on hold, so it can be reactivated.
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
	 * Membership status label for the same state.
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
	 * Metadata is not used: anyone with Dashboard access can edit it.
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
