<?php
/**
 * Tests for the upcoming updates list.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use ReflectionClass;
use UpdateBee\Options;
use UpdateBee\Updates\Delay_Updates;
use UpdateBee\Updates\Upcoming;
use UpdateBee\Updates\Update_Plan;
use UpdateBee\Updates\Version_Controlled;

/**
 * Upcoming list filtering.
 */
class UpcomingTest extends TestCase {

	/**
	 * Directories and files created by a test.
	 *
	 * @var array<int, string>
	 */
	private $created = array();

	/**
	 * Clear option, delay, and fixture state after each test.
	 */
	protected function tearDown(): void {
		foreach ( array_reverse( $this->created ) as $path ) {
			$this->remove_path( $path );
		}
		$this->created = array();
		unset( $GLOBALS['updatebee_test_installed_files'] );
		unset( $GLOBALS['wpdb'] );
		Version_Controlled::flush_cache();
		Options::flush_cache();
		$this->reset_delay_singleton();
		parent::tearDown();
	}

	/**
	 * A blocked plugin with an offer is left off the upcoming list.
	 */
	public function test_blocked_plugin_is_omitted(): void {
		$this->stub_list_helpers(
			array(
				'blocked_plugins' => array( 'akismet' ),
			)
		);

		$list  = Upcoming::get_list();
		$items = $list['items'];
		$ids   = array_column( $items, 'Id' );

		$this->assertSame( 0, $list['delay_updates'] );
		$this->assertSame( array( 'hello.php' ), $ids );
		$this->assertSame( 'plugin', $items[0]['Type'] );
		$this->assertFalse( $items[0]['Blocked'] );
		$this->assertFalse( $items[0]['HasChangelog'] );
		$this->assertSame( '', $items[0]['ChangelogNonce'] );
	}

	/**
	 * A stored changelog section marks the row without calling the info API.
	 */
	public function test_changelog_section_marks_the_row_without_a_remote_request(): void {
		MonkeyFunctions\expect( 'plugins_api' )->never();
		$this->stub_list_helpers(
			array(),
			array(
				'hello.php' => (object) array(
					'new_version' => '1.1',
					'package'     => 'https://downloads.example.com/hello.zip',
					'sections'    => array(
						'changelog' => '<p>Hello notes</p>',
					),
				),
			)
		);

		$hello = null;
		foreach ( Upcoming::get_list()['items'] as $item ) {
			if ( is_array( $item ) && 'hello.php' === ( $item['Id'] ?? '' ) ) {
				$hello = $item;
			}
		}

		$this->assertIsArray( $hello );
		$this->assertTrue( $hello['HasChangelog'] );
		$this->assertSame( 'nonce', $hello['ChangelogNonce'] );
	}

	/**
	 * Disabling every plugin update removes plugin rows from the list.
	 */
	public function test_fully_blocked_plugins_are_omitted(): void {
		$this->stub_list_helpers(
			array(
				'plugin_updates_disabled' => 'on',
			)
		);

		$ids = array_column( Upcoming::get_list()['items'], 'Id' );

		$this->assertSame( array(), $ids );
	}

