<?php
/**
 * Member Access settings over REST.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * The same settings as Settings → Member Access, for admins over REST (an application password
 * reaches REST but not the wp-admin form). Saving goes through Settings::save(), so validation
 * is the form's. A field left out of the request keeps its saved value. Secrets are never
 * returned: GET shows only whether each one is saved.
 */
class Settings_Route {

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
	}

	/**
	 * Register the route.
	 */
	public static function register_routes(): void {
		register_rest_route(
			Webhook::API_NAMESPACE,
			'/member-access/settings',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ __CLASS__, 'api_get' ],
					'permission_callback' => [ __CLASS__, 'api_can_manage' ],
				],
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => [ __CLASS__, 'api_save' ],
					'permission_callback' => [ __CLASS__, 'api_can_manage' ],
				],
			]
		);
		register_rest_route(
			Webhook::API_NAMESPACE,
			'/member-access/events',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'api_events' ],
				'permission_callback' => [ __CLASS__, 'api_can_manage' ],
			]
		);
		register_rest_route(
			Webhook::API_NAMESPACE,
			'/member-access/events/(?P<event_id>evt_[A-Za-z0-9]+)/process',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'api_process' ],
				'permission_callback' => [ __CLASS__, 'api_can_manage' ],
			]
		);
		register_rest_route(
			Webhook::API_NAMESPACE,
			'/member-access/reconcile',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'api_reconcile' ],
				'permission_callback' => [ __CLASS__, 'api_can_manage' ],
			]
		);
		register_rest_route(
			Webhook::API_NAMESPACE,
			'/member-access/run-queue',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'api_run_queue' ],
				'permission_callback' => [ __CLASS__, 'api_can_manage' ],
				'args'                => [
					'limit' => [
						'type'    => 'integer',
						'default' => 25,
						'minimum' => 1,
						'maximum' => 50,
					],
				],
			]
		);
		register_rest_route(
			Webhook::API_NAMESPACE,
			'/member-access/access-check',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'api_access_check' ],
				'permission_callback' => [ __CLASS__, 'api_can_manage' ],
				'args'                => [
					'post_id'  => [
						'type'     => 'integer',
						'required' => true,
					],
					'user_ids' => [
						'type'     => 'array',
						'items'    => [ 'type' => 'integer' ],
						'required' => true,
					],
				],
			]
		);
	}

	/**
	 * Ask Newspack Access Control whether each user may read a post, as it decides for a page
	 * view. Read-only, for testing gates without signing in as each reader. User 0 is a
	 * logged-out visitor.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function api_access_check( \WP_REST_Request $request ) {
		if ( ! class_exists( '\Newspack\Content_Restriction_Control' ) ) {
			return new \WP_Error( 'chicago_reader_no_access_control', esc_html__( 'Newspack Access Control is not loaded.', 'chicago-reader' ), [ 'status' => 409 ] );
		}
		$post_id = (int) $request->get_param( 'post_id' );
		$result  = [];
		foreach ( (array) $request->get_param( 'user_ids' ) as $user_id ) {
			$result[] = [
				'user_id'    => (int) $user_id,
				'restricted' => (bool) \Newspack\Content_Restriction_Control::is_post_restricted( false, $post_id, (int) $user_id ),
			];
		}
		return rest_ensure_response(
			[
				'post_id' => $post_id,
				'gates'   => wp_list_pluck( \Newspack\Content_Restriction_Control::get_post_gates( $post_id ), 'id' ),
				'users'   => $result,
			]
		);
	}

	/**
	 * Queue a reconciliation now, as the admin screen's button does.
	 *
	 * The run itself happens in Member Access actions, so on staging it is carried out by the
	 * run-queue route. Nothing is queued while a run is still going.
	 *
	 * @return \WP_REST_Response
	 */
	public static function api_reconcile() {
		if ( Reconciler::is_running() ) {
			return new \WP_REST_Response(
				[
					'queued' => false,
					'reason' => 'A reconciliation is already running.',
				],
				409 
			);
		}
		as_enqueue_async_action( Reconciler::RECONCILE_HOOK, [], Worker::ACTION_GROUP );
		return new \WP_REST_Response( [ 'queued' => true ] );
	}

	/**
	 * Run the due Member Access actions, and no others, through Action Scheduler's own runner.
	 *
	 * Staging keeps Action Scheduler's default runner off because hundreds of other actions are
	 * overdue there: subscription renewals, WooCommerce updates, AutomateWoo jobs. This runs only
	 * actions in the Member Access group, oldest first, each through the runner's own
	 * process_action(), so they are marked complete or failed and logged exactly as the default
	 * runner would. An action the default runner has already claimed is left to it, and the
	 * event's lease guards against the same event running twice.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response
	 */
	public static function api_run_queue( \WP_REST_Request $request ) {
		if ( ! class_exists( '\ActionScheduler' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return new \WP_REST_Response( [ 'error' => 'Action Scheduler is not loaded.' ], 500 );
		}
		$action_ids = as_get_scheduled_actions(
			[
				'group'        => Worker::ACTION_GROUP,
				'status'       => \ActionScheduler_Store::STATUS_PENDING,
				'date'         => gmdate( 'Y-m-d H:i:s' ),
				'date_compare' => '<=',
				'claimed'      => false,
				'per_page'     => (int) $request['limit'],
				'orderby'      => 'date',
				'order'        => 'ASC',
			],
			'ids'
		);
		$store   = \ActionScheduler::store();
		$runner  = \ActionScheduler::runner();
		$results = [];
		foreach ( $action_ids as $action_id ) {
			$action = $store->fetch_action( $action_id );
			$runner->process_action( $action_id, 'chicago-reader-run-queue' );
			$results[] = [
				'action_id' => (int) $action_id,
				'hook'      => $action->get_hook(),
				'args'      => $action->get_args(),
				'status'    => $store->get_status( $action_id ),
			];
		}
		return new \WP_REST_Response(
			[
				'ran'     => count( $results ),
				'actions' => $results,
			]
		);
	}

	/**
	 * Process one received event now, in this request, instead of waiting for Action Scheduler.
	 * Same work as the background action; the event's own state guards against running it twice.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response
	 */
	public static function api_process( \WP_REST_Request $request ) {
		$event_id = (string) $request->get_param( 'event_id' );
		Worker::process( $event_id );
		global $wpdb;
		$events = Store::get_table_name( 'events' );
		$row    = $wpdb->get_row( $wpdb->prepare( "SELECT event_id, event_type, state, attempts, last_error FROM {$events} WHERE event_id = %s", $event_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// The queued action for a finished event would only find it done; remove it so the queue
		// shows what is really waiting.
		if ( $row && 'succeeded' === $row['state'] ) {
			as_unschedule_all_actions( Worker::PROCESS_EVENT_HOOK, [ $event_id ], Worker::ACTION_GROUP );
		}
		return rest_ensure_response( $row );
	}

	/**
	 * The latest received events and log rows: what the admin page shows, read-only. Neither table
	 * holds a secret or a request body.
	 *
	 * @return \WP_REST_Response
	 */
	public static function api_events() {
		global $wpdb;
		$events = Store::get_table_name( 'events' );
		$log    = Store::get_table_name( 'log' );
		return rest_ensure_response(
			[
				'events'             => $wpdb->get_results( "SELECT event_id, event_type, object_id, state, attempts, last_error, created_at, updated_at FROM {$events} ORDER BY created_at DESC LIMIT 50", ARRAY_A ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'actions'            => array_values(
					array_map(
						function ( $action ) {
							return [
								'args'     => $action->get_args(),
								'schedule' => $action->get_schedule() && $action->get_schedule()->get_date() ? $action->get_schedule()->get_date()->format( 'c' ) : null,
							];
						},
						as_get_scheduled_actions(
							[
								'group'    => Worker::ACTION_GROUP,
								'status'   => \ActionScheduler_Store::STATUS_PENDING,
								'per_page' => 50,
							]
						)
					)
				),
				'past_due_site_wide' => self::get_past_due_by_hook(),
				'reconcile'          => get_option( Reconciler::STATUS_OPTION, [] ),
				'log'                => $wpdb->get_results( "SELECT logged_at, source, customer_id, subscription_id, user_id, outcome, detail FROM {$log} ORDER BY id DESC LIMIT 50", ARRAY_A ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			]
		);
	}

	/**
	 * Only users who can open the settings page may use the route.
	 *
	 * @return bool
	 */
	public static function api_can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * The settings with each secret replaced by whether it is saved.
	 *
	 * @return \WP_REST_Response
	 */
	public static function api_get() {
		return rest_ensure_response( self::public_view() );
	}

	/**
	 * Save, keeping any field the request leaves out.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response
	 */
	public static function api_save( \WP_REST_Request $request ) {
		$current = Settings::get_all();
		$input   = [
			'mode'               => $current['mode'],
			'member_product_id'  => $current['member_product_id'],
			'max_attempts'       => $current['max_attempts'],
			'log_retention_days' => $current['log_retention_days'],
			'alert_email'        => $current['alert_email'],
			'approved_prices'    => implode( ' ', (array) $current['approved_prices'] ),
		];
		foreach ( array_merge( array_keys( $input ), Settings::SECRET_FIELDS ) as $field ) {
			if ( null !== $request->get_param( $field ) ) {
				$input[ $field ] = is_array( $request->get_param( $field ) ) ? implode( ' ', $request->get_param( $field ) ) : (string) $request->get_param( $field );
			}
		}
		$rejected = Settings::save( $input );
		return rest_ensure_response(
			array_merge(
				self::public_view(),
				[ 'rejected' => $rejected ]
			)
		);
	}

	/**
	 * Settings safe to return.
	 *
	 * @return array
	 */
	private static function public_view(): array {
		$view = Settings::get_all();
		foreach ( Settings::SECRET_FIELDS as $field ) {
			$view[ $field ] = '' !== (string) $view[ $field ];
		}
		$view['ready'] = Settings::is_ready();
		return $view;
	}

	/**
	 * Overdue Action Scheduler jobs across the site, counted by hook and group, with the oldest due
	 * date of each. Read-only: shows what the stopped runner has left waiting, runs nothing.
	 *
	 * @return array
	 */
	private static function get_past_due_by_hook(): array {
		global $wpdb;
		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$groups  = $wpdb->prefix . 'actionscheduler_groups';
		return $wpdb->get_results( "SELECT a.hook, g.slug AS action_group, COUNT(*) AS waiting, MIN(a.scheduled_date_gmt) AS oldest_due FROM {$actions} a LEFT JOIN {$groups} g ON g.group_id = a.group_id WHERE a.status = 'pending' AND a.scheduled_date_gmt <= UTC_TIMESTAMP() GROUP BY a.hook, g.slug ORDER BY waiting DESC LIMIT 100", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
