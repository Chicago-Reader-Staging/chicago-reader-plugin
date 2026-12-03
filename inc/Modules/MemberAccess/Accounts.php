<?php
/**
 * Member Access accounts.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

use Newspack\Reader_Activation;

defined( 'ABSPATH' ) || exit;

/**
 * Finds or creates the Newspack reader account for a Stripe Customer.
 *
 * Lookup order: the mapping table, then the checkout email, then a new reader. An email that
 * belongs to an account Newspack does not count as a reader (administrator, editor and the
 * other restricted roles) is a conflict for a person to resolve; the module never grants
 * member access to a staff account.
 *
 * The login email is never changed here. A member changes it in My Account, which asks them
 * to confirm the new address; when the Stripe Customer's email no longer matches, a conflict
 * row is logged instead.
 */
final class Accounts {
	/**
	 * Registration method recorded on readers this module creates.
	 */
	const REGISTRATION_METHOD = 'chicago-reader-member-access';

	/**
	 * Find or create the reader for a Stripe Customer.
	 *
	 * @param string $account  Stripe account ID.
	 * @param array  $customer Stripe Customer.
	 * @param array  $details  Email and name from the Checkout Session, when there is one.
	 *
	 * @return array user_id, and matched_by: mapping, email or created.
	 *
	 * @throws Conflict_Exception When the email belongs to an account that is not a reader.
	 * @throws \RuntimeException  When the account cannot be created.
	 */
	public static function find_or_create( string $account, array $customer, array $details = [] ): array {
		$customer_id = $customer['id'];
		$context     = [ 'customer_id' => $customer_id ];

		$user_id = Store::get_user_for_customer( $account, $customer_id );
		if ( $user_id ) {
			$mapped = get_userdata( $user_id );
			if ( ! $mapped ) {
				// The user was deleted: drop the mapping and look the Customer up again.
				Store::unmap_customer( $account, $customer_id );
			} elseif ( ! Reader_Activation::is_user_reader( $mapped ) ) {
				throw new Conflict_Exception( sprintf( 'The Stripe Customer is mapped to user %d, which is no longer a reader.', $user_id ), $context + [ 'user_id' => $user_id ] );
			} else {
				return [
					'user_id'    => $user_id,
					'matched_by' => 'mapping',
				];
			}
		}

		// An empty value from the Checkout Session falls back to the Stripe Customer.
		$email = sanitize_email( (string) ( empty( $details['email'] ) ? ( $customer['email'] ?? '' ) : $details['email'] ) );
		if ( ! is_email( $email ) ) {
			throw new \RuntimeException( 'The Stripe Customer has no valid email.' );
		}

		$user = get_user_by( 'email', $email );
		if ( $user ) {
			if ( ! Reader_Activation::is_user_reader( $user ) ) {
				throw new Conflict_Exception( sprintf( 'The checkout email belongs to user %d, which is not a reader.', $user->ID ), $context + [ 'user_id' => (int) $user->ID ] );
			}
			Store::map_customer( $account, $customer_id, $user->ID );
			return [
				'user_id'    => (int) $user->ID,
				'matched_by' => 'email',
			];
		}

		// Only after the lookup found nothing: for an existing email, register_reader() sends a
		// sign-in link instead of creating an account.
		$name    = trim( (string) ( empty( $details['name'] ) ? ( $customer['name'] ?? '' ) : $details['name'] ) );
		$created = Reader_Activation::register_reader( $email, $name, false, [ 'registration_method' => self::REGISTRATION_METHOD ] );
		if ( ! $created || is_wp_error( $created ) ) {
			throw new \RuntimeException( 'register_reader() did not create an account.' );
		}
		$user_id = is_object( $created ) ? (int) $created->ID : (int) $created;

		$name_parts = self::split_name( $name );
		wp_update_user(
			[
				'ID'         => $user_id,
				'first_name' => $name_parts[0],
				'last_name'  => $name_parts[1],
			]
		);

		Store::map_customer( $account, $customer_id, $user_id );
		Store::log(
			'account_created',
			[
				'customer_id' => $customer_id,
				'user_id'     => $user_id,
			]
		);
		return [
			'user_id'    => $user_id,
			'matched_by' => 'created',
		];
	}

	/**
	 * Split a full name into first and last name at the first space.
	 *
	 * @param string $name Full name.
	 *
	 * @return string[] First name, last name.
	 */
	public static function split_name( string $name ): array {
		$name  = trim( preg_replace( '/\s+/', ' ', $name ) );
		$space = strpos( $name, ' ' );
		if ( false === $space ) {
			return [ $name, '' ];
		}
		return [ substr( $name, 0, $space ), substr( $name, $space + 1 ) ];
	}

	/**
	 * Copy a Stripe shipping address to the WooCommerce customer, for print delivery.
	 *
	 * @param int   $user_id  User ID.
	 * @param array $shipping Stripe shipping details: name and address.
	 */
	public static function copy_shipping( int $user_id, array $shipping ): void {
		if ( empty( $shipping['address'] ) || ! class_exists( '\WC_Customer' ) ) {
			return;
		}
		$address    = $shipping['address'];
		$name_parts = self::split_name( (string) ( $shipping['name'] ?? '' ) );
		$customer   = new \WC_Customer( $user_id );
		$customer->set_shipping_first_name( $name_parts[0] );
		$customer->set_shipping_last_name( $name_parts[1] );
		$customer->set_shipping_address_1( (string) ( $address['line1'] ?? '' ) );
		$customer->set_shipping_address_2( (string) ( $address['line2'] ?? '' ) );
		$customer->set_shipping_city( (string) ( $address['city'] ?? '' ) );
		$customer->set_shipping_state( (string) ( $address['state'] ?? '' ) );
		$customer->set_shipping_postcode( (string) ( $address['postal_code'] ?? '' ) );
		$customer->set_shipping_country( (string) ( $address['country'] ?? '' ) );
		$customer->save();
	}

	/**
	 * Whether a user has a shipping address on file.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool
	 */
	public static function has_shipping_address( int $user_id ): bool {
		return '' !== (string) get_user_meta( $user_id, 'shipping_address_1', true );
	}

	/**
	 * Log a conflict when the Stripe Customer's email differs from the login email.
	 *
	 * @param int   $user_id  User ID.
	 * @param array $customer Stripe Customer.
	 */
	public static function check_email( int $user_id, array $customer ): void {
		$user  = get_userdata( $user_id );
		$email = (string) ( $customer['email'] ?? '' );
		if ( $user && $email && strtolower( $user->user_email ) !== strtolower( $email ) ) {
			Store::log_conflict(
				[
					'customer_id' => $customer['id'],
					'user_id'     => $user_id,
					'detail'      => 'The Stripe Customer email differs from the login email. The login email is unchanged.',
				]
			);
		}
	}
}
