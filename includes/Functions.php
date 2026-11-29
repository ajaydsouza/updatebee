<?php
/**
 * Helper functions for the plugin.
 *
 * @package updatebee
 */

namespace UpdateBee;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Tables\Table_Logs;
use UpdateBee\Updates\Hide_Blocked_Updates;
use UpdateBee\Updates\Version_Controlled;

/**
 * Class Functions.
 */
class Functions {

	/**
	 * Notes marker for an explicit version skip.
	 */
	public const SKIP_REASON_VERSION = 'updatebee-reason:version';

	/**
	 * Notes marker for a patches-only hold.
	 */
	public const SKIP_REASON_PATCHES = 'updatebee-reason:patches';

	/**
	 * Checks if the plugin is on a multisite install.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $network_admin Check if in network admin.
	 * @return bool True if network-active on multisite, false if not.
	 */
	public static function is_multisite( bool $network_admin = false ): bool {
		if ( $network_admin && ! is_network_admin() ) {
			return false;
		}

		if ( ! is_multisite() ) {
			return false;
		}

		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return is_plugin_active_for_network( self::get_plugin_file() );
	}

	/**
	 * Array data that must be sanitized.
	 *
	 * @param array<array-key, mixed> $data Data to be sanitized.
	 *
	 * @return array<array-key, mixed> Sanitized data.
	 */
	public static function sanitize_array_recursive( array $data ) {
		$sanitized_data = array();
		foreach ( $data as $key => $value ) {
			if ( '0' === $value ) {
				$value = 0;
			}
			if ( 'true' === $value ) {
				$value = true;
			} elseif ( 'false' === $value ) {
				$value = false;
			}
			if ( is_array( $value ) ) {
				$value                  = self::sanitize_array_recursive( $value );
				$sanitized_data[ $key ] = $value;
				continue;
			}
			if ( is_bool( $value ) ) {
				$sanitized_data[ $key ] = (bool) $value;
				continue;
			}
			if ( is_int( $value ) ) {
				$sanitized_data[ $key ] = (int) $value;
				continue;
			}
			if ( is_string( $value ) ) {
				$sanitized_data[ $key ] = sanitize_text_field( $value );
				continue;
			}
		}
		return $sanitized_data;
	}

	/**
	 * Return the URL to the admin screen.
	 *
	 * @param string $tab     Tab path to load.
	 * @param string $sub_tab Subtab path to load.
	 * @return string URL to admin screen. Output is not escaped.
	 */
	public static function get_settings_url( string $tab = '', string $sub_tab = '' ): string {
		$options_url = admin_url( 'tools.php?page=updatebee' );
		if ( self::is_multisite( false ) ) {
			$options_url = network_admin_url( 'settings.php?page=updatebee' );
		}

		if ( ! empty( $tab ) ) {
			$options_url = add_query_arg( array( 'tab' => sanitize_title( $tab ) ), $options_url );
			if ( ! empty( $sub_tab ) ) {
				$options_url = add_query_arg( array( 'subtab' => sanitize_title( $sub_tab ) ), $options_url );
			}
		}

		return $options_url;
	}

	/**
	 * Get the current admin tab.
	 *
	 * @return string|null Current admin tab.
	 */
	public static function get_admin_tab() {
		$tab = filter_input( INPUT_GET, 'tab', FILTER_DEFAULT );
		if ( ! is_string( $tab ) || '' === $tab ) {
			return null;
		}

		return sanitize_text_field( sanitize_title( $tab ) );
	}

	/**
	 * Get the current admin sub-tab.
	 *
	 * @return string|null Current admin sub-tab.
	 */
	public static function get_admin_sub_tab() {
		$tab = filter_input( INPUT_GET, 'tab', FILTER_DEFAULT );
		if ( ! is_string( $tab ) || '' === $tab ) {
			return null;
		}

		$subtab = filter_input( INPUT_GET, 'subtab', FILTER_DEFAULT );
		if ( ! is_string( $subtab ) || '' === $subtab ) {
			return null;
		}

		return sanitize_text_field( sanitize_title( $subtab ) );
	}

	/**
	 * Recursive argument parsing
	 *
	 * This acts like a multi-dimensional version of wp_parse_args() (minus
	 * the querystring parsing - you must pass arrays).
	 *
	 * @since 1.0.0
	 * @param array<array-key, mixed> $a Array of arguments.
	 * @param array<array-key, mixed> $b Array of arguments.
	 * @return array<array-key, mixed> Array of arguments.
	 */
	public static function parse_args_r( array &$a, array $b ): array {
		$a = (array) $a;
		$b = (array) $b;
		$r = $b;

		foreach ( $a as $k => &$v ) {
			if ( is_array( $v ) && isset( $r[ $k ] ) ) {
				$r[ $k ] = self::parse_args_r( $v, $r[ $k ] );
			} else {
				$r[ $k ] = $v;
			}
		}

		return $r;
	}

	/**
	 * Return the plugin slug.
	 *
	 * @return string Plugin slug.
	 */
	public static function get_plugin_slug(): string {
		return dirname( plugin_basename( UPDATEBEE_FILE ) );
	}

	/**
	 * Return the basefile for the plugin.
	 *
	 * @return string Base file for the plugin.
	 */
	public static function get_plugin_file(): string {
		return plugin_basename( UPDATEBEE_FILE );
	}

	/**
	 * Return the version for the plugin.
	 *
	 * @return string Version for the plugin.
	 */
	public static function get_plugin_version(): string {
		return UPDATEBEE_VERSION;
	}

	/**
	 * Return the plugin name for the plugin.
	 *
	 * @return string Plugin name.
	 */
	public static function get_plugin_name(): string {
		/**
		 * Filter the output of the plugin name.
		 *
		 * @since 1.0.0
		 *
		 * @param string $plugin_name Plugin name.
		 */
		return (string) apply_filters( 'updatebee_plugin_name', __( 'UpdateBee', 'updatebee' ) );
	}

	/**
	 * Retrieve the plugin menu name.
	 *
	 * @return string Plugin menu name.
	 */
	public static function get_plugin_menu_name(): string {
		/**
		 * Filter the output of the plugin menu name.
		 *
		 * @since 1.0.0
		 *
		 * @param string $menu_name Plugin menu name.
		 */
		return (string) apply_filters( 'updatebee_plugin_menu_name', __( 'Automatic Updates', 'updatebee' ) );
	}

