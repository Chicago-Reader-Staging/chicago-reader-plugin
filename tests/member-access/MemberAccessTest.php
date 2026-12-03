<?php
/**
 * Member Access unit tests.
 *
 * @package ChicagoReader
 */

use ChicagoReader\Modules\MemberAccess\Status_Map;
use ChicagoReader\Modules\MemberAccess\Webhook;
use ChicagoReader\Modules\MemberAccess\Accounts;
use ChicagoReader\Modules\MemberAccess\Worker;
use PHPUnit\Framework\TestCase;

/**
 * Pure-logic tests for the Member Access module.
 */
class MemberAccessTest extends TestCase {

	/**
	 * Stripe status, site status, membership label.
	 *
	 * @return array
	 */
	public function statuses() {
		return array(
			array( 'incomplete', 'none', 'Pending' ),
			array( 'incomplete_expired', 'cancelled', 'Ended' ),
			array( 'trialing', 'active', 'Active' ),
			array( 'active', 'active', 'Active' ),
			array( 'past_due', 'on-hold', 'Lapsed' ),
			array( 'unpaid', 'on-hold', 'Lapsed' ),
			array( 'paused', 'on-hold', 'Lapsed' ),
			array( 'canceled', 'cancelled', 'Ended' ),
		);
	}

	/**
	 * Status table.
	 *
	 * @dataProvider statuses
	 * @param string $stripe     Stripe status.
	 * @param string $site       Site status.
	 * @param string $membership Membership label.
	 */
	public function test_status_table( $stripe, $site, $membership ) {
		$this->assertSame( $site, Status_Map::site_status( array( 'status' => $stripe ) ) );
		$this->assertSame( $membership, Status_Map::membership_status( array( 'status' => $stripe ) ) );
	}

	/**
	 * Scheduled cancel and paused collection keep access.
	 */
	public function test_scheduled_cancel_and_paused_collection_keep_access() {
		$this->assertSame(
			'active',
			Status_Map::site_status(
				array(
					'status' => 'active',
					'cancel_at_period_end' => true,
				) 
			) 
		);
		$this->assertSame(
			'active',
			Status_Map::site_status(
				array(
					'status' => 'active',
					'pause_collection' => array( 'behavior' => 'void' ),
				) 
			) 
		);
	}

	/**
	 * Approved price.
	 */
	public function test_approved_price() {
		$sub = array( 'items' => array( 'data' => array( array( 'price' => array( 'id' => 'price_ok' ) ) ) ) );
		$this->assertTrue( Status_Map::has_approved_price( $sub, array( 'price_ok' ) ) );
		$this->assertFalse( Status_Map::has_approved_price( $sub, array( 'price_other' ) ) );
		$this->assertFalse( Status_Map::has_approved_price( $sub, array() ) );
		$this->assertFalse( Status_Map::has_approved_price( array( 'metadata' => array( 'membership' => 'print' ) ), array( 'price_ok' ) ) );
	}

	/**
	 * Password protected bypass matches only the webhook route.
	 */
	public function test_password_protected_bypass_matches_only_the_webhook_route() {
		$this->assertTrue( Webhook::is_webhook_request( 'POST', '/wp-json/chicago-reader/v1/stripe' ) );
		$this->assertTrue( Webhook::is_webhook_request( 'POST', '/?rest_route=/chicago-reader/v1/stripe' ) );
		$this->assertFalse( Webhook::is_webhook_request( 'GET', '/wp-json/chicago-reader/v1/stripe' ) );
		$this->assertFalse( Webhook::is_webhook_request( 'POST', '/wp-json/chicago-reader/v1/stripe/extra' ) );
		$this->assertFalse( Webhook::is_webhook_request( 'POST', '/wp-json/chicago-reader/v1/stripe?x=1' ) );
		$this->assertFalse( Webhook::is_webhook_request( 'POST', '/wp-json/wp/v2/users' ) );
		$this->assertFalse( Webhook::is_webhook_request( 'POST', '/?rest_route=/chicago-reader/v1/stripe&x=1' ) );
		$this->assertFalse( Webhook::is_webhook_request( 'POST', '/?rest_route=/wp/v2/users' ) );
		$this->assertFalse( Webhook::is_webhook_request( 'POST', '/some-page/wp-json/chicago-reader/v1/stripe' ) );
	}

	/**
	 * Split name.
	 */
	public function test_split_name() {
		$this->assertSame( array( 'Ana', 'de la Cruz' ), Accounts::split_name( '  Ana   de la Cruz ' ) );
		$this->assertSame( array( 'Prince', '' ), Accounts::split_name( 'Prince' ) );
	}

	/**
	 * Backoff grows and caps.
	 */
	public function test_backoff_grows_and_caps() {
		$this->assertSame( 60, Worker::backoff( 1 ) );
		$this->assertSame( 120, Worker::backoff( 2 ) );
		$this->assertSame( 6 * 3600, Worker::backoff( 30 ) );
	}

	/**
	 * Errors never carry keys.
	 */
	public function test_errors_never_carry_keys() {
		$msg = Worker::safe_message( new RuntimeException( 'bad key sk_test_abc123 and whsec_zzz and rkcs_test_q1' ) );
		$this->assertStringNotContainsString( 'sk_test_abc123', $msg );
		$this->assertStringNotContainsString( 'whsec_zzz', $msg );
		$this->assertStringNotContainsString( 'rkcs_test_q1', $msg );
	}
}
