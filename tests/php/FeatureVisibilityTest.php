<?php
/**
 * Tests for optional admin feature visibility.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use UpdateBee\Admin\Feature_Visibility;
use UpdateBee\Options;

/**
 * Feature visibility test case.
 */
class FeatureVisibilityTest extends TestCase {

	/**
	 * Reset the options cache after each test.
	 */
	protected function tearDown(): void {
		Options::flush_cache();
		parent::tearDown();
	}

	/**
	 * Hidden feature keys are allowlisted and deduplicated.
	 */
	public function test_sanitize_hidden_features_allowlists_and_deduplicates(): void {
		MonkeyFunctions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
			}
		);

		$this->assertSame(
			array( 'upcoming', 'webhooks' ),
			Feature_Visibility::sanitize_hidden_features(
				array( 'upcoming', 'webhooks', 'upcoming', 'unknown', 4, array( 'tools' ) )
			)
		);
	}

	/**
	 * Every hideable top-level tab is removed while core tabs remain.
	 */
	public function test_filter_admin_tabs_hides_all_optional_tabs(): void {
		Options::flush_cache();
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		MonkeyFunctions\when( 'wp_parse_args' )->alias(
			static function ( $args, $defaults ) {
				return array_merge( $defaults, is_array( $args ) ? $args : array() );
			}
		);
		MonkeyFunctions\when( 'get_site_option' )->justReturn(
			array(
				'hidden_features' => Feature_Visibility::FEATURE_KEYS,
			)
		);
		MonkeyFunctions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
			}
		);

		$tabs = array_map(
			static fn( $tab ) => array( 'get' => $tab ),
			array( 'dashboard', 'upcoming', 'webhooks', 'translations', 'emails', 'cron', 'tools', 'plugins', 'themes', 'logs', 'advanced' )
		);

		$filtered = ( new Feature_Visibility() )->filter_admin_tabs( $tabs );

		$this->assertSame(
			array( 'dashboard', 'plugins', 'themes', 'logs', 'advanced' ),
			array_column( $filtered, 'get' )
		);
	}

	/**
	 * The landing screen stays on Settings until Upcoming is chosen.
	 */
	public function test_default_tab_is_dashboard_until_upcoming_is_selected(): void {
		$this->stub_visibility_options( array() );

		$this->assertSame( 'dashboard', Feature_Visibility::get_default_tab() );
		$this->assertSame( 'dashboard', Feature_Visibility::sanitize_default_screen( 'plugins' ) );
		$this->assertSame( 'dashboard', Feature_Visibility::sanitize_default_screen( array( 'upcoming' ) ) );

		Options::flush_cache();
		$this->stub_visibility_options(
			array(
				'default_screen' => 'upcoming',
			)
		);

		$this->assertSame( 'upcoming', Feature_Visibility::get_default_tab() );
	}

	/**
	 * Choosing Upcoming moves that tab ahead of Settings.
	 */
	public function test_filter_admin_tabs_puts_upcoming_first_when_it_is_the_default(): void {
		$this->stub_visibility_options(
			array(
				'default_screen' => 'upcoming',
			)
		);

		$filtered = ( new Feature_Visibility() )->filter_admin_tabs( $this->sample_tabs() );

		$this->assertSame(
			array( 'upcoming', 'dashboard', 'plugins', 'themes', 'logs', 'advanced', 'tools' ),
			array_column( $filtered, 'get' )
		);
	}

	/**
	 * Hide Upcoming does not remove the tab while the dropdown still selects it.
	 */
	public function test_hidden_upcoming_stays_visible_and_first_when_it_is_the_default(): void {
		$this->stub_visibility_options(
			array(
				'hidden_features' => array( 'upcoming', 'tools' ),
				'default_screen'  => 'upcoming',
			)
		);

		$this->assertFalse( Feature_Visibility::is_hidden( 'upcoming' ) );
		$this->assertFalse( Feature_Visibility::is_tab_hidden( 'upcoming' ) );
		$this->assertTrue( Feature_Visibility::is_hidden( 'tools' ) );

		$filtered = ( new Feature_Visibility() )->filter_admin_tabs( $this->sample_tabs() );

		$this->assertSame(
			array( 'upcoming', 'dashboard', 'plugins', 'themes', 'logs', 'advanced' ),
			array_column( $filtered, 'get' )
		);
	}

	/**
	 * Settings can be removed once Upcoming is the screen UpdateBee opens on.
	 */
	public function test_settings_tab_can_be_hidden_when_upcoming_is_the_default(): void {
		$this->stub_visibility_options(
			array(
				'hidden_features' => array( 'settings' ),
				'default_screen'  => 'upcoming',
			)
		);

		$this->assertTrue( Feature_Visibility::is_hidden( 'settings' ) );
		$this->assertTrue( Feature_Visibility::is_tab_hidden( 'dashboard' ) );

		$filtered = ( new Feature_Visibility() )->filter_admin_tabs( $this->sample_tabs() );

		$this->assertSame(
			array( 'upcoming', 'plugins', 'themes', 'logs', 'advanced', 'tools' ),
			array_column( $filtered, 'get' )
		);
	}

	/**
	 * Settings stays visible while it is the default screen.
	 */
	public function test_settings_tab_stays_visible_when_it_is_the_default(): void {
		$this->stub_visibility_options(
			array(
				'hidden_features' => array( 'settings' ),
				'default_screen'  => 'dashboard',
			)
		);

		$this->assertFalse( Feature_Visibility::is_hidden( 'settings' ) );
		$this->assertFalse( Feature_Visibility::is_tab_hidden( 'dashboard' ) );
	}

	/**
	 * Stub option reads used by visibility checks.
	 *
	 * @param array<string, mixed> $stored Stored option overrides.
	 */
	private function stub_visibility_options( array $stored ): void {
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		MonkeyFunctions\when( 'wp_parse_args' )->alias(
			static function ( $args, $defaults ) {
				return array_merge( $defaults, is_array( $args ) ? $args : array() );
			}
		);
		MonkeyFunctions\when( 'get_site_option' )->justReturn( $stored );
		MonkeyFunctions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
			}
		);
	}

	/**
	 * Tabs in the order they are registered, with Upcoming after Settings.
	 *
	 * @return array<int, array{get: string}> Admin tabs.
	 */
	private function sample_tabs(): array {
		return array_map(
			static fn( $tab ) => array( 'get' => $tab ),
			array( 'dashboard', 'upcoming', 'plugins', 'themes', 'logs', 'advanced', 'tools' )
		);
	}
}
