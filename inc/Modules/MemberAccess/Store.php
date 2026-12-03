<?php
/**
 * Member Access tables.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Store Class.
 *
 * Four tables, written only through prepared statements:
 *
 * - events: one row per Stripe event, keyed by its ID, so a resent event is recognized and a
 *   finished one is never run twice. The state and lease let a job that stopped mid-way (PHP
 *   timeout, deploy) be picked up again once its lease runs out.
 * - customers: Stripe Customer to WordPress user, with how the user was found (created by
 *   this module, or matched by email). Rows are added, never overwritten, so one reader can
 *   hold several Stripe Customers (a second checkout makes a second Customer).
 * - locks: one row per Stripe Customer while a job changes that member, so a webhook and the
 *   daily reconciliation never create two subscriptions for one member.
 * - log: what the module did and why, without secrets or request bodies.
 */
final class Store {
	/**
	 * Prefix of the table names, after the WordPress table prefix.
	 */
	const TABLE_PREFIX = 'chicago_reader_member_access_';

	/**
	 * Schema version. Raise it with any change to the CREATE TABLE statements.
	 */
	const TABLE_VERSION = '1.0';

	/**
	 * Option recording the schema version the tables were last brought up to.
	 */
	const TABLE_VERSION_OPTION = 'chicago_reader_member_access_table_version';

	/**
	 * Transient that holds back a failed table creation for an hour.
	 */
	const CREATION_RETRY_AFTER = 'chicago_reader_member_access_table_creation_retry_after';

	/**
	 * Header for Newspack\Logger lines.
	 */
	const LOGGER_HEADER = 'CHICAGO-READER-MEMBER-ACCESS';

	/**
	 * The event is recorded and waiting for the worker.
	 */
	const STATE_QUEUED = 'queued';

	/**
	 * A worker holds the event's lease.
	 */
	const STATE_PROCESSING = 'processing';

	/**
	 * The event was handled.
	 */
	const STATE_SUCCEEDED = 'succeeded';

	/**
	 * The last attempt failed and a retry is scheduled.
	 */
	const STATE_FAILED = 'failed';

	/**
	 * Every attempt failed: the event is on the failed-events list.
	 */
	const STATE_DEAD = 'dead';

