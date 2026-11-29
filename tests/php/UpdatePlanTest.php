<?php
/**
 * Tests for the shared automatic-update plan.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use UpdateBee\Options;
use UpdateBee\Updates\Delay_Updates;
use UpdateBee\Updates\Update_Plan;

/**
 * Update plan decisions.
 */
class UpdatePlanTest extends TestCase {

	/**
	 * Drop a database handle left by another test.
	 */
	protected function setUp(): void {
		parent::setUp();
		unset( $GLOBALS['wpdb'] );
	}

	/**
	 * Clear the options cache after each test.
	 */
	protected function tearDown(): void {
		Options::flush_cache();
		parent::tearDown();
	}

	/**
	 * A missing package is skipped, a delay waits, and an untested offer is skipped.
	 *
	 * Building the plan does not write options.
	 */
	public function test_plan_predicts_package_delay_and_untested_without_writes(): void {
		$stamp = time();
		$next  = $stamp + HOUR_IN_SECONDS;
		$wrote = array();
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() );
		}

		MonkeyFunctions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);
		MonkeyFunctions\when( 'add_filter' )->justReturn( true );
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_kses_post' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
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
		MonkeyFunctions\when( 'get_option' )->alias(
			static function ( $key ) {
				if ( 'date_format' === $key ) {
					return 'Y-m-d';
				}
				if ( 'time_format' === $key ) {
					return 'H:i';
				}

				return false;
			}
		);
		MonkeyFunctions\when( 'wp_date' )->alias(
			static function ( $format, $timestamp ) {
				return gmdate( (string) $format, (int) $timestamp );
			}
		);
		MonkeyFunctions\when( 'get_bloginfo' )->alias(
			static function ( $show ) {
				return 'version' === $show ? '6.8' : '';
			}
		);
		MonkeyFunctions\when( 'wp_get_themes' )->justReturn( array() );
		MonkeyFunctions\when( 'get_plugin_data' )->alias(
			static function ( $plugin_file ) {
				$file = (string) $plugin_file;
				if ( str_contains( $file, 'akismet' ) ) {
					return array( 'Version' => '5.0' );
				}
				if ( str_contains( $file, 'old.php' ) ) {
					return array( 'Version' => '1.0' );
				}

				return array( 'Version' => '1.0' );
			}
		);
		MonkeyFunctions\when( 'get_plugins' )->justReturn(
			array(
				'hello.php'           => array(
					'Name'    => 'Hello Dolly',
					'Version' => '1.0',
				),
				'akismet/akismet.php' => array(
					'Name'    => 'Akismet',
					'Version' => '5.0',
				),
				'old.php'             => array(
					'Name'    => 'Old Plugin',
					'Version' => '1.0',
				),
			)
		);
		MonkeyFunctions\when( 'wp_get_scheduled_event' )->alias(
			static function ( $hook ) use ( $next ) {
				if ( 'wp_version_check' !== $hook ) {
					return false;
				}

				return (object) array(
					'timestamp' => $next,
					'interval'  => DAY_IN_SECONDS,
				);
			}
		);
		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key, $default_value = false ) use ( $stamp ) {
				if ( 'updatebee_options' === $key ) {
					return array(
						'plugin_auto_updates'    => 'on',
						'block_untested_updates' => 'on',
						'delay_updates'          => 2,
					);
				}

				if ( Delay_Updates::PLUGIN_OPTION === $key ) {
					return array(
						'akismet/akismet.php' => array(
							'version' => '5.1',
							'time'    => $stamp,
						),
					);
				}

				return $default_value;
			}
		);
		$plugin_updates = (object) array(
			'response' => array(
				'hello.php'           => (object) array(
					'new_version' => '1.1',
					'package'     => '',
				),
				'akismet/akismet.php' => (object) array(
					'new_version' => '5.1',
					'package'     => 'https://downloads.example.com/akismet.zip',
				),
				'old.php'             => (object) array(
					'new_version' => '2.0',
					'package'     => 'https://downloads.example.com/old.zip',
					'tested'      => '6.0',
				),
			),
		);
		MonkeyFunctions\when( 'get_site_transient' )->alias(
			static function ( $key ) use ( $plugin_updates ) {
				if ( 'update_plugins' !== $key ) {
					return false;
				}

				return Delay_Updates::get_instance()->maybe_set_delay_for_plugin_updates( $plugin_updates );
			}
		);
		MonkeyFunctions\when( 'update_site_option' )->alias(
			static function ( $key ) use ( &$wrote ) {
				$wrote[] = $key;
				return true;
			}
		);
		MonkeyFunctions\when( 'update_option' )->alias(
			static function ( $key ) use ( &$wrote ) {
				$wrote[] = $key;
				return true;
			}
		);

		$plan = array();
		foreach ( Update_Plan::items() as $item ) {
			$plan[ $item['id'] ] = $item;
		}

		$this->assertSame( 'skip', $plan['hello.php']['action'] );
		$this->assertSame( 'no_package', $plan['hello.php']['reason'] );
		$this->assertNull( $plan['hello.php']['next_eligible_run'] );
		$this->assertSame( 'wait', $plan['akismet/akismet.php']['action'] );
		$this->assertSame( 'delayed', $plan['akismet/akismet.php']['reason'] );
		$this->assertIsInt( $plan['akismet/akismet.php']['next_eligible_run'] );
		$this->assertSame( 'skip', $plan['old.php']['action'] );
		$this->assertSame( 'untested', $plan['old.php']['reason'] );
		$this->assertSame( '1.0', $plan['old.php']['from_version'] );
		$this->assertSame( '2.0', $plan['old.php']['to_version'] );
		$this->assertNull( $plan['old.php']['next_eligible_run'] );
		$this->assertSame( array(), $wrote );

		Delay_Updates::get_instance()->maybe_set_delay_for_plugin_updates( $plugin_updates );
		$this->assertContains( Delay_Updates::PLUGIN_OPTION, $wrote );
	}
}
