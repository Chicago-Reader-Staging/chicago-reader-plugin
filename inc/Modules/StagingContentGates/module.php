<?php
/**
 * This file will be automatically loaded when the module is active.
 *
 * Staging Access Control: Newspack turns Access Control on only when NEWSPACK_CONTENT_GATES is
 * defined. Newspack reads and caches it before modules load, so Staging_Switch defines it from
 * plugin.php. This file only adds a read-only status route. Limited to staging hosts, so enabling the module on the
 * live site changes nothing there.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\StagingContentGates;

defined( 'ABSPATH' ) || exit;


add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'chicago-reader/v1',
			'/staging-access-control',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
				'callback'            => function () {
					return rest_ensure_response(
						[
							'host'             => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
							'constant_defined' => defined( 'NEWSPACK_CONTENT_GATES' ),
							'constant_value'   => defined( 'NEWSPACK_CONTENT_GATES' ) ? (bool) NEWSPACK_CONTENT_GATES : null,
							'newspack_enabled' => class_exists( '\Newspack\Content_Gate' ) ? \Newspack\Content_Gate::is_newspack_feature_enabled() : null,
							'gating_active'    => class_exists( '\Newspack\Content_Gate' ) && method_exists( '\Newspack\Content_Gate', 'is_gating_active' ) ? \Newspack\Content_Gate::is_gating_active() : null,
						]
					);
				},
			]
		);
	}
);
