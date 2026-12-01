<?php
/**
 * Tests for delayed automatic updates.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use ReflectionClass;
use UpdateBee\Options;
use UpdateBee\Updates\Delay_Updates;

/**
 * Delay_Updates test case.
 */
class DelayUpdatesTest extends TestCase {

	/**
	 * In-memory site options.
	 *
	 * @var array<string, mixed>
	 */
	private array $site_options = array();

	/**
	 * Define WP_PLUGIN_DIR before each test.
	 */
	protected function setUp(): void {
		parent::setUp();

		unset( $GLOBALS['wpdb'] );

		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', ABSPATH . 'wp-content/plugins' );
		}
	}

	/**
	 * Reset singleton and options cache after each test.
	 */
	protected function tearDown(): void {
		Options::flush_cache();
		$this->reset_delay_singleton();
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/**
	 * Clear the Delay_Updates singleton.
	 */
	private function reset_delay_singleton(): void {
		$reflection = new ReflectionClass( Delay_Updates::class );
		$property   = $reflection->getProperty( 'instance' );
		$property->setValue( null, null );

		$skip = $reflection->getProperty( 'skip_delay' );
		$skip->setValue( null, false );
	}

	/**
	 * Stub WordPress helpers used by Options and Delay_Updates.
	 */
	private function stub_helpers(): void {
		MonkeyFunctions\when( 'add_filter' )->justReturn( true );
		MonkeyFunctions\when( 'add_action' )->justReturn( true );
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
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
		MonkeyFunctions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);
		MonkeyFunctions\when( 'get_site_option' )->alias(
			function ( $key, $default_value = false ) {
				return array_key_exists( $key, $this->site_options ) ? $this->site_options[ $key ] : $default_value;
			}
		);
		MonkeyFunctions\when( 'update_site_option' )->alias(
			function ( $key, $value ) {
				$this->site_options[ $key ] = $value;
				return true;
			}
		);
		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );
	}

	/**
	 * Stub helpers used when an upgrade notice is matched during a delay check.
	 */
	private function stub_keyword_helpers(): void {
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_strip_all_tags' )->alias(
			static function ( $text ) {
				if ( ! is_string( $text ) ) {
					return '';
				}

				return (string) preg_replace( '/<[^>]*>/', '', $text );
			}
		);
	}

	/**
	 * Set up a minimal WPDB mock for delayed log inserts.
	 *
	 * @return object WPDB mock.
	 */
	private function setup_log_insert_mocks(): object {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test mock.
		$GLOBALS['wpdb'] = new class() {
			/**
			 * WPDB base prefix.
			 *
			 * @var string
			 */
			public $base_prefix = 'wp_';

			/**
			 * Recorded insert calls.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public $insert_calls = array();

			/**
			 * Mock get_var.
			 *
			 * @param string $query Query.
			 * @return null
			 */
			public function get_var( $query ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
				return null;
			}

			/**
			 * Mock get_row.
			 *
			 * @param string $query Query.
			 * @return null
			 */
			public function get_row( $query ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
				return null;
			}

			/**
			 * Mock prepare.
			 *
			 * @param string $query Query.
			 * @param mixed  ...$args Arguments.
			 * @return string
			 */
			public function prepare( $query, ...$args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
				return $query;
			}

			/**
			 * Mock insert.
			 *
			 * @param string               $table   Table.
			 * @param array<string, mixed> $data    Data.
			 * @param array<string, mixed> $formats Formats.
			 */
			public function insert( $table, $data, $formats ) {
				$this->insert_calls[] = array( $table, $data, $formats );
			}
		};

		MonkeyFunctions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
		MonkeyFunctions\when( 'wp_date' )->alias(
			static function ( $format, $timestamp ) {
				return gmdate( $format, (int) $timestamp );
			}
		);
		MonkeyFunctions\when( 'get_option' )->justReturn( 'Y-m-d' );
		MonkeyFunctions\when( 'get_plugin_data' )->justReturn(
			array(
				'Name'    => 'Hello Dolly',
				'Version' => '1.0.0',
			)
		);
		MonkeyFunctions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) {
				if ( 'updatebee_allow_log_insert' === $hook ) {
					return true;
				}
				return $value;
			}
		);
		MonkeyFunctions\when( 'do_action' )->justReturn( null );

		return $GLOBALS['wpdb'];
	}

	/**
	 * Return a Delay_Updates instance with default stubs.
	 *
	 * @param array<string, mixed> $options Stored updatebee_options values.
	 * @return Delay_Updates
	 */
	private function get_delay_updates( array $options = array() ): Delay_Updates {
		$this->stub_helpers();
		$this->site_options['updatebee_options'] = $options;

		return Delay_Updates::get_instance();
	}

	/**
	 * Delay of zero never vetoes an auto-update.
	 */
	public function test_delay_zero_never_vetoes(): void {
		$delay = $this->get_delay_updates( array( 'delay_updates' => 0 ) );
		$item  = (object) array(
			'plugin' => 'hello.php',
		);

		$this->site_options[ Delay_Updates::PLUGIN_OPTION ] = array(
			'hello.php' => array(
				'version' => '1.0.1',
				'time'    => time(),
			),
		);

		$this->assertTrue( $delay->auto_update_plugin( true, $item ) );
		$this->assertTrue( $delay->auto_update_theme( true, (object) array( 'theme' => 'twentytwentyfour' ) ) );
	}

	/**
	 * A plugin still inside the delay window is not auto-updated.
	 */
	public function test_plugin_within_window_is_vetoed(): void {
		$delay = $this->get_delay_updates( array( 'delay_updates' => 2 ) );
		$wpdb  = $this->setup_log_insert_mocks();
		$item  = (object) array(
			'plugin'      => 'hello.php',
			'new_version' => '1.0.1',
		);

		$this->site_options[ Delay_Updates::PLUGIN_OPTION ] = array(
			'hello.php' => array(
				'version' => '1.0.1',
				'time'    => time(),
			),
		);

		$this->assertFalse( $delay->auto_update_plugin( true, $item ) );
		$this->assertCount( 1, $wpdb->insert_calls );
		$this->assertSame( 'delayed', $wpdb->insert_calls[0][1]['update_status'] );
	}

	/**
	 * A theme still inside the delay window is not auto-updated.
	 */
	public function test_theme_within_window_is_vetoed(): void {
		$delay = $this->get_delay_updates( array( 'delay_updates' => 2 ) );
		$wpdb  = $this->setup_log_insert_mocks();
		MonkeyFunctions\when( 'wp_get_theme' )->justReturn(
			new class() {
				/**
				 * Get a theme attribute.
				 *
				 * @param string $key Attribute key.
				 * @return string
				 */
				public function get( $key ) {
					return 'Version' === $key ? '1.0.0' : 'Twenty Twenty-Four';
				}
			}
		);
		$item = (object) array(
			'theme'       => 'twentytwentyfour',
			'new_version' => '1.0.1',
		);

		$this->site_options[ Delay_Updates::THEME_OPTION ] = array(
			'twentytwentyfour' => array(
				'version' => '1.0.1',
				'time'    => time(),
			),
		);

		$this->assertFalse( $delay->auto_update_theme( true, $item ) );
		$this->assertCount( 1, $wpdb->insert_calls );
		$this->assertSame( 'delayed', $wpdb->insert_calls[0][1]['update_status'] );
	}

	/**
	 * A force-update skip lets a plugin inside the delay window update without a delayed log.
	 */
	public function test_skip_for_request_updates_plugin_within_window_without_log(): void {
		$delay = $this->get_delay_updates( array( 'delay_updates' => 2 ) );
		$wpdb  = $this->setup_log_insert_mocks();
		Delay_Updates::skip_for_request();
		$item = (object) array(
			'plugin'      => 'hello.php',
			'new_version' => '1.0.1',
		);

		$this->site_options[ Delay_Updates::PLUGIN_OPTION ] = array(
			'hello.php' => array(
				'version' => '1.0.1',
				'time'    => time(),
			),
		);

		$this->assertTrue( $delay->auto_update_plugin( true, $item ) );
		$this->assertCount( 0, $wpdb->insert_calls );

		$this->reset_delay_singleton();

		$this->assertFalse( $delay->auto_update_plugin( true, $item ) );
		$this->assertCount( 1, $wpdb->insert_calls );
	}

	/**
	 * A force-update skip lets a theme inside the delay window update without a delayed log.
	 */
	public function test_skip_for_request_updates_theme_within_window_without_log(): void {
		$delay = $this->get_delay_updates( array( 'delay_updates' => 2 ) );
		$wpdb  = $this->setup_log_insert_mocks();
		Delay_Updates::skip_for_request();
		MonkeyFunctions\when( 'wp_get_theme' )->justReturn(
			new class() {
				/**
				 * Get a theme attribute.
				 *
				 * @param string $key Attribute key.
				 * @return string
				 */
				public function get( $key ) {
					return 'Version' === $key ? '1.0.0' : 'Twenty Twenty-Four';
				}
			}
		);
		$item = (object) array(
			'theme'       => 'twentytwentyfour',
			'new_version' => '1.0.1',
		);

		$this->site_options[ Delay_Updates::THEME_OPTION ] = array(
			'twentytwentyfour' => array(
				'version' => '1.0.1',
				'time'    => time(),
			),
		);

		$this->assertTrue( $delay->auto_update_theme( true, $item ) );
		$this->assertCount( 0, $wpdb->insert_calls );
	}

	/**
	 * A matching upgrade notice skips the plugin delay and is not logged as delayed.
	 */
	public function test_plugin_keyword_match_skips_delay_without_log(): void {
		$delay = $this->get_delay_updates(
			array(
				'delay_updates'                   => 2,
				'upgrade_notice_keywords'         => 'security',
				'upgrade_notice_keywords_enabled' => true,
			)
		);
		$wpdb  = $this->setup_log_insert_mocks();
		$this->stub_keyword_helpers();
		$item = (object) array(
			'plugin'         => 'hello.php',
			'new_version'    => '1.0.1',
			'upgrade_notice' => 'This is a security release.',
		);

		$this->site_options[ Delay_Updates::PLUGIN_OPTION ] = array(
			'hello.php' => array(
				'version' => '1.0.1',
				'time'    => time(),
			),
		);

		$this->assertTrue( $delay->auto_update_plugin( true, $item ) );
		$this->assertCount( 0, $wpdb->insert_calls );
		$this->assertArrayHasKey( 'hello.php', $this->site_options[ Delay_Updates::PLUGIN_OPTION ] );
	}

	/**
	 * A matching upgrade notice skips the theme delay and is not logged as delayed.
	 */
	public function test_theme_keyword_match_skips_delay_without_log(): void {
		$delay = $this->get_delay_updates(
			array(
				'delay_updates'                   => 2,
				'upgrade_notice_keywords'         => 'security',
				'upgrade_notice_keywords_enabled' => true,
			)
		);
		$wpdb  = $this->setup_log_insert_mocks();
		$this->stub_keyword_helpers();
		$item = (object) array(
			'theme'          => 'twentytwentyfour',
			'new_version'    => '1.0.1',
			'upgrade_notice' => 'Security release.',
		);

		$this->site_options[ Delay_Updates::THEME_OPTION ] = array(
			'twentytwentyfour' => array(
				'version' => '1.0.1',
				'time'    => time(),
			),
		);

		$this->assertTrue( $delay->auto_update_theme( true, $item ) );
		$this->assertCount( 0, $wpdb->insert_calls );
	}

	/**
	 * WordPress Site Health fake plugin/theme items are not vetoed.
	 */
	public function test_site_health_fakes_are_not_vetoed(): void {
		$delay = $this->get_delay_updates( array( 'delay_updates' => 2 ) );

		$this->site_options[ Delay_Updates::PLUGIN_OPTION ] = array(
			'a-fake-plugin/a-fake-plugin.php' => array(
				'version' => '1.0.1',
				'time'    => time(),
			),
		);
		$this->site_options[ Delay_Updates::THEME_OPTION ]  = array(
			'a-fake-theme' => array(
				'version' => '1.0.1',
				'time'    => time(),
			),
		);

		$plugin = (object) array(
			'plugin' => 'a-fake-plugin/a-fake-plugin.php',
		);
		$theme  = (object) array(
			'theme' => 'a-fake-theme',
		);

		$this->assertTrue( $delay->auto_update_plugin( true, $plugin ) );
		$this->assertTrue( $delay->auto_update_theme( true, $theme ) );
	}

	/**
	 * A newer version resets the first-seen stamp.
	 */
	public function test_newer_version_resets_stamp(): void {
		$delay = $this->get_delay_updates();

		$this->site_options[ Delay_Updates::PLUGIN_OPTION ] = array(
			'hello.php' => array(
				'version' => '1.0.0',
				'time'    => 100,
			),
		);

		$transient           = new \stdClass();
		$transient->response = array(
			'hello.php' => (object) array(
				'new_version' => '1.0.1',
			),
		);

		$result = $delay->maybe_set_delay_for_plugin_updates( $transient );

		$this->assertSame( $transient, $result );
		$this->assertSame( '1.0.1', $this->site_options[ Delay_Updates::PLUGIN_OPTION ]['hello.php']['version'] );
		$this->assertGreaterThan( 100, $this->site_options[ Delay_Updates::PLUGIN_OPTION ]['hello.php']['time'] );
	}

	/**
	 * An unchanged version does not reset the stamp.
	 */
	public function test_same_version_does_not_reset_stamp(): void {
		$delay = $this->get_delay_updates();

		$this->site_options[ Delay_Updates::PLUGIN_OPTION ] = array(
			'hello.php' => array(
				'version' => '1.0.1',
				'time'    => 100,
			),
		);

		$transient           = new \stdClass();
		$transient->response = array(
			'hello.php' => (object) array(
				'new_version' => '1.0.1',
			),
		);

		$delay->maybe_set_delay_for_plugin_updates( $transient );

		$this->assertSame( 100, $this->site_options[ Delay_Updates::PLUGIN_OPTION ]['hello.php']['time'] );
	}

	/**
	 * After the delay elapses, the stamp is cleared and the original decision stands.
	 */
	public function test_expired_delay_unsets_stamp_and_returns_original(): void {
		$delay = $this->get_delay_updates( array( 'delay_updates' => 2 ) );
		$item  = (object) array(
			'plugin' => 'hello.php',
		);

		$this->site_options[ Delay_Updates::PLUGIN_OPTION ] = array(
			'hello.php' => array(
				'version' => '1.0.1',
				'time'    => time() - ( 3 * DAY_IN_SECONDS ),
			),
			'other.php' => array(
				'version' => '2.0.0',
				'time'    => time(),
			),
		);

		$this->assertTrue( $delay->auto_update_plugin( true, $item ) );
		$this->assertArrayNotHasKey( 'hello.php', $this->site_options[ Delay_Updates::PLUGIN_OPTION ] );
		$this->assertArrayHasKey( 'other.php', $this->site_options[ Delay_Updates::PLUGIN_OPTION ] );
	}

	/**
	 * Empty or invalid transients are a no-op.
	 */
	public function test_empty_or_invalid_transient_is_noop(): void {
		$delay = $this->get_delay_updates();

		$this->assertNull( $delay->maybe_set_delay_for_plugin_updates( null ) );
		$this->assertFalse( $delay->maybe_set_delay_for_theme_updates( false ) );

		$empty           = new \stdClass();
		$empty->response = 'not-an-array';
		$this->assertSame( $empty, $delay->maybe_set_delay_for_plugin_updates( $empty ) );
		$this->assertArrayNotHasKey( Delay_Updates::PLUGIN_OPTION, $this->site_options );
		$this->assertArrayNotHasKey( Delay_Updates::THEME_OPTION, $this->site_options );
	}

	/**
	 * Deleting the update cache clears stamps.
	 */
	public function test_removing_delayed_updates_clears_stamps(): void {
		$delay = $this->get_delay_updates();

		$this->site_options[ Delay_Updates::PLUGIN_OPTION ] = array(
			'hello.php' => array(
				'version' => '1.0.1',
				'time'    => time(),
			),
		);

		$delay->remove_delayed_plugin_updates();

		$this->assertSame( array(), $this->site_options[ Delay_Updates::PLUGIN_OPTION ] );
	}

	/**
	 * A missing per-item delay inherits the global delay.
	 */
	public function test_resolve_delay_days_inherits_global(): void {
		$delay = $this->get_delay_updates( array( 'delay_updates' => 2 ) );

		$this->assertSame( 2, $delay->resolve_delay_days( null ) );
	}

	/**
	 * An explicit zero override updates immediately.
	 */
	public function test_resolve_delay_days_zero_overrides_global(): void {
		$delay = $this->get_delay_updates( array( 'delay_updates' => 2 ) );

		$this->assertSame( 0, $delay->resolve_delay_days( 0 ) );
	}

	/**
	 * A positive per-item delay replaces the global delay.
	 */
	public function test_resolve_delay_days_positive_overrides_global(): void {
		$delay = $this->get_delay_updates( array( 'delay_updates' => 2 ) );

		$this->assertSame( 5, $delay->resolve_delay_days( 5 ) );
	}
}
