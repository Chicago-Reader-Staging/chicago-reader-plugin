<?php
/**
 * Finds or creates the Newspack reader account for a Stripe Customer.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Account lookup per plan Phase 4, "Accounts and Stripe Customers".
 */
class Accounts {

	/**
	 * Find or create the reader for a Stripe Customer.
	 *
	 * @param string $account  Stripe account ID.
	 * @param array  $customer Stripe Customer as an array.
	 * @param array  $details  Name and email from the Checkout Session, when there is one.
	 * @return int User ID.
	 * @throws Conflict_Exception When the email belongs to an account that is not a reader.
	 * @throws \RuntimeException  When the account can't be created.
	 */
	public static function find_or_create( $account, array $customer, array $details = array() ) {
		$customer_id = $customer['id'];

		// 1. Mapping table.
		$user_id = Store::user_for_customer( $account, $customer_id );
		if ( $user_id && get_userdata( $user_id ) ) {
			return $user_id;
		}

		$email = sanitize_email( (string) ( $details['email'] ?? ( $customer['email'] ?? '' ) ) );
		if ( ! is_email( $email ) ) {
			throw new \RuntimeException( 'Stripe Customer has no valid email.' );
		}

		// 2. Email lookup. WordPress compares emails without regard to case.
		$user = get_user_by( 'email', $email );
		if ( $user ) {
			// 3. Accounts Newspack does not count as readers get a conflict, not access.
			if ( ! \Newspack\Reader_Activation::is_user_reader( $user ) ) {
				throw new Conflict_Exception( 'Checkout email belongs to an account that is not a reader (user ' . $user->ID . ').' );
			}
			Store::map_customer( $account, $customer_id, $user->ID );
			return (int) $user->ID;
		}

		// 4. New reader. Only called after the lookup finds nothing: for an existing
		// email register_reader() emails a sign-in link instead of creating one.
		$name    = trim( (string) ( $details['name'] ?? ( $customer['name'] ?? '' ) ) );
		$created = \Newspack\Reader_Activation::register_reader(
			$email,
			$name,
			false,
			array( 'registration_method' => 'cr-member-access' )
		);
		if ( ! $created || is_wp_error( $created ) ) {
			throw new \RuntimeException( 'register_reader did not create an account.' );
		}
		$user_id = is_object( $created ) ? (int) $created->ID : (int) $created;

		$parts = self::split_name( $name );
		wp_update_user(
			array(
				'ID'         => $user_id,
				'first_name' => $parts[0],
				'last_name'  => $parts[1],
			)
		);

		// 5. Mapping row.
		Store::map_customer( $account, $customer_id, $user_id );
		Store::log(
			'account_created',
			array(
				'customer_id' => $customer_id,
				'user_id' => $user_id,
			) 
		);
		return $user_id;
	}

	/**
	 * Split a full name into first and last at the first space.
	 *
	 * @param string $name Full name.
	 * @return string[] First, last.
	 */
	public static function split_name( $name ) {
		$name  = trim( preg_replace( '/\s+/', ' ', (string) $name ) );
		$space = strpos( $name, ' ' );
		if ( false === $space ) {
			return array( $name, '' );
		}
		return array( substr( $name, 0, $space ), substr( $name, $space + 1 ) );
	}

	/**
	 * Copy a shipping address to the WooCommerce customer.
	 *
	 * @param int   $user_id  User ID.
	 * @param array $shipping Stripe shipping details: name, address{line1,line2,city,state,postal_code,country}.
	 * @return void
	 */
	public static function copy_shipping( $user_id, array $shipping ) {
		if ( empty( $shipping['address'] ) || ! class_exists( '\WC_Customer' ) ) {
			return;
		}
		$a     = $shipping['address'];
		$parts = self::split_name( (string) ( $shipping['name'] ?? '' ) );
		$wc    = new \WC_Customer( $user_id );
		$wc->set_shipping_first_name( $parts[0] );
		$wc->set_shipping_last_name( $parts[1] );
		$wc->set_shipping_address_1( (string) ( $a['line1'] ?? '' ) );
		$wc->set_shipping_address_2( (string) ( $a['line2'] ?? '' ) );
		$wc->set_shipping_city( (string) ( $a['city'] ?? '' ) );
		$wc->set_shipping_state( (string) ( $a['state'] ?? '' ) );
		$wc->set_shipping_postcode( (string) ( $a['postal_code'] ?? '' ) );
		$wc->set_shipping_country( (string) ( $a['country'] ?? '' ) );
		$wc->save();
	}

	/**
	 * Report when a Stripe Customer's email no longer matches the login email.
	 * The login email is never changed here; members change it in My Account.
	 *
	 * @param int   $user_id  User ID.
	 * @param array $customer Stripe Customer.
	 * @return void
	 */
	public static function check_email( $user_id, array $customer ) {
		$user  = get_userdata( $user_id );
		$email = (string) ( $customer['email'] ?? '' );
		if ( $user && $email && strtolower( $user->user_email ) !== strtolower( $email ) ) {
			Store::log(
				'conflict',
				array(
					'customer_id' => $customer['id'],
					'user_id'     => $user_id,
					'detail'      => 'Stripe Customer email differs from the login email. Login email unchanged.',
				)
			);
		}
	}
}
