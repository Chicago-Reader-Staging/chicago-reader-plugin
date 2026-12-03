<?php
/**
 * Settings → Member Access: settings form, reconciliation status, failed events, conflicts.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Admin screen. manage_options only, nonce protected.
 */
class Admin_Page {

	const SLUG  = 'cr-member-access';
	const NONCE = 'cr_member_access_save';

	/**
	 * Register the page.
	 *
	 * @return void
	 */
	public static function register() {
		add_options_page( 'Member Access', 'Member Access', 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * Handle form posts.
	 *
	 * @return void
	 */
	public static function handle_post() {
		if ( empty( $_POST['cr_member_access_action'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( self::NONCE );
		$action = sanitize_key( wp_unslash( $_POST['cr_member_access_action'] ) );
		if ( 'save' === $action ) {
			Settings::save( wp_unslash( $_POST['cr_ma'] ?? array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Settings::save sanitizes each field.
			$msg = 'saved';
		} elseif ( 'reconcile' === $action ) {
			Reconciler::run();
			$msg = 'reconciled';
		} elseif ( 'retry' === $action && ! empty( $_POST['event_id'] ) ) {
			$event_id = sanitize_text_field( wp_unslash( $_POST['event_id'] ) );
			Store::finish_event( $event_id, Store::FAILED, 'Retried by an administrator.' );
			Worker::enqueue( $event_id );
			$msg = 'retried';
		} else {
			$msg = '';
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => self::SLUG,
					'done' => $msg,
				),
				admin_url( 'options-general.php' ) 
			) 
		);
		exit;
	}

	/**
	 * Render.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s      = Settings::all();
		$status = get_option( Reconciler::STATUS, array() );
		$dead   = Store::dead_events();
		$confl  = Store::log_rows( 'conflict', 25 );
		?>
		<div class="wrap">
			<h1>Member Access</h1>

			<h2>Reconciliation</h2>
			<p>Last successful run: <strong><?php echo esc_html( $status['last_success'] ?? 'never' ); ?></strong>.
			Last run: <?php echo esc_html( $status['finished'] ?? 'never' ); ?>,
			checked <?php echo (int) ( $status['checked'] ?? 0 ); ?>,
			changed <?php echo (int) ( $status['changed'] ?? 0 ); ?>,
			failures <strong><?php echo (int) ( $status['failures'] ?? 0 ); ?></strong>,
			conflicts <?php echo (int) ( $status['conflicts'] ?? 0 ); ?>.</p>
			<form method="post"><?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="cr_member_access_action" value="reconcile">
				<?php submit_button( 'Run reconciliation now', 'secondary', 'submit', false ); ?>
			</form>

			<h2>Failed events (<?php echo count( $dead ); ?>)</h2>
			<table class="widefat striped"><thead><tr><th>Event</th><th>Type</th><th>Object</th><th>Attempts</th><th>Error</th><th>Updated</th><th></th></tr></thead><tbody>
			<?php foreach ( $dead as $row ) : ?>
				<tr><td><?php echo esc_html( $row['event_id'] ); ?></td><td><?php echo esc_html( $row['event_type'] ); ?></td><td><?php echo esc_html( $row['object_id'] ); ?></td><td><?php echo (int) $row['attempts']; ?></td><td><?php echo esc_html( $row['last_error'] ); ?></td><td><?php echo esc_html( $row['updated_at'] ); ?></td>
				<td><form method="post"><?php wp_nonce_field( self::NONCE ); ?><input type="hidden" name="cr_member_access_action" value="retry"><input type="hidden" name="event_id" value="<?php echo esc_attr( $row['event_id'] ); ?>"><?php submit_button( 'Retry', 'small', 'submit', false ); ?></form></td></tr>
			<?php endforeach; ?>
			</tbody></table>

			<h2>Conflicts</h2>
			<table class="widefat striped"><thead><tr><th>Time</th><th>Customer</th><th>Subscription</th><th>User</th><th>Detail</th></tr></thead><tbody>
			<?php foreach ( $confl as $row ) : ?>
				<tr><td><?php echo esc_html( $row['logged_at'] ); ?></td><td><?php echo esc_html( $row['customer_id'] ); ?></td><td><?php echo esc_html( $row['subscription_id'] ); ?></td><td><?php echo (int) $row['user_id']; ?></td><td><?php echo esc_html( $row['detail'] ); ?></td></tr>
			<?php endforeach; ?>
			</tbody></table>

			<h2>Settings</h2>
			<form method="post"><?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="cr_member_access_action" value="save">
				<table class="form-table" role="presentation">
					<tr><th>Mode</th><td><select name="cr_ma[mode]"><option value="test" <?php selected( $s['mode'], 'test' ); ?>>Test / sandbox</option><option value="live" <?php selected( $s['mode'], 'live' ); ?>>Live</option></select></td></tr>
					<tr><th>Stripe account ID</th><td><input class="regular-text" name="cr_ma[stripe_account]" value="<?php echo esc_attr( $s['stripe_account'] ); ?>"></td></tr>
					<?php
					foreach ( array(
						'stripe_key' => 'Restricted read key',
						'webhook_secret' => 'Webhook signing secret (current)',
						'webhook_secret_next' => 'Webhook signing secret (next, during rotation)',
					) as $field => $label ) :
						?>
						<tr><th><?php echo esc_html( $label ); ?></th><td><input class="regular-text" type="password" autocomplete="off" name="cr_ma[<?php echo esc_attr( $field ); ?>]" value="" placeholder="<?php echo esc_attr( Settings::masked( $field ) ); ?>">
						<label><input type="checkbox" name="cr_ma[clear_<?php echo esc_attr( $field ); ?>]" value="1"> Clear</label></td></tr>
					<?php endforeach; ?>
					<tr><th>Approved Price IDs</th><td><input class="regular-text" name="cr_ma[approved_prices]" value="<?php echo esc_attr( implode( ', ', $s['approved_prices'] ) ); ?>"></td></tr>
					<tr><th>Member product ID</th><td><input type="number" name="cr_ma[member_product_id]" value="<?php echo (int) $s['member_product_id']; ?>"></td></tr>
					<tr><th>Attempts before the failed-events list</th><td><input type="number" min="0" name="cr_ma[max_attempts]" value="<?php echo (int) $s['max_attempts']; ?>"></td></tr>
					<tr><th>Days to keep log rows</th><td><input type="number" min="0" name="cr_ma[log_retention_days]" value="<?php echo (int) $s['log_retention_days']; ?>"> <span class="description">0 keeps everything.</span></td></tr>
					<tr><th>Alert email</th><td><input class="regular-text" type="email" name="cr_ma[alert_email]" value="<?php echo esc_attr( $s['alert_email'] ); ?>"></td></tr>
				</table>
				<?php submit_button( 'Save settings' ); ?>
			</form>
		</div>
		<?php
	}
}
