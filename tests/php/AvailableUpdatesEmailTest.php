<?php
/**
 * Tests for available update reports.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use ReflectionClass;
use ReflectionMethod;
use UpdateBee\Admin\Ajax;
use UpdateBee\Discord\Discord_Available_Updates;
use UpdateBee\Emails\Available_Updates;
use UpdateBee\Emails\Email_Updates_Available;
use UpdateBee\Emails\Emails;
use UpdateBee\Options;
use UpdateBee\Slack\Slack_Available_Updates;
use UpdateBee\Updates\Hide_Blocked_Updates;
use UpdateBee\Updates\Version_Controlled;

/**
 * Available updates email test case.
 */
class AvailableUpdatesEmailTest extends TestCase {

	/**
	 * Directories and files created by a test.
	 *
	 * @var array<int, string>
	 */
	private $created = array();

	/**
	 * Reset options between tests.
	 */
	protected function tearDown(): void {
		foreach ( array_reverse( $this->created ) as $path ) {
			$this->remove_fixture( $path );
		}
		$this->created = array();
		Version_Controlled::flush_cache();
		Options::flush_cache();
		$this->reset_hide_blocked_singleton();
		$_POST = array();
		parent::tearDown();
	}

	/**
	 * Build rows skips core when versions match.
	 */
	public function test_build_rows_skips_core_with_no_version_change(): void {
		MonkeyFunctions\when( 'current_time' )->justReturn( '2026-01-01 12:00:00' );
		MonkeyFunctions\when( 'esc_url' )->returnArg( 1 );
		MonkeyFunctions\when( 'esc_url_raw' )->returnArg( 1 );

		$core = (object) array(
			'version_checked' => '6.8.1',
			'updates'         => array(
				(object) array(
					'version'  => '6.8.1',
					'response' => 'latest',
				),
			),
		);

		$rows = Available_Updates::build_rows(
			$core,
			null,
			null,
			array(
				'core'         => true,
				'plugins'      => false,
				'themes'       => false,
				'translations' => false,
			)
		);

		$this->assertSame( array(), $rows );
	}

	/**
	 * Build rows includes a pending core update.
	 */
	public function test_build_rows_includes_core_update(): void {
		MonkeyFunctions\when( 'current_time' )->justReturn( '2026-01-01 12:00:00' );
		MonkeyFunctions\when( 'esc_url' )->returnArg( 1 );
		MonkeyFunctions\when( 'esc_url_raw' )->returnArg( 1 );

		$core = (object) array(
			'version_checked' => '6.8',
			'updates'         => array(
				(object) array(
					'version'  => '6.8.1',
					'response' => 'upgrade',
				),
			),
		);

		$rows = Available_Updates::build_rows(
			$core,
			null,
			null,
			array(
				'core'         => true,
				'plugins'      => false,
				'themes'       => false,
				'translations' => false,
			)
		);

		$this->assertCount( 1, $rows );
		$this->assertSame( 'core', $rows[0]['update_type'] );
		$this->assertSame( '6.8', $rows[0]['from_version'] );
		$this->assertSame( '6.8.1', $rows[0]['to_version'] );
		$this->assertStringContainsString( 'Version_6.8.1', $rows[0]['detail_url'] );
	}

