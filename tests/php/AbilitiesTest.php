<?php
/**
 * Tests for the Abilities API registry.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use UpdateBee\Abilities\Actions;
use UpdateBee\Abilities\Manual_Run;
use UpdateBee\Abilities\Policy;
use UpdateBee\Abilities\Read;
use UpdateBee\Abilities\Receipt;
use UpdateBee\Abilities\Registry;
use UpdateBee\Logs;
use UpdateBee\Options;
use UpdateBee\Updates\Version_Controlled;

require_once __DIR__ . '/WP_Ajax_Upgrader_Skin_Stub.php';
require_once __DIR__ . '/Plugin_Upgrader_Stub.php';
require_once __DIR__ . '/Theme_Upgrader_Stub.php';
require_once __DIR__ . '/WP_Upgrader_Lock_Stub.php';

/**
 * Abilities API test case.
 */
class AbilitiesTest extends TestCase {

	/**
	 * Request id used by install tests.
	 */
	private const REQUEST_ID = '11111111-1111-4111-8111-111111111111';

	/**
	 * Ability arguments captured from wp_register_ability().
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private static $abilities = array();

	/**
	 * Stored manual-run records for the current test.
	 *
	 * @var array<string, mixed>
	 */
	private $manual_run_options = array();

	/**
	 * Site options returned to Options::get_options().
	 *
	 * @var array<string, mixed>
	 */
	private $site_options = array();

	/**
	 * Unix time stored in auto_updater.lock, or null when the lock is free.
	 *
	 * @var int|null
	 */
	private $updater_lock = null;

	/**
	 * Database object before this test.
	 *
	 * @var object|null
	 */
	private $wpdb_before = null;

	/**
	 * Category arguments captured from wp_register_ability_category().
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private static $categories = array();

	/**
	 * Reset shared option and registration state.
	 */
	protected function setUp(): void {
		parent::setUp();
		self::$abilities   = array();
		self::$categories  = array();
		$this->wpdb_before = $GLOBALS['wpdb'] ?? null;
		Options::flush_cache();
		Version_Controlled::flush_cache();
		ManualRunProbe::reset();
		$this->manual_run_options = array();
		$this->site_options       = array();
		$this->updater_lock       = null;
	}

	/**
	 * Clear the options cache after each test.
	 */
	protected function tearDown(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the database double after the test.
		$GLOBALS['wpdb'] = $this->wpdb_before;
		Logs::end_batch( 'manual' );
		Logs::end_batch( 'automatic' );
		Options::flush_cache();
		Version_Controlled::flush_cache();
		parent::tearDown();
	}

	/**
	 * Stub option helpers used by Options::get_options().
	 */
	private function stub_option_helpers(): void {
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
	}

	/**
	 * Registry registers the category and public abilities when the API hooks run.
	 */
	public function test_registers_category_and_abilities_on_hooks(): void {
		$hooks = array();

		MonkeyFunctions\when( 'add_action' )->alias(
			static function ( $hook, $callback ) use ( &$hooks ) {
				$hooks[ $hook ] = $callback;
				return true;
			}
		);
		MonkeyFunctions\when( 'wp_register_ability_category' )->alias(
			static function ( $slug, $args ) {
				self::$categories[ $slug ] = $args;
				return null;
			}
		);
		MonkeyFunctions\when( 'wp_register_ability' )->alias(
			static function ( $name, $args ) {
				self::$abilities[ $name ] = $args;
				return null;
			}
		);

		Registry::boot();

		$this->assertArrayHasKey( 'wp_abilities_api_categories_init', $hooks );
		$this->assertArrayHasKey( 'wp_abilities_api_init', $hooks );
		$this->assertIsCallable( $hooks['wp_abilities_api_categories_init'] );
		$this->assertIsCallable( $hooks['wp_abilities_api_init'] );

		$hooks['wp_abilities_api_categories_init']();
		$hooks['wp_abilities_api_init']();

		$this->assertArrayHasKey( 'updatebee', self::$categories );

		$expected = array(
			'updatebee/get-update-policy',
			'updatebee/list-plugins',
			'updatebee/list-themes',
			'updatebee/list-translations',
			'updatebee/get-available-updates',
			'updatebee/get-logs',
			'updatebee/get-log',
			'updatebee/get-update-run',
			'updatebee/get-fatal-findings',
			'updatebee/get-update-plan',
			'updatebee/get-update-schedule',
			'updatebee/set-update-policy',
			'updatebee/set-plugin-policy',
			'updatebee/set-theme-policy',
			'updatebee/set-translation-policy',
			'updatebee/refresh-updates',
			'updatebee/schedule-update-checks',
			'updatebee/run-auto-updates',
			'updatebee/install-plugin-update',
			'updatebee/install-theme-update',
		);

		$install_permissions = array(
			'updatebee/install-plugin-update' => array( Registry::class, 'can_install_plugin_update' ),
			'updatebee/install-theme-update'  => array( Registry::class, 'can_install_theme_update' ),
		);

		foreach ( $expected as $name ) {
			$this->assertArrayHasKey( $name, self::$abilities );
			$this->assertTrue( self::$abilities[ $name ]['meta']['public'] );
			$this->assertTrue( self::$abilities[ $name ]['meta']['show_in_rest'] );
			$permission = $install_permissions[ $name ] ?? array( Registry::class, 'can_execute' );
			$this->assertSame( $permission, self::$abilities[ $name ]['permission_callback'] );
		}

		$this->assertTrue( self::$abilities['updatebee/get-update-policy']['meta']['annotations']['readonly'] );
		$this->assertFalse( self::$abilities['updatebee/get-update-policy']['meta']['annotations']['destructive'] );
		$this->assertTrue( self::$abilities['updatebee/get-update-plan']['meta']['annotations']['readonly'] );
		$this->assertTrue( self::$abilities['updatebee/get-update-plan']['meta']['annotations']['idempotent'] );
		$this->assertFalse( self::$abilities['updatebee/get-update-plan']['meta']['annotations']['destructive'] );
		$this->assertStringContainsString( 'does not install updates', self::$abilities['updatebee/get-update-plan']['description'] );
		$this->assertTrue( self::$abilities['updatebee/run-auto-updates']['meta']['annotations']['destructive'] );
		$this->assertFalse( self::$abilities['updatebee/run-auto-updates']['meta']['annotations']['readonly'] );
		$this->assertFalse( self::$abilities['updatebee/run-auto-updates']['meta']['annotations']['idempotent'] );
		$this->assertStringContainsString( 'can change the site', self::$abilities['updatebee/run-auto-updates']['description'] );
		$this->assertFalse( self::$abilities['updatebee/run-auto-updates']['input_schema']['additionalProperties'] );
		$this->assertArrayHasKey( 'request_id', self::$abilities['updatebee/run-auto-updates']['input_schema']['properties'] );
		$this->assertTrue( self::$abilities['updatebee/get-update-run']['meta']['annotations']['readonly'] );
		$this->assertFalse( self::$abilities['updatebee/get-update-run']['meta']['annotations']['destructive'] );
		$this->assertTrue( self::$abilities['updatebee/get-update-run']['meta']['annotations']['idempotent'] );
		$this->assertStringContainsString( 'does not install updates', self::$abilities['updatebee/get-update-run']['description'] );
		$this->assertSame( array( 'run_id' ), self::$abilities['updatebee/get-update-run']['input_schema']['required'] );

		foreach ( array( 'updatebee/install-plugin-update', 'updatebee/install-theme-update' ) as $name ) {
			$this->assertFalse( self::$abilities[ $name ]['meta']['annotations']['readonly'] );
			$this->assertTrue( self::$abilities[ $name ]['meta']['annotations']['destructive'] );
			$this->assertTrue( self::$abilities[ $name ]['meta']['annotations']['idempotent'] );
			$this->assertStringContainsString( 'same request_id again returns the earlier result', self::$abilities[ $name ]['description'] );
			$this->assertStringContainsString( 'different version is refused', self::$abilities[ $name ]['description'] );
			$this->assertStringContainsString( 'does not update any other', self::$abilities[ $name ]['description'] );
			$this->assertFalse( self::$abilities[ $name ]['input_schema']['additionalProperties'] );
			$this->assertContains( 'request_id', self::$abilities[ $name ]['input_schema']['required'] );
			$this->assertContains( 'version', self::$abilities[ $name ]['input_schema']['required'] );
		}

		$this->assertContains( 'file', self::$abilities['updatebee/install-plugin-update']['input_schema']['required'] );
		$this->assertContains( 'stylesheet', self::$abilities['updatebee/install-theme-update']['input_schema']['required'] );
	}

