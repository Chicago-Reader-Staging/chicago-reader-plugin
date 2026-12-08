<?php
/**
 * Member Access site subscription.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and updates the $0 Complimentary WooCommerce subscription that gives member access.
 *
 * Creation follows Newspack's own migration tool (cli/class-teams-migration.php): a pending
 * subscription with the product's billing period, one $0 line item, totals, a next payment
 * date stepped forward from the start, then `active`. The next payment date is kept because
 * Newspack's fix_missing_next_payment_dates command treats a missing one as broken, and
 * Zero_Total_Renewals keeps the $0 renewal quiet.
 *
 * Status changes go only through update_status(), so WooCommerce Subscriptions fires
 * woocommerce_subscription_status_updated and Newspack's data events rebuild the reader's
 * data (active subscriptions, access) on their own.
 *
 * Each site subscription stores its Stripe Subscription ID, so one Stripe Subscription never
 * makes two site subscriptions, and a subscription added by hand (no ID) is never touched. It
 * also stores the Stripe mode it came from, so a site subscription is cancelled as missing
 * only when the plugin is set to that same mode.
 */
final class Member_Subscription {
	/**
	 * Subscription meta holding the Stripe Subscription ID.
	 */
	const STRIPE_SUBSCRIPTION_META = '_chicago_reader_stripe_subscription_id';

	/**
	 * Subscription meta holding the Stripe mode the subscription came from: test or live.
	 */
	const STRIPE_MODE_META = '_chicago_reader_stripe_mode';

	/**
	 * Subscription meta holding a Stripe Subscription ID that no longer controls the subscription.
	 */
	const RETIRED_STRIPE_SUBSCRIPTION_META = '_chicago_reader_retired_stripe_subscription_id';

