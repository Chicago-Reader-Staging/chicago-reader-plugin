<?php
/**
 * Creates and updates the $0 Complimentary member subscription.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Follows Newspack's own migration tool (cli/class-teams-migration.php) and changes
 * status only through WooCommerce Subscriptions methods, so Newspack's data events
 * rebuild reader data on their own.
 */
class Member_Subscription {

	const META = '_cr_stripe_subscription_id';

	/**
	 * Site subscription for a Stripe Subscription.
	 *
	 * @param string $stripe_subscription_id Stripe Subscription ID.
	 * @return \WC_Subscription|null
	 */
	public static function find( $stripe_subscription_id ) {
		$found = wcs_get_subscriptions(
			array(
				'subscriptions_per_page' => 1,
				'subscription_status'    => 'any',
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => self::META,
						'value' => $stripe_subscription_id,
					),
				),
			)
		);
		return $found ? reset( $found ) : null;
	}

	/**
	 * Every site subscription that carries a Stripe Subscription ID.
	 *
	 * @return \WC_Subscription[]
	 */
	public static function all_linked() {
		return wcs_get_subscriptions(
			array(
				'subscriptions_per_page' => -1,
				'subscription_status'    => 'any',
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => self::META,
						'compare' => 'EXISTS',
					),
				),
			)
		);
	}

	/**
	 * Create an active member subscription.
	 *
	 * @param int    $user_id                User ID.
	 * @param string $stripe_subscription_id Stripe Subscription ID.
	 * @param int    $start                  Stripe start date, Unix time.
	 * @return \WC_Subscription
	 * @throws \RuntimeException On any failure; nothing half-made is left active.
	 */
	public static function create( $user_id, $stripe_subscription_id, $start ) {
		$product = wc_get_product( (int) Settings::get( 'member_product_id' ) );
		if ( ! $product || 'publish' !== $product->get_status() ) {
			throw new \RuntimeException( 'Member product missing or not published.' );
		}
		$period   = $product->get_meta( '_subscription_period' ) ? $product->get_meta( '_subscription_period' ) : 'month';
		$interval = (int) $product->get_meta( '_subscription_period_interval' ) ? (int) $product->get_meta( '_subscription_period_interval' ) : 1;
		$start    = min( (int) $start, time() - 1 );

		$sub = wcs_create_subscription(
			array(
				'customer_id'      => $user_id,
				'status'           => 'pending',
				'billing_period'   => $period,
				'billing_interval' => $interval,
				'currency'         => get_woocommerce_currency(),
				'start_date'       => gmdate( 'Y-m-d H:i:s', $start ),
				'created_via'      => 'admin',
			)
		);
		if ( is_wp_error( $sub ) ) {
			throw new \RuntimeException( 'wcs_create_subscription failed: ' . $sub->get_error_message() );
		}

		try {
			$item = new \WC_Order_Item_Product();
			$item->set_product( $product );
			$item->set_quantity( 1 );
			$item->set_subtotal( 0 );
			$item->set_total( 0 );
			$sub->add_item( $item );
			$sub->calculate_totals();

			$sub->update_dates(
				array(
					'next_payment' => gmdate( 'Y-m-d H:i:s', self::next_future_payment( $start, $interval, $period ) ),
				)
			);
			$sub->update_meta_data( self::META, $stripe_subscription_id );
			$sub->save();
			$sub->update_status( 'active' );
		} catch ( \Throwable $e ) {
			// Leave nothing that could grant access: a pending subscription grants none,
			// and deleting it lets the retry start clean.
			$sub->delete( true );
			throw new \RuntimeException( 'Member subscription creation failed: ' . $e->getMessage() );
		}
		return $sub;
	}

	/**
	 * First payment date after now, stepping from the start by the billing interval,
	 * as the Newspack migration tool does.
	 *
	 * @param int    $start    Unix start.
	 * @param int    $interval Interval.
	 * @param string $period   day, week, month or year.
	 * @return int Unix time.
	 */
	public static function next_future_payment( $start, $interval, $period ) {
		$next = (int) $start;
		$now  = time();
		$guard = 0;
		while ( $next <= $now && $guard++ < 1000 ) {
			$next = (int) wcs_add_time( $interval, $period, $next );
		}
		return $next;
	}

	/**
	 * Move a site subscription to the target status using WCS methods.
	 *
	 * @param \WC_Subscription $sub    Site subscription.
	 * @param string           $target Status_Map constant.
	 * @return bool Whether anything changed.
	 */
	public static function apply( $sub, $target ) {
		$status = $sub->get_status();
		if ( Status_Map::ACTIVE === $target && in_array( $status, array( 'on-hold', 'pending' ), true ) ) {
			$sub->update_status( 'active' );
			return true;
		}
		if ( Status_Map::ON_HOLD === $target && in_array( $status, array( 'active', 'pending-cancel' ), true ) ) {
			$sub->update_status( 'on-hold' );
			return true;
		}
		if ( Status_Map::CANCELLED === $target && ! in_array( $status, array( 'cancelled', 'expired' ), true ) ) {
			$sub->update_status( 'cancelled' );
			return true;
		}
		return false;
	}
}