	/**
	 * Seconds a worker holds an event, and a job holds a Stripe Customer's lock. Longer than a
	 * job's Stripe reads with their retries plus the subscription writes.
	 */
	const LEASE_SECONDS = 300;

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'maybe_create_tables' ] );
	}

	/**
	 * Full name of one of the tables.
	 *
	 * @param string $name events, customers, locks or log.
	 *
	 * @return string
	 */
	public static function get_table_name( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_PREFIX . $name;
	}

	/**
	 * Create or update the tables when the stored schema version differs.
	 *
	 * The version is recorded only once every table exists, so a failed creation is retried
	 * instead of leaving every write to fail. It is retried hourly, not on every request: a
	 * database user without CREATE refuses it each time.
	 */
	public static function maybe_create_tables(): void {
		if ( self::TABLE_VERSION === get_option( self::TABLE_VERSION_OPTION ) ) {
			return;
		}
		if ( get_transient( self::CREATION_RETRY_AFTER ) ) {
			return;
		}

		global $wpdb;
		$charset_collate = $wpdb->get_charset_collate();
		$events          = self::get_table_name( 'events' );
		$customers       = self::get_table_name( 'customers' );
		$locks           = self::get_table_name( 'locks' );
		$log             = self::get_table_name( 'log' );

		// The dbDelta parser needs two spaces after PRIMARY KEY and no spaces
		// inside index column lists, or it re-adds the indexes on every run.
		$sql = [
			"CREATE TABLE {$events} (
				event_id varchar(255) NOT NULL,
				event_type varchar(100) NOT NULL,
				object_id varchar(255) NOT NULL DEFAULT '',
				state varchar(20) NOT NULL,
				attempts int(10) unsigned NOT NULL DEFAULT 0,
				lease_until datetime DEFAULT NULL,
				last_error text DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (event_id(191)),
				KEY state (state,updated_at)
			) {$charset_collate};",
			"CREATE TABLE {$customers} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				stripe_account varchar(100) NOT NULL,
				customer_id varchar(100) NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				matched_by varchar(20) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY account_customer (stripe_account,customer_id),
				KEY user_id (user_id)
			) {$charset_collate};",
			"CREATE TABLE {$locks} (
				lock_key varchar(191) NOT NULL,
				token char(32) NOT NULL,
				lease_until datetime NOT NULL,
				PRIMARY KEY  (lock_key)
			) {$charset_collate};",
			"CREATE TABLE {$log} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				logged_at datetime NOT NULL,
				source varchar(255) NOT NULL DEFAULT '',
				customer_id varchar(100) NOT NULL DEFAULT '',
				subscription_id varchar(100) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				outcome varchar(50) NOT NULL,
				detail text DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY outcome (outcome,id),
				KEY logged_at (logged_at)
			) {$charset_collate};",
		];

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		foreach ( [ $events, $customers, $locks, $log ] as $table ) {
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				set_transient( self::CREATION_RETRY_AFTER, 1, HOUR_IN_SECONDS );
				self::logger( 'Could not create table ' . $table );
				return;
			}
		}
		// Autoloaded: maybe_create_tables() reads it on every request.
		update_option( self::TABLE_VERSION_OPTION, self::TABLE_VERSION, true );
	}

	/**
	 * Current UTC time in MySQL format.
	 *
	 * @param int $offset Seconds from now.
	 *
	 * @return string
	 */
	public static function now( int $offset = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', time() + $offset );
	}

	/**
	 * Record a verified event.
	 *
	 * @param string $event_id   Stripe event ID.
	 * @param string $event_type Stripe event type.
	 * @param string $object_id  ID of the object the worker reads from Stripe.
	 *
	 * @return string `queue` for a new event; `requeue` for a queued one; `run_now` for one
	 *                waiting on a retry, or left by a job that died, that Stripe resent, with its attempts kept, so it still
	 *                reaches the failed list; `requeue` for a dead one, with its attempts reset,
	 *                as the admin Retry does; `skip` for one that succeeded or is being processed.
	 *
	 * @throws \RuntimeException When the event cannot be recorded, so the webhook answers with an
	 *                           error and Stripe sends the event again.
	 */
	public static function receive_event( string $event_id, string $event_type, string $object_id ): string {
		global $wpdb;
		$table = self::get_table_name( 'events' );

		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (event_id, event_type, object_id, state, attempts, created_at, updated_at) VALUES (%s, %s, %s, %s, 0, %s, %s)", $event_id, $event_type, $object_id, self::STATE_QUEUED, self::now(), self::now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( false === $inserted ) {
			throw new \RuntimeException( 'Could not record the event.' );
		}
		if ( $inserted ) {
			return 'queue';
		}

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT state, lease_until FROM {$table} WHERE event_id = %s", $event_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( null === $row ) {
			throw new \RuntimeException( 'Could not read the event.' );
		}
		$state = $row->state;
		if ( self::STATE_QUEUED === $state ) {
			// A queued event normally has its action waiting. The worker checks before adding one.
			return 'requeue';
		}
		// A job that died mid-run leaves its row processing with a lease that has run out.
		if ( self::STATE_FAILED === $state || ( self::STATE_PROCESSING === $state && $row->lease_until < self::now() ) ) {
			return 'run_now';
		}
		if ( self::STATE_DEAD === $state ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET state = %s, attempts = 0, updated_at = %s WHERE event_id = %s", self::STATE_QUEUED, self::now(), $event_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return 'requeue';
		}
		return 'skip';
	}

	/**
	 * Claim an event for processing with a lease.
	 *
	 * The UPDATE is the claim: only one worker's UPDATE can match, so two workers never run the
	 * same event. A processing row whose lease ran out can be claimed again.
	 *
	 * @param string $event_id Event ID.
	 * @param int    $lease    Lease length in seconds.
	 *
	 * @return array|null The claimed row, or null when it is done or another worker holds it.
	 */
	public static function claim_event( string $event_id, int $lease = self::LEASE_SECONDS ): ?array {
		global $wpdb;
		$table = self::get_table_name( 'events' );

		$claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET state = %s, lease_until = %s, attempts = attempts + 1, updated_at = %s WHERE event_id = %s AND ( state IN (%s, %s) OR ( state = %s AND lease_until < %s ) )", self::STATE_PROCESSING, self::now( $lease ), self::now(), $event_id, self::STATE_QUEUED, self::STATE_FAILED, self::STATE_PROCESSING, self::now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $claimed ) {
			return null;
		}
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE event_id = %s", $event_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Set an event's state after an attempt.
	 *
	 * @param string      $event_id Event ID.
	 * @param string      $state    New state.
	 * @param string|null $error    Error text, already free of secrets.
	 */
	public static function finish_event( string $event_id, string $state, ?string $error = null ): void {
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			self::get_table_name( 'events' ),
			[
				'state'       => $state,
				'lease_until' => null,
				'last_error'  => $error,
				'updated_at'  => self::now(),
			],
			[ 'event_id' => $event_id ]
		);
	}

	/**
	 * Put an event back in the queue with its attempts reset, for an administrator's retry.
	 *
	 * @param string $event_id Event ID.
	 */
	public static function reset_event( string $event_id ): void {
		global $wpdb;
		$table = self::get_table_name( 'events' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET state = %s, attempts = 0, lease_until = NULL, last_error = NULL, updated_at = %s WHERE event_id = %s", self::STATE_QUEUED, self::now(), $event_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Put a claimed event back in the queue without counting the attempt.
	 *
	 * @param string $event_id Event ID.
	 */
	public static function release_event( string $event_id ): void {
		global $wpdb;
		$table = self::get_table_name( 'events' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET state = %s, lease_until = NULL, attempts = GREATEST(attempts - 1, 0), updated_at = %s WHERE event_id = %s", self::STATE_QUEUED, self::now(), $event_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * IDs of events that may have lost their Action Scheduler action.
	 *
	 * Action Scheduler does not retry an action whose PHP process died, and a request can stop
	 * between recording an event and queueing it, while Stripe already had its 200. So the
	 * reconciliation looks at every unfinished event: queued or failed ones, and processing
	 * ones whose lease ran out. Worker::ensure_queued() adds an action only where none waits.
	 *
	 * @return string[]
	 */
	public static function get_unfinished_event_ids(): array {
		global $wpdb;
		$table = self::get_table_name( 'events' );
		return $wpdb->get_col( $wpdb->prepare( "SELECT event_id FROM {$table} WHERE state IN (%s, %s) OR ( state = %s AND lease_until < %s )", self::STATE_QUEUED, self::STATE_FAILED, self::STATE_PROCESSING, self::now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Events on the failed-events list, newest first.
	 *
	 * @param int $limit Most rows to return.
	 *
	 * @return array
	 */
	public static function get_dead_events( int $limit = 50 ): array {
		global $wpdb;
		$table = self::get_table_name( 'events' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT event_id, event_type, object_id, attempts, last_error, updated_at FROM {$table} WHERE state = %s ORDER BY updated_at DESC LIMIT %d", self::STATE_DEAD, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Take a lock with a lease.
	 *
	 * An expired lease is cleared first, so a lock left by a stopped job frees itself. The
	 * token returned is the holder's proof: unlock() deletes the row only with it, so a job
	 * whose lease ran out cannot remove a lock another job has taken since.
	 *
	 * @param string $key   Lock key.
	 * @param int    $lease Lease length in seconds.
	 *
	 * @return string|null The token, or null when another job holds a live lease.
	 *
	 * @throws \RuntimeException When the lock cannot be written, so the attempt counts.
	 */
	public static function lock( string $key, int $lease = self::LEASE_SECONDS ): ?string {
		global $wpdb;
		$table = self::get_table_name( 'locks' );
		$token = wp_generate_password( 32, false );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE lock_key = %s AND lease_until < %s", $key, self::now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$taken = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (lock_key, token, lease_until) VALUES (%s, %s, %s)", $key, $token, self::now( $lease ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( false === $taken ) {
			throw new \RuntimeException( esc_html__( 'Could not write the lock.', 'chicago-reader' ) );
		}
		return $taken ? $token : null;
	}

	/**
	 * Extend a lock's lease, if the token still holds it.
	 *
	 * Called right before a write, so a job that outlived its lease, during a slow Stripe
	 * response, never writes after another job has taken the lock.
	 *
	 * @param string $key   Lock key.
	 * @param string $token Token lock() returned.
	 * @param int    $lease Lease length in seconds.
	 *
	 * @return bool False when the lock was lost.
	 */
	public static function renew_lock( string $key, string $token, int $lease = self::LEASE_SECONDS ): bool {
		global $wpdb;
		$table = self::get_table_name( 'locks' );
		// The UPDATE extends the lease only while it is still live, in one statement, so no other
		// job can take the lock in between. Its row count is not used: in the same second as
		// lock() it changes nothing and reports zero. The SELECT after it reads the outcome.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET lease_until = %s WHERE lock_key = %s AND token = %s AND lease_until >= %s", self::now( $lease ), $key, $token, self::now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE lock_key = %s AND token = %s AND lease_until >= %s", $key, $token, self::now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Release a lock held with the given token.
	 *
	 * @param string $key   Lock key.
	 * @param string $token Token lock() returned.
	 */
	public static function unlock( string $key, string $token ): void {
		global $wpdb;
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			self::get_table_name( 'locks' ),
			[
				'lock_key' => $key,
				'token'    => $token,
			]
		);
	}

	/**
	 * WordPress user mapped to a Stripe Customer.
	 *
	 * @param string $account     Stripe account ID.
	 * @param string $customer_id Stripe Customer ID.
	 *
	 * @return int User ID, or 0.
	 */
	public static function get_user_for_customer( string $account, string $customer_id ): int {
		global $wpdb;
		$table = self::get_table_name( 'customers' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$table} WHERE stripe_account = %s AND customer_id = %s", $account, $customer_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Map a Stripe Customer to a user. An existing row for the Customer is kept as it is.
	 *
	 * @param string $account     Stripe account ID.
	 * @param string $customer_id Stripe Customer ID.
	 * @param int    $user_id     WordPress user ID.
	 * @param string $matched_by  How the user was found: created or email.
	 */
	public static function map_customer( string $account, string $customer_id, int $user_id, string $matched_by = '' ): void {
		global $wpdb;
		$table = self::get_table_name( 'customers' );
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (stripe_account, customer_id, user_id, matched_by, created_at) VALUES (%s, %s, %d, %s, %s)", $account, $customer_id, $user_id, $matched_by, self::now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Remove a Stripe Customer's mapping, when its user no longer exists.
	 *
	 * @param string $account     Stripe account ID.
	 * @param string $customer_id Stripe Customer ID.
	 */
	public static function unmap_customer( string $account, string $customer_id ): void {
		global $wpdb;
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			self::get_table_name( 'customers' ),
			[
				'stripe_account' => $account,
				'customer_id'    => $customer_id,
			]
		);
	}

	/**
	 * Log a conflict once. The same conflict found again, by a later event or the daily
	 * reconciliation, adds no row, so new conflicts stay at the top of the Conflicts table.
	 *
	 * @param array $context source, customer_id, subscription_id, user_id, detail.
	 *
	 * @return bool Whether the conflict was new.
	 */
	public static function log_conflict( array $context ): bool {
		global $wpdb;
		$table  = self::get_table_name( 'log' );
		$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE outcome = 'conflict' AND customer_id = %s AND subscription_id = %s AND user_id = %d AND detail = %s LIMIT 1", (string) ( $context['customer_id'] ?? '' ), (string) ( $context['subscription_id'] ?? '' ), (int) ( $context['user_id'] ?? 0 ), substr( (string) ( $context['detail'] ?? '' ), 0, 2000 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $exists ) {
			return false;
		}
		self::log( 'conflict', $context );
		return true;
	}

	/**
	 * Write a log row, and a Newspack\Logger line when NEWSPACK_LOG_LEVEL is set.
	 *
	 * Never pass secrets or request bodies.
	 *
	 * @param string $outcome Short outcome code.
	 * @param array  $context source, customer_id, subscription_id, user_id, detail.
	 */
	public static function log( string $outcome, array $context = [] ): void {
		global $wpdb;
		$row = [
			'logged_at'       => self::now(),
			'source'          => substr( (string) ( $context['source'] ?? '' ), 0, 255 ),
			'customer_id'     => (string) ( $context['customer_id'] ?? '' ),
			'subscription_id' => (string) ( $context['subscription_id'] ?? '' ),
			'user_id'         => (int) ( $context['user_id'] ?? 0 ),
			'outcome'         => $outcome,
			'detail'          => isset( $context['detail'] ) ? substr( (string) $context['detail'], 0, 2000 ) : null,
		];
		$wpdb->insert( self::get_table_name( 'log' ), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::logger( $row );
	}

	/**
	 * Send a line to Newspack\Logger, which writes only when NEWSPACK_LOG_LEVEL is defined.
	 *
	 * @param mixed $payload What to log.
	 */
	public static function logger( $payload ): void {
		if ( class_exists( '\Newspack\Logger' ) ) {
			\Newspack\Logger::log( $payload, self::LOGGER_HEADER );
		}
	}

	/**
	 * Newest log rows with one outcome.
	 *
	 * @param string $outcome Outcome code.
	 * @param int    $limit   Most rows to return.
	 *
	 * @return array
	 */
	public static function get_log_rows( string $outcome, int $limit = 50 ): array {
		global $wpdb;
		$table = self::get_table_name( 'log' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE outcome = %s ORDER BY id DESC LIMIT %d", $outcome, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Delete log rows and finished events older than the retention setting. 0 keeps everything.
	 */
	public static function prune(): void {
		// Conflict rows are kept: log_conflict() reads them to send each alert once.
		$days = (int) Settings::get( 'log_retention_days' );
		if ( $days < 1 ) {
			return;
		}
		global $wpdb;
		$cutoff = self::now( -$days * DAY_IN_SECONDS );
		$log    = self::get_table_name( 'log' );
		$events = self::get_table_name( 'events' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$log} WHERE logged_at < %s AND outcome <> %s", $cutoff, 'conflict' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$events} WHERE state = %s AND updated_at < %s", self::STATE_SUCCEEDED, $cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
