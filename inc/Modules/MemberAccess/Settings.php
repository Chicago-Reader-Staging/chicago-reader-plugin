<?php
/**
 * Member Access settings.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Settings, stored as one option that is not autoloaded.
 *
 * The Stripe key and webhook signing secrets are stored unencrypted in wp_options, like every
 * Newspack integration credential, so exposure control is all egress: no secret is ever
 * returned to the settings form, a REST response, a log line or an error message. The form
 * shows only whether a secret is saved, and a blank secret field keeps the saved value.
 *
 * Settings left at their defaults are the values still to be decided; the module does nothing
 * with Stripe until is_ready() is true.
 */
final class Settings {
	/**
	 * Option holding all settings.
	 */
	const OPTION_NAME = 'chicago_reader_member_access_settings';

	/**
	 * Settings that hold secrets.
	 */
	const SECRET_FIELDS = [ 'stripe_key', 'webhook_secret', 'webhook_secret_next' ];

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function get_defaults(): array {
		return [
			'mode'                => 'test',
			'stripe_account'      => '',
			'stripe_key'          => '',
			'webhook_secret'      => '',
			'webhook_secret_next' => '',
			'approved_prices'     => [],
			'member_product_id'   => 0,
			'max_attempts'        => 0,
			'log_retention_days'  => 0,
			'alert_email'         => '',
		];
	}

	/**
	 * All settings.
	 *
	 * @return array
	 */
	public static function get_all(): array {
		$saved = get_option( self::OPTION_NAME, [] );
		return array_merge( self::get_defaults(), is_array( $saved ) ? $saved : [] );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 *
	 * @return mixed
	 */
	public static function get( string $key ) {
		$settings = self::get_all();
		return $settings[ $key ] ?? null;
	}

	/**
	 * Webhook signing secrets currently accepted: the current one and, during a rotation, the next.
	 *
	 * Empty values are dropped, so an unset secret can never verify a signature.
	 *
	 * @return string[]
	 */
	public static function get_webhook_secrets(): array {
		return array_values( array_filter( [ self::get( 'webhook_secret' ), self::get( 'webhook_secret_next' ) ] ) );
	}

	/**
	 * Whether the module has everything it needs to act on Stripe events.
	 *
	 * @return bool
	 */
	public static function is_ready(): bool {
		return self::get( 'stripe_key' ) && self::get_webhook_secrets() && self::get( 'approved_prices' ) && self::get( 'member_product_id' ) && self::get( 'stripe_account' ) && (int) self::get( 'max_attempts' ) >= 1;
	}

	/**
	 * Save from the settings form.
	 *
	 * A value that fails validation keeps the saved value and is reported back, instead of
	 * being saved as empty and switching the module off without a word.
	 *
	 * @param array $input Unslashed form values.
	 *
	 * @return string[] Keys of the fields that were rejected.
	 */
	public static function save( array $input ): array {
		$settings = self::get_all();
		$rejected = [];

		$settings['mode'] = 'live' === ( $input['mode'] ?? '' ) ? 'live' : 'test';

		$account = trim( (string) ( $input['stripe_account'] ?? '' ) );
		if ( '' === $account || preg_match( '/^acct_[A-Za-z0-9]+$/', $account ) ) {
			$settings['stripe_account'] = $account;
		} else {
			$rejected[] = 'stripe_account';
		}

		$settings['member_product_id']  = absint( $input['member_product_id'] ?? 0 );
		$settings['max_attempts']       = absint( $input['max_attempts'] ?? 0 );
		$settings['log_retention_days'] = absint( $input['log_retention_days'] ?? 0 );
		$settings['alert_email']        = sanitize_email( (string) ( $input['alert_email'] ?? '' ) );

		$prices = array_values( array_filter( preg_split( '/[\s,]+/', trim( (string) ( $input['approved_prices'] ?? '' ) ) ) ) );
		$valid  = array_values(
			array_filter(
				$prices,
				function ( $price_id ) {
					return (bool) preg_match( '/^price_[A-Za-z0-9]+$/', $price_id );
				}
			)
		);
		if ( count( $valid ) === count( $prices ) ) {
			$settings['approved_prices'] = $valid;
		} else {
			$rejected[] = 'approved_prices';
		}

		foreach ( self::SECRET_FIELDS as $field ) {
			if ( ! empty( $input[ 'clear_' . $field ] ) ) {
				$settings[ $field ] = '';
				continue;
			}
			$value = trim( (string) ( $input[ $field ] ?? '' ) );
			if ( '' !== $value ) {
				$settings[ $field ] = $value;
			}
		}

		update_option( self::OPTION_NAME, $settings, false );
		return $rejected;
	}

	/**
	 * What the settings form shows for a secret: whether one is saved, never any of its characters.
	 *
	 * @param string $field Secret field.
	 *
	 * @return string
	 */
	public static function get_masked( string $field ): string {
		return '' === (string) self::get( $field ) ? __( 'Not set', 'chicago-reader' ) : __( 'Saved', 'chicago-reader' );
	}
}
