<?php
/**
 * Staging Access Control switch.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\StagingContentGates;

use ChicagoReader\Module_Loader;
use ChicagoReader\Modules\MemberAccess\Staging_Guard;

defined( 'ABSPATH' ) || exit;

/**
 * Defines NEWSPACK_CONTENT_GATES on a staging host when the Staging Access Control module is on.
 *
 * Newspack reads the constant once and caches the answer, and it does so before plugins_loaded,
 * where modules load. So this runs from plugin.php, as the plugin file is included: WordPress
 * includes active plugins in alphabetical order, so chicago-reader-plugin comes before
 * newspack-plugin. Any other host is left alone, so the module changes nothing on the live site.
 */
final class Staging_Switch {

	/**
	 * Define the constant when the module is on and the host is a staging host.
	 */
	public static function maybe_define(): void {
		if ( defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			return;
		}
		$active = get_option( Module_Loader::MODULES_OPTION_NAME );
		if ( ! is_array( $active ) || ! in_array( __DIR__ . '/module.php', $active, true ) ) {
			return;
		}
		if ( Staging_Guard::is_staging_host( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
	}
}
