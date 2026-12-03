<?php
/**
 * Member Access database tables: events, customer mapping, locks, log.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Table access. All writes use prepared statements.
 */
class Store {

	const SCHEMA_VERSION = '1';
	const SCHEMA_OPTION  = 'cr_member_access_schema';

	/** Event states. */
	const QUEUED     = 'queued';
	const PROCESSING = 'processing';
	const SUCCEEDED  = 'succeeded';
	const FAILED     = 'failed';
	const DEAD       = 'dead';

	/**
	 * Table name.
	 *
	 * @param string $name Short name: events, customers, locks, log.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'cr_ma_' . $name;
	}

	/**
	 * Create or update tables when the schema version changes.
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if ( get_option( self::SCHEMA_OPTION ) === self::SCHEMA_VERSION ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$events  = self::table( 'events' );
		$cust    = self::table( 'customers' );
		$locks   = self::table( 'locks' );
		$log     = self::table( 'log' );

		dbDelta(
			"CREATE TABLE $events (
			event_id varchar(255) NOT NULL,
			event_type varchar(100) NOT NULL,
			object_id varchar(255) NOT NULL DEFAULT '',
			state varchar(20) NOT NULL,
			attempts int unsigned NOT NULL DEFAULT 0,
			lease_until datetime NULL,
			last_error text NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (event_id),
			KEY state (state)
		) $charset;" 
		);

		dbDelta(
			"CREATE TABLE $cust (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			stripe_account varchar(255) NOT NULL,
			customer_id varchar(255) NOT NULL,
			user_id bigint unsigned NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY account_customer (stripe_account(100),customer_id(100)),
			KEY user_id (user_id)
		) $charset;" 
		);

		dbDelta(
			"CREATE TABLE $locks (
			lock_key varchar(191) NOT NULL,
			lease_until datetime NOT NULL,
			PRIMARY KEY  (lock_key)
		) $charset;" 
		);

		dbDelta(
			"CREATE TABLE $log (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			logged_at datetime NOT NULL,
			source varchar(255) NOT NULL DEFAULT '',
			customer_id varchar(255) NOT NULL DEFAULT '',
			subscription_id varchar(255) NOT NULL DEFAULT '',
			user_id bigint unsigned NOT NULL DEFAULT 0,
			outcome varchar(50) NOT NULL,
			detail text NULL,
			PRIMARY KEY  (id),
			KEY outcome (outcome),
			KEY logged_at (logged_at)
		) $charset;" 
		);

		update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, false );
	}

	/**
	 * Current UTC time in MySQL format.
	 *
	 * @param int $offset Seconds from now.
	 * @return string
	 */
	public static function now( $offset = 0 ) {
		return gmdate( 'Y-m-d H:i:s', time() + $offset );
	}

