<?php
/**
 * Daily reconciliation: every approved print Subscription in Stripe against the site.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Repairs drift left by missed webhooks.
 */
class Reconciler {

	const HOOK   = 'cr_member_access_reconcile';
	const STATUS = 'cr_member_access_reconcile_status';

	/**
	 * Schedule the daily run once.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::HOOK, array(), Worker::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::HOOK, array(), Worker::GROUP );
		}
	}

	/**
	 * Run reconciliation.
	 *
	 * @return array Summary.
	 */
	public static function run() {
		$summary = array(
			'started'   => gmdate( 'c' ),
			'checked'   => 0,
			'changed'   => 0,
			'failures'  => 0,
			'conflicts' => 0,
		);
		if ( ! Settings::is_ready() ) {
			$summary['failures'] = 1;
			$summary['error']    = 'Not configured.';
			update_option( self::STATUS, $summary, false );
			return $summary;
		}

		$seen = array();
		foreach ( (array) Settings::get( 'approved_prices' ) as $price_id ) {
			try {
				$subs = Stripe_Api::subscriptions_for_price( $price_id );
			} catch ( \Throwable $e ) {
				++$summary['failures'];
				Store::log(
					'reconcile_failed',
					array(
						'source' => 'reconcile',
						'detail' => Worker::safe_message( $e ),
					) 
				);
				continue;
			}
			foreach ( $subs as $sub ) {
				$seen[ $sub['id'] ] = true;
				self::sync_one( $sub['id'], $summary );
			}
		}

		// Site subscriptions linked to a Stripe Subscription the lists did not return.
		foreach ( Member_Subscription::all_linked() as $site_sub ) {
			$sid = (string) $site_sub->get_meta( Member_Subscription::META );
			if ( $sid && empty( $seen[ $sid ] ) && ! in_array( $site_sub->get_status(), array( 'cancelled', 'expired' ), true ) ) {
				self::sync_one( $sid, $summary, $site_sub );
			}
		}

		$summary['finished'] = gmdate( 'c' );
		if ( 0 === $summary['failures'] ) {
			$summary['last_success'] = $summary['finished'];
		} else {
			$previous                = get_option( self::STATUS, array() );
			$summary['last_success'] = $previous['last_success'] ?? '';
			Worker::alert( 'Member access reconciliation had failures', wp_json_encode( $summary ) );
		}
		update_option( self::STATUS, $summary, false );
		Store::prune();
		return $summary;
	}

	/**
	 * Sync one Subscription and count the result.
	 *
	 * @param string                $sid      Stripe Subscription ID.
	 * @param array                 $summary  Summary, by reference.
	 * @param \WC_Subscription|null $site_sub Site subscription whose Stripe Subscription is gone.
	 * @return void
	 */
	private static function sync_one( $sid, array &$summary, $site_sub = null ) {
		++$summary['checked'];
		try {
			$outcome = Provisioner::sync( $sid, null, 'reconcile' );
			if ( in_array( $outcome, array( 'created', 'updated' ), true ) ) {
				++$summary['changed'];
			}
		} catch ( Conflict_Exception $e ) {
			++$summary['conflicts'];
			Store::log(
				'conflict',
				array(
					'source' => 'reconcile',
					'subscription_id' => $sid,
					'detail' => $e->getMessage(),
				) 
			);
		} catch ( \Stripe\Exception\InvalidRequestException $e ) {
			// Stripe has no such Subscription: cancel the site one.
			if ( $site_sub && 404 === $e->getHttpStatus() ) {
				Member_Subscription::apply( $site_sub, Status_Map::CANCELLED );
				++$summary['changed'];
				Store::log(
					'updated',
					array(
						'source' => 'reconcile',
						'subscription_id' => $sid,
						'detail' => 'Missing in Stripe; cancelled.',
					) 
				);
				return;
			}
			++$summary['failures'];
			Store::log(
				'reconcile_failed',
				array(
					'source' => 'reconcile',
					'subscription_id' => $sid,
					'detail' => Worker::safe_message( $e ),
				) 
			);
		} catch ( \Throwable $e ) {
			++$summary['failures'];
			Store::log(
				'reconcile_failed',
				array(
					'source' => 'reconcile',
					'subscription_id' => $sid,
					'detail' => Worker::safe_message( $e ),
				) 
			);
		}
	}
}