	/**
	 * A longer site delay moves a stamped plugin's schedule forward.
	 */
	public function test_schedule_moves_when_delay_changes(): void {
		$stamp  = time();
		$stamps = array(
			'hello.php' => array(
				'version' => '1.1',
				'time'    => $stamp,
			),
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

		$this->stub_list_helpers(
			array(
				'plugin_auto_updates' => 'on',
				'delay_updates'       => 1,
			),
			null,
			$stamps
		);
		$short_list = Upcoming::get_list();
		$short      = $this->row_by_id( $short_list, 'hello.php' );

		Options::flush_cache();
		$this->stub_list_helpers(
			array(
				'plugin_auto_updates' => 'on',
				'delay_updates'       => 4,
			),
			null,
			$stamps
		);
		$long_list = Upcoming::get_list();
		$long      = $this->row_by_id( $long_list, 'hello.php' );

		$this->assertSame( 1, $short_list['delay_updates'] );
		$this->assertSame( 4, $long_list['delay_updates'] );
		$this->assertSame(
			'Delayed until ' . gmdate( 'Y-m-d H:i', $stamp + DAY_IN_SECONDS ),
			$short['Schedule']
		);
		$this->assertSame(
			'Delayed until ' . gmdate( 'Y-m-d H:i', $stamp + ( 4 * DAY_IN_SECONDS ) ),
			$long['Schedule']
		);
		$this->assertNotSame( $short['Schedule'], $long['Schedule'] );
	}

	/**
	 * A delayed offer waits, and an offer with no delay installs on the next run.
	 */
	public function test_summary_counts_eligible_and_waiting_rows(): void {
		$stamp = time();
		$next  = $stamp + HOUR_IN_SECONDS;
		$this->stub_site_clock();
		$stamps                        = $this->hello_stamp( $stamp, '1.1' );
		$stamps['akismet/akismet.php'] = array(
			'version' => '5.1',
			'time'    => $stamp - ( 3 * DAY_IN_SECONDS ),
		);
		$this->stub_list_helpers(
			array(
				'plugin_auto_updates' => 'on',
				'delay_updates'       => 2,
			),
			null,
			$stamps
		);
		$interval = 12 * HOUR_IN_SECONDS;
		MonkeyFunctions\when( 'wp_get_scheduled_event' )->alias(
			static function ( $hook ) use ( $next, $interval ) {
				if ( 'wp_version_check' !== $hook ) {
					return false;
				}

				return (object) array(
					'timestamp' => $next,
					'interval'  => $interval,
				);
			}
		);

		$list      = Upcoming::get_list();
		$hello     = $this->row_by_id( $list, 'hello.php' );
		$akismet   = $this->row_by_id( $list, 'akismet/akismet.php' );
		$available = $stamp + ( 2 * DAY_IN_SECONDS );
		$installs  = $next + ( 4 * $interval );

		$this->assertSame(
			array(
				'date' => gmdate( 'Y-m-d', $next ),
				'time' => gmdate( 'H:i', $next ),
			),
			$list['next_run']
		);
		$this->assertSame( 1, $list['eligible'] );
		$this->assertSame( 1, $list['waiting'] );
		$this->assertSame( 0, $list['skipped'] );
		$this->assertNull( $list['last_run'] );
		$this->assertSame( 'Scheduled for ' . gmdate( 'Y-m-d H:i', $next ), $akismet['Schedule'] );
		$this->assertSame( 'eligible', $akismet['Readiness'] );
		$this->assertNull( $akismet['AvailableAt'] );
		$this->assertSame( $this->moment( $next ), $akismet['InstallsAt'] );
		$this->assertSame(
			'Delayed until ' . gmdate( 'Y-m-d H:i', $available ),
			$hello['Schedule']
		);
		$this->assertSame( 'waiting', $hello['Readiness'] );
		$this->assertSame( $this->moment( $available ), $hello['AvailableAt'] );
		$this->assertSame( $this->moment( $installs ), $hello['InstallsAt'] );
	}

	/**
	 * A delay that lands on an excluded weekday waits for the next allowed day.
	 */
	public function test_waiting_install_skips_an_excluded_weekday(): void {
		$stamp    = time();
		$next     = $stamp + HOUR_IN_SECONDS;
		$interval = DAY_IN_SECONDS;
		$this->stub_site_clock();
		$this->stub_list_helpers(
			array(
				'plugin_auto_updates' => 'on',
				'delay_updates'       => 2,
			),
			$this->hello_offer( '1.1' ),
			$this->hello_stamp( $stamp, '1.1' ),
			$this->hello_plugin( '1.0' )
		);
		MonkeyFunctions\when( 'wp_get_scheduled_event' )->alias(
			static function ( $hook ) use ( $next, $interval ) {
				if ( 'wp_version_check' !== $hook ) {
					return false;
				}

				return (object) array(
					'timestamp' => $next,
					'interval'  => $interval,
				);
			}
		);
		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key, $default_value = false ) use ( $stamp ) {
				if ( 'updatebee_options' === $key ) {
					return array(
						'plugin_auto_updates' => 'on',
						'delay_updates'       => 2,
					);
				}

				if ( Delay_Updates::PLUGIN_OPTION === $key ) {
					return array(
						'hello.php' => array(
							'version' => '1.1',
							'time'    => $stamp,
						),
					);
				}

				if ( 'updatebee_plugin_cron_schedule' === $key ) {
					return array(
						'schedule'  => 'daily',
						'days_list' => array( 1 ),
					);
				}

				return $default_value;
			}
		);
		$weekday_checks = 0;
		MonkeyFunctions\when( 'get_date_from_gmt' )->alias(
			static function ( $datetime, $format ) use ( &$weekday_checks ) {
				unset( $datetime );

				if ( 'w' !== $format ) {
					return '';
				}

				++$weekday_checks;

				return 1 === $weekday_checks ? '0' : '1';
			}
		);

		$hello    = $this->row_by_id( Upcoming::get_list(), 'hello.php' );
		$installs = $next + ( 3 * DAY_IN_SECONDS );

