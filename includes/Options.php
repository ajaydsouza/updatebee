<?php
/**
 * Plugin options helper.
 *
 * @package updatebee
 */

namespace UpdateBee;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Admin\Migrate\CompanionAutoUpdate;
use UpdateBee\Admin\Migrate\EasyUpdatesManager;

/**
 * Class Options.
 */
class Options {


	/**
	 * A static cached version of the main options for the plugin.
	 *
	 * @var array<string, mixed>
	 */
	private static $options = array();

	/**
	 * Site option key for the main settings array.
	 *
	 * @var string
	 */
	public const OPTIONS_KEY = 'updatebee_options';

	/**
	 * Options key.
	 *
	 * @var string
	 */
	private static $options_key = self::OPTIONS_KEY;

	/**
	 * Retrieve default options for the plugin.
	 *
	 * @return array<string, mixed>
	 */
	private static function get_defaults(): array {
		$defaults = array(
			'major_auto_updates'                  => 'off',
			'minor_auto_updates'                  => 'on',
			'plugin_auto_updates'                 => 'off',
			'plugin_auto_updates_custom'          => 'off', /* choose per plugin */
			'plugin_manual_updates_only'          => 'off',
			'plugin_auto_updates_patches_only'    => 'off',
			'plugin_updates_disabled'             => 'off', /* all plugin updates disabled */
			'theme_auto_updates'                  => 'off',
			'theme_auto_updates_custom'           => 'off', /* choose per theme */
			'theme_manual_updates_only'           => 'off',
			'theme_auto_updates_patches_only'     => 'off',
			'theme_updates_disabled'              => 'off', /* all theme updates disabled */
			'translation_auto_updates'            => 'on',
			'translation_auto_updates_custom'     => 'off', /* choose per translation */
			'translation_manual_updates_only'     => 'off',
			'translation_updates_disabled'        => 'off', /* all translation updates disabled */
			'auto_update_plugins'                 => array(),
			'auto_update_plugins_patches'         => array(), /* plugin files limited to patch auto-updates. */
			'blocked_plugins'                     => array(),
			'skipped_plugin_versions'             => array(),
			'auto_update_themes'                  => array(),
			'auto_update_themes_patches'          => array(), /* theme slugs limited to patch auto-updates. */
			'blocked_themes'                      => array(),
			'skipped_theme_versions'              => array(),
			'auto_update_translations'            => array(),
			'blocked_translations'                => array(),
			'enable_core_emails'                  => true,
			'core_email_recipients'               => array(),
			'clear_logs_days'                     => 0,
			'slack_webhook_url'                   => '',
			'slack_enabled'                       => false,
			'slack_skip_delayed'                  => false,
			'discord_webhook_url'                 => '',
			'discord_enabled'                     => false,
			'discord_skip_delayed'                => false,
			'delay_updates'                       => 0,
			'upgrade_notice_keywords'             => implode(
				"\n",
				array(
					'security',
					'CSRF',
					'XSS',
					'CVE',
					'SSRF',
				)
			),
			'upgrade_notice_keywords_enabled'     => false,
			'block_untested_updates'              => 'off',
			'fatal_error_detection'               => true,
			'fatal_email_recipients'              => array(),
			'fatal_notify_slack'                  => false,
			'fatal_notify_discord'                => false,
			'admin_bar_enabled'                   => false,
			'admin_bar_show_admin'                => true,
			'admin_bar_show_frontend'             => true,
			'automatic_updater_disabled_override' => false,
			'hidden_features'                     => array(),
			'default_screen'                      => 'dashboard',
		);

		/**
		 * Filter for option defaults.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $defaults Option defaults.
		 */
		return (array) apply_filters( 'updatebee_options_defaults', $defaults );
	}

	/**
	 * Reset the in-memory options cache.
	 */
	public static function flush_cache(): void {
		self::$options = array();
	}

	/**
	 * Retrieve the plugin's options.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key          Array key to retrieve (if left empty, returns all options).
	 * @param bool   $force_reload Whether to retrieve cached options or forcefully retrieve from the database.
	 * @return mixed All options for key, value for $option, empty array on failure.
	 */
	public static function get_options( string $key = '', bool $force_reload = false ) {
		$options = self::$options;

		if ( empty( $options ) || true === $force_reload ) {
			$options = get_site_option( self::$options_key, array() );
			if ( ! is_array( $options ) ) {
				$options = array();
			}
		}

		$options       = wp_parse_args( $options, self::get_defaults() );
		self::$options = $options;

		if ( ! empty( $key ) && array_key_exists( $key, $options ) ) {
			return $options[ $key ];
		}

		if ( ! empty( $key ) ) {
			return array();
		}

		return $options;
	}

