<?php
/**
 * Member Access module bootstrap.
 *
 * Print subscribers pay on a Stripe Payment Link on the print Stripe account.
 * Stripe's events reach /wp-json/chicago-reader/v1/stripe; a background job reads
 * each Subscription's current state and keeps a $0 Complimentary WooCommerce
 * subscription in step with it. The WooCommerce Stripe gateway (donations) is
 * never touched.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

add_action( 'init', array( Store::class, 'maybe_install' ) );
add_action( 'rest_api_init', array( Webhook::class, 'register' ) );
add_filter( 'password_protected_is_active', array( Webhook::class, 'password_protected_bypass' ) );

add_action( Worker::HOOK, array( Worker::class, 'process' ) );
add_action( Reconciler::HOOK, array( Reconciler::class, 'run' ) );
add_action( 'action_scheduler_init', array( Reconciler::class, 'schedule' ) );

add_action( 'admin_menu', array( Admin_Page::class, 'register' ) );
add_action( 'admin_init', array( Admin_Page::class, 'handle_post' ) );

/**
 * Staging only: remove the older Newspack Newsletters Mailchimp key option, so the
 * provider can never fall back to it. Only removes a value stored on this site; it
 * sends nothing to Mailchimp. Never runs outside newspackstaging.com.
 */
add_action(
	'init',
	function () {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '.newspackstaging.com' !== substr( $host, -20 ) || get_option( 'cr_member_access_mc_legacy_cleared' ) ) {
			return;
		}
		delete_option( 'newspack_newsletters_mailchimp_api_key' );
		update_option( 'cr_member_access_mc_legacy_cleared', gmdate( 'c' ), false );
	}
);

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	\WP_CLI::add_command(
		'cr-member-access reconcile',
		function () {
			$summary = Reconciler::run();
			\WP_CLI::log( wp_json_encode( $summary ) );
			$summary['failures'] ? \WP_CLI::error( 'Reconciliation had failures.' ) : \WP_CLI::success( 'Reconciled.' );
		}
	);
}