	/**
	 * Email template adds a Details column when detail URLs exist.
	 */
	public function test_email_template_renders_details_column(): void {
		MonkeyFunctions\when( 'home_url' )->justReturn( 'https://example.com/' );
		MonkeyFunctions\when( 'get_bloginfo' )->alias(
			static function ( $show = '' ) {
				return 'name' === $show ? 'Example' : '';
			}
		);
		MonkeyFunctions\when( 'esc_url' )->returnArg( 1 );
		MonkeyFunctions\when( 'esc_url_raw' )->returnArg( 1 );
		MonkeyFunctions\when( 'esc_html' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_next_scheduled' )->justReturn( false );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'admin_url' )->justReturn( 'https://example.com/wp-admin/tools.php?page=updatebee' );
		MonkeyFunctions\when( 'add_query_arg' )->returnArg( 2 );
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'is_network_admin' )->justReturn( false );
		MonkeyFunctions\when( 'is_plugin_active_for_network' )->justReturn( false );

		$html = Emails::get_update_report_email(
			array(
				array(
					'name'         => 'Akismet',
					'update_type'  => 'plugin',
					'from_version' => '5.0',
					'to_version'   => '5.1',
					'date'         => '2026-01-01',
					'detail_url'   => 'https://wordpress.org/plugins/akismet/#developers',
					'detail_label' => 'Changelog',
				),
			),
			'Available updates',
			'Intro',
			'updatebee_email_updates_available_report'
		);

		$this->assertStringContainsString( 'Details', $html );
		$this->assertStringContainsString( 'Changelog', $html );
	}

