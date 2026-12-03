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
 * Staging is a copy of the live database, so it still holds the older Newspack Newsletters
 * Mailchimp key option. Removing that option means Newsletters has no key to fall back to.
 * It only deletes a value stored on this site and sends nothing to Mailchimp. It runs once,
 * and only on a newspackstaging.com host, so the live site's key is never touched.
 */
final class Staging_Guard {
	/**
	 * The older Newspack Newsletters Mailchimp key option.
	 */
	const LEGACY_MAILCHIMP_KEY_OPTION = 'newspack_newsletters_mailchimp_api_key';

	/**
	 * Option recording when the key was removed.
	 */
	const DONE_OPTION = 'chicago_reader_member_access_legacy_mailchimp_key_removed';

	/**
	 * Host suffix of Newspack staging sites.
	 */
	const STAGING_HOST_SUFFIX = '.newspackstaging.com';

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'remove_legacy_mailchimp_key' ] );
	}

	/**
	 * Remove the older Mailchimp key option, once, on staging only.
	 */
	public static function remove_legacy_mailchimp_key(): void {
		if ( ! self::is_staging_host( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) || get_option( self::DONE_OPTION ) ) {
			return;
		}
		delete_option( self::LEGACY_MAILCHIMP_KEY_OPTION );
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
