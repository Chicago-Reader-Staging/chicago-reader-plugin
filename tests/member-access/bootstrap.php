<?php
/**
 * Minimal bootstrap for Member Access unit tests: pure logic only, no WordPress.
 *
 * @package ChicagoReader
 */

define( 'ABSPATH', __DIR__ );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

/**
 * Stand-in for the WordPress function.
 *
 * @param string $url       URL.
 * @param int    $component Component.
 * @return mixed
 */
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
}

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