	/**
	 * Record a verified event. Returns the action to take: 'queue', 'skip' (already
	 * succeeded or being processed) or 'requeue' (failed earlier, Stripe resent it).
	 *
	 * @param string $event_id   Stripe event ID.
	 * @param string $event_type Stripe event type.
	 * @param string $object_id  ID of the event's object.
	 * @return string
	 */
	public static function receive_event( $event_id, $event_type, $object_id ) {
		global $wpdb;
		$table    = self::table( 'events' );
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $table (event_id, event_type, object_id, state, attempts, created_at, updated_at) VALUES (%s, %s, %s, %s, 0, %s, %s)", $event_id, $event_type, $object_id, self::QUEUED, self::now(), self::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $inserted ) {
			return 'queue';
		}
		$state = $wpdb->get_var( $wpdb->prepare( "SELECT state FROM $table WHERE event_id = %s", $event_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( in_array( $state, array( self::FAILED, self::DEAD ), true ) ) {
			$wpdb->query( $wpdb->prepare( "UPDATE $table SET state = %s, attempts = 0, updated_at = %s WHERE event_id = %s", self::QUEUED, self::now(), $event_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return 'requeue';
		}
		return 'skip';
	}

	/**
	 * Claim an event for processing with a lease. A processing row whose lease ran
	 * out (PHP stopped mid-job) can be claimed again.
	 *
	 * @param string $event_id Event ID.
	 * @param int    $lease    Lease length in seconds.
	 * @return array|null The claimed row, or null if someone else holds it or it is done.
	 */
	public static function claim_event( $event_id, $lease = 300 ) {
		global $wpdb;
		$table   = self::table( 'events' );
		$claimed = $wpdb->query( $wpdb->prepare( "UPDATE $table SET state = %s, lease_until = %s, attempts = attempts + 1, updated_at = %s WHERE event_id = %s AND ( state IN (%s, %s) OR ( state = %s AND lease_until < %s ) )", self::PROCESSING, self::now( $lease ), self::now(), $event_id, self::QUEUED, self::FAILED, self::PROCESSING, self::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $claimed ) {
			return null;
		}
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE event_id = %s", $event_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Set an event's final or retry state.
	 *
	 * @param string      $event_id Event ID.
	 * @param string      $state    New state.
	 * @param string|null $error    Error text, never containing secrets.
	 * @return void
	 */
	public static function finish_event( $event_id, $state, $error = null ) {
		global $wpdb;
		$wpdb->update(
			self::table( 'events' ),
			array(
				'state'       => $state,
				'lease_until' => null,
				'last_error'  => $error,
				'updated_at'  => self::now(),
			),
			array( 'event_id' => $event_id )
		);
	}

	/**
	 * Events on the failed-events list.
	 *
	 * @param int $limit Max rows.
	 * @return array
	 */
	public static function dead_events( $limit = 50 ) {
		global $wpdb;
		$table = self::table( 'events' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT event_id, event_type, object_id, attempts, last_error, updated_at FROM $table WHERE state = %s ORDER BY updated_at DESC LIMIT %d", self::DEAD, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Take a lock row with a lease. Returns false if someone else holds a live lease.
	 *
	 * @param string $key   Lock key.
	 * @param int    $lease Seconds.
	 * @return bool
	 */
	public static function lock( $key, $lease = 120 ) {
		global $wpdb;
		$table = self::table( 'locks' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE lock_key = %s AND lease_until < %s", $key, self::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $table (lock_key, lease_until) VALUES (%s, %s)", $key, self::now( $lease ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Release a lock.
	 *
	 * @param string $key Lock key.
	 * @return void
	 */
	public static function unlock( $key ) {
		global $wpdb;
		$wpdb->delete( self::table( 'locks' ), array( 'lock_key' => $key ) );
	}

	/**
	 * WordPress user mapped to a Stripe Customer.
	 *
	 * @param string $account     Stripe account ID.
	 * @param string $customer_id Stripe Customer ID.
	 * @return int User ID or 0.
	 */
	public static function user_for_customer( $account, $customer_id ) {
		global $wpdb;
		$table = self::table( 'customers' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM $table WHERE stripe_account = %s AND customer_id = %s", $account, $customer_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Add a mapping row. Rows are added, never overwritten.
	 *
	 * @param string $account     Stripe account ID.
	 * @param string $customer_id Stripe Customer ID.
	 * @param int    $user_id     WordPress user ID.
	 * @return void
	 */
	public static function map_customer( $account, $customer_id, $user_id ) {
		global $wpdb;
		$table = self::table( 'customers' );
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $table (stripe_account, customer_id, user_id, created_at) VALUES (%s, %s, %d, %s)", $account, $customer_id, $user_id, self::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Stripe Customer IDs mapped to a user.
	 *
	 * @param string $account Stripe account ID.
	 * @param int    $user_id User ID.
	 * @return string[]
	 */
	public static function customers_for_user( $account, $user_id ) {
		global $wpdb;
		$table = self::table( 'customers' );
		return $wpdb->get_col( $wpdb->prepare( "SELECT customer_id FROM $table WHERE stripe_account = %s AND user_id = %d", $account, $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Write a log row. Never pass secrets or full request bodies.
	 *
	 * @param string $outcome Short outcome code.
	 * @param array  $context source, customer_id, subscription_id, user_id, detail.
	 * @return void
	 */
	public static function log( $outcome, array $context = array() ) {
		global $wpdb;
		$wpdb->insert(
			self::table( 'log' ),
			array(
				'logged_at'       => self::now(),
				'source'          => substr( (string) ( $context['source'] ?? '' ), 0, 255 ),
				'customer_id'     => (string) ( $context['customer_id'] ?? '' ),
				'subscription_id' => (string) ( $context['subscription_id'] ?? '' ),
				'user_id'         => (int) ( $context['user_id'] ?? 0 ),
				'outcome'         => $outcome,
				'detail'          => isset( $context['detail'] ) ? substr( (string) $context['detail'], 0, 2000 ) : null,
			)
		);
	}

	/**
	 * Recent log rows with a given outcome.
	 *
	 * @param string $outcome Outcome code.
	 * @param int    $limit   Max rows.
	 * @return array
	 */
	public static function log_rows( $outcome, $limit = 50 ) {
		global $wpdb;
		$table = self::table( 'log' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE outcome = %s ORDER BY id DESC LIMIT %d", $outcome, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Delete log and finished event rows older than the retention setting.
	 *
	 * @return void
	 */
	public static function prune() {
		$days = (int) Settings::get( 'log_retention_days' );
		if ( $days < 1 ) {
			return;
		}
		global $wpdb;
		$cutoff = self::now( -$days * DAY_IN_SECONDS );
		$log    = self::table( 'log' );
		$events = self::table( 'events' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $log WHERE logged_at < %s", $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM $events WHERE state = %s AND updated_at < %s", self::SUCCEEDED, $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
