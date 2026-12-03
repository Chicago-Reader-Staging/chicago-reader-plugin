<?php
/**
 * Member Access admin page.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Settings > Member Access: reconciliation status, failed events, conflicts and settings.
 *
 * Every form posts back to the page with a nonce and is handled on admin_init for
 * administrators only (manage_options). Saved secrets are never printed: the form shows
 * whether each one is saved, as a placeholder, and a blank field keeps the saved value.
 */
final class Admin_Page {
	/**
	 * Page slug.
	 */
	const PAGE_SLUG = 'chicago-reader-member-access';

	/**
	 * Nonce action of every form on the page.
	 */
	const NONCE_ACTION = 'chicago_reader_member_access';

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', [ __CLASS__, 'add_admin_menu' ] );
		add_action( 'admin_init', [ __CLASS__, 'handle_post' ] );
	}

	/**
	 * Add the page under Settings.
	 */
	public static function add_admin_menu(): void {
		add_options_page(
			__( 'Member Access', 'chicago-reader' ),
			__( 'Member Access', 'chicago-reader' ),
			'manage_options',
			self::PAGE_SLUG,
			[ __CLASS__, 'render_admin_page' ]
		);
	}

	/**
	 * Handle a form post: save settings, run reconciliation, or retry a failed event.
	 */
	public static function handle_post(): void {
		if ( empty( $_POST['chicago_reader_member_access_action'] ) || ! current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The nonce is checked below, before anything changes.
			return;
		}
		check_admin_referer( self::NONCE_ACTION );

		$action   = sanitize_key( wp_unslash( $_POST['chicago_reader_member_access_action'] ) );
		$done     = '';
		$rejected = [];
		if ( 'save' === $action ) {
			$rejected = Settings::save( wp_unslash( $_POST['chicago_reader_member_access'] ?? [] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Settings::save() sanitizes each field.
			$done     = 'saved';
		} elseif ( 'reconcile' === $action ) {
			// In the background: a full run can outlast a page request. Two runs at once would
			// overwrite each other's status, so a run already in progress is left to finish.
			if ( Reconciler::is_running() ) {
				$done = 'reconcile_running';
			} else {
				as_enqueue_async_action( Reconciler::RECONCILE_HOOK, [], Worker::ACTION_GROUP );
				$done = 'reconcile_queued';
			}
		} elseif ( 'retry' === $action && ! empty( $_POST['event_id'] ) ) {
			$event_id = sanitize_text_field( wp_unslash( $_POST['event_id'] ) );
			Store::reset_event( $event_id );
			Worker::ensure_queued( $event_id );
			$done = 'retried';
		}

		wp_safe_redirect(
			add_query_arg(
				[
					'page'     => self::PAGE_SLUG,
					'done'     => $done,
					'rejected' => implode( ',', $rejected ),
				],
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Render the page.
	 */
	public static function render_admin_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$settings  = Settings::get_all();
		$status    = get_option( Reconciler::STATUS_OPTION, [] );
		$dead      = Store::get_dead_events();
		$conflicts = Store::get_log_rows( 'conflict', 25 );
		$secrets   = [
			'stripe_key'          => __( 'Restricted read key', 'chicago-reader' ),
			'webhook_secret'      => __( 'Webhook signing secret', 'chicago-reader' ),
			'webhook_secret_next' => __( 'Next webhook signing secret, during a rotation', 'chicago-reader' ),
		];
		$labels   = [
			'stripe_account'  => __( 'Stripe account ID', 'chicago-reader' ),
			'approved_prices' => __( 'Approved Price IDs', 'chicago-reader' ),
		];
		$rejected = array_intersect_key( $labels, array_flip( explode( ',', sanitize_text_field( wp_unslash( $_GET['rejected'] ?? '' ) ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$done     = sanitize_key( wp_unslash( $_GET['done'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Member Access', 'chicago-reader' ); ?></h1>
			<?php if ( $rejected ) : ?>
				<div class="notice notice-error"><p>
					<?php
					/* translators: %s: field names. */
					echo esc_html( sprintf( __( 'Not saved, because the value is not valid: %s. The saved value was kept.', 'chicago-reader' ), implode( ', ', $rejected ) ) );
					?>
				</p></div>
			<?php endif; ?>
			<?php if ( 'saved' === $done && ! $rejected ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Settings saved.', 'chicago-reader' ); ?></p></div>
			<?php endif; ?>
			<?php if ( 'retried' === $done ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'The event is queued to run again.', 'chicago-reader' ); ?></p></div>
			<?php endif; ?>
			<?php if ( 'reconcile_running' === $done ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'A reconciliation is already running. Reload this page later to see the result.', 'chicago-reader' ); ?></p></div>
			<?php endif; ?>
			<?php if ( 'reconcile_queued' === $done ) : ?>
				<div class="notice notice-info"><p><?php esc_html_e( 'Reconciliation is running in the background. Reload this page to see the result.', 'chicago-reader' ); ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Reconciliation', 'chicago-reader' ); ?></h2>
			<table class="widefat striped">
				<tbody>
					<tr><th><?php esc_html_e( 'Last run with no failures', 'chicago-reader' ); ?></th><td><?php echo esc_html( $status['last_success'] ?? '' ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Last run started', 'chicago-reader' ); ?></th><td><?php echo esc_html( $status['started'] ?? '' ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Last run finished', 'chicago-reader' ); ?></th><td><?php echo esc_html( empty( $status['started'] ) || ! empty( $status['finished'] ) ? ( $status['finished'] ?? '' ) : __( 'Not finished', 'chicago-reader' ) ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Checked', 'chicago-reader' ); ?></th><td><?php echo (int) ( $status['checked'] ?? 0 ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Changed', 'chicago-reader' ); ?></th><td><?php echo (int) ( $status['changed'] ?? 0 ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Failures', 'chicago-reader' ); ?></th><td><?php echo (int) ( $status['failures'] ?? 0 ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Conflicts', 'chicago-reader' ); ?></th><td><?php echo (int) ( $status['conflicts'] ?? 0 ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Left alone: from another Stripe account or mode', 'chicago-reader' ); ?></th><td><?php echo (int) ( $status['other_stripe'] ?? 0 ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Error', 'chicago-reader' ); ?></th><td><?php echo esc_html( $status['error'] ?? '' ); ?></td></tr>
				</tbody>
			</table>
			<form method="post">
				<?php wp_nonce_field( self::NONCE_ACTION ); ?>
				<input type="hidden" name="chicago_reader_member_access_action" value="reconcile">
				<?php submit_button( __( 'Run reconciliation now', 'chicago-reader' ), 'secondary' ); ?>
			</form>

			<h2><?php esc_html_e( 'Failed events', 'chicago-reader' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Event', 'chicago-reader' ); ?></th>
						<th><?php esc_html_e( 'Type', 'chicago-reader' ); ?></th>
						<th><?php esc_html_e( 'Object', 'chicago-reader' ); ?></th>
						<th><?php esc_html_e( 'Attempts', 'chicago-reader' ); ?></th>
						<th><?php esc_html_e( 'Error', 'chicago-reader' ); ?></th>
						<th><?php esc_html_e( 'Updated', 'chicago-reader' ); ?></th>
						<th></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $dead as $row ) : ?>
						<tr>
							<td><?php echo esc_html( $row['event_id'] ); ?></td>
							<td><?php echo esc_html( $row['event_type'] ); ?></td>
							<td><?php echo esc_html( $row['object_id'] ); ?></td>
							<td><?php echo (int) $row['attempts']; ?></td>
							<td><?php echo esc_html( $row['last_error'] ); ?></td>
							<td><?php echo esc_html( $row['updated_at'] ); ?></td>
							<td>
								<form method="post">
									<?php wp_nonce_field( self::NONCE_ACTION ); ?>
									<input type="hidden" name="chicago_reader_member_access_action" value="retry">
									<input type="hidden" name="event_id" value="<?php echo esc_attr( $row['event_id'] ); ?>">
									<?php submit_button( __( 'Retry', 'chicago-reader' ), 'small', 'submit', false ); ?>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Conflicts', 'chicago-reader' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Time', 'chicago-reader' ); ?></th>
						<th><?php esc_html_e( 'Stripe Customer', 'chicago-reader' ); ?></th>
						<th><?php esc_html_e( 'Stripe Subscription', 'chicago-reader' ); ?></th>
						<th><?php esc_html_e( 'User', 'chicago-reader' ); ?></th>
						<th><?php esc_html_e( 'Detail', 'chicago-reader' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $conflicts as $row ) : ?>
						<tr>
							<td><?php echo esc_html( $row['logged_at'] ); ?></td>
							<td><?php echo esc_html( $row['customer_id'] ); ?></td>
							<td><?php echo esc_html( $row['subscription_id'] ); ?></td>
							<td><?php echo (int) $row['user_id']; ?></td>
							<td><?php echo esc_html( $row['detail'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Settings', 'chicago-reader' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( self::NONCE_ACTION ); ?>
				<input type="hidden" name="chicago_reader_member_access_action" value="save">
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="chicago-reader-member-access-mode"><?php esc_html_e( 'Mode', 'chicago-reader' ); ?></label></th>
						<td>
							<select id="chicago-reader-member-access-mode" name="chicago_reader_member_access[mode]">
								<option value="test" <?php selected( $settings['mode'], 'test' ); ?>><?php esc_html_e( 'Test', 'chicago-reader' ); ?></option>
								<option value="live" <?php selected( $settings['mode'], 'live' ); ?>><?php esc_html_e( 'Live', 'chicago-reader' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th><label for="chicago-reader-member-access-account"><?php esc_html_e( 'Stripe account ID', 'chicago-reader' ); ?></label></th>
						<td><input id="chicago-reader-member-access-account" class="regular-text" name="chicago_reader_member_access[stripe_account]" value="<?php echo esc_attr( $settings['stripe_account'] ); ?>"></td>
					</tr>
					<?php foreach ( $secrets as $field => $label ) : ?>
						<tr>
							<th><label for="chicago-reader-member-access-<?php echo esc_attr( $field ); ?>"><?php echo esc_html( $label ); ?></label></th>
							<td>
								<input id="chicago-reader-member-access-<?php echo esc_attr( $field ); ?>" class="regular-text" type="password" autocomplete="off" name="chicago_reader_member_access[<?php echo esc_attr( $field ); ?>]" value="" placeholder="<?php echo esc_attr( Settings::get_masked( $field ) ); ?>">
								<label><input type="checkbox" name="chicago_reader_member_access[clear_<?php echo esc_attr( $field ); ?>]" value="1"> <?php esc_html_e( 'Clear', 'chicago-reader' ); ?></label>
							</td>
						</tr>
					<?php endforeach; ?>
					<tr>
						<th><label for="chicago-reader-member-access-prices"><?php esc_html_e( 'Approved Price IDs', 'chicago-reader' ); ?></label></th>
						<td><input id="chicago-reader-member-access-prices" class="regular-text" name="chicago_reader_member_access[approved_prices]" value="<?php echo esc_attr( implode( ', ', $settings['approved_prices'] ) ); ?>"></td>
					</tr>
					<tr>
						<th><label for="chicago-reader-member-access-product"><?php esc_html_e( 'Member product ID', 'chicago-reader' ); ?></label></th>
						<td><input id="chicago-reader-member-access-product" type="number" name="chicago_reader_member_access[member_product_id]" value="<?php echo (int) $settings['member_product_id']; ?>"></td>
					</tr>
					<tr>
						<th><label for="chicago-reader-member-access-attempts"><?php esc_html_e( 'Attempts before the failed-events list', 'chicago-reader' ); ?></label></th>
						<td><input id="chicago-reader-member-access-attempts" type="number" min="0" name="chicago_reader_member_access[max_attempts]" value="<?php echo (int) $settings['max_attempts']; ?>"></td>
					</tr>
					<tr>
						<th><label for="chicago-reader-member-access-retention"><?php esc_html_e( 'Days to keep log rows', 'chicago-reader' ); ?></label></th>
						<td>
							<input id="chicago-reader-member-access-retention" type="number" min="0" name="chicago_reader_member_access[log_retention_days]" value="<?php echo (int) $settings['log_retention_days']; ?>">
							<p class="description"><?php esc_html_e( '0 keeps every row.', 'chicago-reader' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="chicago-reader-member-access-alert"><?php esc_html_e( 'Alert email', 'chicago-reader' ); ?></label></th>
						<td><input id="chicago-reader-member-access-alert" class="regular-text" type="email" name="chicago_reader_member_access[alert_email]" value="<?php echo esc_attr( $settings['alert_email'] ); ?>"></td>
					</tr>
				</table>
				<?php submit_button( __( 'Save settings', 'chicago-reader' ) ); ?>
			</form>
		</div>
		<?php
	}
}