	/**
	 * Policy output includes flags and omits the Slack webhook URL.
	 */
	public function test_get_update_policy_omits_secrets(): void {
		$this->stub_option_helpers();
		MonkeyFunctions\expect( 'get_site_option' )
			->once()
			->with( 'updatebee_options', array() )
			->andReturn(
				array(
					'major_auto_updates' => 'on',
					'slack_webhook_url'  => 'https://hooks.slack.com/services/T00/B00/secret',
					'branding_name'      => 'Secret Brand',
				)
			);

		$policy = Read::get_update_policy();

		$this->assertSame( 'on', $policy['major_auto_updates'] );
		$this->assertSame( 'on', $policy['minor_auto_updates'] );
		$this->assertTrue( $policy['slack_configured'] );
		$this->assertFalse( $policy['discord_configured'] );
		$this->assertArrayNotHasKey( 'slack_webhook_url', $policy );
		$this->assertArrayNotHasKey( 'discord_webhook_url', $policy );
		$this->assertArrayNotHasKey( 'branding_name', $policy );
		$this->assertArrayNotHasKey( 'branding_description', $policy );
		$this->assertNotSame( 'https://hooks.slack.com/services/T00/B00/secret', $policy['upgrade_notice_keywords'] );
	}

	/**
	 * A saved Discord webhook is reported as configured without returning the URL.
	 */
	public function test_get_update_policy_reports_discord_without_url(): void {
		$this->stub_option_helpers();
		MonkeyFunctions\when( 'wp_parse_url' )->alias(
			static function ( $url ) {
				$parts = parse_url( (string) $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Stub for wp_parse_url().
				return false === $parts ? false : $parts;
			}
		);
		MonkeyFunctions\expect( 'get_site_option' )
			->once()
			->with( 'updatebee_options', array() )
			->andReturn(
				array(
					'discord_webhook_url' => 'https://discord.com/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz',
				)
			);

		$policy = Read::get_update_policy();

		$this->assertTrue( $policy['discord_configured'] );
		$this->assertArrayNotHasKey( 'discord_webhook_url', $policy );
	}

	/**
	 * Unknown policy keys are rejected before anything is saved.
	 */
	public function test_set_update_policy_rejects_unknown_keys(): void {
		$result = Policy::set_update_policy(
			array(
				'slack_webhook_url' => 'https://hooks.slack.com/services/T00/B00/secret',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'updatebee_unknown_policy_key', $result->get_error_code() );
	}

	/**
	 * A known on/off key is persisted through Options.
	 */
	public function test_set_update_policy_persists_known_key(): void {
		$this->stub_option_helpers();
		MonkeyFunctions\expect( 'get_site_option' )
			->once()
			->with( 'updatebee_options', array() )
			->andReturn( array() );
		MonkeyFunctions\expect( 'update_site_option' )
			->once()
			->with(
				'updatebee_options',
				\Mockery::on(
					static function ( $options ) {
						return is_array( $options ) && 'on' === $options['plugin_auto_updates'];
					}
				)
			)
			->andReturn( true );

		$updated = Policy::set_update_policy(
			array(
				'plugin_auto_updates' => 'on',
			)
		);

		$this->assertIsArray( $updated );
		$this->assertSame( 'on', $updated['plugin_auto_updates'] );
		$this->assertArrayNotHasKey( 'slack_webhook_url', $updated );
	}

	/**
	 * A failed option write is reported as a policy save failure.
	 */
	public function test_set_update_policy_reports_save_failure(): void {
		$this->stub_option_helpers();
		MonkeyFunctions\when( 'get_site_option' )->justReturn( array() );
		MonkeyFunctions\when( 'update_site_option' )->justReturn( false );

		$result = Policy::set_update_policy(
			array(
				'plugin_auto_updates' => 'on',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'updatebee_policy_save_failed', $result->get_error_code() );
	}

	/**
	 * An invalid translation field rejects the request before an earlier valid field is saved.
	 */
	public function test_set_translation_policy_validates_all_fields_before_saving(): void {
		MonkeyFunctions\when( 'wp_get_available_translations' )->justReturn(
			array(
				'da_DK' => array(
					'english_name' => 'Danish',
				),
			)
		);
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		MonkeyFunctions\expect( 'update_site_option' )->never();

		$result = Policy::set_translation_policy(
			array(
				'slug'        => 'da_DK',
				'auto_update' => true,
				'blocked'     => 'yes',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'updatebee_invalid_policy_value', $result->get_error_code() );
	}

	/**
	 * An invalid field rejects the request before an earlier valid field is saved.
	 */
	public function test_set_plugin_policy_validates_all_fields_before_saving(): void {
		MonkeyFunctions\when( 'get_plugins' )->justReturn(
			array(
				'akismet/akismet.php' => array(
					'Name' => 'Akismet',
				),
			)
		);
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		MonkeyFunctions\expect( 'update_site_option' )->never();

		$result = Policy::set_plugin_policy(
			array(
				'file'    => 'akismet/akismet.php',
				'blocked' => true,
				'notes'   => 12,
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'updatebee_invalid_policy_value', $result->get_error_code() );
	}

	/**
	 * Missing plugin files do not change policy.
	 */
	public function test_set_plugin_policy_returns_error_for_missing_file(): void {
		MonkeyFunctions\when( 'get_plugins' )->justReturn( array() );
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );

		$result = Policy::set_plugin_policy(
			array(
				'file'        => 'missing/missing.php',
				'auto_update' => true,
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'updatebee_plugin_not_found', $result->get_error_code() );
	}

	/**
	 * An empty updater run is reported as nothing installed.
	 *
	 * A held major release is not attempted, so the updater returns no results
	 * and the installed version stays unchanged.
	 */
	public function test_run_auto_updates_reports_when_nothing_installed(): void {
		$this->stub_force_update_run(
			static function () {
				return array();
			}
		);

		$result = Actions::run_auto_updates();

		$this->assertSame( 'No updates were installed.', $result['message'] );
		$this->assertSame( '11111111-1111-4111-8111-111111111111', $result['run_id'] );
		$this->assertSame( 'no_changes', $result['items'][0]['outcome'] );
	}

	/**
	 * The ability message uses the updates WordPress actually installed.
	 */
	public function test_run_auto_updates_reports_updater_results(): void {
		MonkeyFunctions\when( '_n' )->alias(
			static function ( $singular, $plural, $count ) {
				return 1 === $count ? $singular : $plural;
			}
		);
		MonkeyFunctions\when( 'number_format_i18n' )->alias( 'strval' );

		$this->stub_force_update_run(
			static function () {
				return array(
					'plugin' => array(
						(object) array( 'result' => true ),
					),
				);
			}
		);

		$result = Actions::run_auto_updates();

		$this->assertSame( '1 plugin updated.', $result['message'] );
		$this->assertSame( '11111111-1111-4111-8111-111111111111', $result['run_id'] );
		$this->assertSame( array(), $result['items'] );
	}

	/**
	 * A caller-supplied request id is the automatic run id.
	 */
	public function test_run_auto_updates_uses_the_request_id_as_the_run_id(): void {
		$this->stub_force_update_run(
			static function () {
				return array();
			}
		);

		$result = Actions::run_auto_updates(
			array(
				'request_id' => '33333333-3333-4333-8333-333333333333',
			)
		);

		$this->assertSame( '33333333-3333-4333-8333-333333333333', $result['run_id'] );
	}

	/**
	 * An invalid request id does not start an automatic run.
	 */
	public function test_run_auto_updates_refuses_an_invalid_request_id(): void {
		MonkeyFunctions\when( 'wp_is_uuid' )->justReturn( false );
		MonkeyFunctions\expect( 'wp_maybe_auto_update' )->never();

		$result = Actions::run_auto_updates(
			array(
				'request_id' => 'not-a-uuid',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'updatebee_invalid_run', $result->get_error_code() );
	}

	/**
	 * Stub a force-update run so the ability sees chosen updater results.
	 *
	 * @param callable $results Results WordPress would return.
	 */
	private function stub_force_update_run( callable $results ): void {
		$this->stub_receipt_helpers();
		MonkeyFunctions\when( 'wp_generate_uuid4' )->justReturn( '11111111-1111-4111-8111-111111111111' );
		MonkeyFunctions\when( 'wp_is_uuid' )->alias(
			static function ( $uuid ) {
				return is_string( $uuid ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid );
			}
		);
		$this->stub_option_helpers();
		MonkeyFunctions\when( 'get_site_option' )->justReturn( array() );
		MonkeyFunctions\when( 'get_site_transient' )->justReturn( (object) array( 'response' => array() ) );
		$stored_options = array();
		MonkeyFunctions\when( 'get_option' )->alias(
			static function ( $key, $fallback = false ) use ( &$stored_options ) {
				return $stored_options[ $key ] ?? $fallback;
			}
		);
		MonkeyFunctions\when( 'add_option' )->alias(
			static function ( $key, $value = '' ) use ( &$stored_options ) {
				if ( array_key_exists( $key, $stored_options ) ) {
					return false;
				}

				$stored_options[ $key ] = $value;
				return true;
			}
		);
		MonkeyFunctions\when( 'update_option' )->alias(
			static function ( $key, $value ) use ( &$stored_options ) {
				$stored_options[ $key ] = $value;
				return true;
			}
		);
		MonkeyFunctions\when( 'delete_option' )->justReturn( true );
		MonkeyFunctions\when( 'wp_cache_delete' )->justReturn( true );
		MonkeyFunctions\when( 'add_filter' )->justReturn( true );
		MonkeyFunctions\when( 'remove_filter' )->justReturn( true );
		MonkeyFunctions\when( 'remove_action' )->justReturn( true );

		$hooks = array();
		MonkeyFunctions\when( 'add_action' )->alias(
			static function ( $hook, $callback ) use ( &$hooks ) {
				$hooks[ $hook ][] = $callback;
				return true;
			}
		);
		MonkeyFunctions\when( 'wp_maybe_auto_update' )->alias(
			static function () use ( &$hooks, $results ) {
				foreach ( $hooks['automatic_updates_complete'] ?? array() as $callback ) {
					$callback( $results() );
				}
			}
		);
	}

	/**
	 * The update plan names the plugin, both versions, and the predicted action.
	 */
	public function test_get_update_plan_returns_offer_fields(): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() );
		}
		$this->stub_option_helpers();
		MonkeyFunctions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);
		MonkeyFunctions\when( 'add_filter' )->justReturn( true );
		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_kses_post' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		MonkeyFunctions\when( 'wp_get_scheduled_event' )->justReturn( false );
		MonkeyFunctions\when( 'wp_get_themes' )->justReturn( array() );
		MonkeyFunctions\when( 'get_plugin_data' )->justReturn(
			array(
				'Version' => '1.0',
			)
		);
		MonkeyFunctions\when( 'get_plugins' )->justReturn(
			array(
				'hello.php' => array(
					'Name'    => 'Hello Dolly',
					'Version' => '1.0',
				),
			)
		);
		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key, $default_value = false ) {
				if ( 'updatebee_options' === $key ) {
					return array(
						'plugin_auto_updates' => 'on',
					);
				}

				return $default_value;
			}
		);
		MonkeyFunctions\when( 'get_site_transient' )->alias(
			static function ( $key ) {
				if ( 'update_plugins' !== $key ) {
					return false;
				}

				return (object) array(
					'response' => array(
						'hello.php' => (object) array(
							'new_version' => '1.1',
							'package'     => '',
						),
					),
				);
			}
		);

		$plan = Read::get_update_plan();

		$this->assertArrayHasKey( 'items', $plan );
		$this->assertCount( 1, $plan['items'] );
		$this->assertSame( 'plugin', $plan['items'][0]['type'] );
		$this->assertSame( 'hello.php', $plan['items'][0]['id'] );
		$this->assertSame( '1.0', $plan['items'][0]['from_version'] );
		$this->assertSame( '1.1', $plan['items'][0]['to_version'] );
		$this->assertSame( 'skip', $plan['items'][0]['action'] );
		$this->assertSame( 'no_package', $plan['items'][0]['reason'] );
		$this->assertNull( $plan['items'][0]['next_eligible_run'] );
	}