	/**
	 * Save options for the plugin.
	 *
	 * @param string                          $key     Key to update.
	 * @param array<int|string, mixed>|string $options Options to save.
	 * @param bool                            $force   True to forcefully retrieve fresh options.
	 * @return array<string, mixed>|null Options.
	 */
	public static function update_options( string $key = '', array|string $options = array(), bool $force = false ) {
		$cached_options = self::get_options( '', $force );

		if ( ! is_array( $cached_options ) ) {
			return null;
		}

		if ( array_key_exists( $key, $cached_options ) && is_array( $options ) && array_key_exists( $key, $options ) ) {
			$cached_options[ $key ] = $options[ $key ];
			/**
			 * Filter for saving options.
			 *
			 * @since 1.0.0
			 *
			 * @param array<string, mixed> $cached_options Options.
			 * @param string               $key            Option key.
			 * @param mixed                $options        Incoming options.
			 * @param bool                 $force          Force reload.
			 */
			$cached_options = apply_filters( 'updatebee_options_save_pre', $cached_options, $key, $options, $force );
			$cached_options = Functions::parse_args_r( $cached_options, self::get_defaults() );
		} elseif ( is_array( $options ) && empty( $key ) ) {
			$cached_options = Functions::parse_args_r( $options, $cached_options );
			$cached_options = apply_filters( 'updatebee_options_save_pre', $cached_options, $key, $options, $force );
			$cached_options = Functions::parse_args_r( $cached_options, self::get_defaults() );
		} elseif ( is_array( $options ) && array_key_exists( $key, $cached_options ) ) {
			$cached_options[ $key ] = $options;
			$cached_options         = apply_filters( 'updatebee_options_save_pre', $cached_options, $key, $options, $force );
			$cached_options         = Functions::parse_args_r( $cached_options, self::get_defaults() );
		} else {
			return null;
		}

		return self::persist_options( $cached_options );
	}

	/**
	 * Write options, treating an unchanged stored value as success.
	 *
	 * The update_site_option() function returns false both when the value is unchanged and when the write fails.
	 * A failed write leaves the previous cache in place.
	 *
	 * @param array<string, mixed> $options Options to store.
	 * @return array<string, mixed>|null Stored options, or null when the write fails.
	 */
	private static function persist_options( array $options ) {
		$saved = update_site_option( self::$options_key, $options );
		if ( ! $saved && ! self::stored_options_match( $options ) ) {
			return null;
		}

		self::$options = $options;

		return self::$options;
	}

	/**
	 * Whether the database already holds this options array.
	 *
	 * @param array<string, mixed> $options Options just written or left unchanged.
	 * @return bool True when the stored value matches.
	 */
	private static function stored_options_match( array $options ): bool {
		$stored = get_site_option( self::$options_key, array() );
		if ( $options === $stored ) {
			return true;
		}

		return function_exists( 'maybe_serialize' ) && maybe_serialize( $options ) === maybe_serialize( $stored );
	}

	/**
	 * Clear plugin auto-update and patch lists.
	 */
	public static function reset_plugin_auto_updates(): void {
		self::update_options( 'auto_update_plugins', array() );
		self::update_options( 'auto_update_plugins_patches', array() );
	}

	/**
	 * Clear blocked plugin updates.
	 */
	public static function reset_plugin_blocked_updates(): void {
		self::update_options( 'blocked_plugins', array() );
	}

	/**
	 * Clear theme auto-update and patch lists.
	 */
	public static function reset_theme_auto_updates(): void {
		self::update_options( 'auto_update_themes', array() );
		self::update_options( 'auto_update_themes_patches', array() );
	}

	/**
	 * Clear blocked theme updates.
	 */
	public static function reset_theme_blocked_updates(): void {
		self::update_options( 'blocked_themes', array() );
	}

	/**
	 * Clear translation auto-update selections.
	 */
	public static function reset_translation_auto_updates(): void {
		self::update_options( 'auto_update_translations', array() );
	}

	/**
	 * Clear blocked translation updates.
	 */
	public static function reset_translation_blocked_updates(): void {
		self::update_options( 'blocked_translations', array() );
	}

	/**
	 * Clear hide flags for all hidden importers without resetting UpdateBee options.
	 */
	public static function reset_importer_options(): void {
		// Clear importer hide flags so hidden Tools cards can return.
		EasyUpdatesManager::clear_importer_hide();
		CompanionAutoUpdate::clear_importer_hide();
	}

	/**
	 * Clear/Reset all options to defaults and restore hidden importers.
	 */
	public static function reset_options(): void {
		self::update_options( '', self::get_defaults() );
		self::update_options( 'hidden_features', array() );
		// Branding lives in its own option. A locked license keeps that option.
		if ( ! Branding::is_locked() ) {
			Branding::reset_stored();
		}
		// Restore all hidden importers.
		EasyUpdatesManager::clear_importer_hide();
		CompanionAutoUpdate::clear_importer_hide();
	}
}
