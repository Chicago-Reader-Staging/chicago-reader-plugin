<?php
/**
 * Member Access staging guard.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the staging copy of the site from reaching the Chicago Reader Mailchimp account.
 *
 * Deletes the copied live Mailchimp keys once, only on a newspackstaging.com host.
 */
final class Staging_Guard {
	/**
	 * Mailchimp key options: current, then older fallback.
	 */
	const MAILCHIMP_KEY_OPTIONS = [ 'newspack_mailchimp_api_key', 'newspack_newsletters_mailchimp_api_key' ];

	/**
	 * Option recording when the keys were removed.
	 */
	const DONE_OPTION = 'chicago_reader_member_access_mailchimp_keys_removed';

	/**
	 * Host suffix of Newspack staging sites.
	 */
	const STAGING_HOST_SUFFIX = '.newspackstaging.com';

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'remove_mailchimp_keys' ] );
	}

	/**
	 * Remove both Mailchimp key options, once, on staging only.
	 */
	public static function remove_mailchimp_keys(): void {
		if ( ! self::is_staging_host( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) || get_option( self::DONE_OPTION ) ) {
			return;
		}
		foreach ( self::MAILCHIMP_KEY_OPTIONS as $option ) {
			delete_option( $option );
		}
		update_option( self::DONE_OPTION, gmdate( 'c' ), false );
	}

	/**
	 * Whether a host is a Newspack staging host.
	 *
	 * @param string $host Host name.
	 *
	 * @return bool
	 */
	public static function is_staging_host( string $host ): bool {
		$suffix_length = strlen( self::STAGING_HOST_SUFFIX );
		return strlen( $host ) > $suffix_length && self::STAGING_HOST_SUFFIX === substr( $host, -$suffix_length );
	}
}