		$this->assertSame( 'waiting', $hello['Readiness'] );
		$this->assertSame( $this->moment( $stamp + ( 2 * DAY_IN_SECONDS ) ), $hello['AvailableAt'] );
		$this->assertSame( $this->moment( $installs ), $hello['InstallsAt'] );
	}

	/**
	 * An offer that is otherwise ready waits when the next run is an excluded weekday.
	 */
	public function test_eligible_install_skips_an_excluded_weekday(): void {
		$stamp    = time();
		$next     = $stamp + HOUR_IN_SECONDS;
		$interval = DAY_IN_SECONDS;
		$this->stub_site_clock();
		$this->stub_list_helpers(
			array(),
			$this->hello_offer( '1.1' ),
			array(),
			$this->hello_plugin( '1.0' )
		);
		MonkeyFunctions\when( 'wp_get_scheduled_event' )->alias(
			static function ( $hook ) use ( $next, $interval ) {
				if ( 'wp_version_check' !== $hook ) {
					return false;
				}

				return (object) array(
					'timestamp' => $next,
					'interval'  => $interval,
				);
			}
		);
		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key, $default_value = false ) {
				if ( 'updatebee_options' === $key ) {
					return array(
						'plugin_auto_updates' => 'on',
					);
				}

				if ( 'updatebee_plugin_cron_schedule' === $key ) {
					return array(
						'schedule'  => 'daily',
						'days_list' => array( 1 ),
					);
				}

				return $default_value;
			}
		);
		$weekday_checks = 0;
		MonkeyFunctions\when( 'get_date_from_gmt' )->alias(
			static function ( $datetime, $format ) use ( &$weekday_checks ) {
				unset( $datetime );

				if ( 'w' !== $format ) {
					return '';
				}

				++$weekday_checks;

				return 1 === $weekday_checks ? '0' : '1';
			}
		);

		$list  = Upcoming::get_list();
		$hello = $this->row_by_id( $list, 'hello.php' );

		$this->assertSame( 0, $list['eligible'] );
		$this->assertSame( 'waiting', $hello['Readiness'] );
		$this->assertNull( $hello['AvailableAt'] );
		$this->assertSame( $this->moment( $next + DAY_IN_SECONDS ), $hello['InstallsAt'] );
		$this->assertSame(
			'Scheduled for ' . gmdate( 'Y-m-d H:i', $next + DAY_IN_SECONDS ),
			$hello['Schedule']
		);
	}

	/**
	 * Disabled automatic updates leave the row installable by hand and off the schedule.
	 */
	public function test_disabled_auto_updates_are_not_eligible(): void {
		$stamp = time();
		$next  = $stamp + HOUR_IN_SECONDS;
		$this->stub_site_clock();
		$this->stub_list_helpers(
			array(
				'plugin_auto_updates' => 'off',
			),
			$this->hello_offer( '1.1' ),
			array(),
			$this->hello_plugin( '1.0' )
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

		$list = Upcoming::get_list();
		$row  = $this->row_by_id( $list, 'hello.php' );

		$this->assertSame( 0, $list['eligible'] );
		$this->assertSame( 'unscheduled', $row['Readiness'] );
		$this->assertNull( $row['InstallsAt'] );
		$this->assertTrue( $row['CanUpdate'] );
	}

	/**
	 * Custom selections schedule only the chosen plugin or theme.
	 */
	public function test_custom_auto_update_selection_limits_eligibility(): void {
		$stamp = time();
		$next  = $stamp + HOUR_IN_SECONDS;
		$this->stub_site_clock();
		$this->stub_list_helpers(
			array(
				'plugin_auto_updates'        => 'on',
				'plugin_auto_updates_custom' => 'on',
				'auto_update_plugins'        => array( 'hello.php' ),
				'theme_auto_updates'         => 'on',
				'theme_auto_updates_custom'  => 'on',
				'auto_update_themes'         => array( 'chosen' ),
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
		MonkeyFunctions\when( 'wp_parse_url' )->justReturn( false );
		MonkeyFunctions\when( 'wp_get_themes' )->justReturn(
			array(
				'chosen' => new class() {
					/**
					 * Theme header value.
					 *
					 * @param string $key Header key.
					 * @return string
					 */
					public function get( $key ) {
						return 'Version' === $key ? '1.0' : 'Chosen';
					}
				},
				'other'  => new class() {
					/**
					 * Theme header value.
					 *
					 * @param string $key Header key.
					 * @return string
					 */
					public function get( $key ) {
						return 'Version' === $key ? '1.0' : 'Other';
					}
				},
			)
		);
		MonkeyFunctions\when( 'get_site_transient' )->alias(
			static function ( $key ) {
				if ( 'update_plugins' === $key ) {
					return (object) array(
						'response' => array(
							'hello.php'           => (object) array(
								'new_version' => '1.1',
								'package'     => 'https://downloads.example.com/hello.zip',
							),
							'akismet/akismet.php' => (object) array(
								'new_version' => '5.1',
								'package'     => 'https://downloads.example.com/akismet.zip',
							),
						),
					);
				}

				if ( 'update_themes' === $key ) {
					return (object) array(
						'response' => array(
							'chosen' => array(
								'new_version' => '2.0',
								'package'     => 'https://downloads.example.com/chosen.zip',
							),
							'other'  => array(
								'new_version' => '2.0',
								'package'     => 'https://downloads.example.com/other.zip',
							),
						),
					);
				}

				return false;
			}
		);

		$list    = Upcoming::get_list();
		$hello   = $this->row_by_id( $list, 'hello.php' );
		$akismet = $this->row_by_id( $list, 'akismet/akismet.php' );
		$chosen  = $this->row_by_id( $list, 'chosen' );
		$other   = $this->row_by_id( $list, 'other' );

		$this->assertSame( 'eligible', $hello['Readiness'] );
		$this->assertSame( $this->moment( $next ), $hello['InstallsAt'] );
		$this->assertTrue( $hello['CanUpdate'] );
		$this->assertSame( 'unscheduled', $akismet['Readiness'] );
		$this->assertNull( $akismet['InstallsAt'] );
		$this->assertTrue( $akismet['CanUpdate'] );
		$this->assertSame( 'eligible', $chosen['Readiness'] );
		$this->assertSame( $this->moment( $next ), $chosen['InstallsAt'] );
		$this->assertTrue( $chosen['CanUpdate'] );
		$this->assertSame( 'unscheduled', $other['Readiness'] );
		$this->assertNull( $other['InstallsAt'] );
		$this->assertTrue( $other['CanUpdate'] );
	}

	/**
	 * An offer with no installable package is not ready for the next automatic run.
	 */
	public function test_offers_without_a_package_are_not_eligible(): void {
		$stamp = time();
		$next  = $stamp + HOUR_IN_SECONDS;
		$this->stub_site_clock();
		$this->stub_list_helpers(
			array(
				'plugin_auto_updates' => 'on',
				'theme_auto_updates'  => 'on',
			),
			array(
				'hello.php'           => (object) array(
					'new_version' => '1.1',
					'package'     => '',
				),
				'akismet/akismet.php' => (object) array(
					'new_version' => '5.1',
					'package'     => 'https://downloads.example.com/akismet.zip',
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
		MonkeyFunctions\when( 'wp_parse_url' )->justReturn( false );
		MonkeyFunctions\when( 'wp_get_themes' )->justReturn(
			array(
				'chosen' => new class() {
					/**
					 * Theme header value.
					 *
					 * @param string $key Header key.
					 * @return string
					 */
					public function get( $key ) {
						return 'Version' === $key ? '1.0' : 'Chosen';
					}
				},
				'other'  => new class() {
					/**
					 * Theme header value.
					 *
					 * @param string $key Header key.
					 * @return string
					 */
					public function get( $key ) {
						return 'Version' === $key ? '1.0' : 'Other';
					}
				},
			)
		);
		MonkeyFunctions\when( 'get_site_transient' )->alias(
			static function ( $key ) {
				if ( 'update_plugins' === $key ) {
					return (object) array(
						'response' => array(
							'hello.php'           => (object) array(
								'new_version' => '1.1',
								'package'     => '',
							),
							'akismet/akismet.php' => (object) array(
								'new_version' => '5.1',
								'package'     => 'https://downloads.example.com/akismet.zip',
							),
						),
					);
				}

				if ( 'update_themes' === $key ) {
					return (object) array(
						'response' => array(
							'chosen' => array(
								'new_version' => '2.0',
								'package'     => '',
							),
							'other'  => array(
								'new_version' => '2.0',
								'package'     => 'https://downloads.example.com/other.zip',
							),
						),
					);
				}

				return false;
			}
		);

		$list    = Upcoming::get_list();
		$hello   = $this->row_by_id( $list, 'hello.php' );
		$akismet = $this->row_by_id( $list, 'akismet/akismet.php' );
		$chosen  = $this->row_by_id( $list, 'chosen' );
		$other   = $this->row_by_id( $list, 'other' );

		$this->assertSame( 2, $list['eligible'] );
		$this->assertSame( 'no_package', $hello['Readiness'] );
		$this->assertSame( 'No package available', $hello['Schedule'] );
		$this->assertFalse( $hello['HasPackage'] );
		$this->assertNull( $hello['InstallsAt'] );
		$this->assertFalse( $hello['CanUpdate'] );
		$this->assertSame( 'eligible', $akismet['Readiness'] );
		$this->assertSame( $this->moment( $next ), $akismet['InstallsAt'] );
		$this->assertTrue( $akismet['CanUpdate'] );
		$this->assertSame( 'no_package', $chosen['Readiness'] );
		$this->assertSame( 'No package available', $chosen['Schedule'] );
		$this->assertFalse( $chosen['HasPackage'] );
		$this->assertNull( $chosen['InstallsAt'] );
		$this->assertFalse( $chosen['CanUpdate'] );
		$this->assertSame( 'eligible', $other['Readiness'] );
		$this->assertSame( $this->moment( $next ), $other['InstallsAt'] );
		$this->assertTrue( $other['CanUpdate'] );

		$plan = array();
		foreach ( Update_Plan::items() as $item ) {
			$plan[ $item['id'] ] = $item;
		}

		$this->assertSame( 'skip', $plan['hello.php']['action'] );
		$this->assertSame( 'no_package', $plan['hello.php']['reason'] );
		$this->assertSame( '1.0', $plan['hello.php']['from_version'] );
		$this->assertSame( '1.1', $plan['hello.php']['to_version'] );
		$this->assertNull( $plan['hello.php']['next_eligible_run'] );
		$this->assertSame( 'install', $plan['akismet/akismet.php']['action'] );
		$this->assertSame( 'ready', $plan['akismet/akismet.php']['reason'] );
		$this->assertSame( $next, $plan['akismet/akismet.php']['next_eligible_run'] );
		$this->assertSame( 'skip', $plan['chosen']['action'] );
		$this->assertSame( 'no_package', $plan['chosen']['reason'] );
		$this->assertSame( 'install', $plan['other']['action'] );
		$this->assertSame( 'ready', $plan['other']['reason'] );
	}

	/**
	 * No cron event leaves the next run empty, and a quiet log table has no last run.
	 */
	public function test_unscheduled_next_run_and_empty_last_run(): void {
		$stamp = time();
		$this->stub_site_clock();
		$this->stub_list_helpers(
			array(
				'plugin_auto_updates' => 'on',
				'delay_updates'       => 2,
			),
			null,
			$this->hello_stamp( $stamp, '1.1' )
		);

		$before = time();
		$list   = Upcoming::get_list();
		$after  = time();

		$this->assertNull( $list['next_run'] );
		$this->assertSame( 0, $list['eligible'] );
		$this->assertSame( 2, $list['waiting'] );
		$this->assertNull( $list['last_run'] );
		$schedule = $this->row_by_id( $list, 'akismet/akismet.php' )['Schedule'];
		$this->assertIsString( $schedule );
		$this->assertStringStartsWith( 'Delayed until ', $schedule );
		$shown = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i', substr( $schedule, strlen( 'Delayed until ' ) ), new \DateTimeZone( 'UTC' ) );
		$this->assertInstanceOf( \DateTimeImmutable::class, $shown );
		$projected = $shown->getTimestamp();
		$this->assertGreaterThanOrEqual( $before + ( 2 * DAY_IN_SECONDS ) - 59, $projected );
		$this->assertLessThanOrEqual( $after + ( 2 * DAY_IN_SECONDS ), $projected );
	}

	/**
	 * A major update stays off the schedule while patches only is on.
	 */
	public function test_non_patch_is_held_by_patch_only_policy(): void {
		$stamp = time();
		$this->stub_site_clock();
		$this->stub_list_helpers(
			array(
				'plugin_auto_updates_patches_only' => 'on',
				'delay_updates'                    => 1,
			),
			$this->hello_offer( '2.0.0' ),
			$this->hello_stamp( $stamp, '2.0.0' ),
			$this->hello_plugin( '1.0.0' )
		);

		$row = $this->row_by_id( Upcoming::get_list(), 'hello.php' );

		$this->assertSame( '1.0.0', $row['FromVersion'] );
		$this->assertSame( '2.0.0', $row['ToVersion'] );
		$this->assertSame( 'scheduled', $row['Status'] );
		$this->assertSame( 'Held by patch-only policy', $row['Schedule'] );
		$this->assertNotSame(
			gmdate( 'Y-m-d H:i', $stamp + DAY_IN_SECONDS ),
			$row['Schedule']
		);
	}

	/**
	 * A patch under the same policy still shows its install time.
	 */
	public function test_patch_keeps_its_install_time_when_patches_only(): void {
		$stamp = time();
		$this->stub_site_clock();
		$this->stub_list_helpers(
			array(
				'plugin_auto_updates'              => 'on',
				'plugin_auto_updates_patches_only' => 'on',
				'delay_updates'                    => 1,
			),
			$this->hello_offer( '1.0.1' ),
			$this->hello_stamp( $stamp, '1.0.1' ),
			$this->hello_plugin( '1.0.0' )
		);

		$row = $this->row_by_id( Upcoming::get_list(), 'hello.php' );

		$this->assertSame(
			'Delayed until ' . gmdate( 'Y-m-d H:i', $stamp + DAY_IN_SECONDS ),
			$row['Schedule']
		);
	}

	/**
	 * A matching upgrade notice skips the patch limit and the delay.
	 */
	public function test_upgrade_notice_keyword_keeps_a_non_patch_on_the_schedule(): void {
		$stamp = time();
		$next  = $stamp + HOUR_IN_SECONDS;
		$this->stub_site_clock();
		MonkeyFunctions\when( 'wp_strip_all_tags' )->returnArg( 1 );
		$this->stub_list_helpers(
			array(
				'plugin_auto_updates'              => 'on',
				'plugin_auto_updates_patches_only' => 'on',
				'upgrade_notice_keywords_enabled'  => true,
				'delay_updates'                    => 1,
			),
			$this->hello_offer( '2.0.0', 'This release fixes a security issue.' ),
			$this->hello_stamp( $stamp, '2.0.0' ),
			$this->hello_plugin( '1.0.0' )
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

		$row = $this->row_by_id( Upcoming::get_list(), 'hello.php' );

		$this->assertSame(
			'Scheduled for ' . gmdate( 'Y-m-d H:i', $next ),
			$row['Schedule']
		);
	}

	/**
	 * An explicit version skip stays visible when the patch-only policy also holds the offer.
	 */
	public function test_skipped_non_patch_stays_skipped(): void {
		$this->stub_list_helpers(
			array(
				'plugin_auto_updates_patches_only' => 'on',
				'skipped_plugin_versions'          => array(
					'hello.php' => '2.0.0',
				),
				'delay_updates'                    => 1,
			),
			$this->hello_offer( '2.0.0' ),
			$this->hello_stamp( time(), '2.0.0' ),
			$this->hello_plugin( '1.0.0' )
		);

		$list = Upcoming::get_list();
		$row  = $this->row_by_id( $list, 'hello.php' );

		$this->assertTrue( $row['Skipped'] );
		$this->assertSame( 'skipped', $row['Status'] );
		$this->assertSame( 'skipped', $row['Readiness'] );
		$this->assertSame( 'Skipped', $row['Schedule'] );
		$this->assertSame( 1, $list['skipped'] );
	}

	/**
	 * A plugin on the per-item patches list is held the same way as the site-wide setting.
	 */
	public function test_per_plugin_patches_list_holds_a_non_patch(): void {
		$stamp = time();
		$this->stub_site_clock();
		$this->stub_list_helpers(
			array(
				'plugin_auto_updates_patches_only' => 'off',
				'auto_update_plugins_patches'      => array( 'hello.php' ),
				'delay_updates'                    => 1,
			),
			$this->hello_offer( '2.0.0' ),
			$this->hello_stamp( $stamp, '2.0.0' ),
			$this->hello_plugin( '1.0.0' )
		);

		$list = Upcoming::get_list();
		$row  = $this->row_by_id( $list, 'hello.php' );

		$this->assertSame( 'patch_held', $row['Readiness'] );
		$this->assertSame( 'Held by patch-only policy', $row['Schedule'] );
		$this->assertSame( 1, $list['skipped'] );
		$this->assertNotSame(
			gmdate( 'Y-m-d H:i', $stamp + DAY_IN_SECONDS ),
			$row['Schedule']
		);
	}

	/**
	 * A plugin directory with a .git marker cannot be updated now.
	 */
	public function test_git_checkout_hides_update_now(): void {
		$this->ensure_plugin_dir();
		$git = $this->plugin_directory( 'ub-upcoming-git' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable checkout marker.
		mkdir( $git . '/.git' );
		$this->plugin_directory( 'ub-upcoming-plain' );
		Version_Controlled::flush_cache();

		$this->stub_list_helpers(
			array(),
			array(
				'ub-upcoming-git/ub-upcoming-git.php'     => (object) array(
					'new_version' => '2.0.0',
					'package'     => 'https://downloads.example.com/git.zip',
				),
				'ub-upcoming-plain/ub-upcoming-plain.php' => (object) array(
					'new_version' => '2.0.0',
					'package'     => 'https://downloads.example.com/plain.zip',
				),
			),
			array(),
			array(
				'ub-upcoming-git/ub-upcoming-git.php'     => array(
					'Name'    => 'Git Plugin',
					'Version' => '1.0.0',
				),
				'ub-upcoming-plain/ub-upcoming-plain.php' => array(
					'Name'    => 'Plain Plugin',
					'Version' => '1.0.0',
				),
			)
		);

		$list  = Upcoming::get_list();
		$git   = $this->row_by_id( $list, 'ub-upcoming-git/ub-upcoming-git.php' );
		$plain = $this->row_by_id( $list, 'ub-upcoming-plain/ub-upcoming-plain.php' );

		$this->assertSame( 'Version controlled', $git['Schedule'] );
		$this->assertTrue( $git['HasPackage'] );
		$this->assertFalse( $git['CanUpdate'] );
		$this->assertTrue( $plain['HasPackage'] );
		$this->assertTrue( $plain['CanUpdate'] );
	}

	/**
	 * A Composer install path cannot be updated now.
	 */
	public function test_composer_install_path_hides_update_now(): void {
		$this->ensure_plugin_dir();
		$directory = $this->plugin_directory( 'ub-upcoming-composer' );
		$this->point_manifest_at( array( $directory ) );
		Version_Controlled::flush_cache();

		$this->stub_list_helpers(
			array(),
			array(
				'ub-upcoming-composer/ub-upcoming-composer.php' => (object) array(
					'new_version' => '2.0.0',
					'package'     => 'https://downloads.example.com/composer.zip',
				),
			),
			array(),
			array(
				'ub-upcoming-composer/ub-upcoming-composer.php' => array(
					'Name'    => 'Composer Plugin',
					'Version' => '1.0.0',
				),
			)
		);

		$row = $this->row_by_id( Upcoming::get_list(), 'ub-upcoming-composer/ub-upcoming-composer.php' );

		$this->assertSame( 'Version controlled', $row['Schedule'] );
		$this->assertTrue( $row['HasPackage'] );
		$this->assertFalse( $row['CanUpdate'] );
	}

	/**
	 * Log queries return no rows.
	 */
	private function stub_quiet_logs(): void {
		$wpdb = new class() {
			/**
			 * Table prefix.
			 *
			 * @var string
			 */
			public $base_prefix = 'wp_';

			/**
			 * Mock prepare.
			 *
			 * @param string $query Query.
			 * @param mixed  ...$args Placeholder values. Unused.
			 * @return string
			 */
			public function prepare( $query, ...$args ) {
				unset( $args );

				return $query;
			}

			/**
			 * Mock get_var.
			 *
			 * @param string $query Query.
			 * @return null
			 */
			public function get_var( $query ) {
				unset( $query );

				return null;
			}

			/**
			 * Mock get_results.
			 *
			 * @param string $query Query.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_results( $query ) {
				unset( $query );

				return array();
			}

			/**
			 * Mock get_row.
			 *
			 * Per-item delay lookups find no saved override.
			 *
			 * @param string $query  Query.
			 * @param string $output Return format. Unused.
			 * @return null
			 */
			public function get_row( $query, $output ) {
				unset( $query, $output );

				return null;
			}
		};

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test mock.
		$GLOBALS['wpdb'] = $wpdb;
	}

	/**
	 * Stub the WordPress calls used while building upcoming rows.
	 *
	 * @param array<string, mixed>                      $options         Stored updatebee_options values.
	 * @param array<string, object>|null                $plugin_response Pending plugin offers. Null uses the default offers.
	 * @param array<string, mixed>                      $plugin_stamps   First-seen plugin update stamps.
	 * @param array<string, array<string, string>>|null $installed       Installed plugins. Null uses the default plugins.
	 */
	private function stub_list_helpers( array $options, ?array $plugin_response = null, array $plugin_stamps = array(), ?array $installed = null ): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', ABSPATH . 'wp-content/plugins' );
		}

		MonkeyFunctions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);
		MonkeyFunctions\when( 'add_filter' )->justReturn( true );
		MonkeyFunctions\when( 'add_action' )->justReturn( true );
		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_kses_post' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		MonkeyFunctions\when( 'current_user_can' )->justReturn( true );
		MonkeyFunctions\when( 'wp_get_scheduled_event' )->justReturn( false );
		$this->stub_quiet_logs();
		MonkeyFunctions\when( 'wp_get_themes' )->justReturn( array() );
		MonkeyFunctions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) {
				if ( 'updatebee_composer_installed_files' === $hook && isset( $GLOBALS['updatebee_test_installed_files'] ) && is_array( $GLOBALS['updatebee_test_installed_files'] ) ) {
					return $GLOBALS['updatebee_test_installed_files'];
				}

				return $value;
			}
		);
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
			static function ( $key, $default_value = false ) use ( $options, $plugin_stamps ) {
				if ( 'updatebee_options' === $key ) {
					return $options;
				}

				if ( Delay_Updates::PLUGIN_OPTION === $key ) {
					return $plugin_stamps;
				}

				return $default_value;
			}
		);
		Options::flush_cache();
		$installed = $installed ?? array(
			'akismet/akismet.php' => array(
				'Name'    => 'Akismet',
				'Version' => '5.0',
			),
			'hello.php'           => array(
				'Name'    => 'Hello Dolly',
				'Version' => '1.0',
			),
		);
		MonkeyFunctions\when( 'get_plugins' )->justReturn( $installed );
		MonkeyFunctions\when( 'get_plugin_data' )->alias(
			static function ( $plugin_file ) {
				if ( str_contains( (string) $plugin_file, 'akismet' ) ) {
					return array( 'Version' => '5.0' );
				}

				return array( 'Version' => '1.0' );
			}
		);
		$plugin_response = $plugin_response ?? array(
			'akismet/akismet.php' => (object) array(
				'new_version' => '5.1',
				'package'     => 'https://downloads.example.com/akismet.zip',
			),
			'hello.php'           => (object) array(
				'new_version' => '1.1',
				'package'     => 'https://downloads.example.com/hello.zip',
			),
		);
		MonkeyFunctions\when( 'get_site_transient' )->alias(
			static function ( $key ) use ( $plugin_response ) {
				if ( 'update_plugins' !== $key ) {
					return false;
				}

				return (object) array(
					'response' => $plugin_response,
				);
			}
		);
	}

	/**
	 * Format timestamps with a fixed site clock.
	 */
	private function stub_site_clock(): void {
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
	}

	/**
	 * Installed Hello Dolly at one version.
	 *
	 * @param string $version Installed version.
	 * @return array<string, array<string, string>> Plugins.
	 */
	private function hello_plugin( string $version ): array {
		return array(
			'hello.php' => array(
				'Name'    => 'Hello Dolly',
				'Version' => $version,
			),
		);
	}

	/**
	 * One Hello Dolly offer.
	 *
	 * @param string $version Offered version.
	 * @param string $notice  Upgrade notice. Empty when the offer has none.
	 * @return array<string, object> Plugin update response.
	 */
	private function hello_offer( string $version, string $notice = '' ): array {
		$offer = array(
			'new_version' => $version,
			'package'     => 'https://downloads.example.com/hello.zip',
		);
		if ( '' !== $notice ) {
			$offer['upgrade_notice'] = $notice;
		}

		return array(
			'hello.php' => (object) $offer,
		);
	}

	/**
	 * First-seen stamp for Hello Dolly.
	 *
	 * @param int    $stamp   Unix timestamp when the offer was first seen.
	 * @param string $version Offered version.
	 * @return array<string, array<string, int|string>> Stamps.
	 */
	private function hello_stamp( int $stamp, string $version ): array {
		return array(
			'hello.php' => array(
				'version' => $version,
				'time'    => $stamp,
			),
		);
	}

	/**
	 * Date, time, and unix time for one column assertion.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return array{date: string, time: string, timestamp: int} Moment payload.
	 */
	private function moment( int $timestamp ): array {
		return array(
			'date'      => gmdate( 'Y-m-d', $timestamp ),
			'time'      => gmdate( 'H:i', $timestamp ),
			'timestamp' => $timestamp,
		);
	}

	/**
	 * One upcoming row by asset id.
	 *
	 * @param array<string, mixed> $payload Upcoming list payload.
	 * @param string               $id      Plugin file or theme stylesheet.
	 * @return array<string, mixed> Matching row.
	 */
	private function row_by_id( array $payload, string $id ): array {
		$items = isset( $payload['items'] ) && is_array( $payload['items'] ) ? $payload['items'] : array();
		foreach ( $items as $item ) {
			if ( is_array( $item ) && ( $item['Id'] ?? '' ) === $id ) {
				return $item;
			}
		}

		$this->fail( 'Upcoming row was not found.' );

		return array();
	}

	/**
	 * Make sure the plugin directory constant points at the fixture root.
	 */
	private function ensure_plugin_dir(): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', ABSPATH . 'wp-content/plugins' );
		}
	}

	/**
	 * Create a plugin directory under WP_PLUGIN_DIR.
	 *
	 * @param string $slug Plugin directory name.
	 * @return string Absolute directory.
	 */
	private function plugin_directory( string $slug ): string {
		$directory = rtrim( WP_PLUGIN_DIR, '/\\' ) . '/' . $slug;
		$this->make_directory( $directory );

		return $directory;
	}

	/**
	 * Point the Composer manifest filter at these directories.
	 *
	 * @param array<int, string> $directories Absolute install paths.
	 */
	private function point_manifest_at( array $directories ): void {
		$base = sys_get_temp_dir() . '/updatebee-upcoming-' . uniqid( '', true ) . '/vendor/composer';
		$this->make_directory( $base );

		$packages = array();
		foreach ( $directories as $directory ) {
			$real = realpath( $directory );
			if ( ! is_string( $real ) ) {
				continue;
			}

			$packages[] = array(
				'name'         => 'acme/' . basename( $real ),
				'install-path' => $real,
			);
		}

		$file = $base . '/installed.json';
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Disposable Composer manifest.
		file_put_contents(
			$file,
			(string) json_encode(
				array(
					'packages' => $packages,
				)
			)
		);
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.WP.AlternativeFunctions.json_encode_json_encode
		$this->created[]                           = dirname( $base, 2 );
		$GLOBALS['updatebee_test_installed_files'] = array( $file );
		Version_Controlled::flush_cache();
	}

	/**
	 * Create a directory and remember it for cleanup.
	 *
	 * @param string $directory Absolute path.
	 */
	private function make_directory( string $directory ): void {
		if ( is_dir( $directory ) ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable fixture directory.
		mkdir( $directory, 0777, true );
		$this->created[] = $directory;
	}

	/**
	 * Delete a file or directory tree.
	 *
	 * @param string $path Absolute path.
	 */
	private function remove_path( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Disposable fixture cleanup.
			unlink( $path );
			return;
		}

		if ( ! is_dir( $path ) ) {
			return;
		}

		$items = scandir( $path );
		if ( is_array( $items ) ) {
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}

				$this->remove_path( $path . '/' . $item );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Disposable fixture cleanup.
		rmdir( $path );
	}

	/**
	 * Clear the Delay_Updates singleton created while labeling a schedule.
	 */
	private function reset_delay_singleton(): void {
		$reflection = new ReflectionClass( Delay_Updates::class );
		$property   = $reflection->getProperty( 'instance' );
		$property->setAccessible( true );
		$property->setValue( null, null );

		$skip = $reflection->getProperty( 'skip_delay' );
		$skip->setAccessible( true );
		$skip->setValue( null, false );
	}
}