	/**
	 * Slack available digest posts to the webhook.
	 */
	public function test_slack_available_send_posts_webhook(): void {
		$this->expectNotToPerformAssertions();
		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key, $fallback = false ) {
				if ( 'updatebee_options' === $key ) {
					return array(
						'slack_webhook_url' => 'https://hooks.slack.com/services/test',
						'slack_enabled'     => true,
					);
				}
				return $fallback;
			}
		);
		MonkeyFunctions\when( 'wp_parse_args' )->alias(
			static function ( $args, $defaults ) {
				return array_merge( (array) $defaults, (array) $args );
			}
		);
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		MonkeyFunctions\when( 'get_bloginfo' )->justReturn( 'Example' );
		MonkeyFunctions\when( 'home_url' )->justReturn( 'https://example.com/' );
		MonkeyFunctions\when( 'esc_url' )->returnArg( 1 );
		MonkeyFunctions\when( 'esc_url_raw' )->returnArg( 1 );
		MonkeyFunctions\when( 'esc_html' )->returnArg( 1 );
		MonkeyFunctions\when( 'esc_url_raw' )->returnArg( 1 );
		MonkeyFunctions\when( 'admin_url' )->justReturn( 'https://example.com/wp-admin/update-core.php' );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'is_network_admin' )->justReturn( false );
		MonkeyFunctions\when( 'is_plugin_active_for_network' )->justReturn( false );
		MonkeyFunctions\when( 'add_query_arg' )->returnArg( 2 );
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );

		MonkeyFunctions\expect( 'wp_safe_remote_post' )->once();

		$slack = new Slack_Available_Updates();
		$slack->send_report(
			array(
				array(
					'name'          => 'Akismet',
					'update_type'   => 'plugin',
					'from_version'  => '5.0',
					'to_version'    => '5.1',
					'update_status' => 'available',
				),
			)
		);
	}

	/**
	 * Send now rejects requests with no delivery channel.
	 */
	public function test_send_now_requires_recipients_or_slack(): void {
		MonkeyFunctions\when( 'check_ajax_referer' )->justReturn( true );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'is_network_admin' )->justReturn( false );
		MonkeyFunctions\when( 'is_plugin_active_for_network' )->justReturn( false );
		MonkeyFunctions\when( 'current_user_can' )->justReturn( true );
		MonkeyFunctions\when( 'wp_parse_args' )->alias(
			static function ( $args, $defaults ) {
				return array_merge( (array) $defaults, (array) $args );
			}
		);
		MonkeyFunctions\when( 'get_site_option' )->justReturn( array() );
		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_send_json_error' )->alias(
			static function (): void {
				throw new \RuntimeException( 'json-error' );
			}
		);

		$_POST = array(
			'toField'     => array(),
			'bccField'    => array(),
			'notifySlack' => 'false',
		);

		$report = new Email_Updates_Available();

		// WordPress ends the request inside wp_send_json_error(). The test double stops the same way.
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'json-error' );
		$report->ajax_send_now();
	}

	/**
	 * An explicit empty recipient list does not fall back to saved addresses.
	 */
	public function test_send_now_empty_lists_do_not_reuse_saved_recipients(): void {
		MonkeyFunctions\when( 'check_ajax_referer' )->justReturn( true );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'is_network_admin' )->justReturn( false );
		MonkeyFunctions\when( 'is_plugin_active_for_network' )->justReturn( false );
		MonkeyFunctions\when( 'current_user_can' )->justReturn( true );
		MonkeyFunctions\when( 'wp_parse_args' )->alias(
			static function ( $args, $defaults ) {
				return array_merge( (array) $defaults, (array) $args );
			}
		);
		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key, $fallback = array() ) {
				if ( 'updatebee_email_updates_available' === $key ) {
					return array(
						'to_field'  => array( 'saved@example.com' ),
						'bcc_field' => array( 'bcc@example.com' ),
					);
				}
				return $fallback;
			}
		);
		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_send_json_error' )->alias(
			static function ( $data = null ): void {
				$message = '';
				if ( is_array( $data ) && isset( $data['message'] ) ) {
					$message = (string) $data['message'];
				}

				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double, not rendered output.
				throw new \RuntimeException( $message );
			}
		);

		$_POST = array(
			'toField'       => array( '' ),
			'bccField'      => array( '' ),
			'notifySlack'   => 'false',
			'notifyDiscord' => 'false',
		);

		$report = new Email_Updates_Available();

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Enter at least one email address or enable Slack or Discord notifications.' );
		$report->ajax_send_now();
	}

	/**
	 * Immediate report hook is disabled for available updates.
	 */
	public function test_maybe_send_immediate_report_is_noop(): void {
		$report = new Email_Updates_Available();
		$report->maybe_send_immediate_report(
			array(
				array( 'name' => 'Test' ),
			)
		);
		$this->assertTrue( true );
	}

	/**
	 * Slack available message includes headline text.
	 */
	public function test_slack_available_message_headline(): void {
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		MonkeyFunctions\when( 'get_bloginfo' )->justReturn( 'Example' );
		MonkeyFunctions\when( 'home_url' )->justReturn( 'https://example.com/' );
		MonkeyFunctions\when( 'esc_url' )->returnArg( 1 );
		MonkeyFunctions\when( 'esc_url_raw' )->returnArg( 1 );
		MonkeyFunctions\when( 'esc_html' )->returnArg( 1 );
		MonkeyFunctions\when( 'esc_url_raw' )->returnArg( 1 );
		MonkeyFunctions\when( 'admin_url' )->justReturn( 'https://example.com/wp-admin/update-core.php' );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'is_network_admin' )->justReturn( false );
		MonkeyFunctions\when( 'is_plugin_active_for_network' )->justReturn( false );
		MonkeyFunctions\when( 'add_query_arg' )->returnArg( 2 );
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );

		$slack   = new Slack_Available_Updates();
		$message = $slack->build_message(
			array(
				array(
					'name'         => 'Akismet',
					'update_type'  => 'plugin',
					'from_version' => '5.0',
					'to_version'   => '5.1',
					'detail_url'   => '',
					'detail_label' => '',
				),
			)
		);

		$this->assertStringContainsString( 'Updates available', $message['blocks'][0]['text']['text'] );
	}

	/**
	 * Discord available digest posts an embed, not Slack blocks.
	 */
	public function test_discord_available_send_posts_embed(): void {
		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key, $fallback = false ) {
				if ( 'updatebee_options' === $key ) {
					return array(
						'discord_webhook_url' => 'https://discord.com/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz',
						'discord_enabled'     => true,
					);
				}
				return $fallback;
			}
		);
		MonkeyFunctions\when( 'wp_parse_args' )->alias(
			static function ( $args, $defaults ) {
				return array_merge( (array) $defaults, (array) $args );
			}
		);
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		MonkeyFunctions\when( 'get_bloginfo' )->justReturn( 'Example' );
		MonkeyFunctions\when( 'home_url' )->justReturn( 'https://example.com/' );
		MonkeyFunctions\when( 'esc_url_raw' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_json_encode' )->alias(
			static function ( $data ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test double for wp_json_encode().
				return (string) json_encode( $data );
			}
		);
		MonkeyFunctions\when( 'admin_url' )->justReturn( 'https://example.com/wp-admin/tools.php?page=updatebee' );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'add_query_arg' )->returnArg( 2 );
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_parse_url' )->alias(
			static function ( $url ) {
				$parts = parse_url( (string) $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Stub for wp_parse_url().
				return false === $parts ? false : $parts;
			}
		);
		MonkeyFunctions\when( '_n' )->alias(
			static function ( $single, $plural, $number ) {
				unset( $plural );
				return sprintf( $single, $number );
			}
		);

		$posted = array();
		MonkeyFunctions\when( 'wp_safe_remote_post' )->alias(
			static function ( $url, $args = array() ) use ( &$posted ) {
				unset( $url );
				$posted[] = isset( $args['body'] ) ? (string) $args['body'] : '';
				return array();
			}
		);

		$discord = new Discord_Available_Updates();
		$discord->send_report(
			array(
				array(
					'name'          => 'Akismet',
					'update_type'   => 'plugin',
					'from_version'  => '5.0',
					'to_version'    => '5.1',
					'update_status' => 'available',
				),
				array(
					'name'          => 'WooCommerce (fr_FR)',
					'update_type'   => 'translation',
					'from_version'  => '',
					'to_version'    => '11.3.1',
					'update_status' => 'available',
				),
			)
		);

		$this->assertCount( 1, $posted );
		$this->assertStringContainsString( '"embeds"', $posted[0] );
		$this->assertStringNotContainsString( '"blocks"', $posted[0] );
		$payload     = json_decode( $posted[0], true );
		$description = $payload['embeds'][0]['description'];
		$this->assertStringContainsString( 'Akismet — 5.0 → 5.1', $description );
		$this->assertStringContainsString( 'WooCommerce (fr_FR) → 11.3.1', $description );
		$this->assertStringNotContainsString( '— —', $description );
		$this->assertStringContainsString( 'Akismet', $posted[0] );
		$this->assertStringContainsString( 'update available', $posted[0] );
		$this->assertStringContainsString( 'Example', $posted[0] );
		$this->assertStringNotContainsString( '"fields"', $posted[0] );
		$this->assertFalse( $discord->send_report( array() ) );
	}

	/**
	 * A rejected Discord response is not reported as a successful send.
	 */
	public function test_deliver_report_does_not_claim_discord_when_the_webhook_fails(): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', ABSPATH . 'wp-content/plugins' );
		}

		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key, $fallback = false ) {
				if ( 'updatebee_options' === $key ) {
					return array(
						'discord_webhook_url' => 'https://discord.com/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz',
					);
				}
				return $fallback;
			}
		);
		MonkeyFunctions\when( 'get_site_transient' )->alias(
			static function ( $key ) {
				if ( 'update_plugins' === $key ) {
					return (object) array(
						'response' => array(
							'updatebee/updatebee.php' => (object) array(
								'new_version' => '9.9.9',
							),
						),
					);
				}
				return false;
			}
		);
		MonkeyFunctions\when( 'wp_parse_args' )->alias(
			static function ( $args, $defaults ) {
				return array_merge( (array) $defaults, (array) $args );
			}
		);
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		MonkeyFunctions\when( 'current_time' )->justReturn( '2026-01-01 12:00:00' );
		MonkeyFunctions\when( 'get_plugin_data' )->justReturn(
			array(
				'Name'    => 'UpdateBee',
				'Version' => '1.0.0',
			)
		);
		MonkeyFunctions\when( 'get_bloginfo' )->justReturn( 'Example' );
		MonkeyFunctions\when( 'home_url' )->justReturn( 'https://example.com/' );
		MonkeyFunctions\when( 'esc_url_raw' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_json_encode' )->alias(
			static function ( $data ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test double for wp_json_encode().
				return (string) json_encode( $data );
			}
		);
		MonkeyFunctions\when( 'admin_url' )->justReturn( 'https://example.com/wp-admin/tools.php?page=updatebee' );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'add_query_arg' )->returnArg( 2 );
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_parse_url' )->alias(
			static function ( $url ) {
				$parts = parse_url( (string) $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Stub for wp_parse_url().
				return false === $parts ? false : $parts;
			}
		);
		MonkeyFunctions\when( '_n' )->alias(
			static function ( $single, $plural, $number ) {
				unset( $plural );
				return sprintf( $single, $number );
			}
		);
		MonkeyFunctions\when( 'wp_safe_remote_post' )->justReturn(
			array(
				'response' => array(
					'code' => 400,
				),
			)
		);

		$report = new Email_Updates_Available();
		$method = new ReflectionMethod( Email_Updates_Available::class, 'deliver_report' );
		$method->setAccessible( true );
		$result = $method->invoke(
			$report,
			array(
				'notify_discord'       => true,
				'notify_slack'         => false,
				'to_field'             => array(),
				'bcc_field'            => array(),
				'include_plugins'      => true,
				'include_themes'       => false,
				'include_core'         => false,
				'include_translations' => false,
				'send_schedule'        => 'none',
			),
			false,
			false
		);

		$this->assertFalse( $result['delivered'] );
		$this->assertStringNotContainsString( 'sent to Discord', $result['message'] );
	}

	/**
	 * Refresh uses live plugin transients when capture copies were not stored.
	 */
	public function test_refresh_and_capture_falls_back_to_live_transients(): void {
		$plugins = (object) array(
			'response' => array(
				'hello.php' => (object) array(
					'new_version' => '2.0',
				),
			),
		);

		MonkeyFunctions\when( 'add_filter' )->justReturn( true );
		MonkeyFunctions\when( 'remove_filter' )->justReturn( true );
		MonkeyFunctions\when( 'delete_site_transient' )->justReturn( true );
		MonkeyFunctions\when( 'wp_version_check' )->justReturn( null );
		MonkeyFunctions\when( 'wp_update_plugins' )->justReturn( null );
		MonkeyFunctions\when( 'wp_update_themes' )->justReturn( null );
		MonkeyFunctions\when( 'get_site_transient' )->alias(
			function ( $key ) use ( $plugins ) {
				if ( in_array( $key, array( Available_Updates::PLUGIN_CAPTURE_TRANSIENT, Available_Updates::THEME_CAPTURE_TRANSIENT, Available_Updates::CORE_CAPTURE_TRANSIENT ), true ) ) {
					return false;
				}
				if ( 'update_plugins' === $key ) {
					return $plugins;
				}

				return false;
			}
		);

		$data = Available_Updates::refresh_and_capture();

		$this->assertSame( $plugins, $data['plugins'] );
	}

	/**
	 * A newer plugin version is returned without the package URL.
	 */
	public function test_plugin_offer_returns_newer_version(): void {
		$this->stub_offer_helpers( '1.0' );

		$offer = Available_Updates::plugin_offer( 'akismet/akismet.php' );

		$this->assertIsArray( $offer );
		$this->assertSame( '2.0', $offer['new_version'] );
		$this->assertSame( 'Security release.', $offer['upgrade_notice'] );
		$this->assertTrue( $offer['has_package'] );
		$this->assertSame( 'update-nonce', $offer['nonce'] );
		$this->assertFalse( $offer['skipped'] );
		$this->assertSame( 'update-nonce', $offer['skip_nonce'] );
		$this->assertArrayNotHasKey( 'package', $offer );
	}

	/**
	 * A stored skip for the offered version is reported on the plugin offer.
	 */
	public function test_plugin_offer_reports_skipped_version(): void {
		$this->stub_offer_helpers( '1.0' );
		$this->stub_options(
			array(
				'skipped_plugin_versions' => array(
					'akismet/akismet.php' => '2.0',
				),
			)
		);

		$offer = Available_Updates::plugin_offer( 'akismet/akismet.php' );

		$this->assertIsArray( $offer );
		$this->assertTrue( $offer['skipped'] );
	}

	/**
	 * An offer is omitted when the installed version already matches.
	 */
	public function test_plugin_offer_returns_null_when_versions_match(): void {
		$this->stub_offer_helpers( '2.0' );

		$this->assertNull( Available_Updates::plugin_offer( 'akismet/akismet.php' ) );
	}

	/**
	 * A missing upgrade notice stays an empty string.
	 */
	public function test_plugin_offer_empty_upgrade_notice_stays_empty(): void {
		$this->stub_offer_helpers(
			'1.0',
			(object) array(
				'new_version'    => '2.0',
				'upgrade_notice' => '',
				'package'        => 'https://downloads.example.com/akismet.zip',
			)
		);

		$offer = Available_Updates::plugin_offer( 'akismet/akismet.php' );

		$this->assertIsArray( $offer );
		$this->assertSame( '', $offer['upgrade_notice'] );
	}

	/**
	 * A blocked plugin still has an offer because the transient is read unfiltered.
	 */
	public function test_plugin_offer_includes_blocked_plugin(): void {
		$this->stub_offer_helpers( '5.0' );
		$this->stub_options(
			array(
				'blocked_plugins' => array( 'akismet' ),
			)
		);

		$plugins = (object) array(
			'response' => array(
				'akismet/akismet.php' => (object) array(
					'new_version'    => '5.1',
					'upgrade_notice' => '',
					'package'        => 'https://downloads.example.com/akismet.zip',
				),
			),
		);
		$hide    = Hide_Blocked_Updates::get_instance();
		MonkeyFunctions\when( 'get_site_transient' )->alias(
			static function ( $key ) use ( $hide, $plugins ) {
				if ( 'update_plugins' !== $key ) {
					return false;
				}

				return $hide->filter_plugins( $plugins );
			}
		);

		$offer = Available_Updates::plugin_offer( 'akismet/akismet.php' );

		$this->assertIsArray( $offer );
		$this->assertSame( '5.1', $offer['new_version'] );
	}

	/**
	 * A newer theme version includes its upgrade notice.
	 */
	public function test_theme_offer_returns_newer_version(): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', ABSPATH . 'wp-content/plugins' );
		}

		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_kses_post' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_create_nonce' )->justReturn( 'theme-nonce' );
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
			static function ( $key, $default_value = false ) {
				if ( 'updatebee_options' === $key ) {
					return array();
				}

				return $default_value;
			}
		);
		Options::flush_cache();
		MonkeyFunctions\when( 'wp_get_theme' )->alias(
			static function () {
				return new class() {
					/**
					 * Theme header value.
					 *
					 * @param string $key Header key.
					 * @return string
					 */
					public function get( $key ) {
						return 'Version' === $key ? '1.0' : '';
					}
				};
			}
		);
		MonkeyFunctions\when( 'get_site_transient' )->alias(
			static function ( $key ) {
				if ( 'update_themes' !== $key ) {
					return false;
				}

				return (object) array(
					'response' => array(
						'twentytwentyfour' => array(
							'new_version'    => '1.3',
							'upgrade_notice' => 'Fixes a security issue.',
							'package'        => 'https://downloads.example.com/theme.zip',
						),
					),
				);
			}
		);

		$offer = Available_Updates::theme_offer( 'twentytwentyfour' );

		$this->assertIsArray( $offer );
		$this->assertSame( '1.3', $offer['new_version'] );
		$this->assertSame( 'Fixes a security issue.', $offer['upgrade_notice'] );
		$this->assertTrue( $offer['has_package'] );
		$this->assertFalse( $offer['skipped'] );
		$this->assertSame( 'theme-nonce', $offer['skip_nonce'] );
		$this->assertArrayNotHasKey( 'package', $offer );
	}

	/**
	 * A blocked plugin is rejected before the upgrader runs.
	 */
	public function test_update_plugin_refuses_blocked_file_before_upgrader(): void {
		$this->stub_options(
			array(
				'blocked_plugins' => array( 'akismet' ),
			)
		);
		MonkeyFunctions\when( 'is_plugin_active_for_network' )->justReturn( false );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'is_network_admin' )->justReturn( false );
		MonkeyFunctions\when( 'current_user_can' )->alias(
			static function ( $capability ) {
				return in_array( $capability, array( 'manage_options', 'update_plugins' ), true );
			}
		);
		MonkeyFunctions\when( 'check_ajax_referer' )->justReturn( true );
		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'get_plugins' )->justReturn(
			array(
				'akismet/akismet.php' => array(
					'Name' => 'Akismet',
				),
			)
		);
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		MonkeyFunctions\when( 'wp_send_json_error' )->alias(
			static function ( $data = null ) {
				$message = '';
				if ( is_array( $data ) && isset( $data['message'] ) ) {
					$message = (string) $data['message'];
				}

				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double, not rendered output.
				throw new \RuntimeException( $message );
			}
		);
		MonkeyFunctions\expect( 'wp_update_plugins' )->never();

		$_POST = array(
			'file'  => 'akismet/akismet.php',
			'nonce' => 'test',
		);

		$ajax = new Ajax();

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Plugin updates are blocked.' );

		$ajax->update_plugin();
	}

	/**
	 * A Git checkout is rejected before the upgrader runs.
	 */
	public function test_update_plugin_refuses_version_controlled_file_before_upgrader(): void {
		$this->ensure_content_dirs();
		$slug      = $this->fixture_slug( 'ub-ajax-git' );
		$directory = rtrim( WP_PLUGIN_DIR, '/\\' ) . '/' . $slug;
		$file      = $slug . '/' . $slug . '.php';
		$this->make_fixture( $directory );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable checkout marker.
		mkdir( $directory . '/.git' );
		Version_Controlled::flush_cache();

		$this->stub_options( array() );
		MonkeyFunctions\when( 'is_plugin_active_for_network' )->justReturn( false );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'is_network_admin' )->justReturn( false );
		MonkeyFunctions\when( 'current_user_can' )->alias(
			static function ( $capability ) {
				return in_array( $capability, array( 'manage_options', 'update_plugins' ), true );
			}
		);
		MonkeyFunctions\when( 'check_ajax_referer' )->justReturn( true );
		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'get_plugins' )->justReturn(
			array(
				$file => array(
					'Name' => 'Git Plugin',
				),
			)
		);
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		$this->stub_json_error();
		MonkeyFunctions\expect( 'wp_update_plugins' )->never();

		$_POST = array(
			'file'  => $file,
			'nonce' => 'test',
		);

		$ajax = new Ajax();

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'This plugin is version controlled.' );

		$ajax->update_plugin();
	}

	/**
	 * A Git theme checkout is rejected before the upgrader runs.
	 */
	public function test_update_theme_refuses_version_controlled_stylesheet_before_upgrader(): void {
		$this->ensure_content_dirs();
		$stylesheet = $this->fixture_slug( 'ub-ajax-theme' );
		$directory  = rtrim( WP_CONTENT_DIR, '/\\' ) . '/themes/' . $stylesheet;
		$this->make_fixture( $directory );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable checkout marker.
		mkdir( $directory . '/.git' );
		Version_Controlled::flush_cache();

		$this->stub_options( array() );
		MonkeyFunctions\when( 'is_plugin_active_for_network' )->justReturn( false );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'is_network_admin' )->justReturn( false );
		MonkeyFunctions\when( 'current_user_can' )->alias(
			static function ( $capability ) {
				return in_array( $capability, array( 'manage_options', 'update_themes' ), true );
			}
		);
		MonkeyFunctions\when( 'check_ajax_referer' )->justReturn( true );
		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_get_themes' )->justReturn(
			array(
				$stylesheet => new \stdClass(),
			)
		);
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		$this->stub_json_error();
		MonkeyFunctions\expect( 'wp_update_themes' )->never();

		$_POST = array(
			'stylesheet' => $stylesheet,
			'nonce'      => 'test',
		);

		$ajax = new Ajax();

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'This theme is version controlled.' );

		$ajax->update_theme();
	}

	/**
	 * Stub the helpers used while reading one plugin offer.
	 *
	 * @param string $installed_version Installed plugin version.
	 * @param object $item              Update item.
	 */
	private function stub_offer_helpers( string $installed_version, $item = null ): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', ABSPATH . 'wp-content/plugins' );
		}

		if ( null === $item ) {
			$item = (object) array(
				'new_version'    => '2.0',
				'upgrade_notice' => 'Security release.',
				'package'        => 'https://downloads.example.com/akismet.zip',
			);
		}

		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_kses_post' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_create_nonce' )->justReturn( 'update-nonce' );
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
			static function ( $key, $default_value = false ) {
				if ( 'updatebee_options' === $key ) {
					return array();
				}

				return $default_value;
			}
		);
		Options::flush_cache();
		MonkeyFunctions\when( 'get_plugin_data' )->justReturn(
			array(
				'Version' => $installed_version,
			)
		);
		MonkeyFunctions\when( 'get_site_transient' )->alias(
			static function ( $key ) use ( $item ) {
				if ( 'update_plugins' !== $key ) {
					return false;
				}

				return (object) array(
					'response' => array(
						'akismet/akismet.php' => $item,
					),
				);
			}
		);
	}

	/**
	 * Store plugin options and clear the in-memory cache.
	 *
	 * @param array<string, mixed> $options Option overrides.
	 */
	private function stub_options( array $options ): void {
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
			static function ( $key, $default_value = false ) use ( $options ) {
				if ( 'updatebee_options' === $key ) {
					return $options;
				}

				return $default_value;
			}
		);
		Options::flush_cache();
	}

	/**
	 * Clear the hide-blocked singleton and its suspend flag.
	 */
	private function reset_hide_blocked_singleton(): void {
		$reflection = new ReflectionClass( Hide_Blocked_Updates::class );

		$instance = $reflection->getProperty( 'instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, null );

		$suspended = $reflection->getProperty( 'suspended' );
		$suspended->setAccessible( true );
		$suspended->setValue( null, false );
	}

	/**
	 * Point plugin and theme fixtures at the temporary WordPress root.
	 */
	private function ensure_content_dirs(): void {
		if ( ! defined( 'WP_CONTENT_DIR' ) ) {
			define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
		}

		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', ABSPATH . 'wp-content/plugins' );
		}
	}

	/**
	 * Create a directory and remember it for cleanup.
	 *
	 * A path that already exists is rejected and is not registered for deletion.
	 *
	 * @param string $directory Absolute path.
	 */
	private function make_fixture( string $directory ): void {
		if ( is_dir( $directory ) || is_file( $directory ) || is_link( $directory ) ) {
			$this->fail( 'Refusing to clean up a fixture path that already exists.' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable fixture directory.
		if ( ! mkdir( $directory, 0777, true ) ) {
			$this->fail( 'Fixture directory could not be created.' );
		}

		$this->created[] = $directory;
	}

	/**
	 * Unique fixture slug that cannot collide with a directory the test does not own.
	 *
	 * @param string $prefix Slug prefix.
	 * @return string Slug.
	 */
	private function fixture_slug( string $prefix ): string {
		return $prefix . '-' . str_replace( '.', '', uniqid( '', true ) );
	}

	/**
	 * Delete a file or directory tree.
	 *
	 * @param string $path Absolute path.
	 */
	private function remove_fixture( string $path ): void {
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

				$this->remove_fixture( $path . '/' . $item );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Disposable fixture cleanup.
		rmdir( $path );
	}

	/**
	 * Turn a JSON error response into an exception the test can catch.
	 */
	private function stub_json_error(): void {
		MonkeyFunctions\when( 'wp_send_json_error' )->alias(
			static function ( $data = null ) {
				$message = '';
				if ( is_array( $data ) && isset( $data['message'] ) ) {
					$message = (string) $data['message'];
				}

				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double, not rendered output.
				throw new \RuntimeException( $message );
			}
		);
	}
}