	/**
	 * Retrieve the plugin title.
	 *
	 * @return string Plugin title.
	 */
	public static function get_plugin_title(): string {
		/**
		 * Filter the output of the plugin title.
		 *
		 * @since 1.0.0
		 *
		 * @param string $plugin_title Plugin title.
		 */
		return (string) apply_filters( 'updatebee_plugin_menu_title', self::get_plugin_name() );
	}

	/**
	 * Determine the role/capability of the user needing admin access.
	 *
	 * @return bool False if user can't access options, true if they can.
	 */
	public static function can_access_options(): bool {
		if ( self::is_multisite() ) {
			return current_user_can( 'manage_network' );
		}

		return current_user_can( 'manage_options' );
	}

	/**
	 * Returns appropriate html for KSES.
	 *
	 * @param bool $svg         Whether to add SVG data to KSES.
	 * @param bool $with_tables Whether to add table data to KSES.
	 * @return array<string, mixed> Allowed KSES tags.
	 */
	public static function get_kses_allowed_html( bool $svg = true, bool $with_tables = false ): array {
		$allowed_tags = wp_kses_allowed_html( 'post' );

		$allowed_tags['nav']        = array(
			'class' => array(),
		);
		$allowed_tags['a']['class'] = array();

		$allowed_tags['html']  = array(
			'lang' => array(),
		);
		$allowed_tags['head']  = array();
		$allowed_tags['title'] = array();
		$allowed_tags['meta']  = array(
			'http-equiv' => array(),
			'content'    => array(),
			'name'       => array(),
			'charset'    => array(),
		);
		$allowed_tags['style'] = array(
			'type' => array(),
		);
		$allowed_tags['body']  = array(
			'style' => array(),
		);

		if ( ! $svg ) {
			return $allowed_tags;
		}

		$allowed_tags['svg'] = array(
			'xmlns'       => array(),
			'fill'        => array(),
			'viewbox'     => array(),
			'role'        => array(),
			'aria-hidden' => array(),
			'focusable'   => array(),
			'class'       => array(),
			'width'       => array(),
			'height'      => array(),
		);

		$allowed_tags['path'] = array(
			'd'       => array(),
			'fill'    => array(),
			'opacity' => array(),
		);

		$allowed_tags['g'] = array();

		$allowed_tags['circle'] = array(
			'cx'     => array(),
			'cy'     => array(),
			'r'      => array(),
			'fill'   => array(),
			'stroke' => array(),
		);

		$allowed_tags['use'] = array(
			'href'       => array(),
			'xlink:href' => array(),
		);

		$allowed_tags['symbol'] = array(
			'aria-hidden' => array(),
			'viewBox'     => array(),
			'id'          => array(),
			'xmls'        => array(),
		);

		if ( $with_tables ) {
			$allowed_tags['table'] = array(
				'class'        => array(),
				'width'        => array(),
				'border'       => array(),
				'cellpadding'  => array(),
				'cellspacing'  => array(),
				'role'         => array(),
				'presentation' => array(),
				'align'        => array(),
				'bgcolor'      => array(),
			);
			$allowed_tags['tbody'] = array();
			$allowed_tags['thead'] = array();
			$allowed_tags['tr']    = array(
				'bgcolor' => array(),
				'align'   => array(),
				'style'   => array(),
			);
			$allowed_tags['th']    = array();
			$allowed_tags['td']    = array(
				'class' => array(),
				'width' => array(),
				'style' => array(),
			);
		}

		return $allowed_tags;
	}

	/**
	 * Gets an array of plugins active on either the current site, or site-wide
	 *
	 * @since 1.0.0
	 *
	 * @return array<int|string, mixed> Plugin paths relative to the plugin directory.
	 */
	public static function get_active_plugins() {

		// Gets all active plugins on the current site.
		$active_plugins = get_option( 'active_plugins' );

		if ( self::is_multisite() ) {
			$network_active_plugins = get_site_option( 'active_sitewide_plugins' );
			if ( ! empty( $network_active_plugins ) ) {
				$network_active_plugins = array_keys( $network_active_plugins );
				$active_plugins         = array_merge( $active_plugins, $network_active_plugins );
			}
		}

		return $active_plugins;
	}

	/**
	 * Get auto-update stats for plugins or themes.
	 *
	 * @param string $type Type of asset to retrieve stats for.
	 *
	 * @return array{enabled: int, disabled: int, blocked: int} Asset stats count.
	 */
	public static function get_auto_update_stats( $type = 'plugins' ) {

		$enabled  = 0;
		$disabled = 0;
		$blocked  = 0;
		switch ( $type ) {
			case 'plugins':
				$plugins = self::get_installed_plugin_files();
				foreach ( $plugins as $file => $plugin ) {
					if ( self::auto_updates_enabled( $file, 'plugin' ) ) {
						++$enabled;
					} else {
						++$disabled;
					}
				}
				$blocked = count( Options::get_options( 'blocked_plugins' ) );
				break;
			case 'themes':
				$themes = self::get_installed_themes();
				foreach ( $themes as $slug => $theme ) {
					if ( self::auto_updates_enabled( $slug, 'theme' ) ) {
						++$enabled;
					} else {
						++$disabled;
					}
				}
				$blocked = count( Options::get_options( 'blocked_themes' ) );
				break;
		}
		return array(
			'enabled'  => $enabled,
			'disabled' => $disabled,
			'blocked'  => $blocked,
		);
	}

	/**
	 * Gets an array of plugins active on either the current site, or site-wide
	 *
	 * @since 1.0.0
	 *
	 * @param string $mode active|inactive.
	 *
	 * @return array<string, mixed> Plugin file => plugin data for the requested mode.
	 */
	public static function get_auto_updates_plugins( $mode = 'active' ) {

		// Gets all active plugins on the current site.
		$plugins                       = self::get_installed_plugin_files();
		$auto_updated_plugins          = array();
		$auto_updated_plugins_disabled = array();

		foreach ( $plugins as $key => $plugin ) {
			if ( self::auto_updates_enabled( $key, 'plugin' ) ) {
				$auto_updated_plugins[ $key ] = $plugin;
			} else {
				$auto_updated_plugins_disabled[ $key ] = $plugin;
			}
		}
		if ( 'active' === $mode ) {
			return $auto_updated_plugins;
		}
		return $auto_updated_plugins_disabled;
	}

