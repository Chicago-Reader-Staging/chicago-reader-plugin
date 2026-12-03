<?php
/**
 * Member Access reconciliation.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Daily check of every print Subscription in Stripe against the site.
 *
 * Webhooks can be missed: the site down past Stripe's retries, a disabled endpoint, a bad
 * deploy. Once a day this lists every Subscription for each approved Price and runs it through
 * the same Provisioner::sync() the webhook uses, then checks each linked site subscription
 * whose Stripe Subscription the lists did not return, cancelling it when Stripe no longer has
 * it. Site subscriptions added by hand carry no Stripe ID and are never touched.
 *
 * The result, with the time of the last run with no failures, shows on Settings > Member
 * Access; a run with failures emails the alert address.
 */
final class Reconciler {
	/**
	 * Action Scheduler hook of the daily run.
	 */
	const RECONCILE_HOOK = 'chicago_reader_member_access_reconcile';

	/**
	 * Option holding the last run's summary.
	 */
	const STATUS_OPTION = 'chicago_reader_member_access_reconcile_status';

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( self::RECONCILE_HOOK, [ __CLASS__, 'run' ] );
		add_action( 'action_scheduler_init', [ __CLASS__, 'schedule' ] );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'chicago-reader member-access reconcile', [ __CLASS__, 'cli_reconcile' ] );
		}
	}

	/**
	 * Schedule the daily run once.
	 */
	public static function schedule() {
		if ( ! as_has_scheduled_action( self::RECONCILE_HOOK, [], Worker::ACTION_GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::RECONCILE_HOOK, [], Worker::ACTION_GROUP );
		}
	}

	/**
	 * Reconcile every print Subscription.
	 *
	 * ## EXAMPLES
	 *
	 *     wp chicago-reader member-access reconcile
	 */
	public static function cli_reconcile() {
		$summary = self::run();
		\WP_CLI::log( wp_json_encode( $summary ) );
		if ( $summary['failures'] ) {
			\WP_CLI::error( 'Reconciliation had failures.' );
		}
		\WP_CLI::success( 'Reconciled.' );
	}

	/**
	 * Run reconciliation.
	 *
	 * @return array Summary: checked, changed, failures, conflicts and times.
	 */
	public static function run(): array {
		$summary = [
			'started'   => gmdate( 'c' ),
			'checked'   => 0,
			'changed'   => 0,
			'failures'  => 0,
			'conflicts' => 0,
		];
		if ( ! Settings::is_ready() ) {
			$summary['failures'] = 1;
			$summary['error']    = 'Not configured.';
			update_option( self::STATUS_OPTION, $summary, false );
			return $summary;
		}

		$seen = [];
		foreach ( (array) Settings::get( 'approved_prices' ) as $price_id ) {
			try {
				$subscriptions = Stripe_Api::get_subscriptions_for_price( $price_id );
			} catch ( \Throwable $e ) {
				++$summary['failures'];
				self::log_failure( '', $e );
				continue;
			}
			foreach ( $subscriptions as $subscription ) {
				$seen[ $subscription['id'] ] = true;
				self::sync_one( $subscription['id'], $summary );
			}
		}

		foreach ( Member_Subscription::get_all_linked() as $site_subscription ) {
			$subscription_id = (string) $site_subscription->get_meta( Member_Subscription::STRIPE_SUBSCRIPTION_META );
			if ( $subscription_id && empty( $seen[ $subscription_id ] ) && ! in_array( $site_subscription->get_status(), [ 'cancelled', 'expired' ], true ) ) {
				self::sync_one( $subscription_id, $summary, $site_subscription );
			}
		}

		$summary['finished'] = gmdate( 'c' );
		if ( 0 === $summary['failures'] ) {
			$summary['last_success'] = $summary['finished'];
		} else {
			$previous                = get_option( self::STATUS_OPTION, [] );
			$summary['last_success'] = $previous['last_success'] ?? '';
			Worker::send_alert( 'Member access reconciliation had failures', wp_json_encode( $summary ) );
		}
		update_option( self::STATUS_OPTION, $summary, false );
		Store::prune();
		return $summary;
	}

	/**
	 * Sync one Stripe Subscription and count the result.
	 *
	 * @param string                $subscription_id   Stripe Subscription ID.
	 * @param array                 $summary           Summary, updated in place.
	 * @param \WC_Subscription|null $site_subscription Linked site subscription the Price lists did not return.
	 */
	private static function sync_one( string $subscription_id, array &$summary, $site_subscription = null ): void {
		++$summary['checked'];
		try {
			if ( in_array( Provisioner::sync( $subscription_id, null, 'reconcile' ), [ 'created', 'updated' ], true ) ) {
				++$summary['changed'];
			}
		} catch ( Conflict_Exception $e ) {
			++$summary['conflicts'];
			Store::log(
				'conflict',
				[
					'source'          => 'reconcile',
					'subscription_id' => $subscription_id,
					'detail'          => $e->getMessage(),
				]
			);
		} catch ( \Stripe\Exception\InvalidRequestException $e ) {
			if ( $site_subscription && 404 === $e->getHttpStatus() ) {
				Member_Subscription::apply_status( $site_subscription, Status_Map::CANCELLED );
				++$summary['changed'];
				Store::log(
					'updated',
					[
						'source'          => 'reconcile',
						'subscription_id' => $subscription_id,
						'detail'          => 'Missing in Stripe; cancelled.',
					]
				);
				return;
			}
			++$summary['failures'];
			self::log_failure( $subscription_id, $e );
		} catch ( \Throwable $e ) {
			++$summary['failures'];
			self::log_failure( $subscription_id, $e );
		}
	}

	/**
	 * Log a reconciliation failure.
	 *
	 * @param string     $subscription_id Stripe Subscription ID, or empty for a list failure.
	 * @param \Throwable $e               Error.
	 */
	private static function log_failure( string $subscription_id, \Throwable $e ): void {
		Store::log(
			'reconcile_failed',
			[
				'source'          => 'reconcile',
				'subscription_id' => $subscription_id,
				'detail'          => Worker::get_safe_message( $e ),
			]
		);
	}
}
