<?php
/**
 * Member Access worker.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Processes recorded Stripe events in the background, through Action Scheduler.
 *
 * Each event is claimed with a lease, handled, and marked done. A failure is retried after a
 * growing delay (1, 2, 4 ... minutes, at most 6 hours) until the attempts setting is reached;
 * then the event goes on the failed-events list on Settings > Member Access and the alert
 * address gets an email. A conflict is never retried: it is logged and emailed at once. An
 * event whose Stripe Customer is locked by another job goes back in the queue uncounted.
 */
final class Worker {
	/**
	 * Action Scheduler hook that processes one event.
	 */
	const PROCESS_EVENT_HOOK = 'chicago_reader_member_access_process_event';

	/**
	 * Action Scheduler group for every action of this module.
	 */
	const ACTION_GROUP = 'chicago-reader-member-access';

	/**
	 * Seconds to wait before trying again an event whose Stripe Customer was locked.
	 */
	const LOCK_RETRY_DELAY = 30;

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( self::PROCESS_EVENT_HOOK, [ __CLASS__, 'process' ] );
	}

	/**
	 * Queue an event.
	 *
	 * @param string $event_id Event ID.
	 * @param int    $delay    Seconds to wait.
	 *
	 * @return bool Whether Action Scheduler created the action.
	 */
	public static function enqueue( string $event_id, int $delay = 0 ): bool {
		if ( $delay > 0 ) {
			return (bool) as_schedule_single_action( time() + $delay, self::PROCESS_EVENT_HOOK, [ $event_id ], self::ACTION_GROUP );
		}
		return (bool) as_enqueue_async_action( self::PROCESS_EVENT_HOOK, [ $event_id ], self::ACTION_GROUP );
	}

	/**
	 * Run an event waiting on a delayed retry now, when Stripe resends it.
	 *
	 * @param string $event_id Event ID.
	 *
	 * @return bool Whether Action Scheduler created the action.
	 */
	public static function run_now( string $event_id ): bool {
		as_unschedule_all_actions( self::PROCESS_EVENT_HOOK, [ $event_id ], self::ACTION_GROUP );
		return self::enqueue( $event_id );
	}

	/**
	 * Queue an event when no action for it is waiting.
	 *
	 * @param string $event_id Event ID.
	 *
	 * @return bool Whether an action is waiting, already or newly added.
	 */
	public static function ensure_queued( string $event_id ): bool {
		$waiting = as_get_scheduled_actions(
			[
				'hook'     => self::PROCESS_EVENT_HOOK,
				'args'     => [ $event_id ],
				'group'    => self::ACTION_GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			],
			'ids'
		);
		if ( $waiting ) {
			return true;
		}
		return self::enqueue( $event_id );
	}

	/**
	 * Process one event.
	 *
	 * @param string $event_id Event ID.
	 */
	public static function process( $event_id ): void {
		$event_id = (string) $event_id;
		$row      = Store::claim_event( $event_id );
		if ( ! $row ) {
			// Done already, or another worker holds a live lease.
			return;
		}

		try {
			$outcome = self::run( $row );
			Store::finish_event( $event_id, Store::STATE_SUCCEEDED );
			Store::log(
				'event_done',
				[
					'source' => $event_id,
					'detail' => $row['event_type'] . ': ' . $outcome,
				]
			);
		} catch ( Lock_Exception $e ) {
			Store::release_event( $event_id );
			self::enqueue( $event_id, self::LOCK_RETRY_DELAY );
		} catch ( Conflict_Exception $e ) {
			Store::finish_event( $event_id, Store::STATE_SUCCEEDED, $e->getMessage() );
			$is_new = Store::log_conflict(
				[
					'source' => $event_id,
					'detail' => $e->getMessage(),
				] + $e->get_context()
			);
			if ( $is_new ) {
				/* translators: 1: conflict, 2: Stripe event ID. */
				self::send_alert( __( 'Member access conflict', 'chicago-reader' ), sprintf( __( '%1$s Event: %2$s', 'chicago-reader' ), $e->getMessage(), $event_id ) );
			}
		} catch ( \Throwable $e ) {
			$attempts = (int) $row['attempts'];
			$message  = self::get_safe_message( $e );
			if ( $attempts >= max( 1, (int) Settings::get( 'max_attempts' ) ) ) {
				Store::finish_event( $event_id, Store::STATE_DEAD, $message );
				Store::log(
					'event_dead',
					[
						'source' => $event_id,
						'detail' => $message,
					]
				);
				/* translators: 1: Stripe event ID, 2: number of attempts, 3: error. */
				self::send_alert( __( 'Member access event failed', 'chicago-reader' ), sprintf( __( 'Event %1$s failed %2$d times. %3$s', 'chicago-reader' ), $event_id, $attempts, $message ) );
				return;
			}
			Store::finish_event( $event_id, Store::STATE_FAILED, $message );
			self::enqueue( $event_id, self::get_retry_delay( $attempts ) );
		}
	}

	/**
	 * Do the work for one event row.
	 *
	 * @param array $row Event row.
	 *
	 * @return string Outcome.
	 */
	private static function run( array $row ): string {
		if ( 'customer.updated' === $row['event_type'] ) {
			return Provisioner::sync_customer( Stripe_Api::get_customer( $row['object_id'] ), $row['event_id'] );
		}
		if ( 'checkout.session.completed' === $row['event_type'] ) {
			$session = Stripe_Api::get_checkout_session( $row['object_id'] );
			if ( empty( $session['subscription'] ) ) {
				return 'no_subscription';
			}
			$subscription_id = is_array( $session['subscription'] ) ? $session['subscription']['id'] : $session['subscription'];
			return Provisioner::sync( $subscription_id, $session, $row['event_id'] );
		}
		// Subscription events, and invoice events, whose object ID Webhook set to the Subscription.
		return Provisioner::sync( $row['object_id'], null, $row['event_id'] );
	}

	/**
	 * Retry delay: 1, 2, 4, 8 ... minutes, at most 6 hours.
	 *
	 * @param int $attempts Attempts so far.
	 *
	 * @return int Seconds.
	 */
	public static function get_retry_delay( int $attempts ): int {
		return (int) min( 6 * HOUR_IN_SECONDS, 60 * pow( 2, max( 0, $attempts - 1 ) ) );
	}

	/**
	 * Error text with anything shaped like a Stripe key or signing secret removed.
	 *
	 * @param \Throwable $e Error.
	 *
	 * @return string
	 */
	public static function get_safe_message( \Throwable $e ): string {
		// Messages escaped where they were thrown, as Newspack does, are decoded to plain text here,
		// so the admin page escapes them once and alert emails read cleanly.
		$message = html_entity_decode( $e->getMessage(), ENT_QUOTES, 'UTF-8' );
		return substr( preg_replace( '/\b(sk|rk|rkcs|whsec|pk)_[A-Za-z0-9_]+/', '[redacted]', get_class( $e ) . ': ' . $message ), 0, 1000 );
	}

	/**
	 * Email the alert address, when one is set.
	 *
	 * @param string $subject Subject.
	 * @param string $body    Body.
	 */
	public static function send_alert( string $subject, string $body ): void {
		$to = (string) Settings::get( 'alert_email' );
		if ( $to ) {
			wp_mail( $to, '[' . wp_parse_url( home_url(), PHP_URL_HOST ) . '] ' . $subject, $body ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_mail_wp_mail -- One email per failure, to one address.
		}
	}
}