	/**
	 * Site subscription for a Stripe Subscription.
	 *
	 * @param string $stripe_subscription_id Stripe Subscription ID.
	 *
	 * @return \WC_Subscription|null
	 */
	public static function find( string $stripe_subscription_id ): ?\WC_Subscription {
		$found = wcs_get_subscriptions(
			[
				'subscriptions_per_page' => 1,
				'subscription_status'    => 'any',
				'meta_query'             => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'   => self::STRIPE_SUBSCRIPTION_META,
						'value' => $stripe_subscription_id,
					],
				],
			]
		);
		return $found ? reset( $found ) : null;
	}

	/**
	 * One page of open site subscriptions that carry a Stripe Subscription ID, oldest first.
	 * Ended ones are left out, so the daily reconciliation does not load the whole history.
	 *
	 * @param int $limit  Page size.
	 * @param int $offset Number to skip.
	 *
	 * @return \WC_Subscription[]
	 */
	public static function get_open_linked( int $limit, int $offset ): array {
		return array_values(
			wcs_get_subscriptions(
				[
					'subscriptions_per_page' => $limit,
					'offset'                 => $offset,
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'subscription_status'    => [ 'active', 'on-hold', 'pending', 'pending-cancel' ],
					'meta_query'             => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						[
							'key'     => self::STRIPE_SUBSCRIPTION_META,
							'compare' => 'EXISTS',
						],
					],
				]
			)
		);
	}

	/**
	 * Create an active member subscription.
	 *
	 * @param int    $user_id                User ID.
	 * @param string $stripe_subscription_id Stripe Subscription ID.
	 * @param int    $start                  Stripe start date, as a Unix timestamp.
	 *
	 * @return \WC_Subscription
	 *
	 * @throws \RuntimeException On any failure. Nothing half-made is left behind.
	 */
	public static function create( int $user_id, string $stripe_subscription_id, int $start ): \WC_Subscription {
		$product = wc_get_product( (int) Settings::get( 'member_product_id' ) );
		if ( ! self::is_member_product( $product ) ) {
			throw new \RuntimeException( esc_html__( 'The member product must be a published $0 subscription product with Complimentary access turned on.', 'chicago-reader' ) );
		}
		$period   = $product->get_meta( '_subscription_period' ) ? $product->get_meta( '_subscription_period' ) : 'month';
		$interval = (int) $product->get_meta( '_subscription_period_interval' ) ? (int) $product->get_meta( '_subscription_period_interval' ) : 1;
		$start    = min( $start, time() - 1 );

		$subscription = wcs_create_subscription(
			[
				'customer_id'      => $user_id,
				'status'           => 'pending',
				'billing_period'   => $period,
				'billing_interval' => $interval,
				'currency'         => get_woocommerce_currency(),
				'start_date'       => gmdate( 'Y-m-d H:i:s', $start ),
				'created_via'      => 'admin',
			]
		);
		if ( is_wp_error( $subscription ) ) {
			/* translators: %s: error message. */
			throw new \RuntimeException( esc_html( sprintf( __( 'WooCommerce Subscriptions could not create the subscription: %s', 'chicago-reader' ), $subscription->get_error_message() ) ) );
		}

		try {
			$item = new \WC_Order_Item_Product();
			$item->set_product( $product );
			$item->set_quantity( 1 );
			$item->set_subtotal( 0 );
			$item->set_total( 0 );
			$subscription->add_item( $item );

			// The reader's own name and login email, as Newspack's migration tool sets them, so
			// the subscription reads correctly in wp-admin, emails and exports.
			$user = get_userdata( $user_id );
			if ( $user ) {
				$billing_first = get_user_meta( $user_id, 'billing_first_name', true );
				$billing_last  = get_user_meta( $user_id, 'billing_last_name', true );
				$subscription->set_address(
					[
						'first_name' => '' !== $billing_first ? $billing_first : $user->first_name,
						'last_name'  => '' !== $billing_last ? $billing_last : $user->last_name,
						'email'      => $user->user_email,
						'country'    => get_user_meta( $user_id, 'billing_country', true ),
					],
					'billing'
				);
			}
			$subscription->calculate_totals();

			$subscription->update_dates( [ 'next_payment' => gmdate( 'Y-m-d H:i:s', self::get_next_payment_after_now( $start, $interval, $period ) ) ] );
			$subscription->update_meta_data( self::STRIPE_SUBSCRIPTION_META, $stripe_subscription_id );
			$subscription->update_meta_data( self::STRIPE_MODE_META, (string) Settings::get( 'mode' ) );
			$subscription->save();
			$subscription->update_status( 'active' );
		} catch ( \Throwable $e ) {
			// A pending subscription grants no access, and deleting it lets the retry start clean.
			$subscription->delete( true );
			/* translators: %s: error message. */
			throw new \RuntimeException( esc_html( sprintf( __( 'Creating the member subscription failed: %s', 'chicago-reader' ), $e->getMessage() ) ) );
		}
		return $subscription;
	}

	/**
	 * Whether a product can carry member access: published, a subscription product, $0, and
	 * flagged with Newspack's Complimentary access, so readers cannot buy or cancel it and its
	 * subscriptions stay out of revenue reports.
	 *
	 * @param \WC_Product|false|null $product Product.
	 *
	 * @return bool
	 */
	public static function is_member_product( $product ): bool {
		return $product instanceof \WC_Product
			&& 'publish' === $product->get_status()
			&& \WC_Subscriptions_Product::is_subscription( $product )
			&& 0.0 === (float) $product->get_price()
			&& \Newspack\Complimentary_Access::is_complimentary_product( $product );
	}

	/**
	 * First payment date after now, stepping from the start by the billing interval.
	 *
	 * @param int    $start    Start, as a Unix timestamp.
	 * @param int    $interval Billing interval.
	 * @param string $period   day, week, month or year.
	 *
	 * @return int Unix timestamp.
	 */
	public static function get_next_payment_after_now( int $start, int $interval, string $period ): int {
		$next  = $start;
		$now   = time();
		$steps = 0;
		while ( $next <= $now && $steps++ < 1000 ) {
			$next = (int) wcs_add_time( $interval, $period, $next );
		}
		return $next;
	}

	/**
	 * Move a site subscription to a Status_Map status.
	 *
	 * @param \WC_Subscription $subscription Site subscription.
	 * @param string           $target       Status_Map constant.
	 *
	 * @return bool Whether the status changed.
	 */
	public static function apply_status( \WC_Subscription $subscription, string $target ): bool {
		$status = $subscription->get_status();
		if ( Status_Map::ACTIVE === $target && in_array( $status, [ 'on-hold', 'pending', 'pending-cancel' ], true ) ) {
			$subscription->update_status( 'active' );
			return true;
		}
		if ( Status_Map::ON_HOLD === $target && 'active' === $status ) {
			$subscription->update_status( 'on-hold' );
			return true;
		}
		if ( Status_Map::ON_HOLD === $target && 'pending-cancel' === $status ) {
			// WooCommerce Subscriptions cannot put a pending-cancel subscription on hold. It was
			// already ending, and Stripe stopped collecting, so access ends now.
			$subscription->update_status( 'cancelled' );
			return true;
		}
		if ( Status_Map::CANCELLED === $target && ! in_array( $status, [ 'cancelled', 'expired' ], true ) ) {
			$subscription->update_status( 'cancelled' );
			return true;
		}
		return false;
	}

	/**
	 * Unlink a site subscription that was cancelled by hand while Stripe still bills.
	 *
	 * WooCommerce Subscriptions cannot reactivate a cancelled subscription, so the old one keeps
	 * the Stripe ID under the retired key and the caller creates a new one.
	 *
	 * @param \WC_Subscription $subscription Site subscription.
	 */
	public static function retire( \WC_Subscription $subscription ): void {
		$stripe_subscription_id = (string) $subscription->get_meta( self::STRIPE_SUBSCRIPTION_META );
		$subscription->delete_meta_data( self::STRIPE_SUBSCRIPTION_META );
		$subscription->update_meta_data( self::RETIRED_STRIPE_SUBSCRIPTION_META, $stripe_subscription_id );
		$subscription->save();
	}

	/**
	 * Whether a site subscription came from the Stripe mode now in the settings.
	 *
	 * @param \WC_Subscription $subscription Site subscription.
	 *
	 * @return bool
	 */
	public static function is_from_current_mode( \WC_Subscription $subscription ): bool {
		return (string) Settings::get( 'mode' ) === (string) $subscription->get_meta( self::STRIPE_MODE_META );
	}
}