	/**
	 * Retrieve an ajax response in an error state.
	 *
	 * @param string $message The message to display in a modal.
	 * @param string $title   The title to display in a modal.
	 *
	 * @return array{type: string, message: string, title: string, isDismissable: bool, isPersistent: bool}
	 */
	public static function get_ajax_error_response( $message = '', $title = '' ) {
		return array(
			'type'          => 'critical',
			'message'       => $message,
			'title'         => $title,
			'isDismissable' => true,
			'isPersistent'  => true,

		);
	}

	/**
	 * Retrieve an ajax response in a success state.
	 *
	 * @param string $message The message to display in a snackbar.
	 *
	 * @return array{type: string, message: string, isDismissable: bool, isPersistent: bool}
	 */
	public static function get_ajax_success_response( $message ) {
		return array(
			'type'          => 'success',
			'message'       => $message,
			'isDismissable' => false,
			'isPersistent'  => false,
		);
	}

	/**
	 * Gets an array of translations active on either the current site, or site-wide
	 *
	 * @since 1.0.0
	 *
	 * @param string $mode active|inactive.
	 *
	 * @return array<string, mixed> Locale => translation data for the requested mode.
	 */
	public static function get_auto_updates_translations( $mode = 'active' ) {

		$translations                       = self::get_available_translations();
		$auto_updated_translations          = array();
		$auto_updated_translations_disabled = array();

		// Now let's group them in buckets of enabled/disabled.
		foreach ( $translations as $key => $translation_data ) {
			if ( self::auto_updates_enabled( $key, 'translation' ) ) {
				$auto_updated_translations[ $key ] = $translation_data;
			} else {
				$auto_updated_translations_disabled[ $key ] = $translation_data;
			}
		}
		if ( 'active' === $mode ) {
			return $auto_updated_translations;
		}
		return $auto_updated_translations_disabled;
	}

	/**
	 * Gets an array of themes active on either the current site, or site-wide
	 *
	 * @since 1.0.0
	 *
	 * @param string $mode active|inactive.
	 *
	 * @return array<string, mixed> Stylesheet => theme data for the requested mode.
	 */
	public static function get_auto_updates_themes( $mode = 'active' ) {

		// Gets all installed themes on the current site.
		$themes                       = self::get_installed_themes();
		$auto_updated_themes          = array();
		$auto_updated_themes_disabled = array();

		foreach ( $themes as $slug => $theme ) {
			if ( self::auto_updates_enabled( $slug, 'theme' ) ) {
				$auto_updated_themes[ $slug ] = $theme;
			} else {
				$auto_updated_themes_disabled[ $slug ] = $theme;
			}
		}
		if ( 'active' === $mode ) {
			return $auto_updated_themes;
		}
		return $auto_updated_themes_disabled;
	}

