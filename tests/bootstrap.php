<?php
/**
 * PHPUnit bootstrap.
 *
 * The tests cover the module's pure logic, so they run without a WordPress install. ABSPATH
 * lets the class files load, and the one WordPress function they call is defined below.
 *
 * @package ChicagoReader
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

/**
 * Stand-in for wp_parse_url().
 *
 * @param string $url       URL.
 * @param int    $component Component.
 *
 * @return mixed
 */
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
