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

/**
 * Upcoming list filtering.
 */
class UpcomingTest extends TestCase {

	/**
	 * Clear option and delay state after each test.
	 */
	protected function tearDown(): void {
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
				'delay_updates' => 1,
			),
			null,
			$stamps
		);
		$short_list = Upcoming::get_list();
		$short      = $this->row_by_id( $short_list, 'hello.php' );

		Options::flush_cache();
		$this->stub_list_helpers(
			array(
				'delay_updates' => 4,
			),
			null,
			$stamps
		);
		$long_list = Upcoming::get_list();
		$long      = $this->row_by_id( $long_list, 'hello.php' );

		$this->assertSame( 1, $short_list['delay_updates'] );
		$this->assertSame( 4, $long_list['delay_updates'] );
		$this->assertSame(
			gmdate( 'Y-m-d H:i', $stamp + DAY_IN_SECONDS ),
			$short['Schedule']
		);
		$this->assertSame(
			gmdate( 'Y-m-d H:i', $stamp + ( 4 * DAY_IN_SECONDS ) ),
			$long['Schedule']
		);
		$this->assertNotSame( $short['Schedule'], $long['Schedule'] );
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
				'plugin_auto_updates_patches_only' => 'on',
				'delay_updates'                    => 1,
			),
			$this->hello_offer( '1.0.1' ),
			$this->hello_stamp( $stamp, '1.0.1' ),
			$this->hello_plugin( '1.0.0' )
		);

		$row = $this->row_by_id( Upcoming::get_list(), 'hello.php' );

		$this->assertSame(
			gmdate( 'Y-m-d H:i', $stamp + DAY_IN_SECONDS ),
			$row['Schedule']
		);
	}

	/**
	 * A matching upgrade notice still receives an install time.
	 */
	public function test_upgrade_notice_keyword_keeps_a_non_patch_on_the_schedule(): void {
		$stamp = time();
		$this->stub_site_clock();
		MonkeyFunctions\when( 'wp_strip_all_tags' )->returnArg( 1 );
		$this->stub_list_helpers(
			array(
				'plugin_auto_updates_patches_only' => 'on',
				'upgrade_notice_keywords_enabled'  => true,
				'delay_updates'                    => 1,
			),
			$this->hello_offer( '2.0.0', 'This release fixes a security issue.' ),
			$this->hello_stamp( $stamp, '2.0.0' ),
			$this->hello_plugin( '1.0.0' )
		);

		$row = $this->row_by_id( Upcoming::get_list(), 'hello.php' );

		$this->assertSame(
			gmdate( 'Y-m-d H:i', $stamp + DAY_IN_SECONDS ),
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

		$row = $this->row_by_id( Upcoming::get_list(), 'hello.php' );

		$this->assertTrue( $row['Skipped'] );
		$this->assertSame( 'skipped', $row['Status'] );
		$this->assertSame( 'Skipped', $row['Schedule'] );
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

		$row = $this->row_by_id( Upcoming::get_list(), 'hello.php' );

		$this->assertSame( 'Held by patch-only policy', $row['Schedule'] );
		$this->assertNotSame(
			gmdate( 'Y-m-d H:i', $stamp + DAY_IN_SECONDS ),
			$row['Schedule']
		);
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
		MonkeyFunctions\when( 'wp_get_themes' )->justReturn( array() );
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
