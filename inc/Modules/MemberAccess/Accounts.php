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
	 * User meta holding a hash of the shipping address this module last wrote. While the
	 * address on file still matches it, the address is the module's to replace; once the reader
	 * edits it in My Account, it no longer matches and is theirs.
	 */
	const SHIPPING_HASH_META = '_chicago_reader_stripe_shipping_hash';

	/**
	 * User meta keys of the WooCommerce shipping address.
	 */
	const SHIPPING_FIELDS = [ 'shipping_first_name', 'shipping_last_name', 'shipping_address_1', 'shipping_address_2', 'shipping_city', 'shipping_state', 'shipping_postcode', 'shipping_country' ];

	/**
	 * Registration method recorded on readers this module creates.
	 */
	const REGISTRATION_METHOD = 'chicago-reader-member-access';

	/**
	 * Find or create the reader for a Stripe Customer.
	 *
	 * @param array $customer Stripe Customer.
	 * @param array $details  Email and name from the Checkout Session, when there is one.
	 *
	 * @return int User ID.
	 *
	 * @throws Conflict_Exception When the email belongs to an account that is not a reader.
	 * @throws \RuntimeException  When the account cannot be created.
	 */
	public static function find_or_create( array $customer, array $details = [] ): int {
		$customer_id = $customer['id'];
		$context     = [ 'customer_id' => $customer_id ];

		$user_id = Store::get_user_for_customer( $customer_id );
		if ( $user_id ) {
			$mapped = get_userdata( $user_id );
			if ( ! $mapped ) {
				// The user was deleted: drop the mapping and look the Customer up again.
				Store::unmap_customer( $customer_id );
			} elseif ( ! Reader_Activation::is_user_reader( $mapped ) ) {
				throw new Conflict_Exception( /* translators: %d: user ID. */ sprintf( __( 'The Stripe Customer is mapped to user %d, which is no longer a reader.', 'chicago-reader' ), $user_id ), $context + [ 'user_id' => $user_id ] );
			} else {
				return $user_id;
			}
		}

		// An empty value from the Checkout Session falls back to the Stripe Customer.
		$email = sanitize_email( (string) ( empty( $details['email'] ) ? ( $customer['email'] ?? '' ) : $details['email'] ) );
		if ( ! is_email( $email ) ) {
			throw new \RuntimeException( esc_html__( 'The Stripe Customer has no valid email.', 'chicago-reader' ) );
		}

		$user = get_user_by( 'email', $email );
		if ( $user ) {
			if ( ! Reader_Activation::is_user_reader( $user ) ) {
				throw new Conflict_Exception( /* translators: %d: user ID. */ sprintf( __( 'The checkout email belongs to user %d, which is not a reader.', 'chicago-reader' ), $user->ID ), $context + [ 'user_id' => (int) $user->ID ] );
			}
			Store::map_customer( $customer_id, $user->ID, 'email' );
			return (int) $user->ID;
		}

		// Only after the lookup found nothing: for an existing email, register_reader() sends a
		// sign-in link instead of creating an account.
		$name    = trim( (string) ( empty( $details['name'] ) ? ( $customer['name'] ?? '' ) : $details['name'] ) );
		$created = Reader_Activation::register_reader( $email, $name, false, [ 'registration_method' => self::REGISTRATION_METHOD ] );
		if ( ! $created || is_wp_error( $created ) ) {
			throw new \RuntimeException( esc_html__( 'Newspack did not create the reader account.', 'chicago-reader' ) );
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

		Store::map_customer( $customer_id, $user_id, 'created' );
		Store::log(
			'account_created',
			[
				'customer_id' => $customer_id,
				'user_id'     => $user_id,
			]
		);
		return $user_id;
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
		update_user_meta( $user_id, self::SHIPPING_HASH_META, self::get_shipping_hash( $user_id ) );
	}

	/**
	 * Whether a Stripe shipping address may replace the user's address on file.
	 *
	 * A checkout email is not proof of identity, and a reader may edit their address in My
	 * Account, so an address the reader entered themselves is never replaced. An empty address,
	 * or one this module wrote and the reader has not edited since, is replaced.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool
	 */
	public static function may_copy_shipping( int $user_id ): bool {
		if ( ! self::has_shipping_address( $user_id ) ) {
			return true;
		}
		$written = (string) get_user_meta( $user_id, self::SHIPPING_HASH_META, true );
		return '' !== $written && hash_equals( $written, self::get_shipping_hash( $user_id ) );
	}

	/**
	 * Hash of the user's shipping address on file.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string
	 */
	public static function get_shipping_hash( int $user_id ): string {
		$values = [];
		foreach ( self::SHIPPING_FIELDS as $field ) {
			$values[] = (string) get_user_meta( $user_id, $field, true );
		}
		return md5( implode( "\n", $values ) );
	}

	/**
	 * Copy a Stripe shipping address when may_copy_shipping() allows it, otherwise log a conflict.
	 *
	 * @param int   $user_id  User ID.
	 * @param array $shipping Stripe shipping details.
	 * @param array $context  Log context.
	 */
	public static function maybe_copy_shipping( int $user_id, array $shipping, array $context ): void {
		if ( self::may_copy_shipping( $user_id ) ) {
			self::copy_shipping( $user_id, $shipping );
			return;
		}
		Store::log_conflict( $context + [ 'detail' => __( 'The reader has their own shipping address on file. It was kept; the Stripe address was not copied.', 'chicago-reader' ) ] );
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
					/* translators: %s: Stripe Customer email, masked. */
					'detail'      => sprintf( __( 'The Stripe Customer email (%s) differs from the login email. The login email is unchanged.', 'chicago-reader' ), self::mask_email( $email ) ),
				]
			);
		}
	}

	/**
	 * An email with all but its first character before the @ hidden, so conflict rows stay
	 * distinct for each address without keeping the address itself.
	 *
	 * @param string $email Email.
	 *
	 * @return string
	 */
	public static function mask_email( string $email ): string {
		$at = strpos( $email, '@' );
		if ( false === $at || 0 === $at ) {
			return '***';
		}
		return substr( $email, 0, 1 ) . '***' . substr( $email, $at );
	}
}
