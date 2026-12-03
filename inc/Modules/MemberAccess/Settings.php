<?php
/**
 * Member Access settings: stored as one non-autoloaded option, secrets never echoed back.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Settings storage and the settings form handler.
 */
class Settings {

	const OPTION = 'cr_member_access_settings';

	const SECRET_FIELDS = array( 'stripe_key', 'webhook_secret', 'webhook_secret_next' );

	/**
	 * Default values. Blank values are the open settings Ja sets (plan, "Settings Ja sets").
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'mode'                => 'test',
			'stripe_account'      => '',
			'stripe_key'          => '',
			'webhook_secret'      => '',
			'webhook_secret_next' => '',
			'approved_prices'     => array(),
			'member_product_id'   => 0,
			'max_attempts'        => 0,
			'log_retention_days'  => 0,
			'alert_email'         => '',
		);
	}

	/**
	 * All settings.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	/**
	 * Webhook signing secrets that are currently accepted: current and next.
	 *
	 * @return string[]
	 */
	public static function webhook_secrets() {
		return array_values( array_filter( array( self::get( 'webhook_secret' ), self::get( 'webhook_secret_next' ) ) ) );
	}

	/**
	 * Whether the module has what it needs to talk to Stripe.
	 *
	 * @return bool
	 */
	public static function is_ready() {
		return self::get( 'stripe_key' ) && self::webhook_secrets() && self::get( 'approved_prices' ) && self::get( 'member_product_id' ) && self::get( 'stripe_account' );
	}

	/**
	 * Save from the admin form. Blank secret fields keep the saved value; a
	 * "clear" checkbox removes it.
	 *
	 * @param array $input Raw $_POST values.
	 * @return void
	 */
	public static function save( array $input ) {
		$current = self::all();
		$new     = $current;

		$new['mode']              = ( 'live' === ( $input['mode'] ?? '' ) ) ? 'live' : 'test';
		$new['stripe_account']    = preg_match( '/^acct_[A-Za-z0-9]+$/', (string) ( $input['stripe_account'] ?? '' ) ) ? $input['stripe_account'] : '';
		$new['member_product_id'] = absint( $input['member_product_id'] ?? 0 );
		$new['max_attempts']      = absint( $input['max_attempts'] ?? 0 );
		$new['log_retention_days'] = absint( $input['log_retention_days'] ?? 0 );
		$new['alert_email']       = sanitize_email( (string) ( $input['alert_email'] ?? '' ) );

		$prices = preg_split( '/[\s,]+/', (string) ( $input['approved_prices'] ?? '' ) );
		$new['approved_prices'] = array_values(
			array_filter(
				$prices,
				function ( $p ) {
					return (bool) preg_match( '/^price_[A-Za-z0-9]+$/', $p );
				} 
			) 
		);

		foreach ( self::SECRET_FIELDS as $field ) {
			if ( ! empty( $input[ 'clear_' . $field ] ) ) {
				$new[ $field ] = '';
				continue;
			}
			$value = trim( (string) ( $input[ $field ] ?? '' ) );
			if ( '' !== $value ) {
				$new[ $field ] = $value;
			}
		}

		update_option( self::OPTION, $new, false );
	}

	/**
	 * Masked view of a secret for display: never the value itself.
	 *
	 * @param string $field Secret field.
	 * @return string
	 */
	public static function masked( $field ) {
		$value = (string) self::get( $field );
		return '' === $value ? '' : 'Saved (ending ' . substr( $value, -4 ) . ')';
	}
}
