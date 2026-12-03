<?php
/**
 * Background processing of recorded webhook events through Action Scheduler.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Event worker with leases, growing retry delays and a failed-events list.
 */
class Worker {

	const HOOK  = 'cr_member_access_process_event';
	const GROUP = 'cr-member-access';

	/**
	 * Queue an event.
	 *
	 * @param string $event_id Event ID.
	 * @param int    $delay    Seconds.
	 * @return void
	 */
	public static function enqueue( $event_id, $delay = 0 ) {
		if ( $delay > 0 ) {
			as_schedule_single_action( time() + $delay, self::HOOK, array( $event_id ), self::GROUP );
		} else {
			as_enqueue_async_action( self::HOOK, array( $event_id ), self::GROUP );
		}
	}

	/**
	 * Process one event.
	 *
	 * @param string $event_id Event ID.
	 * @return void
	 */
	public static function process( $event_id ) {
		$row = Store::claim_event( $event_id );
		if ( ! $row ) {
			return; // Done already, or another worker holds a live lease.
		}
		try {
			$outcome = self::run( $row );
			Store::finish_event( $event_id, Store::SUCCEEDED );
			Store::log(
				'event_done',
				array(
					'source' => $event_id,
					'detail' => $row['event_type'] . ': ' . $outcome,
				) 
			);
		} catch ( Conflict_Exception $e ) {
			// A conflict will not fix itself by retrying: record it for Ja.
			Store::finish_event( $event_id, Store::SUCCEEDED, $e->getMessage() );
			Store::log(
				'conflict',
				array(
					'source' => $event_id,
					'detail' => $e->getMessage(),
				) 
			);
			self::alert( 'Member access conflict', $e->getMessage() . "\nEvent: " . $event_id );
		} catch ( \Throwable $e ) {
			$attempts = (int) $row['attempts'];
			$max      = max( 1, (int) Settings::get( 'max_attempts' ) );
			$message  = self::safe_message( $e );
			if ( $attempts >= $max ) {
				Store::finish_event( $event_id, Store::DEAD, $message );
				Store::log(
					'event_dead',
					array(
						'source' => $event_id,
						'detail' => $message,
					) 
				);
				self::alert( 'Member access event failed', "Event $event_id failed $attempts times.\n$message" );
			} else {
				Store::finish_event( $event_id, Store::FAILED, $message );
				self::enqueue( $event_id, self::backoff( $attempts ) );
			}
		}
	}

	/**
	 * Do the work for one event row.
	 *
	 * @param array $row Event row.
	 * @return string Outcome.
	 */
	private static function run( array $row ) {
		$type      = $row['event_type'];
		$object_id = $row['object_id'];

		if ( 'customer.updated' === $type ) {
			return Provisioner::customer_updated( Stripe_Api::customer( $object_id ), $row['event_id'] );
		}
		if ( 'checkout.session.completed' === $type ) {
			$session = Stripe_Api::checkout_session( $object_id );
			if ( empty( $session['subscription'] ) ) {
				return 'no_subscription';
			}
			$sub_id = is_array( $session['subscription'] ) ? $session['subscription']['id'] : $session['subscription'];
			return Provisioner::sync( $sub_id, $session, $row['event_id'] );
		}
		// Subscription events, and invoice events (whose object_id is the Subscription ID,
		// set by Webhook::handle): read the Subscription's current state and sync.
		return Provisioner::sync( $object_id, null, $row['event_id'] );
	}

	/**
	 * Growing retry delay: 1, 2, 4, 8... minutes, capped at 6 hours.
	 *
	 * @param int $attempts Attempts so far.
	 * @return int Seconds.
	 */
	public static function backoff( $attempts ) {
		return (int) min( 6 * HOUR_IN_SECONDS, 60 * pow( 2, max( 0, $attempts - 1 ) ) );
	}

	/**
	 * Error text with anything that looks like a Stripe key or secret removed.
	 *
	 * @param \Throwable $e Error.
	 * @return string
	 */
	public static function safe_message( $e ) {
		return substr( preg_replace( '/\b(sk|rk|rkcs|whsec|pk)_[A-Za-z0-9_]+/', '[redacted]', get_class( $e ) . ': ' . $e->getMessage() ), 0, 1000 );
	}

	/**
	 * Email Ja.
	 *
	 * @param string $subject Subject.
	 * @param string $body    Body.
	 * @return void
	 */
	public static function alert( $subject, $body ) {
		$to = (string) Settings::get( 'alert_email' );
		if ( $to ) {
			wp_mail( $to, '[' . wp_parse_url( home_url(), PHP_URL_HOST ) . '] ' . $subject, $body );
		}
	}
}
