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
 * it, but only when the site subscription came from the Stripe account and mode now in the
 * settings. Site subscriptions added by hand carry no Stripe ID and are never touched.
 * Unfinished events with no Action Scheduler action waiting are queued again.
 *
 * Before changing anything, every approved Price is read from Stripe and checked against the
 * configured mode. A key from another Stripe account cannot see the Prices, so the run stops
 * there instead of reading every member's Subscription as missing and cancelling it.
 *
 * Subscriptions whose site subscription already matches Stripe are skipped without another
 * Stripe read or a lock. Stripe calls grow with the day's changes; database lookups still grow
 * with the member list, one per open Subscription.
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
		add_action( 'update_option_' . \ChicagoReader\Module_Loader::MODULES_OPTION_NAME, [ __CLASS__, 'maybe_unschedule' ], 10, 2 );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'chicago-reader member-access reconcile', [ __CLASS__, 'cli_reconcile' ] );
		}
	}

	/**
	 * Schedule the daily run once.
	 */
	public static function schedule(): void {
		if ( ! as_has_scheduled_action( self::RECONCILE_HOOK, [], Worker::ACTION_GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::RECONCILE_HOOK, [], Worker::ACTION_GROUP );
		}
	}

	/**
	 * Whether a reconciliation action is running now.
	 *
	 * @return bool
	 */
	public static function is_running(): bool {
		return (bool) as_get_scheduled_actions(
			[
				'hook'     => self::RECONCILE_HOOK,
				'group'    => Worker::ACTION_GROUP,
				'status'   => \ActionScheduler_Store::STATUS_RUNNING,
				'per_page' => 1,
			],
			'ids'
		);
	}

	/**
	 * Remove this module's scheduled actions when it is turned off at Settings > Custom Modules.
	 *
	 * The module is still loaded during the request that turns it off, so this is its last chance;
	 * afterwards nothing handles the hooks. Events left unfinished are picked up by the first
	 * reconciliation after the module is turned back on.
	 *
	 * @param mixed $old_value Previous active module files.
	 * @param mixed $new_value New active module files.
	 */
	public static function maybe_unschedule( $old_value, $new_value ): void {
		if ( in_array( __DIR__ . '/module.php', (array) $new_value, true ) ) {
			return;
		}
		as_unschedule_all_actions( self::RECONCILE_HOOK, [], Worker::ACTION_GROUP );
		as_unschedule_all_actions( Worker::PROCESS_EVENT_HOOK, null, Worker::ACTION_GROUP );
	}

	/**
	 * Reconcile every print Subscription.
	 *
	 * ## EXAMPLES
	 *
	 *     wp chicago-reader member-access reconcile
	 */
	public static function cli_reconcile(): void {
		$summary = self::run();
		\WP_CLI::log( wp_json_encode( $summary ) );
		if ( $summary['failures'] ) {
			\WP_CLI::error( __( 'Reconciliation had failures.', 'chicago-reader' ) );
		}
		\WP_CLI::success( __( 'Reconciled.', 'chicago-reader' ) );
	}

	/**
	 * Run reconciliation.
	 *
	 * @return array Summary: checked, changed, failures, conflicts and times.
	 */
	public static function run(): array {
		$summary = [
			'started'      => gmdate( 'c' ),
			'checked'      => 0,
			'changed'      => 0,
			'failures'     => 0,
			'conflicts'    => 0,
			// Linked site subscriptions from another Stripe account or mode, left alone.
			'other_stripe' => 0,
		];
		// Recorded before any work, so a run killed partway shows as unfinished on the page and the
		// next run sends an alert about it.
		$previous = get_option( self::STATUS_OPTION, [] );
		if ( ! empty( $previous['started'] ) && empty( $previous['finished'] ) && Settings::is_ready() ) {
			/* translators: %s: start time. */
			Worker::send_alert( __( 'Member access reconciliation did not finish', 'chicago-reader' ), sprintf( __( 'The run that started at %s stopped before it finished.', 'chicago-reader' ), $previous['started'] ) );
		}
		update_option(
			self::STATUS_OPTION,
			[
				'started'      => $summary['started'],
				'last_success' => $previous['last_success'] ?? '',
			],
			false
		);

		if ( ! Settings::is_ready() ) {
			$summary['failures'] = 1;
			$summary['error']    = __( 'Member Access is not configured.', 'chicago-reader' );
			return self::finish( $summary );
		}

		foreach ( Store::get_unfinished_event_ids() as $event_id ) {
			Worker::ensure_queued( $event_id );
		}

		$approved_prices = (array) Settings::get( 'approved_prices' );
		try {
			self::check_prices( $approved_prices );
		} catch ( \Throwable $e ) {
			$summary['failures'] = 1;
			$summary['error']    = __( 'The Stripe key, account or mode does not match the approved Prices. Nothing was changed.', 'chicago-reader' );
			self::log_failure( '', $e );
			return self::finish( $summary );
		}

		$seen = [];
		foreach ( $approved_prices as $price_id ) {
			try {
				$subscriptions = Stripe_Api::get_subscriptions_for_price( $price_id );
			} catch ( \Throwable $e ) {
				++$summary['failures'];
				self::log_failure( '', $e );
				continue;
			}
			foreach ( $subscriptions as $subscription ) {
				$seen[ $subscription['id'] ] = true;
				if ( self::is_settled( $subscription ) ) {
					continue;
				}
				self::sync_one( $subscription['id'], $summary, null, $subscription );
			}
		}

		foreach ( Member_Subscription::get_all_linked() as $site_subscription ) {
			$subscription_id = (string) $site_subscription->get_meta( Member_Subscription::STRIPE_SUBSCRIPTION_META );
			if ( ! $subscription_id || ! empty( $seen[ $subscription_id ] ) || in_array( $site_subscription->get_status(), [ 'cancelled', 'expired' ], true ) ) {
				continue;
			}
			// Came from another Stripe account or mode: the saved key cannot read it, so it is
			// left alone and counted, not reported as a failure.
			if ( ! Member_Subscription::is_from_current_stripe( $site_subscription ) ) {
				++$summary['other_stripe'];
				continue;
			}
			self::sync_one( $subscription_id, $summary, $site_subscription );
		}

		return self::finish( $summary );
	}

	/**
	 * Whether a listed Subscription needs no work: its site subscription already has the status
	 * Stripe implies, or it has none and Stripe does not count it as active. These are skipped
	 * without a Stripe read or a lock, so Stripe calls grow with the day's changes;
	 * email and address changes reach the site through customer.updated instead.
	 *
	 * @param array $subscription Subscription as listed from Stripe.
	 *
	 * @return bool
	 */
	private static function is_settled( array $subscription ): bool {
		$target            = Status_Map::site_status( $subscription );
		$site_subscription = Member_Subscription::find( $subscription['id'] );
		if ( ! $site_subscription ) {
			return Status_Map::ACTIVE !== $target;
		}
		$matching = [
			Status_Map::ACTIVE    => [ 'active' ],
			Status_Map::ON_HOLD   => [ 'on-hold' ],
			Status_Map::CANCELLED => [ 'cancelled', 'expired' ],
		];
		return in_array( $site_subscription->get_status(), $matching[ $target ] ?? [], true );
	}

	/**
	 * Check that every approved Price exists for the saved key, in the configured mode.
	 *
	 * @param string[] $price_ids Approved Price IDs.
	 *
	 * @throws \RuntimeException When a Price is in the other mode. Stripe throws when the key cannot see it.
	 */
	private static function check_prices( array $price_ids ): void {
		$live = 'live' === Settings::get( 'mode' );
		foreach ( $price_ids as $price_id ) {
			$price = Stripe_Api::get_price( $price_id );
			if ( (bool) ( $price['livemode'] ?? false ) !== $live ) {
				/* translators: %s: Stripe Price ID. */
				throw new \RuntimeException( esc_html( sprintf( __( 'Price %s is not in the configured mode.', 'chicago-reader' ), $price_id ) ) );
			}
		}
	}

	/**
	 * Record the run's summary, alert on failures, and prune old rows.
	 *
	 * @param array $summary Summary.
	 *
	 * @return array The summary, with its finish time and last success.
	 */
	private static function finish( array $summary ): array {
		$summary['finished'] = gmdate( 'c' );
		if ( 0 === $summary['failures'] ) {
			$summary['last_success'] = $summary['finished'];
		} else {
			$previous                = get_option( self::STATUS_OPTION, [] );
			$summary['last_success'] = $previous['last_success'] ?? '';
			// Before setup is finished, the page shows why; no daily email.
			if ( Settings::is_ready() ) {
				Worker::send_alert( __( 'Member access reconciliation had failures', 'chicago-reader' ), wp_json_encode( $summary ) );
			}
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
	 * @param array|null            $subscription      The Subscription as listed from Stripe.
	 */
	private static function sync_one( string $subscription_id, array &$summary, $site_subscription = null, ?array $subscription = null ): void {
		++$summary['checked'];
		try {
			if ( in_array( Provisioner::sync( $subscription_id, null, 'reconcile', $subscription ), [ 'created', 'updated' ], true ) ) {
				++$summary['changed'];
			}
		} catch ( Lock_Exception $e ) {
			// A webhook job is changing this member right now and will finish the work.
			return;
		} catch ( Conflict_Exception $e ) {
			++$summary['conflicts'];
			$is_new = Store::log_conflict(
				[
					'source'          => 'reconcile',
					'subscription_id' => $subscription_id,
					'detail'          => $e->getMessage(),
				] + $e->get_context()
			);
			if ( $is_new ) {
				/* translators: 1: conflict, 2: Stripe Subscription ID. */
				Worker::send_alert( __( 'Member access conflict', 'chicago-reader' ), sprintf( __( '%1$s Subscription: %2$s', 'chicago-reader' ), $e->getMessage(), $subscription_id ) );
			}
		} catch ( \Stripe\Exception\InvalidRequestException $e ) {
			// Cancel as missing only when the site subscription came from the account and mode the
			// settings point at now; read with another account's or mode's key, every ID is a 404.
			if ( $site_subscription && 404 === $e->getHttpStatus() && Member_Subscription::is_from_current_stripe( $site_subscription ) ) {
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
