<?php
/**
 * Module Loader
 *
 * @package ChicagoReader
 */

namespace ChicagoReader;

defined( 'ABSPATH' ) || exit;

/**
 * Module Loader
 */
class Module_Loader {

	const MODULES_OPTION_NAME = __NAMESPACE__ . '-modules';

	/**
	 * Initialize the class
	 *
	 * @return void
	 */
	public static function init() {

		add_action( 'admin_menu', [ __CLASS__, 'add_admin_menu' ] );
		add_filter( 'allowed_options', [ __CLASS__, 'add_allowed_options' ] );
		add_action( 'plugins_loaded', [ __CLASS__, 'load_modules' ] );
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
	}

	/**
	 * Register the modules route: the same switch as the Custom Modules page, for admins over REST
	 * (an application password reaches REST but not the options.php form).
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			'chicago-reader/v1',
			'/modules',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ __CLASS__, 'api_get_modules' ],
					'permission_callback' => [ __CLASS__, 'api_can_manage' ],
				],
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => [ __CLASS__, 'api_set_modules' ],
					'permission_callback' => [ __CLASS__, 'api_can_manage' ],
					'args'                => [
						'active' => [
							'type'     => 'array',
							'items'    => [ 'type' => 'string' ],
							'required' => true,
						],
					],
				],
			]
		);
	}

	/**
	 * Only users who can open the Custom Modules page may use the route.
	 *
	 * @return bool
	 */
	public static function api_can_manage() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Every available module and whether it is active.
	 *
	 * @return \WP_REST_Response
	 */
	public static function api_get_modules() {
		$active = get_option( self::MODULES_OPTION_NAME );
		$active = is_array( $active ) ? $active : [];
		$result = [];
		foreach ( self::get_available_modules() as $module ) {
			$result[] = [
				'slug'   => $module['slug'],
				'name'   => $module['name'],
				'active' => in_array( $module['path'], $active, true ),
			];
		}
		return rest_ensure_response( $result );
	}

	/**
	 * Set the active modules by slug. The list replaces the current one, as the page's form does;
	 * an unknown slug is refused and nothing is saved.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function api_set_modules( \WP_REST_Request $request ) {
		$available = self::get_available_modules();
		$paths     = [];
		foreach ( (array) $request->get_param( 'active' ) as $slug ) {
			if ( ! isset( $available[ $slug ] ) ) {
				return new \WP_Error( 'chicago_reader_unknown_module', esc_html__( 'Unknown module.', 'chicago-reader' ), [ 'status' => 400 ] );
			}
			$paths[] = $available[ $slug ]['path'];
		}
		update_option( self::MODULES_OPTION_NAME, $paths );
		return self::api_get_modules();
	}

	/**
	 * Add the admin menu.
	 *
	 * @return void
	 */
	public static function add_admin_menu() {
		add_options_page(
			'Custom Modules',
			'Custom Modules',
			'manage_options',
			'custom-modules',
			[ __CLASS__, 'render_admin_page' ]
		);
	}

	/**
	 * Add the custom modules to the allowed options.
	 *
	 * @param array $options The allowed options.
	 * @return array
	 */
	public static function add_allowed_options( $options ) {
		$options['custom-modules'] = [ self::MODULES_OPTION_NAME ];
		return $options;
	}

	/**
	 * Render the admin page.
	 *
	 * @return void
	 */
	public static function render_admin_page() {
		$current_active_modules = get_option( self::MODULES_OPTION_NAME );
		if ( ! is_array( $current_active_modules ) ) {
			$current_active_modules = [];
		}
		$available_modules = self::get_available_modules();
		?>
		<div class="wrap">
			<h1>Custom Modules</h1>
			<p>Enable or disable Custom modules</p>
			<form method="post" action="options.php">
				<?php wp_nonce_field( 'custom-modules-options' ); ?>
				<input type="hidden" name="option_page" value="custom-modules">
				<input type="hidden" name="action" value="update">
				<table class="form-table" role="presentation">
					<tbody>
						<?php foreach ( $available_modules as $module ) : ?>
							<?php $checked = in_array( $module['path'], $current_active_modules, true ) ? 'checked' : ''; ?>
							<tr>
								<th scope="row"><?php echo esc_html( $module['name'] ); ?></th>
								<td>
									<fieldset>
										<legend class="screen-reader-text">
											<span><?php echo esc_html( $module['name'] ); ?></span>
										</legend>
										<label for="<?php echo esc_attr( $module['slug'] ); ?>">
											<input name="<?php echo esc_attr( self::MODULES_OPTION_NAME ); ?>[]" type="checkbox" value="<?php echo esc_attr( $module['path'] ); ?>" <?php echo esc_attr( $checked ); ?>>
											Enabled
										</label>
										<p class="description">
											<?php echo esc_html( $module['description'] ); ?>
										</p>
									</fieldset>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Get the available modules in the file system.
	 *
	 * @return array
	 */
	private static function get_available_modules() {
		$modules_dir = __DIR__ . '/Modules';
		$dirs = scandir( $modules_dir );
		$modules = [];
		foreach ( $dirs as $dir ) {
			if ( '.' === $dir || '..' === $dir ) {
				continue;
			}
			$module_file = $modules_dir . '/' . $dir . '/module.php';
			if ( file_exists( $module_file ) ) {
				$modules[ $dir ] = [
					'slug'        => $dir,
					'path'        => $module_file,
					'name'        => $dir,
					'description' => '',
				];
			}

			$info_file = $modules_dir . '/' . $dir . '/info.json';
			if ( file_exists( $info_file ) ) {
				$info = json_decode( file_get_contents( $info_file ), true ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
				if ( ! empty( $info['name'] ) ) {
					$modules[ $dir ]['name'] = $info['name'];
				}
				if ( ! empty( $info['description'] ) ) {
					$modules[ $dir ]['description'] = $info['description'];
				}
			}
		}
		return $modules;
	}

	/**
	 * Load the active modules.
	 *
	 * @return void
	 */
	public static function load_modules() {
		$saved = get_option( self::MODULES_OPTION_NAME, [] );
		if ( ! is_array( $saved ) || empty( $saved ) ) {
			return;
		}
		// Load only modules that exist in inc/Modules now, matched by folder name so a change in
		// the plugin's path on the server keeps them on. A saved module that was removed from the
		// plugin is dropped from the option instead of being kept or loaded.
		$saved_slugs = array_map(
			function ( $path ) {
				return basename( dirname( (string) $path ) );
			},
			$saved
		);
		$active      = [];
		foreach ( self::get_available_modules() as $slug => $module ) {
			if ( in_array( $slug, $saved_slugs, true ) ) {
				$active[] = $module['path'];
			}
		}
		if ( array_values( $saved ) !== $active ) {
			update_option( self::MODULES_OPTION_NAME, $active );
		}
		foreach ( $active as $module ) {
			require_once $module;
		}
	}
}
