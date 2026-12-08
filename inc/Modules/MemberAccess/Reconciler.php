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
 * deploy. Once a day this lists every open Subscription for each approved Price and runs it
 * through the same Provisioner::sync() the webhook uses, then checks each open linked site
 * subscription whose Stripe Subscription the lists did not return, cancelling it when Stripe no
 * longer has it, but only when the site subscription came from the Stripe mode now in the
 * settings. Site subscriptions added by hand carry no Stripe ID and are never touched.
 * Unfinished events with no Action Scheduler action waiting are queued again.
 *
 * Before changing anything, every approved Price is read from Stripe and checked against the
 * configured mode. A key from another Stripe account cannot see the Prices, so the run stops
 * there instead of reading every member's Subscription as missing and cancelling it.
 *
 * The work runs in batches of BATCH_SIZE, one Action Scheduler action each, with the place
 * reached saved in RUN_OPTION. No single action grows with the member list, and a batch that
 * dies leaves the run unfinished: the page shows it, and the next day's run sends an alert and
 * starts again. Subscriptions whose site subscription already matches Stripe are skipped
 * without another Stripe read or a lock.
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
	 * Action Scheduler hook of one batch of a run.
	 */
	const BATCH_HOOK = 'chicago_reader_member_access_reconcile_batch';

	/**
	 * Option holding the last run's summary.
	 */
	const STATUS_OPTION = 'chicago_reader_member_access_reconcile_status';

	/**
	 * Option holding a run in progress: its summary so far, the place reached, and the Stripe
	 * Subscription IDs the Price lists returned.
	 */
	const RUN_OPTION = 'chicago_reader_member_access_reconcile_run';

	/**
	 * Subscriptions per batch: one page of a Stripe list, or of open linked site subscriptions.
	 */
	const BATCH_SIZE = 100;

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( self::RECONCILE_HOOK, [ __CLASS__, 'run' ] );
		add_action( self::BATCH_HOOK, [ __CLASS__, 'run_batch_action' ] );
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
	 * Whether a run is in progress: one has started and a batch is waiting or running.
	 *
	 * @return bool
	 */
	public static function is_running(): bool {
		if ( ! is_array( get_option( self::RUN_OPTION ) ) ) {
			return false;
		}
		foreach ( [ \ActionScheduler_Store::STATUS_PENDING, \ActionScheduler_Store::STATUS_RUNNING ] as $status ) {
			$found = as_get_scheduled_actions(
				[
					'hook'     => self::BATCH_HOOK,
					'group'    => Worker::ACTION_GROUP,
					'status'   => $status,
					'per_page' => 1,
				],
				'ids'
			);
			if ( $found ) {
				return true;
			}
		}
		return false;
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
		as_unschedule_all_actions( self::BATCH_HOOK, [], Worker::ACTION_GROUP );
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
		if ( self::start() ) {
			while ( self::run_batch() ) {
				// Each call does one batch; the loop runs them all in this process.
				continue;
			}
		}
		$summary = get_option( self::STATUS_OPTION, [] );
		\WP_CLI::log( wp_json_encode( $summary ) );
		if ( ! empty( $summary['failures'] ) ) {
			\WP_CLI::error( __( 'Reconciliation had failures.', 'chicago-reader' ) );
		}
		\WP_CLI::success( __( 'Reconciled.', 'chicago-reader' ) );
	}

	/**
	 * Start the daily run and queue its first batch.
	 */
	public static function run(): void {
		if ( self::start() ) {
			self::queue_batch();
		}
	}

	/**
	 * Run one batch and queue the next.
	 */
	public static function run_batch_action(): void {
		if ( self::run_batch() ) {
			self::queue_batch();
		}
	}

	/**
	 * Queue the next batch.
	 */
	private static function queue_batch(): void {
		as_enqueue_async_action( self::BATCH_HOOK, [], Worker::ACTION_GROUP );
	}

	/**
	 * Start a run: alert on an unfinished previous run, check the settings and Prices, and save
	 * the place to start from.
	 *
	 * @return bool Whether batches should run.
	 */
	public static function start(): bool {
		$summary = [
			'started'    => gmdate( 'c' ),
			'checked'    => 0,
			'changed'    => 0,
			'failures'   => 0,
			'conflicts'  => 0,
			// Linked site subscriptions from the other Stripe mode, left alone.
			'other_mode' => 0,
		];
		// Recorded before any work, so a run killed partway shows as unfinished on the page and the
		// next run sends an alert about it.
		$previous = get_option( self::STATUS_OPTION, [] );
		if ( ! empty( $previous['started'] ) && empty( $previous['finished'] ) && Settings::is_ready() ) {
			/* translators: %s: start time. */
			Worker::send_alert( __( 'Member access reconciliation did not finish', 'chicago-reader' ), sprintf( __( 'The run that started at %s stopped before it finished.', 'chicago-reader' ), $previous['started'] ) );
		}
		as_unschedule_all_actions( self::BATCH_HOOK, [], Worker::ACTION_GROUP );
		delete_option( self::RUN_OPTION );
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
			self::finish( $summary );
			return false;
		}

		foreach ( Store::get_unfinished_event_ids() as $event_id ) {
			Worker::ensure_queued( $event_id );
		}

		try {
			self::check_prices( (array) Settings::get( 'approved_prices' ) );
		} catch ( \Throwable $e ) {
			$summary['failures'] = 1;
			$summary['error']    = __( 'The Stripe key or mode does not match the approved Prices. Nothing was changed.', 'chicago-reader' );
			self::log_failure( '', $e );
			self::finish( $summary );
			return false;
		}

		update_option(
			self::RUN_OPTION,
			[
				'summary' => $summary,
				'phase'   => 'stripe',
				'price'   => 0,
				'status'  => 0,
				'after'   => '',
				'offset'  => 0,
				'seen'    => [],
			],
			false
		);
		return true;
	}

	/**
	 * Run one batch: a page of one Price's Subscriptions in one status, then, once every list is
	 * done, a page of open linked site subscriptions the lists did not return.
	 *
	 * @return bool Whether another batch follows.
	 */
	public static function run_batch(): bool {
		$run = get_option( self::RUN_OPTION );
		if ( ! is_array( $run ) ) {
			return false;
		}
		$summary = $run['summary'];

		if ( 'stripe' === $run['phase'] ) {
			$prices = array_values( (array) Settings::get( 'approved_prices' ) );
			if ( $run['price'] >= count( $prices ) ) {
				$run['phase'] = 'linked';
				update_option( self::RUN_OPTION, $run, false );
				return true;
			}
			$has_more = false;
			try {
				$page = Stripe_Api::get_subscriptions_page( $prices[ $run['price'] ], Stripe_Api::OPEN_STATUSES[ $run['status'] ], $run['after'], self::BATCH_SIZE );
				foreach ( $page['data'] as $subscription ) {
					$run['seen'][ $subscription['id'] ] = true;
					if ( ! self::is_settled( $subscription ) ) {
						self::sync_one( $subscription['id'], $summary, null, $subscription );
					}
				}
				$has_more = $page['has_more'] && $page['data'];
				if ( $has_more ) {
					$last         = end( $page['data'] );
					$run['after'] = (string) $last['id'];
				}
			} catch ( \Throwable $e ) {
				++$summary['failures'];
				self::log_failure( '', $e );
			}
			if ( ! $has_more ) {
				$run['after'] = '';
				++$run['status'];
				if ( $run['status'] >= count( Stripe_Api::OPEN_STATUSES ) ) {
					$run['status'] = 0;
					++$run['price'];
				}
			}
			$run['summary'] = $summary;
			update_option( self::RUN_OPTION, $run, false );
			return true;
		}

		$batch = Member_Subscription::get_open_linked( self::BATCH_SIZE, (int) $run['offset'] );
		if ( ! $batch ) {
			self::finish( $summary );
			return false;
		}
		$closed = 0;
		foreach ( $batch as $site_subscription ) {
			$subscription_id = (string) $site_subscription->get_meta( Member_Subscription::STRIPE_SUBSCRIPTION_META );
			if ( ! $subscription_id || ! empty( $run['seen'][ $subscription_id ] ) ) {
				continue;
			}
			// From the other Stripe mode: the saved key cannot read it, so it is left alone and
			// counted, not reported as a failure.
			if ( ! Member_Subscription::is_from_current_mode( $site_subscription ) ) {
				++$summary['other_mode'];
				continue;
			}
			self::sync_one( $subscription_id, $summary, $site_subscription );
			$reloaded = wcs_get_subscription( $site_subscription->get_id() );
			if ( ! $reloaded || in_array( $reloaded->get_status(), [ 'cancelled', 'expired' ], true ) ) {
				++$closed;
			}
		}
		// A subscription cancelled in this batch leaves the open list, so the next page starts
		// that many places earlier.
		$run['offset']  = (int) $run['offset'] + count( $batch ) - $closed;
		$run['summary'] = $summary;
		update_option( self::RUN_OPTION, $run, false );
		return true;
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
	 * Check that the saved key is in the configured mode and can see every approved Price.
	 *
	 * @param string[] $price_ids Approved Price IDs.
	 *
	 * @throws \RuntimeException When the key is in the other mode. Stripe throws when the key cannot see a Price.
	 */
	private static function check_prices( array $price_ids ): void {
		if ( Stripe_Api::is_live_key() !== ( 'live' === Settings::get( 'mode' ) ) ) {
			throw new \RuntimeException( esc_html__( 'The Stripe key is not in the configured mode.', 'chicago-reader' ) );
		}
		foreach ( $price_ids as $price_id ) {
			Stripe_Api::check_price_visible( $price_id );
		}
	}

	/**
	 * Record the run's summary, alert on failures, and prune old rows.
	 *
	 * @param array $summary Summary.
	 */
	private static function finish( array $summary ): void {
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
		delete_option( self::RUN_OPTION );
		Store::prune();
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
			// Cancel as missing only when the site subscription came from the mode the settings
			// point at now; read with the other mode's key, every ID is a 404.
			if ( $site_subscription && 404 === $e->getHttpStatus() && Member_Subscription::is_from_current_mode( $site_subscription ) ) {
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
