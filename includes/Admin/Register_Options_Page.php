<?php
/**
 * Register the plugin settings page.
 *
 * @package updatebee
 */

namespace UpdateBee\Admin;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Admin\Templates\Init;
use UpdateBee\Functions;

/**
 * Register the admin menu option page for the plugin.
 */
class Register_Options_Page {

	/**
	 * Class runner.
	 */
	public function run(): void {
		add_action( 'admin_post_updatebee_save_automatic_updater_override', array( Settings_Page::class, 'save_automatic_updater_override' ) );

		if ( Functions::is_multisite() ) {
			add_action( 'network_admin_menu', array( $this, 'register_admin_menu' ) );
		} else {
			add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
		}

		add_filter( 'parent_file', array( $this, 'filter_parent_file' ) );
		add_filter( 'submenu_file', array( $this, 'filter_submenu_file' ) );
		add_action( 'admin_init', array( Settings_Page::class, 'maybe_redirect_branding_tab' ) );

		$tab_init = new Init();
		$tab_init->run();
	}

	/**
	 * Initialize the sub menu.
	 */
	public function register_admin_menu(): void {
		$pagename     = Functions::is_multisite() ? 'settings.php' : 'tools.php';
		$capabilities = Functions::is_multisite() ? 'manage_network' : 'manage_options';

		/**
		 * Filter: Change capability types for managing options.
		 *
		 * @since 1.0.0
		 *
		 * @param string $capabilities Capabilities to manage options.
		 */
		$capabilities = apply_filters( 'updatebee_manage_options_capabilities', $capabilities );

		add_submenu_page(
			$pagename,
			Functions::get_plugin_title(),
			Functions::get_plugin_menu_name(),
			$capabilities,
			'updatebee',
			array( Settings_Page::class, 'settings_page' )
		);

		global $submenu;
		if ( is_array( $submenu ) ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The page hook stays updatebee. The visible link follows the default screen.
			$submenu = self::apply_default_screen_slug( $submenu, $pagename );
		}
	}

	/**
	 * Slug stored for the Automatic Updates menu item.
	 *
	 * Registration stays on updatebee. When Upcoming is the default screen, the
	 * visible link uses the same relative URL as the Upcoming shortcut.
	 *
	 * @return string Menu slug.
	 */
	public static function admin_menu_slug(): string {
		if ( 'upcoming' !== Feature_Visibility::get_default_tab() ) {
			return 'updatebee';
		}

		return Upcoming_Menu::menu_slug();
	}

	/**
	 * Parent file for the Automatic Updates menu item.
	 *
	 * @return string settings.php on a network, otherwise tools.php.
	 */
	public static function menu_parent(): string {
		return Functions::is_multisite() ? 'settings.php' : 'tools.php';
	}

	/**
	 * Point the registered Automatic Updates item at the default screen.
	 *
	 * @param array<string, mixed> $submenu     Admin submenu rows.
	 * @param string               $parent_file Parent file.
	 * @return array<string, mixed> Submenu rows.
	 */
	public static function apply_default_screen_slug( array $submenu, string $parent_file ): array {
		$slug = self::admin_menu_slug();
		if ( 'updatebee' === $slug || ! isset( $submenu[ $parent_file ] ) || ! is_array( $submenu[ $parent_file ] ) ) {
			return $submenu;
		}

		foreach ( $submenu[ $parent_file ] as $index => $item ) {
			if ( ! is_array( $item ) || ! isset( $item[2] ) || 'updatebee' !== $item[2] ) {
				continue;
			}

			$submenu[ $parent_file ][ $index ][2] = $slug;
			break;
		}

		return $submenu;
	}

	/**
	 * Keep Settings or Tools open while the menu points at Upcoming.
	 *
	 * @param mixed $parent_file Parent menu file.
	 * @return mixed Parent file.
	 */
	public function filter_parent_file( $parent_file ) {
		return self::parent_file_for_page( $parent_file, self::requested_page() );
	}

	/**
	 * Mark Automatic Updates current on every UpdateBee screen.
	 *
	 * @param mixed $submenu_file Submenu file.
	 * @return mixed Submenu file.
	 */
	public function filter_submenu_file( $submenu_file ) {
		return self::submenu_file_for_page( $submenu_file, self::requested_page() );
	}

	/**
	 * Parent file for one admin request.
	 *
	 * @param mixed  $parent_file Parent menu file.
	 * @param string $page        Requested page query value.
	 * @return mixed Parent file.
	 */
	public static function parent_file_for_page( $parent_file, string $page ) {
		if ( ! self::menu_targets_upcoming( $page ) ) {
			return $parent_file;
		}

		return self::menu_parent();
	}

	/**
	 * Submenu file for one admin request.
	 *
	 * @param mixed  $submenu_file Submenu file.
	 * @param string $page         Requested page query value.
	 * @return mixed Submenu file.
	 */
	public static function submenu_file_for_page( $submenu_file, string $page ) {
		if ( ! self::menu_targets_upcoming( $page ) ) {
			return $submenu_file;
		}

		return self::admin_menu_slug();
	}

	/**
	 * Whether this request should highlight the Upcoming menu link.
	 *
	 * @param string $page Requested page query value.
	 * @return bool True when Upcoming is the default and this is an UpdateBee screen.
	 */
	private static function menu_targets_upcoming( string $page ): bool {
		return 'upcoming' === Feature_Visibility::get_default_tab() && 'updatebee' === sanitize_key( $page );
	}

	/**
	 * Page query value for the current admin request.
	 *
	 * @return string Page slug, or an empty string when the request has none.
	 */
	private static function requested_page(): string {
		$page = filter_input( INPUT_GET, 'page', FILTER_DEFAULT );

		return is_string( $page ) ? sanitize_key( $page ) : '';
	}
}
