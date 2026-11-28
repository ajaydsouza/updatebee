<?php
/**
 * Tests for Functions helpers.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use ReflectionClass;
use UpdateBee\Functions;
use UpdateBee\Options;
use UpdateBee\Updates\Hide_Blocked_Updates;

/**
 * Functions test case.
 */
class FunctionsTest extends TestCase {

	/**
	 * Test camelCase conversion.
	 */
	public function test_to_camelcase_converts_underscore_fields() {
		$this->assertSame( 'majorUpdates', Functions::to_camelcase( 'major_updates' ) );
		$this->assertSame( 'dashboard', Functions::to_camelcase( 'dashboard' ) );
		$this->assertSame( 'autoUpdatePlugins', Functions::to_camelcase( 'auto_update_plugins' ) );
	}

	/**
	 * A forced refresh asks WordPress to check without deleting current offers first.
	 */
	public function test_forced_update_check_keeps_current_offers_until_replaced(): void {
		$calls = array();
		MonkeyFunctions\when( 'wp_clean_update_cache' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'clean' );
			}
		);
		MonkeyFunctions\when( 'wp_version_check' )->alias(
			static function ( $extra_stats, $force_check ) use ( &$calls ) {
				$calls[] = array( 'version', $extra_stats, $force_check );
			}
		);
		MonkeyFunctions\when( 'wp_update_plugins' )->alias(
			static function ( $extra_stats ) use ( &$calls ) {
				$calls[] = array( 'plugins', $extra_stats );
			}
		);
		MonkeyFunctions\when( 'wp_update_themes' )->alias(
			static function ( $extra_stats ) use ( &$calls ) {
				$calls[] = array( 'themes', $extra_stats );
			}
		);

		Functions::clear_update_cache( true );

		$this->assertSame(
			array(
				array( 'version', array(), true ),
				array( 'plugins', array( 'updatebee' => 1 ) ),
				array( 'themes', array( 'updatebee' => 1 ) ),
			),
			$calls
		);
	}

	/**
	 * A timed-out forced check writes the stored plugin transient back, including blocked offers.
	 */
	public function test_forced_update_check_timeout_keeps_blocked_plugin_offer(): void {
		$stored = array(
			'update_plugins' => (object) array(
				'last_checked' => 42,
				'response'     => array(
					'akismet/akismet.php' => (object) array( 'new_version' => '5.1' ),
					'hello.php'           => (object) array( 'new_version' => '1.8' ),
				),
			),
		);
		$hide   = $this->prepare_blocked_plugin_storage( array( 'akismet' ) );

		MonkeyFunctions\when( 'get_site_transient' )->alias(
			static function ( $key ) use ( &$stored, $hide ) {
				if ( ! isset( $stored[ $key ] ) || ! is_object( $stored[ $key ] ) ) {
					return false;
				}

				if ( 'update_plugins' === $key ) {
					return $hide->filter_plugins( $stored[ $key ] );
				}

				return $stored[ $key ];
			}
		);
		MonkeyFunctions\when( 'set_site_transient' )->alias(
			static function ( $key, $value ) use ( &$stored ) {
				$stored[ $key ] = $value;
				return true;
			}
		);
		MonkeyFunctions\when( 'wp_version_check' )->justReturn( null );
		MonkeyFunctions\when( 'wp_update_themes' )->justReturn( null );
		MonkeyFunctions\when( 'wp_update_plugins' )->alias(
			static function () {
				$current = get_site_transient( 'update_plugins' );
				if ( ! is_object( $current ) ) {
					$current = new \stdClass();
				}

				$current->last_checked = 99;
				set_site_transient( 'update_plugins', $current );
			}
		);

		Functions::clear_update_cache( true );

		$this->assertIsObject( $stored['update_plugins'] );
		$this->assertArrayHasKey( 'akismet/akismet.php', $stored['update_plugins']->response );
		$this->assertArrayHasKey( 'hello.php', $stored['update_plugins']->response );
		$this->assertSame( 99, $stored['update_plugins']->last_checked );

		$visible = get_site_transient( 'update_plugins' );
		$this->assertIsObject( $visible );
		$this->assertArrayNotHasKey( 'akismet/akismet.php', $visible->response );
		$this->assertArrayHasKey( 'hello.php', $visible->response );
	}

	/**
	 * Refresh deletes the stored lists before the directory check and passes no extra stats.
	 */
	public function test_refresh_update_lists_deletes_before_checking(): void {
		$calls = array();
		$this->stub_refresh_request_filters();
		MonkeyFunctions\when( 'wp_clean_update_cache' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'clean' );
			}
		);
		MonkeyFunctions\when( 'wp_update_plugins' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'plugins', func_get_args() );
			}
		);
		MonkeyFunctions\when( 'wp_update_themes' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'themes', func_get_args() );
			}
		);
		MonkeyFunctions\when( 'wp_version_check' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'version', func_get_args() );
			}
		);
		$this->stub_stored_directory_lists( false );

		Functions::refresh_update_lists();

		$this->assertSame(
			array(
				array( 'clean' ),
				array( 'plugins', array() ),
				array( 'themes', array() ),
				array( 'version', array() ),
			),
			$calls
		);
	}

	/**
	 * Other updaters are unhooked while the directory check runs, then restored.
	 */
	public function test_refresh_update_lists_restores_update_save_hooks(): void {
		$plugins_hook = 'pre_set_site_transient_update_plugins';
		$themes_hook  = 'pre_set_site_transient_update_themes';
		$plugins      = new \stdClass();
		$themes       = new \stdClass();
		$this->set_saved_update_filter( $plugins_hook, $plugins );
		$this->set_saved_update_filter( $themes_hook, $themes );

		$seen_plugins = 'missing';
		$seen_themes  = 'missing';
		$this->stub_refresh_request_filters();
		MonkeyFunctions\when( 'wp_clean_update_cache' )->justReturn( null );
		MonkeyFunctions\when( 'wp_version_check' )->justReturn( null );
		MonkeyFunctions\when( 'wp_update_plugins' )->alias(
			static function () use ( &$seen_plugins, $plugins_hook ) {
				$seen_plugins = $GLOBALS['wp_filter'][ $plugins_hook ] ?? null;
			}
		);
		MonkeyFunctions\when( 'wp_update_themes' )->alias(
			static function () use ( &$seen_themes, $themes_hook ) {
				$seen_themes = $GLOBALS['wp_filter'][ $themes_hook ] ?? null;
			}
		);
		$this->stub_stored_directory_lists( false );

		Functions::refresh_update_lists();

		$this->assertNull( $seen_plugins );
		$this->assertNull( $seen_themes );
		$this->assertSame( $plugins, $GLOBALS['wp_filter'][ $plugins_hook ] );
		$this->assertSame( $themes, $GLOBALS['wp_filter'][ $themes_hook ] );

		unset( $GLOBALS['wp_filter'][ $plugins_hook ], $GLOBALS['wp_filter'][ $themes_hook ] );
	}

	/**
	 * Directory requests get 30 seconds. Other hosts keep the timeout they were given.
	 */
	public function test_refresh_update_lists_extends_directory_timeout(): void {
		$callback = null;
		MonkeyFunctions\when( 'add_filter' )->alias(
			static function ( $hook, $filter_callback ) use ( &$callback ) {
				if ( 'http_request_args' === $hook ) {
					$callback = $filter_callback;
				}
			}
		);
		MonkeyFunctions\when( 'remove_filter' )->justReturn( true );
		MonkeyFunctions\when( 'wp_clean_update_cache' )->justReturn( null );
		MonkeyFunctions\when( 'wp_update_plugins' )->justReturn( null );
		MonkeyFunctions\when( 'wp_update_themes' )->justReturn( null );
		MonkeyFunctions\when( 'wp_version_check' )->justReturn( null );
		$this->stub_stored_directory_lists( false );

		Functions::refresh_update_lists();

		$this->assertIsCallable( $callback );
		$directory = $callback( array( 'timeout' => 3 ), 'https://api.wordpress.org/plugins/update-check/1.1/' );
		$other     = $callback( array( 'timeout' => 3 ), 'https://example.com/' );

		$this->assertSame( 30, $directory['timeout'] );
		$this->assertSame( 3, $other['timeout'] );
	}

	/**
	 * Refresh reports success only when both stored lists have directory arrays.
	 *
	 * An external object cache is the only copy while it is in use. A miss does
	 * not fall back to a site option.
	 */
	public function test_refresh_update_lists_requires_stored_directory_lists(): void {
		$this->stub_refresh_request_filters();
		MonkeyFunctions\when( 'wp_clean_update_cache' )->justReturn( null );
		MonkeyFunctions\when( 'wp_update_plugins' )->justReturn( null );
		MonkeyFunctions\when( 'wp_update_themes' )->justReturn( null );
		MonkeyFunctions\when( 'wp_version_check' )->justReturn( null );

		$use_cache    = false;
		$cache_miss   = false;
		$option_reads = 0;
		MonkeyFunctions\when( 'wp_using_ext_object_cache' )->alias(
			static function () use ( &$use_cache ) {
				return $use_cache;
			}
		);
		MonkeyFunctions\when( 'wp_cache_get' )->alias(
			static function ( $key ) use ( &$cache_miss ) {
				if ( $cache_miss ) {
					return false;
				}

				if ( 'update_plugins' === $key || 'update_themes' === $key ) {
					return (object) array(
						'checked'   => array( 'item' => '1.0' ),
						'no_update' => array(),
					);
				}

				return false;
			}
		);
		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key ) use ( &$option_reads ) {
				++$option_reads;
				if ( '_site_transient_update_plugins' === $key ) {
					return (object) array(
						'checked'   => array( 'akismet/akismet.php' => '5.3' ),
						'no_update' => array(),
					);
				}

				return (object) array(
					'last_checked' => 1,
				);
			}
		);

		$this->assertFalse( Functions::refresh_update_lists() );

		$use_cache    = true;
		$option_reads = 0;

		$this->assertTrue( Functions::refresh_update_lists() );
		$this->assertSame( 0, $option_reads );

		$cache_miss = true;

		$this->assertFalse( Functions::refresh_update_lists() );
		$this->assertSame( 0, $option_reads );
	}

	/**
	 * Test settings URL query args on a single site.
	 */
	public function test_get_settings_url_adds_tab_query_args() {
		MonkeyFunctions\when( 'is_plugin_active_for_network' )->justReturn( false );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'is_network_admin' )->justReturn( false );
		MonkeyFunctions\when( 'admin_url' )->alias(
			static function ( $path ) {
				return 'https://example.com/wp-admin/' . ltrim( $path, '/' );
			}
		);
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				return $url . '&' . http_build_query( $args );
			}
		);
		MonkeyFunctions\when( 'plugin_basename' )->alias(
			static function ( $file ) {
				return basename( dirname( $file ) ) . '/' . basename( $file );
			}
		);

		$url = Functions::get_settings_url( 'dashboard', 'status' );

		$this->assertStringContainsString( 'page=updatebee', $url );
		$this->assertStringContainsString( 'tab=dashboard', $url );
		$this->assertStringContainsString( 'subtab=status', $url );
	}

	/**
	 * Test settings URL uses network admin when the plugin is network-active.
	 */
	public function test_get_settings_url_uses_network_admin_when_network_active() {
		MonkeyFunctions\when( 'is_plugin_active_for_network' )->justReturn( true );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( true );
		MonkeyFunctions\when( 'is_network_admin' )->justReturn( false );
		MonkeyFunctions\when( 'plugin_basename' )->alias(
			static function ( $file ) {
				return basename( dirname( $file ) ) . '/' . basename( $file );
			}
		);
		MonkeyFunctions\when( 'admin_url' )->alias(
			static function ( $path ) {
				return 'https://example.com/wp-admin/' . ltrim( $path, '/' );
			}
		);
		MonkeyFunctions\when( 'network_admin_url' )->alias(
			static function ( $path ) {
				return 'https://example.com/wp-admin/network/' . ltrim( $path, '/' );
			}
		);
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				return $url . '&' . http_build_query( $args );
			}
		);

		$url = Functions::get_settings_url( 'dashboard' );

		$this->assertStringContainsString( 'wp-admin/network/settings.php?page=updatebee', $url );
		$this->assertStringContainsString( 'tab=dashboard', $url );
	}

	/**
	 * Script translations are loaded from the plugin languages directory.
	 */
	public function test_set_script_translations_uses_plugin_languages_directory() {
		MonkeyFunctions\when( 'plugin_dir_path' )->justReturn( '/var/www/wp-content/plugins/updatebee/' );
		MonkeyFunctions\expect( 'wp_set_script_translations' )
			->once()
			->with( 'updatebee-dashboard', 'updatebee', '/var/www/wp-content/plugins/updatebee/languages' );

		Functions::set_script_translations( 'updatebee-dashboard' );

		$this->assertTrue( true );
	}

	/**
	 * Clear the hide-updates singleton so later tests see the filter again.
	 */
	protected function tearDown(): void {
		$this->reset_hide_blocked_updates();
		parent::tearDown();
	}

	/**
	 * Store blocked plugin slugs and return the hide-updates filter.
	 *
	 * @param array<int, string> $blocked_plugins Blocked plugin directory names.
	 * @return Hide_Blocked_Updates
	 */
	private function prepare_blocked_plugin_storage( array $blocked_plugins ): Hide_Blocked_Updates {
		$this->reset_hide_blocked_updates();
		$site_options = array(
			'updatebee_options' => array(
				'blocked_plugins' => $blocked_plugins,
			),
		);

		MonkeyFunctions\when( 'add_filter' )->justReturn( true );
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_parse_args' )->alias(
			static function ( $args, $defaults ) {
				if ( ! is_array( $args ) ) {
					$args = array();
				}
				if ( ! is_array( $defaults ) ) {
					$defaults = array();
				}
				return array_merge( $defaults, $args );
			}
		);
		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key, $default_value = false ) use ( $site_options ) {
				return array_key_exists( $key, $site_options ) ? $site_options[ $key ] : $default_value;
			}
		);

		return Hide_Blocked_Updates::get_instance();
	}

	/**
	 * Install one updater hook for the refresh test.
	 *
	 * @param string $hook     Update save hook.
	 * @param object $callback Stand-in for the hooked updater.
	 */
	private function set_saved_update_filter( string $hook, object $callback ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double for an updater hooked to the transient save.
		$GLOBALS['wp_filter'][ $hook ] = $callback;
	}

	/**
	 * Ignore the directory timeout filter. These tests call the callback themselves.
	 */
	private function stub_refresh_request_filters(): void {
		MonkeyFunctions\when( 'add_filter' )->justReturn( true );
		MonkeyFunctions\when( 'remove_filter' )->justReturn( true );
	}

	/**
	 * Stored lists for a refresh that does not assert their contents.
	 *
	 * @param bool $use_cache Whether the object cache is in use.
	 */
	private function stub_stored_directory_lists( bool $use_cache ): void {
		MonkeyFunctions\when( 'wp_using_ext_object_cache' )->justReturn( $use_cache );
		MonkeyFunctions\when( 'wp_cache_get' )->justReturn( false );
		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key ) {
				if ( '_site_transient_update_plugins' === $key || '_site_transient_update_themes' === $key ) {
					return (object) array(
						'checked'   => array( 'item' => '1.0' ),
						'no_update' => array(),
					);
				}

				return false;
			}
		);
	}

	/**
	 * Clear the singleton and the suspend flag.
	 */
	private function reset_hide_blocked_updates(): void {
		$reflection = new ReflectionClass( Hide_Blocked_Updates::class );

		$instance = $reflection->getProperty( 'instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, null );

		$suspended = $reflection->getProperty( 'suspended' );
		$suspended->setAccessible( true );
		$suspended->setValue( null, false );

		Options::flush_cache();
	}
}
