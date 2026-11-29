<?php
/**
 * Tests for the Automatic Updates admin menu target.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use UpdateBee\Admin\Register_Options_Page;
use UpdateBee\Options;

/**
 * Register_Options_Page menu target test case.
 */
class RegisterOptionsPageTest extends TestCase {

	/**
	 * Reset option and menu state after each test.
	 */
	protected function tearDown(): void {
		Options::flush_cache();
		unset( $GLOBALS['submenu'] );
		parent::tearDown();
	}

	/**
	 * The registered page slug stays updatebee, and the visible link stays there too.
	 */
	public function test_dashboard_default_keeps_the_menu_slug(): void {
		$this->stub_menu_environment( false, 'dashboard' );
		$registered = $this->capture_registered_slug();

		( new Register_Options_Page() )->register_admin_menu();

		$this->assertSame( 'updatebee', $registered() );
		$this->assertSame( 'updatebee', $GLOBALS['submenu']['tools.php'][0][2] );
		$this->assertSame( 'updatebee', Register_Options_Page::admin_menu_slug() );
	}

	/**
	 * Upcoming as the default screen rewrites the visible menu link.
	 */
	public function test_upcoming_default_points_the_menu_at_upcoming(): void {
		$this->stub_menu_environment( false, 'upcoming' );
		$registered = $this->capture_registered_slug();

		( new Register_Options_Page() )->register_admin_menu();

		$this->assertSame( 'updatebee', $registered() );
		$this->assertSame(
			'tools.php?page=updatebee&amp;tab=upcoming',
			$GLOBALS['submenu']['tools.php'][0][2]
		);
		$this->assertSame(
			'tools.php?page=updatebee&amp;tab=upcoming',
			Register_Options_Page::admin_menu_slug()
		);
	}

	/**
	 * A network install uses the Settings parent and the network Upcoming URL.
	 */
	public function test_network_upcoming_default_uses_the_settings_parent(): void {
		$this->stub_menu_environment( true, 'upcoming' );

		$this->assertSame( 'settings.php', Register_Options_Page::menu_parent() );
		$this->assertSame(
			'settings.php?page=updatebee&amp;tab=upcoming',
			Register_Options_Page::admin_menu_slug()
		);
		$this->assertSame(
			'settings.php',
			Register_Options_Page::parent_file_for_page( '', 'updatebee' )
		);
	}

	/**
	 * UpdateBee screens highlight the rewritten link. Other screens are left alone.
	 */
	public function test_submenu_file_follows_upcoming_only_on_updatebee_screens(): void {
		$this->stub_menu_environment( false, 'upcoming' );

		$this->assertSame(
			'tools.php?page=updatebee&amp;tab=upcoming',
			Register_Options_Page::submenu_file_for_page( 'plugins.php', 'updatebee' )
		);
		$this->assertSame(
			'tools.php',
			Register_Options_Page::parent_file_for_page( 'index.php', 'updatebee' )
		);
		$this->assertSame(
			'plugins.php',
			Register_Options_Page::submenu_file_for_page( 'plugins.php', 'plugins' )
		);
		$this->assertSame(
			'index.php',
			Register_Options_Page::parent_file_for_page( 'index.php', 'plugins' )
		);

		Options::flush_cache();
		$this->stub_menu_environment( false, 'dashboard' );

		$this->assertSame(
			'plugins.php',
			Register_Options_Page::submenu_file_for_page( 'plugins.php', 'updatebee' )
		);
		$this->assertSame(
			'index.php',
			Register_Options_Page::parent_file_for_page( 'index.php', 'updatebee' )
		);
	}

	/**
	 * Stub the reads used to build the admin menu link.
	 *
	 * @param bool   $is_multisite   Whether the site is a network.
	 * @param string $default_screen Saved default screen.
	 */
	private function stub_menu_environment( bool $is_multisite, string $default_screen ): void {
		Options::flush_cache();
		MonkeyFunctions\when( 'is_multisite' )->justReturn( $is_multisite );
		MonkeyFunctions\when( 'is_plugin_active_for_network' )->justReturn( $is_multisite );
		MonkeyFunctions\when( 'is_network_admin' )->justReturn( $is_multisite );
		MonkeyFunctions\when( 'plugin_basename' )->justReturn( 'updatebee/updatebee.php' );
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		MonkeyFunctions\when( 'wp_parse_args' )->alias(
			static function ( $args, $defaults ) {
				return array_merge( $defaults, is_array( $args ) ? $args : array() );
			}
		);
		MonkeyFunctions\when( 'get_site_option' )->justReturn(
			array(
				'default_screen' => $default_screen,
			)
		);
		MonkeyFunctions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
			}
		);
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'esc_url_raw' )->returnArg( 1 );
		MonkeyFunctions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				return $url . '&' . http_build_query( $args );
			}
		);
		MonkeyFunctions\when( 'admin_url' )->alias(
			static function ( $path = '' ) {
				return 'https://example.com/wp-admin/' . ltrim( (string) $path, '/' );
			}
		);
		MonkeyFunctions\when( 'network_admin_url' )->alias(
			static function ( $path = '' ) {
				return 'https://example.com/wp-admin/network/' . ltrim( (string) $path, '/' );
			}
		);
	}

	/**
	 * Record the slug passed to add_submenu_page() and seed the submenu row.
	 *
	 * @return callable Registered slug reader.
	 */
	private function capture_registered_slug(): callable {
		$registered = '';
		MonkeyFunctions\when( 'add_submenu_page' )->alias(
			static function ( $parent_file, $page_title, $menu_title, $capability, $slug ) use ( &$registered ) {
				unset( $page_title );
				$registered = (string) $slug;
				if ( ! isset( $GLOBALS['submenu'] ) || ! is_array( $GLOBALS['submenu'] ) ) {
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Seeds the menu row the registrar rewrites.
					$GLOBALS['submenu'] = array();
				}
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Seeds the menu row the registrar rewrites.
				$GLOBALS['submenu'][ $parent_file ][] = array( $menu_title, $capability, $slug, $menu_title );

				return 'settings_page_updatebee';
			}
		);

		return static function () use ( &$registered ): string {
			return $registered;
		};
	}
}
