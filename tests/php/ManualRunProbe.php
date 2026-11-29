<?php
/**
 * Versions and upgrader calls observed by manual-install tests.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

/**
 * Shared state for manual-install upgrader doubles.
 */
class ManualRunProbe {

	/**
	 * Installed plugin version returned to the ability.
	 *
	 * @var string
	 */
	public static $plugin_version = '1.0';

	/**
	 * Plugin version the stub upgrader leaves installed.
	 *
	 * @var string
	 */
	public static $plugin_target = '2.0';

	/**
	 * Installed theme version returned to the ability.
	 *
	 * @var string
	 */
	public static $theme_version = '1.0';

	/**
	 * Theme version the stub upgrader leaves installed.
	 *
	 * @var string
	 */
	public static $theme_target = '2.0';

	/**
	 * Plugin bulk_upgrade arguments.
	 *
	 * @var array<int, mixed>
	 */
	public static $plugin_upgrades = array();

	/**
	 * Theme bulk_upgrade arguments.
	 *
	 * @var array<int, mixed>
	 */
	public static $theme_upgrades = array();

	/**
	 * Batch id open while the stub upgrader ran.
	 *
	 * @var string
	 */
	public static $batch_id = '';

	/**
	 * Log rows recorded by the stub upgrader, keyed by batch id.
	 *
	 * @var array<string, array<int, array<string, mixed>>>
	 */
	public static $log_rows = array();

	/**
	 * Callback invoked at the start of a stubbed bulk upgrade.
	 *
	 * @var callable|null
	 */
	public static $during_upgrade = null;

	/**
	 * Clear recorded upgrades and versions.
	 */
	public static function reset(): void {
		self::$plugin_version  = '1.0';
		self::$plugin_target   = '2.0';
		self::$theme_version   = '1.0';
		self::$theme_target    = '2.0';
		self::$plugin_upgrades = array();
		self::$theme_upgrades  = array();
		self::$batch_id        = '';
		self::$log_rows        = array();
		self::$during_upgrade  = null;
	}
}