	/**
	 * The permission callback denies users who cannot manage settings.
	 */
	public function test_permission_callback_denies_users_without_access(): void {
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'is_network_admin' )->justReturn( false );
		MonkeyFunctions\when( 'is_plugin_active_for_network' )->justReturn( false );
		MonkeyFunctions\when( 'current_user_can' )->justReturn( false );

		$this->assertFalse( Registry::can_execute() );
	}

	/**
	 * Read access does not grant plugin or theme installs, and the two update caps stay separate.
	 */
	public function test_install_permissions_stay_separate_from_read_access(): void {
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'is_network_admin' )->justReturn( false );
		MonkeyFunctions\when( 'is_plugin_active_for_network' )->justReturn( false );

		$caps = array();
		MonkeyFunctions\when( 'current_user_can' )->alias(
			static function ( $cap ) use ( &$caps ) {
				return in_array( $cap, $caps, true );
			}
		);

		$caps = array();
		$this->assertFalse( Registry::can_execute() );
		$this->assertFalse( Registry::can_install_plugin_update() );
		$this->assertFalse( Registry::can_install_theme_update() );

		$caps = array( 'manage_options' );
		$this->assertTrue( Registry::can_execute() );
		$this->assertFalse( Registry::can_install_plugin_update() );
		$this->assertFalse( Registry::can_install_theme_update() );

		$caps = array( 'update_plugins' );
		$this->assertFalse( Registry::can_install_plugin_update() );
		$this->assertFalse( Registry::can_install_theme_update() );

		$caps = array( 'manage_options', 'update_plugins' );
		$this->assertTrue( Registry::can_install_plugin_update() );
		$this->assertFalse( Registry::can_install_theme_update() );

		$caps = array( 'manage_options', 'update_themes' );
		$this->assertFalse( Registry::can_install_plugin_update() );
		$this->assertTrue( Registry::can_install_theme_update() );
	}

	/**
	 * A different offered version is refused and does not install the plugin.
	 */
	public function test_install_plugin_update_refuses_a_different_version(): void {
		$this->stub_manual_install();

		$result = Manual_Run::install_plugin( $this->plugin_request( 'hello.php', '9.9' ) );

		$this->assert_install_error( $result, 'updatebee_offer_mismatch' );
		$this->assertSame( array(), $this->manual_run_options );
		$this->assertSame( array(), ManualRunProbe::$plugin_upgrades );
	}

	/**
	 * A blocked plugin is refused.
	 */
	public function test_install_plugin_update_refuses_a_blocked_plugin(): void {
		$this->stub_manual_install();
		$this->site_options = array(
			'blocked_plugins' => array( 'updatebee-manual-plain' ),
		);

		$result = Manual_Run::install_plugin( $this->plugin_request( 'updatebee-manual-plain/plugin.php', '2.0' ) );

		$this->assert_install_error( $result, 'updatebee_update_blocked' );
		$this->assertSame( array(), $this->manual_run_options );
		$this->assertSame( array(), ManualRunProbe::$plugin_upgrades );
	}

	/**
	 * A version-controlled plugin is refused.
	 */
	public function test_install_plugin_update_refuses_a_version_controlled_plugin(): void {
		$this->stub_manual_install();
		$this->make_version_controlled_plugin();

		$result = Manual_Run::install_plugin( $this->plugin_request( 'updatebee-manual-vc/plugin.php', '2.0' ) );

		$this->assert_install_error( $result, 'updatebee_version_controlled' );
		$this->assertSame( array(), $this->manual_run_options );
		$this->assertSame( array(), ManualRunProbe::$plugin_upgrades );
	}

	/**
	 * A different offered version is refused and does not install the theme.
	 */
	public function test_install_theme_update_refuses_a_different_version(): void {
		$this->stub_manual_install();

		$result = Manual_Run::install_theme( $this->theme_request( 'twentytwentyfive', '9.9' ) );

		$this->assert_install_error( $result, 'updatebee_offer_mismatch' );
		$this->assertSame( array(), $this->manual_run_options );
		$this->assertSame( array(), ManualRunProbe::$theme_upgrades );
	}

	/**
	 * A version-controlled theme is refused.
	 */
	public function test_install_theme_update_refuses_a_version_controlled_theme(): void {
		$this->stub_manual_install();
		$this->make_version_controlled_theme();

		$result = Manual_Run::install_theme( $this->theme_request( 'updatebee-manual-vc-theme', '2.0' ) );

		$this->assert_install_error( $result, 'updatebee_version_controlled' );
		$this->assertSame( array(), $this->manual_run_options );
		$this->assertSame( array(), ManualRunProbe::$theme_upgrades );
	}

	/**
	 * A held updater lock returns busy and writes no request record.
	 */
	public function test_install_plugin_update_returns_busy_when_an_update_is_running(): void {
		$this->stub_manual_install();
		$this->updater_lock = time();

		$result = Manual_Run::install_plugin( $this->plugin_request( 'hello.php', '2.0' ) );

		$this->assert_install_error( $result, 'updatebee_update_in_progress' );
		$data = $result->get_error_data();
		$this->assertIsArray( $data );
		$this->assertSame( 409, $data['status'] );
		$this->assertSame( array(), $this->manual_run_options );
		$this->assertSame( array(), ManualRunProbe::$plugin_upgrades );
	}

	/**
	 * The same request id replays the plugin result and does not install again.
	 */
	public function test_install_plugin_update_replays_the_same_request_id(): void {
		$this->stub_manual_install();
		MonkeyFunctions\expect( 'wp_update_plugins' )->never();
		MonkeyFunctions\expect( 'wp_update_themes' )->never();

		$first = Manual_Run::install_plugin( $this->plugin_request( 'hello.php', '2.0' ) );

		$this->assertSame( self::REQUEST_ID, $first['run_id'] );
		$this->assertSame( 'completed', $first['status'] );
		$this->assertFalse( $first['replayed'] );
		$this->assertSame( 'installed', $first['items'][0]['outcome'] );
		$this->assertSame( 'hello.php', $first['items'][0]['id'] );
		$this->assertSame( '2.0', $first['items'][0]['installed_version'] );
		$this->assertSame( 41, $first['items'][0]['log_id'] );
		$this->assertStringContainsString( 'tab=logs', $first['items'][0]['log_url'] );
		$this->assertTrue( $first['items'][0]['checks']['offer_matched'] );
		$this->assertSame( self::REQUEST_ID, ManualRunProbe::$batch_id );

		$second = Manual_Run::install_plugin( $this->plugin_request( 'hello.php', '2.0' ) );

		$this->assertSame( 'installed', $second['items'][0]['outcome'] );
		$this->assertTrue( $second['replayed'] );
		$this->assertSame( '2.0', $second['items'][0]['installed_version'] );
		$this->assertCount( 1, ManualRunProbe::$plugin_upgrades );
		$this->assertSame( array( 'hello.php' ), ManualRunProbe::$plugin_upgrades[0] );

		$looked_up = Read::get_update_run(
			array(
				'run_id' => self::REQUEST_ID,
			)
		);

		$this->assertSame( self::REQUEST_ID, $looked_up['run_id'] );
		$this->assertSame( 'installed', $looked_up['items'][0]['outcome'] );
		$this->assertSame( '2.0', $looked_up['items'][0]['installed_version'] );
		$this->assertSame( 41, $looked_up['items'][0]['log_id'] );
		$this->assertCount( 1, ManualRunProbe::$plugin_upgrades );
	}

	/**
	 * An earlier log row keeps its measured version. The current attempt is updated.
	 */
	public function test_install_receipt_measures_the_current_attempt(): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/updatebee-manual-run-plugins' );
		}

		$this->stub_manual_install();
		ManualRunProbe::$log_rows[ self::REQUEST_ID ] = array(
			array(
				'id'                => 6,
				'slug'              => 'hello',
				'from_version'      => '0.00',
				'to_version'        => '2.0',
				'installed_version' => '0.00',
				'update_type'       => 'plugin',
				'update_status'     => 'success',
				'raw'               => 'Logged empty version as 0.00.',
			),
			array(
				'id'                => 7,
				'slug'              => 'hello',
				'from_version'      => '0.9',
				'to_version'        => '1.0',
				'installed_version' => '1.0',
				'update_type'       => 'plugin',
				'update_status'     => 'success',
				'raw'               => 'Earlier install.',
			),
			array(
				'id'                => 8,
				'slug'              => 'akismet',
				'from_version'      => '1.0',
				'to_version'        => '2.0',
				'installed_version' => '1.5',
				'update_type'       => 'plugin',
				'update_status'     => 'failure',
				'raw'               => 'A different plugin.',
			),
		);

		$result = Manual_Run::install_plugin( $this->plugin_request( 'hello.php', '2.0' ) );

		$this->assertSame( 'hello.php', $result['items'][0]['id'] );
		$this->assertSame( '0.00', $result['items'][0]['installed_version'] );
		$this->assertSame( 'hello.php', $result['items'][1]['id'] );
		$this->assertSame( '1.0', $result['items'][1]['installed_version'] );
		$this->assertNull( $result['items'][1]['checks']['offer_matched'] );
		$this->assertSame( 'akismet', $result['items'][2]['id'] );
		$this->assertSame( '1.5', $result['items'][2]['installed_version'] );
		$this->assertSame( 'hello.php', $result['items'][3]['id'] );
		$this->assertSame( '2.0', $result['items'][3]['installed_version'] );
		$this->assertSame( 41, $result['items'][3]['log_id'] );
		$this->assertTrue( $result['items'][3]['checks']['offer_matched'] );
	}

	/**
	 * A subsite install acquires and releases the main site's updater lock.
	 */
	public function test_updater_lock_uses_the_main_site_on_multisite(): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/updatebee-manual-run-plugins' );
		}

		$this->stub_manual_install();
		MonkeyFunctions\when( 'is_multisite' )->justReturn( true );
		MonkeyFunctions\when( 'is_plugin_active_for_network' )->justReturn( false );
		MonkeyFunctions\when( 'plugin_basename' )->returnArg( 1 );
		MonkeyFunctions\when( 'get_main_network_id' )->justReturn( 1 );

		$networks = array();
		MonkeyFunctions\when( 'get_main_site_id' )->alias(
			static function ( $network_id = null ) use ( &$networks ) {
				$networks[] = $network_id;

				return 1;
			}
		);

		$blog    = 4;
		$locks   = array();
		$options = &$this->manual_run_options;
		MonkeyFunctions\when( 'get_current_blog_id' )->alias(
			static function () use ( &$blog ) {
				return $blog;
			}
		);
		MonkeyFunctions\when( 'switch_to_blog' )->alias(
			static function ( $site_id ) use ( &$blog ) {
				$blog = (int) $site_id;
			}
		);
		MonkeyFunctions\when( 'restore_current_blog' )->alias(
			static function () use ( &$blog ) {
				$blog = 4;
			}
		);
		MonkeyFunctions\when( 'get_option' )->alias(
			static function ( $key, $fallback = false ) use ( &$options, &$locks, &$blog ) {
				if ( 'auto_updater.lock' === $key ) {
					return $locks[ $blog ][ $key ] ?? $fallback;
				}

				return $options[ $key ] ?? $fallback;
			}
		);
		MonkeyFunctions\when( 'update_option' )->alias(
			static function ( $key, $value ) use ( &$options, &$locks, &$blog ) {
				if ( 'auto_updater.lock' === $key ) {
					$locks[ $blog ][ $key ] = $value;
					return true;
				}

				$options[ $key ] = $value;
				return true;
			}
		);
		MonkeyFunctions\when( 'delete_option' )->alias(
			static function ( $key ) use ( &$options, &$locks, &$blog ) {
				if ( 'auto_updater.lock' === $key ) {
					unset( $locks[ $blog ][ $key ] );
					return true;
				}

				unset( $options[ $key ] );
				return true;
			}
		);

		$during                         = null;
		ManualRunProbe::$during_upgrade = static function () use ( &$locks, &$blog, &$during ) {
			$during = array(
				'blog' => $blog,
				'lock' => $locks[1]['auto_updater.lock'] ?? null,
			);
		};

		$installed = Manual_Run::install_plugin( $this->plugin_request( 'hello.php', '2.0' ) );

		$this->assertSame( 'completed', $installed['status'] );
		$this->assertSame( 4, $during['blog'] );
		$this->assertNotNull( $during['lock'] );
		$this->assertArrayNotHasKey( 'auto_updater.lock', $locks[1] ?? array() );
		$this->assertSame( 4, $blog );
		$this->assertContains( 1, $networks );
		$this->assertNotContains( null, $networks, true );
		$this->assertArrayHasKey( 'updatebee_manual_run_' . self::REQUEST_ID, $this->manual_run_options );

		ManualRunProbe::$plugin_version = '1.0';
		ManualRunProbe::$during_upgrade = static function () use ( &$locks ) {
			$locks[1]['auto_updater.lock'] = 'reassigned';
		};

		$reassigned = Manual_Run::install_plugin(
			$this->plugin_request( 'hello.php', '2.0', '33333333-3333-4333-8333-333333333333' )
		);

		$this->assertSame( 'completed', $reassigned['status'] );
		$this->assertSame( 'reassigned', $locks[1]['auto_updater.lock'] );
	}

	/**
	 * A listener after the log row is stored cannot fail an install that already finished.
	 */
	public function test_after_log_insert_exception_does_not_fail_the_install(): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/updatebee-manual-run-plugins' );
		}

		$this->stub_manual_install();
		$hooks = array();
		MonkeyFunctions\when( 'add_action' )->alias(
			static function ( $hook, $callback ) use ( &$hooks ) {
				$hooks[ $hook ][] = $callback;
				return true;
			}
		);
		MonkeyFunctions\when( 'do_action' )->alias(
			static function ( $hook, ...$args ) use ( &$hooks ) {
				foreach ( $hooks[ $hook ] ?? array() as $callback ) {
					$callback( ...$args );
				}
			}
		);
		MonkeyFunctions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) {
				unset( $hook );

				return $value;
			}
		);
		MonkeyFunctions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
		MonkeyFunctions\when( 'get_current_user_id' )->justReturn( 1 );

		$nested                         = null;
		ManualRunProbe::$during_upgrade = function () use ( &$nested ) {
			ManualRunProbe::$plugin_version = ManualRunProbe::$plugin_target;
			$nested                         = Manual_Run::install_plugin(
				$this->plugin_request( 'hello.php', '2.0', '44444444-4444-4444-8444-444444444444' )
			);
			add_action(
				'updatebee_after_log_insert',
				static function ( ...$args ) {
					unset( $args );
					throw new \RuntimeException( 'listener failed' );
				}
			);
			( new Logs() )->insert_log( 'Hello Dolly', 'hello.php', 1, '', '2.0', 'manual', 'plugin', 'success', 'Plugin updated.' );
		};

		$installed = Manual_Run::install_plugin( $this->plugin_request( 'hello.php', '2.0' ) );

		$this->assert_install_error( $nested, 'updatebee_update_in_progress' );
		$this->assertArrayNotHasKey( 'auto_updater.lock', $this->manual_run_options );
		$this->assertSame( 'completed', $installed['status'] );
		$this->assertSame( 'hello.php', $installed['items'][0]['id'] );
		$this->assertSame( 99, $installed['items'][0]['log_id'] );
		$this->assertSame( 'hello.php', $installed['items'][1]['id'] );
		$this->assertSame( 41, $installed['items'][1]['log_id'] );
		$this->assertSame( 'installed', $installed['items'][1]['outcome'] );
		$this->assertSame( '2.0', $installed['items'][1]['installed_version'] );
		$this->assertTrue( $installed['items'][1]['checks']['offer_matched'] );

		ManualRunProbe::$plugin_version = '1.0';
		ManualRunProbe::$during_upgrade = static function () {
			throw new \RuntimeException( 'upgrader failed' );
		};

		$failed = Manual_Run::install_plugin(
			$this->plugin_request( 'hello.php', '2.0', '33333333-3333-4333-8333-333333333333' )
		);

		$this->assert_install_error( $failed, 'updatebee_plugin_update_failed' );
	}

	/**
	 * A theme install returns the pinned version.
	 */
	public function test_install_theme_update_returns_the_pinned_version(): void {
		$this->stub_manual_install();

		$result = Manual_Run::install_theme(
			$this->theme_request( 'twentytwentyfive', '2.0', '22222222-2222-4222-8222-222222222222' )
		);

		$this->assertSame( '22222222-2222-4222-8222-222222222222', $result['run_id'] );
		$this->assertSame( 'theme', $result['items'][0]['type'] );
		$this->assertSame( 'twentytwentyfive', $result['items'][0]['id'] );
		$this->assertSame( '1.0', $result['items'][0]['from_version'] );
		$this->assertSame( '2.0', $result['items'][0]['installed_version'] );
		$this->assertSame( 'installed', $result['items'][0]['outcome'] );
		$this->assertFalse( $result['replayed'] );
		$this->assertCount( 1, ManualRunProbe::$theme_upgrades );
	}

	/**
	 * The same request id cannot install a theme or a different version.
	 */
	public function test_install_request_id_conflicts_for_a_different_target(): void {
		$this->stub_manual_install();
		Manual_Run::install_plugin( $this->plugin_request( 'hello.php', '2.0' ) );

		$theme = Manual_Run::install_theme( $this->theme_request( 'twentytwentyfive', '2.0' ) );
		$this->assert_install_error( $theme, 'updatebee_request_conflict' );
		$theme_data = $theme->get_error_data();
		$this->assertIsArray( $theme_data );
		$this->assertSame( 409, $theme_data['status'] );
		$this->assertSame( array(), ManualRunProbe::$theme_upgrades );

		$version = Manual_Run::install_plugin( $this->plugin_request( 'hello.php', '3.0' ) );
		$this->assert_install_error( $version, 'updatebee_request_conflict' );
		$this->assertCount( 1, ManualRunProbe::$plugin_upgrades );
	}

	/**
	 * An item that is already on the requested version is no_changes and can be read back.
	 */
	public function test_install_plugin_update_reports_no_changes_when_already_installed(): void {
		$this->stub_manual_install();
		ManualRunProbe::$plugin_version = '2.0';

		$first = Manual_Run::install_plugin( $this->plugin_request( 'hello.php', '2.0' ) );

		$this->assertSame( 'no_changes', $first['items'][0]['outcome'] );
		$this->assertSame( '2.0', $first['items'][0]['installed_version'] );
		$this->assertNull( $first['items'][0]['log_id'] );
		$this->assertSame( array(), ManualRunProbe::$plugin_upgrades );

		$looked_up = Read::get_update_run(
			array(
				'run_id' => self::REQUEST_ID,
			)
		);

		$this->assertSame( 'no_changes', $looked_up['items'][0]['outcome'] );
		$this->assertSame( '2.0', $looked_up['items'][0]['installed_version'] );
		$this->assertSame( array(), ManualRunProbe::$plugin_upgrades );
	}

	/**
	 * Held and older successful rows map to held and rolled_back.
	 */
	public function test_receipt_maps_held_and_rolled_back_log_rows(): void {
		$this->stub_receipt_helpers();

		$receipt = Receipt::from_log_rows(
			self::REQUEST_ID,
			array(
				array(
					'id'            => 7,
					'slug'          => 'akismet',
					'from_version'  => '5.0',
					'to_version'    => '5.1',
					'update_type'   => 'plugin',
					'update_status' => 'delayed',
					'raw'           => 'Waiting for the delay.',
				),
				array(
					'id'            => 8,
					'slug'          => 'twentytwentyfive',
					'from_version'  => '2.0',
					'to_version'    => '1.9',
					'update_type'   => 'theme',
					'update_status' => 'success',
					'raw'           => 'Rolled back.',
				),
				array(
					'id'            => 9,
					'slug'          => 'hello',
					'from_version'  => '1.0',
					'to_version'    => '2.0',
					'update_type'   => 'plugin',
					'update_status' => 'failure',
					'raw'           => 'Install failed.',
				),
			)
		);

		$this->assertSame( 'held', $receipt['items'][0]['outcome'] );
		$this->assertSame( '1.0', $receipt['items'][2]['installed_version'] );
		$this->assertSame( 'failed', $receipt['items'][2]['outcome'] );
		$this->assertSame( 'rolled_back', $receipt['items'][1]['outcome'] );
		$this->assertSame( '1.9', $receipt['items'][1]['installed_version'] );
		$this->assertSame( 7, $receipt['items'][0]['log_id'] );

		$restored = Receipt::from_log_rows(
			self::REQUEST_ID,
			array(
				array(
					'id'                => 10,
					'slug'              => 'hello',
					'from_version'      => '1.0',
					'to_version'        => '2.0',
					'installed_version' => '1.0',
					'update_type'       => 'plugin',
					'update_status'     => 'success',
					'raw'               => 'Restored.',
				),
			)
		);
		$this->assertSame( 'installed', $restored['items'][0]['outcome'] );
		$this->assertSame( '1.0', $restored['items'][0]['installed_version'] );
	}

	/**
	 * An unknown id is not a run. A running claim stays running even after a log row is written.
	 */
	public function test_get_update_run_reports_missing_and_running_claims(): void {
		$this->stub_manual_install();

		$missing = Read::get_update_run(
			array(
				'run_id' => '44444444-4444-4444-8444-444444444444',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $missing );
		$this->assertSame( 'updatebee_run_not_found', $missing->get_error_code() );

		$this->manual_run_options[ 'updatebee_manual_run_' . self::REQUEST_ID ] = array(
			'type'       => 'plugin',
			'id'         => 'hello.php',
			'version'    => '2.0',
			'status'     => 'running',
			'updated_at' => time(),
			'result'     => null,
		);

		$running = Read::get_update_run(
			array(
				'run_id' => self::REQUEST_ID,
			)
		);

		$this->assertSame( self::REQUEST_ID, $running['run_id'] );
		$this->assertSame( 'running', $running['status'] );
		$this->assertSame( array(), $running['items'] );

		ManualRunProbe::$log_rows[ self::REQUEST_ID ][] = array(
			'id'            => 41,
			'slug'          => 'hello.php',
			'from_version'  => '1.0',
			'to_version'    => '2.0',
			'update_type'   => 'plugin',
			'update_status' => 'success',
			'raw'           => 'Plugin updated.',
		);

		$from_logs = Read::get_update_run(
			array(
				'run_id' => self::REQUEST_ID,
			)
		);

		$this->assertSame( 'running', $from_logs['status'] );
		$this->assertSame( array(), $from_logs['items'] );

		$this->manual_run_options[ 'updatebee_manual_run_' . self::REQUEST_ID ]['status'] = 'completed';
		$this->manual_run_options[ 'updatebee_manual_run_' . self::REQUEST_ID ]['result'] = array(
			'run_id' => self::REQUEST_ID,
			'status' => 'completed',
			'items'  => array(
				array(
					'outcome' => 'installed',
					'log_id'  => 41,
				),
			),
		);

		$completed = Read::get_update_run(
			array(
				'run_id' => self::REQUEST_ID,
			)
		);

		$this->assertSame( 'completed', $completed['status'] );
		$this->assertSame( 'installed', $completed['items'][0]['outcome'] );
		$this->assertSame( 41, $completed['items'][0]['log_id'] );
	}

	/**
	 * Stub the reads and option store used by a manual install.
	 */
	private function stub_manual_install(): void {
		$this->stub_receipt_helpers();
		MonkeyFunctions\when( 'wp_cache_delete' )->justReturn( true );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double for $wpdb.
		$GLOBALS['wpdb'] = new class() {
			/**
			 * Table prefix used by Table_Logs.
			 *
			 * @var string
			 */
			public $base_prefix = 'wp_';

			/**
			 * Return the batch id passed to the prepared query.
			 *
			 * @param string $query SQL.
			 * @param mixed  ...$args Prepared values.
			 * @return string Batch id.
			 */
			public function prepare( $query, ...$args ) {
				unset( $query );

				return isset( $args[0] ) ? (string) $args[0] : '';
			}

			/**
			 * Rows the stub upgrader stored for that batch.
			 *
			 * @param string $query  Prepared batch id.
			 * @param string $output Output shape.
			 * @return array<int, array<string, mixed>> Log rows.
			 */
			public function get_results( $query, $output = ARRAY_A ) {
				unset( $output );
				$batch = is_string( $query ) ? $query : '';

				return ManualRunProbe::$log_rows[ $batch ] ?? array();
			}

			/**
			 * Stored id of the latest inserted log row.
			 *
			 * @var int
			 */
			public $insert_id = 0;

			/**
			 * Record a log insert and expose its id.
			 *
			 * @param string               $table  Table name.
			 * @param array<string, mixed> $data   Row values.
			 * @param array<int, string>   $format Placeholder formats.
			 * @return int Rows inserted.
			 */
			public function insert( $table, $data = array(), $format = null ) {
				unset( $table, $format );
				$this->insert_id = 99;
				if ( is_array( $data ) ) {
					$batch = isset( $data['batch_id'] ) && is_string( $data['batch_id'] ) ? $data['batch_id'] : '';
					if ( '' !== $batch ) {
						$data['id']                           = 99;
						ManualRunProbe::$log_rows[ $batch ][] = $data;
					}
				}

				return 1;
			}
		};
		$this->stub_option_helpers();
		ManualRunProbe::reset();
		ManualRunProbe::$plugin_version = '1.0';
		ManualRunProbe::$plugin_target  = '2.0';
		ManualRunProbe::$theme_version  = '1.0';
		ManualRunProbe::$theme_target   = '2.0';

		$options = &$this->manual_run_options;
		$lock    = &$this->updater_lock;
		MonkeyFunctions\when( 'get_option' )->alias(
			static function ( $key, $fallback = false ) use ( &$options, &$lock ) {
				if ( 'auto_updater.lock' === $key && null !== $lock ) {
					return $lock;
				}

				return $options[ $key ] ?? $fallback;
			}
		);
		MonkeyFunctions\when( 'add_option' )->alias(
			static function ( $key, $value = '', $deprecated = '', $autoload = 'yes' ) use ( &$options ) {
				unset( $deprecated, $autoload );
				if ( array_key_exists( $key, $options ) ) {
					return false;
				}

				$options[ $key ] = $value;
				return true;
			}
		);
		MonkeyFunctions\when( 'update_option' )->alias(
			static function ( $key, $value ) use ( &$options ) {
				$options[ $key ] = $value;
				return true;
			}
		);
		MonkeyFunctions\when( 'delete_option' )->alias(
			static function ( $key ) use ( &$options ) {
				unset( $options[ $key ] );
				return true;
			}
		);
		MonkeyFunctions\when( 'get_site_option' )->alias(
			function ( $key, $fallback = false ) {
				if ( 'updatebee_options' === $key ) {
					return $this->site_options;
				}

				return $fallback;
			}
		);
		MonkeyFunctions\when( 'get_plugins' )->justReturn(
			array(
				'hello.php'                         => array(
					'Name'    => 'Hello Dolly',
					'Version' => '1.0',
				),
				'updatebee-manual-plain/plugin.php' => array(
					'Name'    => 'Plain',
					'Version' => '1.0',
				),
				'updatebee-manual-vc/plugin.php'    => array(
					'Name'    => 'Version Controlled',
					'Version' => '1.0',
				),
			)
		);
		MonkeyFunctions\when( 'get_theme_root' )->justReturn( sys_get_temp_dir() . '/updatebee-manual-run-themes-absent' );
		MonkeyFunctions\when( 'wp_get_themes' )->justReturn(
			array(
				'twentytwentyfive'          => true,
				'updatebee-manual-vc-theme' => true,
			)
		);
		MonkeyFunctions\when( 'get_plugin_data' )->alias(
			static function () {
				return array(
					'Version' => ManualRunProbe::$plugin_version,
				);
			}
		);
		MonkeyFunctions\when( 'wp_get_theme' )->alias(
			static function () {
				return new class() {
					/**
					 * Theme header value.
					 *
					 * @param string $key Header key.
					 * @return string Header value.
					 */
					public function get( $key ) {
						unset( $key );

						return ManualRunProbe::$theme_version;
					}
				};
			}
		);
		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );
		MonkeyFunctions\when( 'current_user_can' )->justReturn( true );
		MonkeyFunctions\when( 'wp_is_uuid' )->alias(
			static function ( $uuid ) {
				return is_string( $uuid ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid );
			}
		);
		MonkeyFunctions\when( 'get_site_transient' )->alias(
			static function ( $key ) {
				if ( 'update_plugins' === $key ) {
					return (object) array(
						'response' => array(
							'hello.php' => (object) array(
								'new_version' => '2.0',
								'package'     => 'https://example.com/hello.zip',
							),
							'updatebee-manual-plain/plugin.php' => (object) array(
								'new_version' => '2.0',
								'package'     => 'https://example.com/plain.zip',
							),
							'updatebee-manual-vc/plugin.php' => (object) array(
								'new_version' => '2.0',
								'package'     => 'https://example.com/vc.zip',
							),
						),
					);
				}

				if ( 'update_themes' === $key ) {
					return (object) array(
						'response' => array(
							'twentytwentyfive'          => array(
								'new_version' => '2.0',
								'package'     => 'https://example.com/theme.zip',
							),
							'updatebee-manual-vc-theme' => array(
								'new_version' => '2.0',
								'package'     => 'https://example.com/vc-theme.zip',
							),
						),
					);
				}

				return false;
			}
		);
	}

	/**
	 * Stub the admin URL used on every receipt item.
	 */
	private function stub_receipt_helpers(): void {
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'admin_url' )->alias(
			static function ( $path = '' ) {
				return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' );
			}
		);
		MonkeyFunctions\when( 'add_query_arg' )->alias(
			static function ( $args, $url = '' ) {
				if ( ! is_array( $args ) ) {
					return (string) $url;
				}

				$url    = (string) $url;
				$joiner = str_contains( $url, '?' ) ? '&' : '?';

				return $url . $joiner . http_build_query( $args );
			}
		);
	}

	/**
	 * Plugin install input.
	 *
	 * @param string $file       Plugin basename.
	 * @param string $version    Requested version.
	 * @param string $request_id Request id.
	 * @return array<string, string> Ability input.
	 */
	private function plugin_request( string $file, string $version, string $request_id = self::REQUEST_ID ): array {
		return array(
			'file'       => $file,
			'version'    => $version,
			'request_id' => $request_id,
		);
	}

	/**
	 * Theme install input.
	 *
	 * @param string $stylesheet Theme stylesheet.
	 * @param string $version    Requested version.
	 * @param string $request_id Request id.
	 * @return array<string, string> Ability input.
	 */
	private function theme_request( string $stylesheet, string $version, string $request_id = self::REQUEST_ID ): array {
		return array(
			'stylesheet' => $stylesheet,
			'version'    => $version,
			'request_id' => $request_id,
		);
	}

	/**
	 * Assert an install error code.
	 *
	 * @param mixed  $result   Ability result.
	 * @param string $code     Expected error code.
	 */
	private function assert_install_error( $result, string $code ): void {
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	/**
	 * Create a plugin directory git checkout.
	 */
	private function make_version_controlled_plugin(): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/updatebee-manual-run-plugins' );
		}

		$dir = WP_PLUGIN_DIR . '/updatebee-manual-vc';
		if ( ! is_dir( $dir . '/.git' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable checkout marker.
			mkdir( $dir . '/.git', 0777, true );
		}

		Version_Controlled::flush_cache();
	}

	/**
	 * Create a theme directory git checkout.
	 */
	private function make_version_controlled_theme(): void {
		$root = sys_get_temp_dir() . '/updatebee-manual-run-themes';
		$dir  = $root . '/updatebee-manual-vc-theme';
		if ( ! is_dir( $dir . '/.git' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable checkout marker.
			mkdir( $dir . '/.git', 0777, true );
		}

		MonkeyFunctions\when( 'get_theme_root' )->justReturn( $root );
		Version_Controlled::flush_cache();
	}
}
