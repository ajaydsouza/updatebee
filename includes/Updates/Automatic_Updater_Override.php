<?php
/**
 * Scoped override for the AUTOMATIC_UPDATER_DISABLED default.
 *
 * @package updatebee
 */

namespace UpdateBee\Updates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Options;

/** Manage the automatic updater override. */
class Automatic_Updater_Override {

	public const OPTION          = 'automatic_updater_disabled_override';
	public const FILTER_PRIORITY = PHP_INT_MIN;

	/** Check whether the disabling constant is active. */
	public static function is_constant_active(): bool {
		return defined( 'AUTOMATIC_UPDATER_DISABLED' ) && (bool) AUTOMATIC_UPDATER_DISABLED;
	}

	/** Check whether the override is enabled. */
	public static function is_enabled(): bool {
		if ( ! self::is_constant_active() ) {
			return false;
		}

		$value = Options::get_options( self::OPTION );
		return true === $value || 1 === $value || '1' === $value || 'on' === $value || 'true' === $value;
	}

	/** Check whether the constant can be ignored for one run. */
	public static function can_ignore_for_one_run(): bool {
		return self::is_constant_active() && ! self::is_enabled();
	}

	/**
	 * Apply the saved override to the disabled state.
	 *
	 * @param mixed $disabled Current disabled state.
	 * @return bool Filtered disabled state.
	 */
	public static function filter_disabled( mixed $disabled ): bool {
		return self::allow_constant_default( $disabled, self::is_enabled() );
	}

	/**
	 * Apply the temporary override to the disabled state.
	 *
	 * @param mixed $disabled Current disabled state.
	 * @return bool Filtered disabled state.
	 */
	public static function filter_disabled_for_one_run( mixed $disabled ): bool {
		return self::allow_constant_default( $disabled, self::is_constant_active() );
	}

	/**
	 * Resolve the disabled state with the requested override.
	 *
	 * @param mixed $disabled Current disabled state.
	 * @param bool  $override_enabled Whether the override is enabled.
	 * @return bool Filtered disabled state.
	 */
	public static function allow_constant_default( mixed $disabled, bool $override_enabled ): bool {
		return $override_enabled && $disabled ? false : (bool) $disabled;
	}

	/**
	 * Run a callback with a temporary override.
	 *
	 * @param callable $callback Callback to run.
	 * @return mixed Callback result.
	 */
	public static function with_one_run_override( callable $callback ): mixed {
		if ( ! self::can_ignore_for_one_run() ) {
			return $callback();
		}

		$filter = array( self::class, 'filter_disabled_for_one_run' );
		add_filter( 'automatic_updater_disabled', $filter, self::FILTER_PRIORITY );

		try {
			return $callback();
		} finally {
			remove_filter( 'automatic_updater_disabled', $filter, self::FILTER_PRIORITY );
		}
	}

	/**
	 * Check whether the WordPress automatic updater is disabled.
	 *
	 * @param bool $doing_cron Whether to check in a cron context.
	 * @return bool Whether updates are disabled.
	 */
	public static function is_disabled( bool $doing_cron = false ): bool {
		if ( ! class_exists( '\\WP_Automatic_Updater' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-automatic-updater.php';
		}

		$updater = new \WP_Automatic_Updater();
		if ( ! $doing_cron ) {
			return $updater->is_disabled();
		}

		add_filter( 'wp_doing_cron', array( self::class, 'filter_doing_cron' ) );
		try {
			return $updater->is_disabled();
		} finally {
			remove_filter( 'wp_doing_cron', array( self::class, 'filter_doing_cron' ) );
		}
	}

	/**
	 * Report that cron is running for one is_disabled() check.
	 *
	 * This callback is separate from the filter Init registers around an automatic run.
	 *
	 * @return bool True.
	 */
	public static function filter_doing_cron(): bool {
		return true;
	}
}
