<?php
/**
 * Test_Member_Access class.
 *
 * @package ChicagoReader
 */

use ChicagoReader\Modules\MemberAccess\Accounts;
use ChicagoReader\Modules\MemberAccess\Staging_Guard;
use ChicagoReader\Modules\MemberAccess\Status_Map;
use ChicagoReader\Modules\MemberAccess\Webhook;
use ChicagoReader\Modules\MemberAccess\Worker;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the parts of Member Access that decide access without WordPress or Stripe.
 *
 * The status table is the whole access rule, so every Stripe status is checked against it.
 * The approved-Price check, the Password Protected bypass and the staging host check guard
 * against granting access, opening the site or touching Mailchimp by mistake, so each is
 * checked with the inputs that must be refused. Name splitting, the retry delay and secret
 * redaction are checked where they could fail quietly.
 *
 * @group member-access
 */
class Test_Member_Access extends TestCase {

	/**
	 * Stripe status, site status and membership label, one row per Stripe status.
	 *
	 * @return array
	 */
	public function data_statuses(): array {
		return [
			[ 'incomplete', 'none', 'Pending' ],
			[ 'incomplete_expired', 'cancelled', 'Ended' ],
			[ 'trialing', 'active', 'Active' ],
			[ 'active', 'active', 'Active' ],
			[ 'past_due', 'on-hold', 'Lapsed' ],
			[ 'unpaid', 'on-hold', 'Lapsed' ],
			[ 'paused', 'on-hold', 'Lapsed' ],
			[ 'canceled', 'cancelled', 'Ended' ],
		];
	}

	/**
	 * Each Stripe status maps to the site status and label in the plan's table.
	 *
	 * @dataProvider data_statuses
	 *
	 * @param string $stripe     Stripe status.
	 * @param string $site       Site status.
	 * @param string $membership Membership label.
	 */
	public function test_status_table( $stripe, $site, $membership ): void {
		$this->assertSame( $site, Status_Map::site_status( [ 'status' => $stripe ] ) );
		$this->assertSame( $membership, Status_Map::membership_status( [ 'status' => $stripe ] ) );
	}

	/**
	 * A scheduled cancellation and paused collection keep access.
	 */
	public function test_scheduled_cancel_and_paused_collection_keep_access(): void {
		$this->assertSame(
			'active',
			Status_Map::site_status(
				[
					'status'               => 'active',
					'cancel_at_period_end' => true,
				]
			)
		);
		$this->assertSame(
			'active',
			Status_Map::site_status(
				[
					'status'           => 'active',
					'pause_collection' => [ 'behavior' => 'void' ],
				]
			)
		);
	}

	/**
	 * Only an approved Price counts, and metadata never does.
	 */
	public function test_approved_price(): void {
		$subscription = [ 'items' => [ 'data' => [ [ 'price' => [ 'id' => 'price_ok' ] ] ] ] ];
		$this->assertTrue( Status_Map::has_approved_price( $subscription, [ 'price_ok' ] ) );
		$this->assertFalse( Status_Map::has_approved_price( $subscription, [ 'price_other' ] ) );
		$this->assertFalse( Status_Map::has_approved_price( $subscription, [] ) );
		$this->assertFalse( Status_Map::has_approved_price( [ 'metadata' => [ 'membership' => 'print' ] ], [ 'price_ok' ] ) );
	}

	/**
	 * A linked subscription that loses its approved Price goes on hold, and returns when it is put back.
	 */
	public function test_linked_status_follows_the_approved_price(): void {
		$approved = [
			'status' => 'active',
			'items'  => [ 'data' => [ [ 'price' => [ 'id' => 'price_ok' ] ] ] ],
		];
		$swapped  = [
			'status' => 'active',
			'items'  => [ 'data' => [ [ 'price' => [ 'id' => 'price_other' ] ] ] ],
		];
		$this->assertSame( Status_Map::ACTIVE, Status_Map::linked_site_status( $approved, [ 'price_ok' ] ) );
		$this->assertSame( Status_Map::ON_HOLD, Status_Map::linked_site_status( $swapped, [ 'price_ok' ] ) );
		$this->assertSame( Status_Map::CANCELLED, Status_Map::linked_site_status( [ 'status' => 'canceled' ] + $swapped, [ 'price_ok' ] ) );
		$this->assertSame( Status_Map::ON_HOLD, Status_Map::linked_site_status( [ 'status' => 'past_due' ] + $approved, [ 'price_ok' ] ) );
	}

	/**
	 * The Password Protected bypass matches only a POST to the exact webhook route.
	 */
	public function test_password_protected_bypass_matches_only_the_webhook_route(): void {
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
	 * A full name splits at the first space.
	 */
	public function test_split_name(): void {
		$this->assertSame( [ 'Ana', 'de la Cruz' ], Accounts::split_name( '  Ana   de la Cruz ' ) );
		$this->assertSame( [ 'Prince', '' ], Accounts::split_name( 'Prince' ) );
	}

	/**
	 * The retry delay doubles and stops at 6 hours.
	 */
	public function test_retry_delay_grows_and_caps(): void {
		$this->assertSame( 60, Worker::get_retry_delay( 1 ) );
		$this->assertSame( 120, Worker::get_retry_delay( 2 ) );
		$this->assertSame( 6 * 3600, Worker::get_retry_delay( 30 ) );
	}

	/**
	 * Error text never carries a Stripe key or signing secret.
	 */
	public function test_errors_never_carry_keys(): void {
		$message = Worker::get_safe_message( new RuntimeException( 'bad key sk_test_abc123 and whsec_zzz and rkcs_test_q1' ) );
		$this->assertStringNotContainsString( 'sk_test_abc123', $message );
		$this->assertStringNotContainsString( 'whsec_zzz', $message );
		$this->assertStringNotContainsString( 'rkcs_test_q1', $message );
	}

	/**
	 * The Mailchimp key removal runs only on a newspackstaging.com host.
	 */
	public function test_staging_guard_matches_only_staging_hosts(): void {
		$this->assertTrue( Staging_Guard::is_staging_host( 'chicagoreader.newspackstaging.com' ) );
		$this->assertFalse( Staging_Guard::is_staging_host( 'chicagoreader.com' ) );
		$this->assertFalse( Staging_Guard::is_staging_host( 'newspackstaging.com' ) );
		$this->assertFalse( Staging_Guard::is_staging_host( 'chicagoreader.newspackstaging.com.example.com' ) );
		$this->assertFalse( Staging_Guard::is_staging_host( '' ) );
	}
}