	/**
	 * Checks to see if an asset is activated or not.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Plugin basename (for example `folder/plugin.php`).
	 *
	 * @return bool true if activated, false if not.
	 */
	public static function is_activated( $path ) {

		// Gets all active plugins on the current site.
		$active_plugins = self::is_multisite() ? get_site_option( 'active_sitewide_plugins' ) : get_option( 'active_plugins', array() );
		if ( in_array( $path, $active_plugins, true ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Coerce a scalar into the boolean rest_sanitize_boolean() would return.
	 *
	 * Arrays and objects are false. bool, int, and string values are passed through.
	 *
	 * @param mixed $value Value to sanitize.
	 */
	public static function sanitize_rest_boolean( $value ): bool {
		if ( is_bool( $value ) || is_int( $value ) ) {
			return rest_sanitize_boolean( $value );
		}

		if ( is_string( $value ) ) {
			return rest_sanitize_boolean( $value );
		}

		return false;
	}

	/**
	 * Re-check plugin, theme, and core versions.
	 *
	 * A forced check does not delete the current transients first. WordPress
	 * replaces them only after a successful response, so a timeout keeps the
	 * offers already on screen. The check reads those transients before the
	 * request and writes that copy back if the request times out, so it runs
	 * unfiltered. Otherwise a blocked offer is missing from the copy that gets
	 * stored. The extra stats make WordPress run the plugin and theme requests
	 * instead of treating them as recently checked.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $force_check Whether to bypass the recent-check throttle.
	 */
	public static function clear_update_cache( bool $force_check = false ): void {
		if ( $force_check ) {
			Hide_Blocked_Updates::unfiltered(
				static function (): void {
					wp_version_check( array(), true );
					wp_update_plugins( array( 'updatebee' => 1 ) );
					wp_update_themes( array( 'updatebee' => 1 ) );
				}
			);
			return;
		}

		wp_clean_update_cache();
		wp_update_plugins();
		wp_update_themes();
		wp_version_check();
	}

	/**
	 * Delete the stored update lists and check WordPress.org with other updaters unhooked.
	 *
	 * WordPress saves the plugin list twice. An updater on that save can call its own
	 * store before the directory request and leave the preflight stamp in place.
	 * Those save hooks are removed for this check and restored afterward. A failed
	 * check leaves the lists empty until the next successful check.
	 *
	 * @since 1.3.10
	 *
	 * @return bool Whether the plugin and theme lists are a finished directory payload.
	 */
	public static function refresh_update_lists(): bool {
		$extend_timeout = static function ( array $args, string $url ): array {
			if ( false !== strpos( $url, 'api.wordpress.org' ) ) {
				$args['timeout'] = 30;
			}

			return $args;
		};

		add_filter( 'http_request_args', $extend_timeout, 10, 2 );
		wp_clean_update_cache();

		$saved = self::lift_directory_update_filters();
		try {
			wp_update_plugins();
			wp_update_themes();
			wp_version_check();
		} finally {
			self::restore_directory_update_filters( $saved );
			remove_filter( 'http_request_args', $extend_timeout, 10 );
		}

		return self::directory_update_lists_stored();
	}

	/**
	 * Take plugin and theme update-save hooks off for one directory check.
	 *
	 * @since 1.3.10
	 *
	 * @return array<string, mixed> Hook objects to put back, keyed by hook name.
	 */
	private static function lift_directory_update_filters(): array {
		$saved = array();
		$hooks = array(
			'pre_set_site_transient_update_plugins',
			'pre_set_site_transient_update_themes',
		);
		foreach ( $hooks as $hook ) {
			if ( ! isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
				continue;
			}

			$saved[ $hook ] = $GLOBALS['wp_filter'][ $hook ];
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Other updaters are unhooked only while this directory check runs.
			unset( $GLOBALS['wp_filter'][ $hook ] );
		}

		return $saved;
	}

	/**
	 * Put plugin and theme update-save hooks back after a directory check.
	 *
	 * @since 1.3.10
	 *
	 * @param array<string, mixed> $saved Hook objects from lift_directory_update_filters().
	 */
	private static function restore_directory_update_filters( array $saved ): void {
		foreach ( $saved as $hook => $hook_object ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Put the updater hooks back after the directory check.
			$GLOBALS['wp_filter'][ $hook ] = $hook_object;
		}
	}

	/**
	 * Whether the stored plugin and theme lists came from a finished directory check.
	 *
	 * Core sets checked and no_update only after api.wordpress.org responds. The
	 * preflight stamp has neither. With an external object cache, a cache miss is
	 * an empty list. The site option is only the store when that cache is off.
	 *
	 * @since 1.3.10
	 *
	 * @return bool True when both lists have those arrays.
	 */
	private static function directory_update_lists_stored(): bool {
		foreach ( array( 'update_plugins', 'update_themes' ) as $key ) {
			$list = self::stored_update_list( $key );
			if ( ! is_object( $list ) ) {
				return false;
			}

			$fields = get_object_vars( $list );
			if ( ! isset( $fields['checked'], $fields['no_update'] ) ) {
				return false;
			}

			if ( ! is_array( $fields['checked'] ) || ! is_array( $fields['no_update'] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Stored plugin or theme update list, without filters that hide offers on read.
	 *
	 * @since 1.3.10
	 *
	 * @param string $key Transient key, update_plugins or update_themes.
	 * @return object|null Stored list, or null when nothing is stored.
	 */
	private static function stored_update_list( string $key ) {
		if ( wp_using_ext_object_cache() ) {
			$value = wp_cache_get( $key, 'site-transient' );
			return is_object( $value ) ? $value : null;
		}

		$value = get_site_option( '_site_transient_' . $key );

		return is_object( $value ) ? $value : null;
	}

	/**
	 * Checks to see if an asset is blocked from updates or not.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Path to the asset.
	 * @param string $type Type to check if it is blocked or not.
	 *
	 * @return bool true if blocked, false if not.
	 */
	public static function auto_updates_blocked( $path, $type = 'plugin' ) {
		if ( 'plugin' === $type ) {
			$path = sanitize_title( dirname( $path ) );
		} elseif ( 'theme' === $type ) {
			$path = sanitize_title( $path );
		} else {
			$path = sanitize_text_field( $path );
		}

		switch ( $type ) {
			case 'plugin':
				$blocked_plugin = in_array( $path, Options::get_options( 'blocked_plugins' ), true );
				if ( $blocked_plugin ) {
					return true;
				}
				break;
			case 'theme':
				$blocked_theme = in_array( $path, Options::get_options( 'blocked_themes' ), true );
				if ( $blocked_theme ) {
					return true;
				}
				break;
			case 'translation':
				$blocked_translation = in_array( $path, Options::get_options( 'blocked_translations' ), true );
				if ( $blocked_translation ) {
					return true;
				}
				break;
		}
		return false;
	}

	/**
	 * Checks to see if an asset can be auto-updated or not.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path         Path to the asset.
	 * @param string $type         Type to check if it is activated or not. Values (plugin|translation|theme).
	 * @param bool   $skip_blocked Skip blocked update status.
	 *
	 * @return bool true if enabled, false if not.
	 */
	public static function auto_updates_enabled( $path, $type = 'plugin', $skip_blocked = false ) {
		$path = sanitize_text_field( $path );

		$options = Options::get_options();

		switch ( $type ) {
			case 'plugin':
				if ( Version_Controlled::is_plugin( $path ) ) {
					return false;
				}

				$plugin_auto_updates_enabled = isset( $options['plugin_auto_updates'] ) ? $options['plugin_auto_updates'] : 'off';
				$plugin_auto_updates_custom  = isset( $options['plugin_auto_updates_custom'] ) ? $options['plugin_auto_updates_custom'] : 'off';
				$is_active_update            = in_array( $path, $options['auto_update_plugins'], true );

				// Make sure plugin auto-updates are enabled or not.
				if ( ! $plugin_auto_updates_enabled || 'off' === $plugin_auto_updates_enabled ) {
					return false;
				}

				// If plugin is blocked, return false.
				if ( ! $skip_blocked && self::auto_updates_blocked( $path, 'plugin' ) ) {
					return false;
				}

				// Plugin updates are on, custom is enabled, and is not an active update.
				if ( 'on' === $plugin_auto_updates_enabled && 'on' === $plugin_auto_updates_custom && ! $is_active_update ) {
					return false;
				}

				// Plugins updates are enabled and custom plugins flag is off.
				if ( 'on' === $plugin_auto_updates_enabled && 'off' === $plugin_auto_updates_custom ) {
					return true;
				}

				// Return active or inactive state.
				return $is_active_update;
			case 'theme':
				if ( Version_Controlled::is_theme( $path ) ) {
					return false;
				}

				$theme_auto_updates_enabled = isset( $options['theme_auto_updates'] ) ? $options['theme_auto_updates'] : 'off';
				$theme_auto_updates_custom  = isset( $options['theme_auto_updates_custom'] ) ? $options['theme_auto_updates_custom'] : 'off';
				$auto_update_themes         = isset( $options['auto_update_themes'] ) && is_array( $options['auto_update_themes'] ) ? $options['auto_update_themes'] : array();
				$is_active_update           = in_array( $path, $auto_update_themes, true );

				// Make sure theme auto-updates are enabled or not.
				if ( ! $theme_auto_updates_enabled || 'off' === $theme_auto_updates_enabled ) {
					return false;
				}

				// If theme is blocked, return false.
				if ( ! $skip_blocked && self::auto_updates_blocked( $path, 'theme' ) ) {
					return false;
				}

				// Theme updates are on, custom is enabled, and is not an active update.
				if ( 'on' === $theme_auto_updates_enabled && 'on' === $theme_auto_updates_custom && ! $is_active_update ) {
					return false;
				}

				// Theme updates are enabled and custom themes flag is off.
				if ( 'on' === $theme_auto_updates_enabled && 'off' === $theme_auto_updates_custom ) {
					return true;
				}

				// Return active or inactive state.
				return $is_active_update;
			case 'translation':
				$translation_auto_updates_enabled = isset( $options['translation_auto_updates'] ) ? $options['translation_auto_updates'] : 'on';
				$translation_custom               = isset( $options['translation_auto_updates_custom'] ) ? $options['translation_auto_updates_custom'] : 'off';
				$auto_update_translations         = isset( $options['auto_update_translations'] ) && is_array( $options['auto_update_translations'] ) ? $options['auto_update_translations'] : array();
				$is_active_update                 = in_array( $path, $auto_update_translations, true );

				// Make sure translation auto-updates are enabled or not.
				if ( ! $translation_auto_updates_enabled || 'off' === $translation_auto_updates_enabled ) {
					return false;
				}

				// If translation is blocked, return false.
				if ( ! $skip_blocked && self::auto_updates_blocked( $path, 'translation' ) ) {
					return false;
				}

				// Translation updates are on, custom is enabled, and is not an active update.
				if ( 'on' === $translation_auto_updates_enabled && 'on' === $translation_custom && ! $is_active_update ) {
					return false;
				}

				// Translation updates are enabled and custom translations flag is off.
				if ( 'on' === $translation_auto_updates_enabled && 'off' === $translation_custom ) {
					return true;
				}

				// Return active or inactive state.
				return $is_active_update;
		}
		return false;
	}

	/**
	 * Checks whether an asset is limited to patch auto-updates.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Path to the asset.
	 * @param string $type Asset type. Values (plugin|theme).
	 * @return bool True if patches only.
	 */
	public static function auto_updates_patches_only( $path, $type = 'plugin' ): bool {
		$path    = sanitize_text_field( $path );
		$options = Options::get_options();

		if ( 'plugin' === $type ) {
			if ( isset( $options['plugin_auto_updates_patches_only'] ) && 'on' === $options['plugin_auto_updates_patches_only'] ) {
				return true;
			}

			$patches = array();
			if ( isset( $options['auto_update_plugins_patches'] ) && is_array( $options['auto_update_plugins_patches'] ) ) {
				$patches = $options['auto_update_plugins_patches'];
			}

			return in_array( $path, $patches, true );
		}

		if ( 'theme' === $type ) {
			if ( isset( $options['theme_auto_updates_patches_only'] ) && 'on' === $options['theme_auto_updates_patches_only'] ) {
				return true;
			}

			$patches = array();
			if ( isset( $options['auto_update_themes_patches'] ) && is_array( $options['auto_update_themes_patches'] ) ) {
				$patches = $options['auto_update_themes_patches'];
			}

			return in_array( $path, $patches, true );
		}

		return false;
	}

	/**
	 * Parse a version string into numeric segments.
	 *
	 * @param string $version Version string.
	 * @return array<int, int> Numeric version segments.
	 */
	private static function parse_version_segments( string $version ): array {
		$version = strtolower( trim( $version ) );
		$version = ltrim( $version, 'v' );

		if ( ! preg_match( '/^(\d+(?:\.\d+)*)/', $version, $matches ) ) {
			return array();
		}

		return array_map( 'intval', explode( '.', $matches[1] ) );
	}

	/**
	 * Whether a version string can be parsed into numeric segments.
	 *
	 * @param string $version Version string.
	 * @return bool True when the version is parseable.
	 */
	public static function is_version_parseable( string $version ): bool {
		return ! empty( self::parse_version_segments( $version ) );
	}

	/**
	 * Whether an offered version is a patch update from the current version.
	 *
	 * A patch update keeps the major and minor segments identical while changing
	 * at least one later segment.
	 *
	 * @param string $current_version Installed version.
	 * @param string $new_version     Offered version.
	 * @return bool True when the update is a patch update.
	 */
	public static function is_patch_update( string $current_version, string $new_version ): bool {
		$current = self::parse_version_segments( $current_version );
		$new     = self::parse_version_segments( $new_version );

		if ( empty( $current ) || empty( $new ) ) {
			return false;
		}

		$max     = max( count( $current ), count( $new ) );
		$current = array_pad( $current, $max, 0 );
		$new     = array_pad( $new, $max, 0 );

		if ( (int) $current[0] !== (int) $new[0] ) {
			return false;
		}

		if ( ! isset( $current[1] ) || ! isset( $new[1] ) || (int) $current[1] !== (int) $new[1] ) {
			return false;
		}

		for ( $i = 2; $i < $max; $i++ ) {
			if ( (int) $current[ $i ] !== (int) $new[ $i ] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get the installed version of a plugin.
	 *
	 * @param string $file Plugin basename path.
	 * @return string Installed version, or empty string if unavailable.
	 */
	public static function get_plugin_current_version( string $file ): string {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugin_path = WP_PLUGIN_DIR . '/' . $file;
		$data        = get_plugin_data( $plugin_path, false, false );
		if ( ! is_array( $data ) || ! isset( $data['Version'] ) ) {
			return '';
		}

		return sanitize_text_field( (string) $data['Version'] );
	}

	/**
	 * Get the installed version of a theme.
	 *
	 * @param string $stylesheet Theme stylesheet slug.
	 * @return string Installed version, or empty string if unavailable.
	 */
	public static function get_theme_current_version( string $stylesheet ): string {
		if ( ! function_exists( 'wp_get_theme' ) ) {
			return '';
		}

		$theme = wp_get_theme( $stylesheet );
		if ( ! is_object( $theme ) || ! method_exists( $theme, 'get' ) ) {
			return '';
		}

		return sanitize_text_field( (string) $theme->get( 'Version' ) );
	}

	/**
	 * Whether an identical automatic log row already exists for an asset and version.
	 *
	 * An open batch only matches rows from that batch, so an earlier run does not
	 * suppress a new record. Repeated checks in the same batch still deduplicate.
	 * Outside a run, any matching row still counts.
	 *
	 * @param string $id          Plugin file or theme stylesheet.
	 * @param string $type        plugin|theme.
	 * @param string $status      update_status value.
	 * @param string $new_version Offered version.
	 * @return bool True when a matching row exists.
	 */
	private static function has_existing_auto_log( string $id, string $type, string $status, string $new_version ): bool {
		global $wpdb;

		if ( ! is_object( $wpdb ) ) {
			return false;
		}

		$table_name = \esc_sql( Table_Logs::get_table_name() );
		$batch_id   = Logs::current_batch_id();

		if ( null !== $batch_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Deduplicating custom logs table.
			$found = $wpdb->get_var(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is escaped with esc_sql.
					"SELECT id FROM `{$table_name}` WHERE slug = %s AND update_type = %s AND update_status = %s AND to_version = %s AND batch_id = %s LIMIT 1",
					$id,
					$type,
					$status,
					$new_version,
					$batch_id
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Deduplicating custom logs table.
			$found = $wpdb->get_var(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is escaped with esc_sql.
					"SELECT id FROM `{$table_name}` WHERE slug = %s AND update_type = %s AND update_status = %s AND to_version = %s LIMIT 1",
					$id,
					$type,
					$status,
					$new_version
				)
			);
		}

		return null !== $found;
	}

	/**
	 * Resolve a display name for a plugin or theme log row.
	 *
	 * @param string $id   Plugin file or theme stylesheet.
	 * @param string $type plugin|theme.
	 * @return string Asset name.
	 */
	private static function get_auto_update_log_name( string $id, string $type ): string {
		$name = '';

		if ( 'plugin' === $type ) {
			if ( ! function_exists( 'get_plugin_data' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			$data = get_plugin_data( WP_PLUGIN_DIR . '/' . $id, false, false );
			if ( is_array( $data ) && isset( $data['Name'] ) ) {
				$name = sanitize_text_field( (string) $data['Name'] );
			}
		} elseif ( 'theme' === $type && function_exists( 'wp_get_theme' ) ) {
			$theme = wp_get_theme( $id );
			if ( is_object( $theme ) && method_exists( $theme, 'get' ) ) {
				$name = sanitize_text_field( (string) $theme->get( 'Name' ) );
			}
		}

		if ( '' === $name ) {
			$name = $id;
		}

		return $name;
	}

	/**
	 * Log a patch-only update that was skipped.
	 *
	 * @param string $id              Plugin file or theme stylesheet.
	 * @param string $type            plugin|theme.
	 * @param string $current_version Installed version.
	 * @param string $new_version     Offered version.
	 * @param string $reason          Human-readable reason.
	 */
	public static function log_patch_update_skipped( string $id, string $type, string $current_version, string $new_version, string $reason ): void {
		if ( 'plugin' !== $type && 'theme' !== $type ) {
			return;
		}

		if ( self::has_existing_auto_log( $id, $type, 'skipped', $new_version ) ) {
			return;
		}

		$name  = self::get_auto_update_log_name( $id, $type );
		$notes = self::prefix_skip_reason(
			self::SKIP_REASON_PATCHES,
			sprintf(
				/* translators: 1: Reason text, 2: Installed version, 3: Offered version. */
				__( 'Automatic update skipped: %1$s (installed: %2$s, offered: %3$s).', 'updatebee' ),
				$reason,
				$current_version,
				$new_version
			)
		);

		$logs = new Logs();
		$logs->insert_log( $name, $id, 0, $current_version, $new_version, 'automatic', $type, 'skipped', $notes );
	}

	/**
	 * Log an explicit version skip during an open automatic update run.
	 *
	 * @param string $id          Plugin file or theme stylesheet.
	 * @param string $type        plugin|theme.
	 * @param string $new_version Offered version.
	 */
	public static function log_version_skipped( string $id, string $type, string $new_version ): void {
		if ( 'plugin' !== $type && 'theme' !== $type ) {
			return;
		}

		if ( null === Logs::current_batch_id() || '' === $new_version ) {
			return;
		}

		$current_version = 'plugin' === $type ? self::get_plugin_current_version( $id ) : self::get_theme_current_version( $id );
		if ( self::has_existing_auto_log( $id, $type, 'skipped', $new_version ) ) {
			return;
		}

		$name  = self::get_auto_update_log_name( $id, $type );
		$notes = self::prefix_skip_reason(
			self::SKIP_REASON_VERSION,
			sprintf(
				/* translators: 1: Installed version, 2: Offered version. */
				__( 'Automatic update skipped: this version was skipped (installed: %1$s, offered: %2$s).', 'updatebee' ),
				$current_version,
				$new_version
			)
		);

		$logs = new Logs();
		$logs->insert_log( $name, $id, 0, $current_version, $new_version, 'automatic', $type, 'skipped', $notes );
	}

	/**
	 * Put a machine-readable skip reason on the first line of log notes.
	 *
	 * @param string $reason Skip reason marker.
	 * @param string $notes  Human-readable notes.
	 * @return string Notes with the marker.
	 */
	public static function prefix_skip_reason( string $reason, string $notes ): string {
		return $reason . "\n" . $notes;
	}

	/**
	 * Remove a skip-reason marker before notes are shown.
	 *
	 * @param string $notes Stored notes.
	 * @return string Notes without the marker line.
	 */
	public static function strip_skip_reason( string $notes ): string {
		$stripped = preg_replace( '/\Aupdatebee-reason:(?:version|patches)\R?/', '', $notes, 1 );

		return is_string( $stripped ) ? $stripped : $notes;
	}

	/**
	 * Whether a skipped log row is an explicit version skip or a patches-only hold.
	 *
	 * Unmarked rows are patch holds. That is the only skipped status written before version skips.
	 *
	 * @param string $notes Stored notes.
	 * @return string skipped or patches.
	 */
	public static function skip_result_from_notes( string $notes ): string {
		if ( str_starts_with( $notes, self::SKIP_REASON_VERSION ) ) {
			return 'skipped';
		}

		return 'patches';
	}

	/**
	 * Log an automatic update delayed by the configured wait period.
	 *
	 * @param string $id                 Plugin file or theme stylesheet.
	 * @param string $type               plugin|theme.
	 * @param string $current_version    Installed version.
	 * @param string $new_version        Offered version.
	 * @param int    $delay_days         Delay in whole days.
	 * @param int    $eligible_timestamp Unix timestamp when the update may proceed.
	 */
	public static function log_auto_update_delayed( string $id, string $type, string $current_version, string $new_version, int $delay_days, int $eligible_timestamp ): void {
		if ( 'plugin' !== $type && 'theme' !== $type ) {
			return;
		}

		if ( self::has_existing_auto_log( $id, $type, 'delayed', $new_version ) ) {
			return;
		}

		$name = self::get_auto_update_log_name( $id, $type );

		$eligible_label = '';
		if ( $eligible_timestamp > 0 ) {
			if ( function_exists( 'wp_date' ) ) {
				$eligible_label = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $eligible_timestamp );
			} else {
				$eligible_label = gmdate( 'Y-m-d H:i:s', $eligible_timestamp );
			}
		}

		$notes = sprintf(
			/* translators: 1: Delay in days, 2: Eligible date/time, 3: Installed version, 4: Offered version. */
			__( 'Automatic update delayed for %1$d day(s). Eligible after %2$s (installed: %3$s, offered: %4$s).', 'updatebee' ),
			$delay_days,
			$eligible_label,
			$current_version,
			$new_version
		);

		$logs = new Logs();
		$logs->insert_log( $name, $id, 0, $current_version, $new_version, 'automatic', $type, 'delayed', $notes );
	}

	/**
	 * Whether all plugin updates are blocked from the dashboard.
	 *
	 * @return bool True when plugin updates are fully blocked.
	 */
	public static function plugin_updates_fully_blocked(): bool {
		$options = Options::get_options();
		if ( ! is_array( $options ) ) {
			return false;
		}

		return isset( $options['plugin_updates_disabled'] ) && 'on' === $options['plugin_updates_disabled'];
	}

	/**
	 * Whether the dashboard allows plugin auto-updates.
	 *
	 * @return bool True when auto-updates are on and not fully blocked.
	 */
	public static function plugin_auto_updates_available(): bool {
		if ( self::plugin_updates_fully_blocked() ) {
			return false;
		}

		$options = Options::get_options();
		if ( ! is_array( $options ) ) {
			return false;
		}

		return isset( $options['plugin_auto_updates'] ) && 'on' === $options['plugin_auto_updates'];
	}

	/**
	 * Installed plugin data keyed by plugin file.
	 *
	 * @return array<string, mixed> Plugin data.
	 */
	public static function get_installed_plugin_files(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
		$all_plugins = apply_filters( 'all_plugins', get_plugins() );
		if ( ! is_array( $all_plugins ) ) {
			return array();
		}

		return $all_plugins;
	}

	/**
	 * Whether a plugin file is installed.
	 *
	 * @param string $file Plugin basename path.
	 * @return bool True when the plugin exists.
	 */
	public static function plugin_file_exists( string $file ): bool {
		$all_plugins = self::get_installed_plugin_files();

		return isset( $all_plugins[ $file ] );
	}

	/**
	 * Add or remove an item from a stored options list.
	 *
	 * @param string $option_key Option array key.
	 * @param string $item       Item to add or remove.
	 * @param bool   $enabled    True to add, false to remove.
	 * @return array<int, mixed>|null Updated list or null on failure.
	 */
	public static function update_option_list( string $option_key, string $item, bool $enabled ) {
		if ( '' === $item ) {
			return null;
		}

		$list = Options::get_options( $option_key );
		if ( ! is_array( $list ) ) {
			$list = array();
		}

		$list = array_values( array_unique( $list ) );

		if ( $enabled ) {
			$list[] = $item;
			$list   = array_values( array_unique( $list ) );
		} else {
			$key = array_search( $item, $list, true );
			if ( false !== $key ) {
				unset( $list[ $key ] );
				$list = array_values( $list );
			}
		}

		$updated = Options::update_options( $option_key, $list );
		if ( null === $updated ) {
			return null;
		}

		$saved = Options::get_options( $option_key );

		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Enable or disable auto-updates for a plugin file.
	 *
	 * @param string $file    Plugin basename path.
	 * @param bool   $enabled True to enable auto-updates.
	 * @return array<int, mixed>|null Updated auto-update list or null on failure.
	 */
	public static function set_plugin_auto_update( string $file, bool $enabled ) {
		if ( $enabled && Version_Controlled::is_plugin( $file ) ) {
			return null;
		}

		$result = self::update_option_list( 'auto_update_plugins', $file, $enabled );
		if ( null === $result ) {
			return null;
		}

		if ( ! $enabled ) {
			self::update_option_list( 'auto_update_plugins_patches', $file, false );
		}

		return $result;
	}

	/**
	 * Enable or disable patches-only auto-updates for a plugin file.
	 *
	 * @param string $file    Plugin basename path.
	 * @param bool   $enabled True to limit the plugin to patch auto-updates.
	 * @return array<int, mixed>|null Updated patches list or null on failure.
	 */
	public static function set_plugin_patches_only( string $file, bool $enabled ) {
		if ( $enabled && Version_Controlled::is_plugin( $file ) ) {
			return null;
		}

		if ( $enabled ) {
			self::update_option_list( 'auto_update_plugins', $file, true );
		}

		return self::update_option_list( 'auto_update_plugins_patches', $file, $enabled );
	}

	/**
	 * Block or unblock a plugin from updates.
	 *
	 * @param string $file    Plugin basename path.
	 * @param bool   $blocked True to block updates.
	 * @return array<int, mixed>|null Updated blocked list or null on failure.
	 */
	public static function set_plugin_blocked( string $file, bool $blocked ) {
		$block_id = sanitize_title( dirname( $file ) );

		return self::update_option_list( 'blocked_plugins', $block_id, $blocked );
	}

	/**
	 * Whether all theme updates are blocked from the dashboard.
	 *
	 * @return bool True when theme updates are fully blocked.
	 */
	public static function theme_updates_fully_blocked(): bool {
		$options = Options::get_options();
		if ( ! is_array( $options ) ) {
			return false;
		}

		return isset( $options['theme_updates_disabled'] ) && 'on' === $options['theme_updates_disabled'];
	}

	/**
	 * Whether the dashboard allows theme auto-updates.
	 *
	 * @return bool True when auto-updates are on and not fully blocked.
	 */
	public static function theme_auto_updates_available(): bool {
		if ( self::theme_updates_fully_blocked() ) {
			return false;
		}

		$options = Options::get_options();
		if ( ! is_array( $options ) ) {
			return false;
		}

		return isset( $options['theme_auto_updates'] ) && 'on' === $options['theme_auto_updates'];
	}

	/**
	 * Installed themes keyed by stylesheet.
	 *
	 * @return array<string, \WP_Theme> Theme objects.
	 */
	public static function get_installed_themes(): array {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
		$all_themes = apply_filters( 'all_themes', wp_get_themes() );
		if ( ! is_array( $all_themes ) ) {
			return array();
		}

		return $all_themes;
	}

	/**
	 * Whether a theme stylesheet is installed.
	 *
	 * @param string $stylesheet Theme stylesheet slug.
	 * @return bool True when the theme exists.
	 */
	public static function theme_stylesheet_exists( string $stylesheet ): bool {
		$all_themes = self::get_installed_themes();

		return isset( $all_themes[ $stylesheet ] );
	}

	/**
	 * Enable or disable auto-updates for a theme stylesheet.
	 *
	 * @param string $stylesheet Theme stylesheet slug.
	 * @param bool   $enabled    True to enable auto-updates.
	 * @return array<int, mixed>|null Updated auto-update list or null on failure.
	 */
	public static function set_theme_auto_update( string $stylesheet, bool $enabled ) {
		if ( $enabled && Version_Controlled::is_theme( $stylesheet ) ) {
			return null;
		}

		$result = self::update_option_list( 'auto_update_themes', $stylesheet, $enabled );
		if ( null === $result ) {
			return null;
		}

		if ( ! $enabled ) {
			self::update_option_list( 'auto_update_themes_patches', $stylesheet, false );
		}

		return $result;
	}

	/**
	 * Enable or disable patches-only auto-updates for a theme stylesheet.
	 *
	 * @param string $stylesheet Theme stylesheet slug.
	 * @param bool   $enabled    True to limit the theme to patch auto-updates.
	 * @return array<int, mixed>|null Updated patches list or null on failure.
	 */
	public static function set_theme_patches_only( string $stylesheet, bool $enabled ) {
		if ( $enabled && Version_Controlled::is_theme( $stylesheet ) ) {
			return null;
		}

		if ( $enabled ) {
			self::update_option_list( 'auto_update_themes', $stylesheet, true );
		}

		return self::update_option_list( 'auto_update_themes_patches', $stylesheet, $enabled );
	}

	/**
	 * Block or unblock a theme from updates.
	 *
	 * @param string $stylesheet Theme stylesheet slug.
	 * @param bool   $blocked    True to block updates.
	 * @return array<int, mixed>|null Updated blocked list or null on failure.
	 */
	public static function set_theme_blocked( string $stylesheet, bool $blocked ) {
		$block_id = sanitize_title( $stylesheet );

		return self::update_option_list( 'blocked_themes', $block_id, $blocked );
	}

	/**
	 * Available locales from WordPress.org, keyed by locale.
	 *
	 * @return array<string, array<string, mixed>> Translation catalog.
	 */
	public static function get_available_translations(): array {
		if ( ! function_exists( 'wp_get_available_translations' ) ) {
			require_once ABSPATH . 'wp-admin/includes/translation-install.php';
		}

		$translations = wp_get_available_translations();
		if ( ! is_array( $translations ) ) {
			return array();
		}

		return $translations;
	}

	/**
	 * Whether a locale exists in the WordPress.org translation catalog.
	 *
	 * @param string $locale Locale key such as `da_DK`.
	 * @return bool True when the locale is listed.
	 */
	public static function translation_locale_exists( string $locale ): bool {
		if ( '' === $locale ) {
			return false;
		}

		$translations = self::get_available_translations();

		return isset( $translations[ $locale ] );
	}

	/**
	 * Whether all translation updates are blocked from the dashboard.
	 *
	 * @return bool True when translation updates are fully blocked.
	 */
	public static function translation_updates_fully_blocked(): bool {
		$options = Options::get_options();
		if ( ! is_array( $options ) ) {
			return false;
		}

		return isset( $options['translation_updates_disabled'] ) && 'on' === $options['translation_updates_disabled'];
	}

	/**
	 * Whether the dashboard allows translation auto-updates.
	 *
	 * @return bool True when auto-updates are on and not fully blocked.
	 */
	public static function translation_auto_updates_available(): bool {
		if ( self::translation_updates_fully_blocked() ) {
			return false;
		}

		$options = Options::get_options();
		if ( ! is_array( $options ) ) {
			return false;
		}

		return isset( $options['translation_auto_updates'] ) && 'on' === $options['translation_auto_updates'];
	}

	/**
	 * Enable or disable auto-updates for a translation locale.
	 *
	 * @param string $locale  Locale key such as `da_DK`.
	 * @param bool   $enabled True to enable auto-updates.
	 * @return array<int, mixed>|null Updated auto-update list or null on failure.
	 */
	public static function set_translation_auto_update( string $locale, bool $enabled ) {
		return self::update_option_list( 'auto_update_translations', $locale, $enabled );
	}

	/**
	 * Block or unblock a translation locale from updates.
	 *
	 * @param string $locale  Locale key such as `da_DK`.
	 * @param bool   $blocked True to block updates.
	 * @return array<int, mixed>|null Updated blocked list or null on failure.
	 */
	public static function set_translation_blocked( string $locale, bool $blocked ) {
		return self::update_option_list( 'blocked_translations', $locale, $blocked );
	}

	/**
	 * Take a _ separated field and convert to camelcase.
	 *
	 * @param string $field Field to convert to camelcase.
	 * @return string camelCased field.
	 */
	public static function to_camelcase( string $field ): string {
		return str_replace( '_', '', lcfirst( ucwords( $field, '_' ) ) );
	}

	/**
	 * Load the JavaScript translations for an enqueued admin script.
	 *
	 * The script must already be registered or enqueued. Translation files are read
	 * from the plugin languages directory.
	 *
	 * @param string $handle Script handle registered with wp_enqueue_script().
	 */
	public static function set_script_translations( string $handle ): void {
		wp_set_script_translations( $handle, 'updatebee', self::get_plugin_dir( 'languages' ) );
	}

	/**
	 * Get the plugin directory for a path.
	 *
	 * @param string $path The path to the file.
	 * @return string The new path.
	 */
	public static function get_plugin_dir( string $path = '' ): string {
		$dir = rtrim( plugin_dir_path( UPDATEBEE_FILE ), '/' );
		if ( ! empty( $path ) ) {
			$dir .= '/' . ltrim( $path, '/' );
		}

		return $dir;
	}

	/**
	 * Return a plugin URL path.
	 *
	 * @param string $path Path to the file.
	 * @return string URL to the file.
	 */
	public static function get_plugin_url( string $path = '' ): string {
		$dir = rtrim( plugin_dir_url( UPDATEBEE_FILE ), '/' );
		if ( ! empty( $path ) ) {
			$dir .= '/' . ltrim( $path, '/' );
		}

		return $dir;
	}

	/**
	 * Gets the highest priority for a filter.
	 *
	 * @since 1.0.0
	 *
	 * @param int $subtract The amount to subtract from the high priority.
	 * @return int Priority.
	 */
	public static function get_highest_priority( int $subtract = 0 ): int {
		$highest_priority = PHP_INT_MAX;
		$subtract         = absint( $subtract );
		if ( 0 === $subtract ) {
			--$highest_priority;
		} else {
			$highest_priority = absint( $highest_priority - $subtract );
		}

		return $highest_priority;
	}
}
