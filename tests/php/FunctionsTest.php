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
