<?php
/**
 * Ajax handlers for the plugin.
 *
 * @package updatebee
 */

namespace UpdateBee\Admin;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Discord\Discord_Webhook;
use UpdateBee\Branding;
use UpdateBee\Cron\Clear_Logs;
use UpdateBee\Emails\Available_Updates;
use UpdateBee\Emails\Email_Failures;
use UpdateBee\Emails\Email_Fatals;
use UpdateBee\Emails\Email_Successes;
use UpdateBee\Functions;
use UpdateBee\Logs;
use UpdateBee\Options;
use UpdateBee\Slack\Slack_Webhook;
use UpdateBee\Uninstall;
use UpdateBee\Updater\FluentLicensing;
use UpdateBee\Updater\License_Details;
use UpdateBee\Updater\License_Key;
use UpdateBee\Updates\Automatic_Updater_Override;
use UpdateBee\Updates\Changelog;
use UpdateBee\Updates\Fatal_Detection;
use UpdateBee\Updates\Force_Update_Report;
use UpdateBee\Updates\Version_Controlled;
use UpdateBee\Updates\Hide_Blocked_Updates;
use UpdateBee\Updates\Init as Updates_Init;
use UpdateBee\Updates\Rollback;
use UpdateBee\Updates\Skip_Version;
use UpdateBee\Updates\Upcoming;
use UpdateBee\Updates\Upgrade_Notice_Keywords;
use UpdateBee\Admin\Migrate\CompanionAutoUpdate;
use UpdateBee\Admin\Migrate\EasyUpdatesManager;
use UpdateBee\Tables\Table_Logs;
use UpdateBee\Tables\Table_Plugins;
use UpdateBee\Tables\Table_Themes;

/**
 * Class Ajax.
 */
class Ajax {

	/**
	 * Class runner.
	 */
	public function run(): void {
		// Dashboard and Settings Ajax.
		add_action( 'wp_ajax_updatebee_get_dashboard_updates', array( $this, 'get_dashboard_updates' ) );
		add_action( 'wp_ajax_updatebee_save_dashboard_settings', array( $this, 'save_dashboard_settings' ) );
		add_action( 'wp_ajax_updatebee_reset_dashboard_settings', array( $this, 'reset_dashboard_settings' ) );
		add_action( 'wp_ajax_updatebee_retrieve_upcoming_updates', array( $this, 'retrieve_upcoming_updates' ) );
		add_action( 'wp_ajax_updatebee_save_upcoming_delay', array( $this, 'save_upcoming_delay' ) );
		add_action( 'wp_ajax_updatebee_skip_plugin_version', array( $this, 'skip_plugin_version' ) );
		add_action( 'wp_ajax_updatebee_skip_theme_version', array( $this, 'skip_theme_version' ) );

		// Plugin Ajax actions.
		add_action( 'wp_ajax_updatebee_retrieve_plugins', array( $this, 'retrieve_plugins' ) );
		add_action( 'wp_ajax_updatebee_toggle_plugin_auto_updates', array( $this, 'toggle_plugin_auto_updates' ) );
		add_action( 'wp_ajax_updatebee_toggle_plugin_block_updates', array( $this, 'toggle_plugin_block_updates' ) );
		add_action( 'wp_ajax_updatebee_toggle_plugin_patches', array( $this, 'toggle_plugin_patches' ) );
		add_action( 'wp_ajax_updatebee_bulk_plugin_action', array( $this, 'bulk_plugin_action' ) );
		add_action( 'wp_ajax_updatebee_save_plugin_note', array( $this, 'save_plugin_note' ) );
		add_action( 'wp_ajax_updatebee_save_plugin_settings', array( $this, 'save_plugin_settings' ) );
		add_action( 'wp_ajax_updatebee_update_plugin', array( $this, 'update_plugin' ) );
		add_action( 'wp_ajax_updatebee_plugin_rollback_versions', array( $this, 'plugin_rollback_versions' ) );
		add_action( 'wp_ajax_updatebee_rollback_plugin', array( $this, 'rollback_plugin' ) );
		add_action( 'wp_ajax_updatebee_plugin_changelog', array( $this, 'plugin_changelog' ) );

		// Theme Ajax actions.
		add_action( 'wp_ajax_updatebee_retrieve_themes', array( $this, 'retrieve_themes' ) );
		add_action( 'wp_ajax_updatebee_toggle_theme_auto_updates', array( $this, 'toggle_theme_auto_updates' ) );
		add_action( 'wp_ajax_updatebee_toggle_theme_block_updates', array( $this, 'toggle_theme_block_updates' ) );
		add_action( 'wp_ajax_updatebee_toggle_theme_patches', array( $this, 'toggle_theme_patches' ) );
		add_action( 'wp_ajax_updatebee_bulk_theme_action', array( $this, 'bulk_theme_action' ) );
		add_action( 'wp_ajax_updatebee_save_theme_note', array( $this, 'save_theme_note' ) );
		add_action( 'wp_ajax_updatebee_save_theme_settings', array( $this, 'save_theme_settings' ) );
		add_action( 'wp_ajax_updatebee_update_theme', array( $this, 'update_theme' ) );
		add_action( 'wp_ajax_updatebee_theme_rollback_versions', array( $this, 'theme_rollback_versions' ) );
		add_action( 'wp_ajax_updatebee_rollback_theme', array( $this, 'rollback_theme' ) );
		add_action( 'wp_ajax_updatebee_theme_changelog', array( $this, 'theme_changelog' ) );

		// Translation Ajax actions.
		add_action( 'wp_ajax_updatebee_retrieve_translations', array( $this, 'retrieve_translations' ) );
		add_action( 'wp_ajax_updatebee_toggle_translation_auto_updates', array( $this, 'toggle_translation_auto_updates' ) );
		add_action( 'wp_ajax_updatebee_toggle_translation_block_updates', array( $this, 'toggle_translation_block_updates' ) );
		add_action( 'wp_ajax_updatebee_bulk_translation_action', array( $this, 'bulk_translation_action' ) );

		// Log Ajax actions.
		add_action( 'wp_ajax_updatebee_retrieve_logs', array( $this, 'retrieve_logs' ) );
		add_action( 'wp_ajax_updatebee_retrieve_log_detail', array( $this, 'retrieve_log_detail' ) );
		add_action( 'wp_ajax_updatebee_export_logs', array( $this, 'export_logs' ) );
		add_action( 'wp_ajax_updatebee_clear_logs', array( $this, 'clear_logs' ) );
		add_action( 'wp_ajax_updatebee_save_logs_settings', array( $this, 'save_logs_settings' ) );

		// Email Ajax actions.
		add_action( 'wp_ajax_updatebee_retrieve_email_settings', array( $this, 'retrieve_email_settings' ) );
		add_action( 'wp_ajax_updatebee_save_wordpress_email_settings', array( $this, 'save_wordpress_email_settings' ) );
		add_action( 'wp_ajax_updatebee_save_fatal_email_settings', array( $this, 'save_fatal_email_settings' ) );

		// Tools Ajax actions.
		add_action( 'wp_ajax_updatebee_force_updates', array( $this, 'force_updates' ) );
		add_action( 'wp_ajax_updatebee_trigger_update_cron', array( $this, 'trigger_update_cron' ) );
		add_action( 'wp_ajax_updatebee_refresh_updates', array( $this, 'refresh_updates' ) );
		add_action( 'wp_ajax_updatebee_migrate_eum', array( $this, 'migrate_eum' ) );
		add_action( 'wp_ajax_updatebee_hide_eum_importer', array( $this, 'hide_eum_importer' ) );
		add_action( 'wp_ajax_updatebee_migrate_cau', array( $this, 'migrate_cau' ) );
		add_action( 'wp_ajax_updatebee_hide_cau_importer', array( $this, 'hide_cau_importer' ) );

		// Advanced Ajax actions.
		add_action( 'wp_ajax_updatebee_save_advanced_settings', array( $this, 'save_advanced_settings' ) );
		add_action( 'wp_ajax_updatebee_reset_options', array( $this, 'reset_options' ) );
		add_action( 'wp_ajax_updatebee_deactivate_plugin', array( $this, 'deactivate_plugin' ) );

		// Branding Ajax actions.
		add_action( 'wp_ajax_updatebee_save_branding_settings', array( $this, 'save_branding_settings' ) );

		// License Ajax actions.
		add_action( 'wp_ajax_updatebee_activate_license', array( $this, 'activate_license' ) );
		add_action( 'wp_ajax_updatebee_check_license', array( $this, 'check_license' ) );
		add_action( 'wp_ajax_updatebee_revoke_license', array( $this, 'revoke_license' ) );
	}

	/**
	 * Return pending plugin and theme updates for the Upcoming tab.
	 */
	public function retrieve_upcoming_updates(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-retrieve-upcoming-updates', 'nonce' );

		wp_send_json_success( Upcoming::get_list() );
	}

	/**
	 * Save the site-wide update delay and return the refreshed upcoming list.
	 */
	public function save_upcoming_delay(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-save-upcoming-delay', 'nonce' );

		if ( ! isset( $_POST['delay_updates'] ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Update delay could not be saved.', 'updatebee' ),
				)
			);
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Days are passed through absint.
		$delay_updates = absint( wp_unslash( $_POST['delay_updates'] ) );
		$updated       = Options::update_options(
			'',
			array(
				'delay_updates' => $delay_updates,
			)
		);

		if ( null === $updated ) {
			wp_send_json_error(
				array(
					'message' => __( 'Update delay could not be saved.', 'updatebee' ),
				)
			);
		}

		$response            = Upcoming::get_list();
		$response['message'] = __( 'Update delay has been saved.', 'updatebee' );

		wp_send_json_success( $response );
	}

	/**
	 * Skip or restore one offered plugin version.
	 */
	public function skip_plugin_version(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		$file = $this->get_posted_plugin_file();
		check_ajax_referer( 'updatebee-plugin-skip-' . $file, 'nonce' );

		if ( ! Functions::plugin_file_exists( $file ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'The plugin version could not be skipped.', 'updatebee' ),
				)
			);
		}

		$saved = Skip_Version::set_skipped( 'plugin', $file, $this->get_posted_version(), $this->get_posted_enabled() );
		if ( ! $saved ) {
			wp_send_json_error(
				array(
					'message' => __( 'The plugin version could not be skipped.', 'updatebee' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'message' => $this->get_posted_enabled()
					? __( 'This plugin version will be skipped.', 'updatebee' )
					: __( 'This plugin version skip has been removed.', 'updatebee' ),
			)
		);
	}

	/**
	 * Skip or restore one offered theme version.
	 */
	public function skip_theme_version(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		$stylesheet = $this->get_posted_theme_stylesheet();
		check_ajax_referer( 'updatebee-theme-skip-' . $stylesheet, 'nonce' );

		if ( ! Functions::theme_stylesheet_exists( $stylesheet ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'The theme version could not be skipped.', 'updatebee' ),
				)
			);
		}

		$saved = Skip_Version::set_skipped( 'theme', $stylesheet, $this->get_posted_version(), $this->get_posted_enabled() );
		if ( ! $saved ) {
			wp_send_json_error(
				array(
					'message' => __( 'The theme version could not be skipped.', 'updatebee' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'message' => $this->get_posted_enabled()
					? __( 'This theme version will be skipped.', 'updatebee' )
					: __( 'This theme version skip has been removed.', 'updatebee' ),
			)
		);
	}

	/**
	 * Return dashboard automatic-update options.
	 */
	public function get_dashboard_updates(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-retrieve-dashboard-settings', 'nonce' );

		wp_send_json_success( Options::get_options() );
	}

	/**
	 * Save dashboard automatic-update options.
	 */
	public function save_dashboard_settings(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-save-dashboard-settings', 'nonce' );

		$options = array();
		foreach ( $this->get_dashboard_option_keys() as $key ) {
			$value           = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
			$options[ $key ] = $this->sanitize_on_off( $value );
		}

		$updated = Options::update_options( '', $options );
		if ( null === $updated ) {
			wp_send_json_error();
		}

		wp_send_json_success( $updated );
	}

	/**
	 * Reset dashboard automatic-update options to defaults.
	 */
	public function reset_dashboard_settings(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-reset-dashboard-settings', 'nonce' );

		// Match Options defaults for the dashboard toggles only.
		$updated = Options::update_options( '', $this->get_dashboard_option_defaults() );
		if ( null === $updated ) {
			wp_send_json_error();
		}

		wp_send_json_success( $updated );
	}

	/**
	 * Default values for dashboard automatic-update options.
	 *
	 * @return array<string, string>
	 */
	private function get_dashboard_option_defaults(): array {
		return array(
			'major_auto_updates'               => 'off',
			'minor_auto_updates'               => 'on',
			'plugin_auto_updates'              => 'off',
			'plugin_auto_updates_custom'       => 'off',
			'plugin_updates_disabled'          => 'off',
			'plugin_manual_updates_only'       => 'off',
			'plugin_auto_updates_patches_only' => 'off',
			'theme_auto_updates'               => 'off',
			'theme_auto_updates_custom'        => 'off',
			'theme_updates_disabled'           => 'off',
			'theme_manual_updates_only'        => 'off',
			'theme_auto_updates_patches_only'  => 'off',
			'translation_auto_updates'         => 'on',
			'translation_auto_updates_custom'  => 'off',
			'translation_updates_disabled'     => 'off',
			'translation_manual_updates_only'  => 'off',
		);
	}

	/**
	 * Allowed dashboard automatic-update option keys.
	 *
	 * @return array<int, string>
	 */
	private function get_dashboard_option_keys(): array {
		return array_keys( $this->get_dashboard_option_defaults() );
	}

	/**
	 * Sanitize an on/off option value.
	 *
	 * @param string $value Incoming value.
	 * @return string `on` or `off`.
	 */
	private function sanitize_on_off( string $value ): string {
		return 'on' === $value ? 'on' : 'off';
	}

	/**
	 * Return plugin list data for the Plugins screen.
	 */
	public function retrieve_plugins(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-retrieve-plugins', 'nonce' );

		$all_plugins = Functions::get_installed_plugin_files();

		$active_plugin_slugs = Functions::get_active_plugins();
		if ( ! is_array( $active_plugin_slugs ) ) {
			$active_plugin_slugs = array();
		}

		$auto_updated_plugins = Functions::get_auto_updates_plugins();
		if ( ! is_array( $auto_updated_plugins ) ) {
			$auto_updated_plugins = array();
		}

		$plugin_notes  = Table_Plugins::get_all_notes();
		$plugin_delays = Table_Plugins::get_all_delay_settings();

		foreach ( $all_plugins as $file => $plugin ) {
			if ( ! is_string( $file ) ) {
				continue;
			}

			if ( ! is_array( $plugin ) ) {
				$plugin = array();
			}

			$plugin['File']              = $file;
			$plugin['Slug']              = dirname( $file );
			$plugin['EnableNonce']       = wp_create_nonce( 'updatebee-plugin-enable-' . $file );
			$plugin['BlockNonce']        = wp_create_nonce( 'updatebee-plugin-block-' . $file );
			$plugin['PatchNonce']        = wp_create_nonce( 'updatebee-plugin-patches-' . $file );
			$plugin['NoteNonce']         = wp_create_nonce( 'updatebee-plugin-notes-' . $file );
			$plugin['Notes']             = isset( $plugin_notes[ $file ] ) ? (string) $plugin_notes[ $file ] : '';
			$plugin['SettingsNonce']     = wp_create_nonce( 'updatebee-plugin-settings-' . $file );
			$plugin['DelayDays']         = isset( $plugin_delays[ $file ]['delay_days'] ) ? $plugin_delays[ $file ]['delay_days'] : null;
			$plugin['AllowUntested']     = ! empty( $plugin_delays[ $file ]['allow_untested'] );
			$version_control             = Version_Controlled::plugin_reason( $file );
			$version_controlled          = null !== $version_control;
			$plugin['Active']            = in_array( $file, $active_plugin_slugs, true );
			$plugin['Autoupdates']       = ! $version_controlled && isset( $auto_updated_plugins[ $file ] );
			$plugin['Blocked']           = Functions::auto_updates_blocked( $file, 'plugin' );
			$plugin['PatchesOnly']       = ! $version_controlled && Functions::auto_updates_patches_only( $file, 'plugin' );
			$plugin['VersionControlled'] = $version_controlled;
			$plugin['VersionControl']    = $version_controlled ? $version_control : '';

			$plugin_file_path = WP_PLUGIN_DIR . '/' . $file;
			$mtime            = file_exists( $plugin_file_path ) ? filemtime( $plugin_file_path ) : false;
			if ( false !== $mtime ) {
				$date_format           = (string) get_option( 'date_format' );
				$time_format           = (string) get_option( 'time_format' );
				$plugin['LastUpdated'] = gmdate( $date_format, $mtime ) . ' ' . _x( 'at', 'Date and time separator', 'updatebee' ) . ' ' . gmdate( $time_format, $mtime );
			} else {
				$plugin['LastUpdated'] = __( 'Unknown', 'updatebee' );
			}

			$all_plugins[ $file ] = $plugin;
		}

		$plugin_info = Hide_Blocked_Updates::unfiltered(
			static function () {
				return get_site_transient( 'update_plugins' );
			}
		);
		foreach ( $all_plugins as $plugin_file => $plugin_data ) {
			if ( ! is_string( $plugin_file ) || ! is_array( $plugin_data ) ) {
				continue;
			}
			if ( isset( $plugin_data['Description'] ) ) {
				$plugin_data['Description'] = wp_trim_words( wp_strip_all_tags( $plugin_data['Description'] ), 20, '...' );
			}

			$extra = null;
			if ( is_object( $plugin_info ) ) {
				if ( isset( $plugin_info->response[ $plugin_file ] ) ) {
					$extra = $plugin_info->response[ $plugin_file ];
				} elseif ( isset( $plugin_info->no_update[ $plugin_file ] ) ) {
					$extra = $plugin_info->no_update[ $plugin_file ];
				}
			}

			$plugin_data                   = $this->copy_update_display_fields( $plugin_data, $extra );
			$plugin_data['Update']         = Available_Updates::plugin_offer( $plugin_file );
			$plugin_slug                   = isset( $plugin_data['slug'] ) && is_string( $plugin_data['slug'] ) ? $plugin_data['slug'] : '';
			$plugin_directory_id           = isset( $plugin_data['id'] ) && is_string( $plugin_data['id'] ) ? $plugin_data['id'] : '';
			$can_rollback                  = current_user_can( 'update_plugins' ) && Rollback::plugin_is_eligible(
				$plugin_file,
				! empty( $plugin_data['VersionControlled'] ),
				$plugin_slug,
				$plugin_directory_id
			);
			$has_changelog                 = Changelog::plugin_is_available( $plugin_file );
			$plugin_data['CanRollback']    = $can_rollback;
			$plugin_data['RollbackNonce']  = $can_rollback ? wp_create_nonce( 'updatebee-plugin-rollback-' . $plugin_file ) : '';
			$plugin_data['HasChangelog']   = $has_changelog;
			$plugin_data['ChangelogNonce'] = $has_changelog ? wp_create_nonce( 'updatebee-plugin-changelog-' . $plugin_file ) : '';

			$slug = $plugin_data['slug'] ?? '';
			if ( is_string( $slug ) && '' !== $slug ) {
				// AJAX is not a network admin request, so self_admin_url() cannot be used here.
				$plugin_install_url     = Functions::is_multisite() ? network_admin_url( 'plugin-install.php' ) : admin_url( 'plugin-install.php' );
				$plugin_data['Details'] = esc_url_raw(
					add_query_arg(
						array(
							'tab'       => 'plugin-information',
							'plugin'    => $slug,
							'TB_iframe' => 'true',
							'width'     => 600,
							'height'    => 550,
						),
						$plugin_install_url
					)
				);
			}

			$all_plugins[ $plugin_file ] = $plugin_data;
		}

		$options = Options::get_options();
		if ( ! is_array( $options ) ) {
			$options = array();
		}

		$status = 'disabled';
		if ( isset( $options['plugin_updates_disabled'] ) && 'on' === $options['plugin_updates_disabled'] ) {
			$status = 'blocked';
		} elseif ( isset( $options['plugin_auto_updates'] ) && 'on' === $options['plugin_auto_updates'] ) {
			if ( isset( $options['plugin_auto_updates_custom'] ) && 'on' === $options['plugin_auto_updates_custom'] ) {
				$status = 'custom';
			} else {
				$status = 'enabled';
			}
		}

		wp_send_json_success(
			array(
				'plugins'                => $all_plugins,
				'auto_updates_enabled'   => $status,
				'delay_updates'          => absint( $options['delay_updates'] ?? 0 ),
				'block_untested_updates' => 'on' === ( $options['block_untested_updates'] ?? 'off' ),
			)
		);
	}

	/**
	 * Enable or disable auto-updates for a single plugin.
	 */
	public function toggle_plugin_auto_updates(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		$file = $this->get_posted_plugin_file();
		check_ajax_referer( 'updatebee-plugin-enable-' . $file, 'nonce' );

		if ( ! Functions::plugin_file_exists( $file ) || ! Functions::plugin_auto_updates_available() ) {
			wp_send_json_error();
		}

		$updated = Functions::set_plugin_auto_update( $file, $this->get_posted_enabled() );
		if ( null === $updated ) {
			wp_send_json_error();
		}

		wp_send_json_success();
	}

	/**
	 * Block or unblock updates for a single plugin.
	 */
	public function toggle_plugin_block_updates(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		$file = $this->get_posted_plugin_file();
		check_ajax_referer( 'updatebee-plugin-block-' . $file, 'nonce' );

		if ( ! Functions::plugin_file_exists( $file ) || Functions::plugin_updates_fully_blocked() ) {
			wp_send_json_error();
		}

		$updated = Functions::set_plugin_blocked( $file, $this->get_posted_enabled() );
		if ( null === $updated ) {
			wp_send_json_error();
		}

		wp_send_json_success();
	}

	/**
	 * Enable or disable patches-only auto-updates for a single plugin.
	 */
	public function toggle_plugin_patches(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		$file = $this->get_posted_plugin_file();
		check_ajax_referer( 'updatebee-plugin-patches-' . $file, 'nonce' );

		if ( ! Functions::plugin_file_exists( $file ) || ! Functions::plugin_auto_updates_available() ) {
			wp_send_json_error();
		}

		$updated = Functions::set_plugin_patches_only( $file, $this->get_posted_enabled() );
		if ( null === $updated ) {
			wp_send_json_error();
		}

		wp_send_json_success();
	}

	/**
	 * Apply a bulk action to selected plugin files.
	 */
	public function bulk_plugin_action(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-plugin-bulk', 'nonce' );

		$bulk_action = isset( $_POST['bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['bulk_action'] ) ) : '';
		$allowed     = array( 'enable', 'disable', 'block', 'unblock', 'patches' );
		if ( ! in_array( $bulk_action, $allowed, true ) ) {
			wp_send_json_error();
		}

		$needs_auto_updates = in_array( $bulk_action, array( 'enable', 'disable', 'patches' ), true );
		if ( $needs_auto_updates && ! Functions::plugin_auto_updates_available() ) {
			wp_send_json_error();
		}

		$is_block_action = in_array( $bulk_action, array( 'block', 'unblock' ), true );
		if ( $is_block_action && Functions::plugin_updates_fully_blocked() ) {
			wp_send_json_error();
		}

		$files = $this->get_posted_plugin_files();
		foreach ( $files as $file ) {
			if ( in_array( $bulk_action, array( 'enable', 'patches' ), true ) && Version_Controlled::is_plugin( $file ) ) {
				continue;
			}

			switch ( $bulk_action ) {
				case 'enable':
					Functions::set_plugin_auto_update( $file, true );
					break;
				case 'disable':
					Functions::set_plugin_auto_update( $file, false );
					break;
				case 'block':
					Functions::set_plugin_blocked( $file, true );
					break;
				case 'unblock':
					Functions::set_plugin_blocked( $file, false );
					break;
				case 'patches':
					Functions::set_plugin_patches_only( $file, true );
					break;
			}
		}

		wp_send_json_success();
	}

	/**
	 * Save or remove notes for a single plugin.
	 */
	public function save_plugin_note(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		$file = $this->get_posted_plugin_file();
		check_ajax_referer( 'updatebee-plugin-notes-' . $file, 'nonce' );

		if ( ! Functions::plugin_file_exists( $file ) ) {
			wp_send_json_error();
		}

		$notes = '';
		if ( isset( $_POST['notes'] ) && is_string( $_POST['notes'] ) ) {
			$notes = sanitize_textarea_field( wp_unslash( $_POST['notes'] ) );
		}

		$saved = Table_Plugins::save_notes( $file, $notes );
		if ( is_wp_error( $saved ) ) {
			wp_send_json_error();
		}

		wp_send_json_success(
			array(
				'notes' => Table_Plugins::get_notes( $file ),
			)
		);
	}

	/**
	 * Save delay settings for a single plugin.
	 */
	public function save_plugin_settings(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		$file = $this->get_posted_plugin_file();
		check_ajax_referer( 'updatebee-plugin-settings-' . $file, 'nonce' );

		if ( ! Functions::plugin_file_exists( $file ) ) {
			wp_send_json_error();
		}

		$saved = Table_Plugins::save_delay_settings( $file, $this->get_posted_delay_days() );
		if ( is_wp_error( $saved ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Plugin settings could not be saved.', 'updatebee' ),
				)
			);
		}

		$untested = Table_Plugins::save_untested_setting( $file, $this->get_posted_allow_untested() );
		if ( is_wp_error( $untested ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Plugin settings could not be saved.', 'updatebee' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'message'        => __( 'Plugin settings have been saved.', 'updatebee' ),
				'delay_days'     => $saved['delay_days'],
				'allow_untested' => $untested['allow_untested'],
			)
		);
	}

	/**
	 * Return theme list data for the Themes screen.
	 */
	public function retrieve_themes(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-retrieve-themes', 'nonce' );

		// Gather the installed themes and the per-theme settings stored by UpdateBee.
		$installed_themes    = Functions::get_installed_themes();
		$auto_updated_themes = Functions::get_auto_updates_themes();
		if ( ! is_array( $auto_updated_themes ) ) {
			$auto_updated_themes = array();
		}

		$theme_notes  = Table_Themes::get_all_notes();
		$theme_delays = Table_Themes::get_all_delay_settings();

		$current_stylesheet = get_stylesheet();
		$all_themes         = array();

		// First pass: describe each installed theme, with a nonce for every action the screen can take on it.

		foreach ( $installed_themes as $slug => $theme ) {
			if ( ! is_string( $slug ) || ! $theme instanceof \WP_Theme ) {
				continue;
			}

			// Themes managed through version control (for example a git checkout) are never auto-updated.
			$stylesheet         = $theme->get_stylesheet();
			$version_control    = Version_Controlled::theme_reason( $stylesheet );
			$version_controlled = null !== $version_control;
			$parent             = $theme->parent();
			$screenshot         = $theme->get_screenshot();
			$style_css          = $theme->get_stylesheet_directory() . '/style.css';
			$mtime              = file_exists( $style_css ) ? filemtime( $style_css ) : false;
			// Use the modification time of style.css as the "last updated" date.
			if ( false !== $mtime ) {
				$date_format  = (string) get_option( 'date_format' );
				$time_format  = (string) get_option( 'time_format' );
				$last_updated = gmdate( $date_format, $mtime ) . ' ' . _x( 'at', 'Date and time separator', 'updatebee' ) . ' ' . gmdate( $time_format, $mtime );
			} else {
				$last_updated = __( 'Unknown', 'updatebee' );
			}

			$all_themes[ $stylesheet ] = array(
				'Stylesheet'        => $stylesheet,
				'Template'          => $theme->get_template(),
				'Slug'              => $stylesheet,
				'Name'              => (string) $theme->get( 'Name' ),
				'Description'       => (string) $theme->get( 'Description' ),
				'Version'           => (string) $theme->get( 'Version' ),
				'AuthorName'        => (string) $theme->display( 'Author', false ),
				'AuthorURI'         => (string) $theme->get( 'AuthorURI' ),
				'ThemeURI'          => (string) $theme->get( 'ThemeURI' ),
				'Screenshot'        => is_string( $screenshot ) ? $screenshot : '',
				'ParentName'        => $parent instanceof \WP_Theme ? (string) $parent->get( 'Name' ) : '',
				'EnableNonce'       => wp_create_nonce( 'updatebee-theme-enable-' . $stylesheet ),
				'BlockNonce'        => wp_create_nonce( 'updatebee-theme-block-' . $stylesheet ),
				'PatchNonce'        => wp_create_nonce( 'updatebee-theme-patches-' . $stylesheet ),
				'NoteNonce'         => wp_create_nonce( 'updatebee-theme-notes-' . $stylesheet ),
				'Notes'             => isset( $theme_notes[ $stylesheet ] ) ? (string) $theme_notes[ $stylesheet ] : '',
				'SettingsNonce'     => wp_create_nonce( 'updatebee-theme-settings-' . $stylesheet ),
				'DelayDays'         => isset( $theme_delays[ $stylesheet ]['delay_days'] ) ? $theme_delays[ $stylesheet ]['delay_days'] : null,
				'AllowUntested'     => ! empty( $theme_delays[ $stylesheet ]['allow_untested'] ),
				'Active'            => $stylesheet === $current_stylesheet,
				'NetworkEnabled'    => Functions::is_multisite() ? (bool) $theme->is_allowed( 'network' ) : false,
				'Autoupdates'       => ! $version_controlled && isset( $auto_updated_themes[ $stylesheet ] ),
				'Blocked'           => Functions::auto_updates_blocked( $stylesheet, 'theme' ),
				'PatchesOnly'       => ! $version_controlled && Functions::auto_updates_patches_only( $stylesheet, 'theme' ),
				'VersionControlled' => $version_controlled,
				'VersionControl'    => $version_controlled ? $version_control : '',
				'LastUpdated'       => $last_updated,
			);
		}

		// Second pass: add update offers and rollback details. Read the raw update data, because
		// blocked updates are hidden from the filtered transient.
		$theme_info = Hide_Blocked_Updates::unfiltered(
			static function () {
				return get_site_transient( 'update_themes' );
			}
		);
		foreach ( $all_themes as $stylesheet => $theme_data ) {
			if ( ! is_string( $stylesheet ) ) {
				continue;
			}
			$theme_data['Description'] = wp_trim_words( wp_strip_all_tags( $theme_data['Description'] ), 20, '...' );

			// Prefer the pending update record. Fall back to the "no update" record for display details.
			$extra = null;
			if ( is_object( $theme_info ) ) {
				if ( isset( $theme_info->response[ $stylesheet ] ) ) {
					$extra = $theme_info->response[ $stylesheet ];
				} elseif ( isset( $theme_info->no_update[ $stylesheet ] ) ) {
					$extra = $theme_info->no_update[ $stylesheet ];
				}
			}

			$theme_data           = $this->copy_update_display_fields( $theme_data, $extra );
			$theme_data['Update'] = Available_Updates::theme_offer( $stylesheet );
			$theme_directory_id   = isset( $theme_data['id'] ) && is_string( $theme_data['id'] ) ? $theme_data['id'] : '';
			$theme_directory_url  = isset( $theme_data['url'] ) && is_string( $theme_data['url'] ) ? $theme_data['url'] : '';
			// Rollback needs the update_themes capability and a theme that can be fetched from the directory.
			$can_rollback                 = current_user_can( 'update_themes' ) && Rollback::theme_is_eligible(
				$stylesheet,
				! empty( $theme_data['VersionControlled'] ),
				$theme_directory_id,
				$theme_directory_url
			);
			$has_changelog                = Changelog::theme_is_available( $stylesheet );
			$theme_data['CanRollback']    = $can_rollback;
			$theme_data['RollbackNonce']  = $can_rollback ? wp_create_nonce( 'updatebee-theme-rollback-' . $stylesheet ) : '';
			$theme_data['HasChangelog']   = $has_changelog;
			$theme_data['ChangelogNonce'] = $has_changelog ? wp_create_nonce( 'updatebee-theme-changelog-' . $stylesheet ) : '';
			$all_themes[ $stylesheet ]    = $theme_data;
		}

		$options = Options::get_options();
		if ( ! is_array( $options ) ) {
			$options = array();
		}

		// Summarize the global theme policy: blocked, custom (per-theme choices), enabled for all, or disabled.
		$status = 'disabled';
		if ( isset( $options['theme_updates_disabled'] ) && 'on' === $options['theme_updates_disabled'] ) {
			$status = 'blocked';
		} elseif ( isset( $options['theme_auto_updates'] ) && 'on' === $options['theme_auto_updates'] ) {
			if ( isset( $options['theme_auto_updates_custom'] ) && 'on' === $options['theme_auto_updates_custom'] ) {
				$status = 'custom';
			} else {
				$status = 'enabled';
			}
		}

		wp_send_json_success(
			array(
				'themes'                 => $all_themes,
				'auto_updates_enabled'   => $status,
				'delay_updates'          => absint( $options['delay_updates'] ?? 0 ),
				'block_untested_updates' => 'on' === ( $options['block_untested_updates'] ?? 'off' ),
			)
		);
	}

	/**
	 * Enable or disable auto-updates for a single theme.
	 */
	public function toggle_theme_auto_updates(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		$stylesheet = $this->get_posted_theme_stylesheet();
		check_ajax_referer( 'updatebee-theme-enable-' . $stylesheet, 'nonce' );

		if ( ! Functions::theme_stylesheet_exists( $stylesheet ) || ! Functions::theme_auto_updates_available() ) {
			wp_send_json_error();
		}

		$updated = Functions::set_theme_auto_update( $stylesheet, $this->get_posted_enabled() );
		if ( null === $updated ) {
			wp_send_json_error();
		}

		wp_send_json_success();
	}

	/**
	 * Block or unblock updates for a single theme.
	 */
	public function toggle_theme_block_updates(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		$stylesheet = $this->get_posted_theme_stylesheet();
		check_ajax_referer( 'updatebee-theme-block-' . $stylesheet, 'nonce' );

		if ( ! Functions::theme_stylesheet_exists( $stylesheet ) || Functions::theme_updates_fully_blocked() ) {
			wp_send_json_error();
		}

		$updated = Functions::set_theme_blocked( $stylesheet, $this->get_posted_enabled() );
		if ( null === $updated ) {
			wp_send_json_error();
		}

		wp_send_json_success();
	}

	/**
	 * Enable or disable patches-only auto-updates for a single theme.
	 */
	public function toggle_theme_patches(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		$stylesheet = $this->get_posted_theme_stylesheet();
		check_ajax_referer( 'updatebee-theme-patches-' . $stylesheet, 'nonce' );

		if ( ! Functions::theme_stylesheet_exists( $stylesheet ) || ! Functions::theme_auto_updates_available() ) {
			wp_send_json_error();
		}

		$updated = Functions::set_theme_patches_only( $stylesheet, $this->get_posted_enabled() );
		if ( null === $updated ) {
			wp_send_json_error();
		}

		wp_send_json_success();
	}

	/**
	 * Apply a bulk action to selected theme stylesheets.
	 */
	public function bulk_theme_action(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-theme-bulk', 'nonce' );

		$bulk_action = isset( $_POST['bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['bulk_action'] ) ) : '';
		$allowed     = array( 'enable', 'disable', 'block', 'unblock', 'patches' );
		if ( ! in_array( $bulk_action, $allowed, true ) ) {
			wp_send_json_error();
		}

		$needs_auto_updates = in_array( $bulk_action, array( 'enable', 'disable', 'patches' ), true );
		if ( $needs_auto_updates && ! Functions::theme_auto_updates_available() ) {
			wp_send_json_error();
		}

		$is_block_action = in_array( $bulk_action, array( 'block', 'unblock' ), true );
		if ( $is_block_action && Functions::theme_updates_fully_blocked() ) {
			wp_send_json_error();
		}

		$stylesheets = $this->get_posted_theme_stylesheets();
		foreach ( $stylesheets as $stylesheet ) {
			if ( in_array( $bulk_action, array( 'enable', 'patches' ), true ) && Version_Controlled::is_theme( $stylesheet ) ) {
				continue;
			}

			switch ( $bulk_action ) {
				case 'enable':
					Functions::set_theme_auto_update( $stylesheet, true );
					break;
				case 'disable':
					Functions::set_theme_auto_update( $stylesheet, false );
					break;
				case 'block':
					Functions::set_theme_blocked( $stylesheet, true );
					break;
				case 'unblock':
					Functions::set_theme_blocked( $stylesheet, false );
					break;
				case 'patches':
					Functions::set_theme_patches_only( $stylesheet, true );
					break;
			}
		}

		wp_send_json_success();
	}

	/**
	 * Save or remove notes for a single theme.
	 */
	public function save_theme_note(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		$stylesheet = $this->get_posted_theme_stylesheet();
		check_ajax_referer( 'updatebee-theme-notes-' . $stylesheet, 'nonce' );

		if ( ! Functions::theme_stylesheet_exists( $stylesheet ) ) {
			wp_send_json_error();
		}

		$notes = '';
		if ( isset( $_POST['notes'] ) && is_string( $_POST['notes'] ) ) {
			$notes = sanitize_textarea_field( wp_unslash( $_POST['notes'] ) );
		}

		$saved = Table_Themes::save_notes( $stylesheet, $notes );
		if ( is_wp_error( $saved ) ) {
			wp_send_json_error();
		}

		wp_send_json_success(
			array(
				'notes' => Table_Themes::get_notes( $stylesheet ),
			)
		);
	}

	/**
	 * Save delay settings for a single theme.
	 */
	public function save_theme_settings(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		$stylesheet = $this->get_posted_theme_stylesheet();
		check_ajax_referer( 'updatebee-theme-settings-' . $stylesheet, 'nonce' );

		if ( ! Functions::theme_stylesheet_exists( $stylesheet ) ) {
			wp_send_json_error();
		}

		$saved = Table_Themes::save_delay_settings( $stylesheet, $this->get_posted_delay_days() );
		if ( is_wp_error( $saved ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Theme settings could not be saved.', 'updatebee' ),
				)
			);
		}

		$untested = Table_Themes::save_untested_setting( $stylesheet, $this->get_posted_allow_untested() );
		if ( is_wp_error( $untested ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Theme settings could not be saved.', 'updatebee' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'message'        => __( 'Theme settings have been saved.', 'updatebee' ),
				'delay_days'     => $saved['delay_days'],
				'allow_untested' => $untested['allow_untested'],
			)
		);
	}

	/**
	 * Return translation locale data for the Translations screen.
	 */
	public function retrieve_translations(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-retrieve-translations', 'nonce' );

		$catalog = Functions::get_available_translations();
		$options = Options::get_options();
		if ( ! is_array( $options ) ) {
			$options = array();
		}

		$auto_update_translations = isset( $options['auto_update_translations'] ) && is_array( $options['auto_update_translations'] )
			? $options['auto_update_translations']
			: array();

		$all_translations = array();
		foreach ( $catalog as $locale => $translation ) {
			if ( ! is_string( $locale ) || ! is_array( $translation ) ) {
				continue;
			}

			$all_translations[] = array(
				'Locale'      => $locale,
				'EnglishName' => isset( $translation['english_name'] ) ? (string) $translation['english_name'] : $locale,
				'NativeName'  => isset( $translation['native_name'] ) ? (string) $translation['native_name'] : $locale,
				'Autoupdates' => in_array( $locale, $auto_update_translations, true ),
				'Blocked'     => Functions::auto_updates_blocked( $locale, 'translation' ),
				'EnableNonce' => wp_create_nonce( 'updatebee-translation-enable-' . $locale ),
				'BlockNonce'  => wp_create_nonce( 'updatebee-translation-block-' . $locale ),
			);
		}

		$status = 'disabled';
		if ( isset( $options['translation_updates_disabled'] ) && 'on' === $options['translation_updates_disabled'] ) {
			$status = 'blocked';
		} elseif ( isset( $options['translation_auto_updates'] ) && 'on' === $options['translation_auto_updates'] ) {
			if ( isset( $options['translation_auto_updates_custom'] ) && 'on' === $options['translation_auto_updates_custom'] ) {
				$status = 'custom';
			} else {
				$status = 'enabled';
			}
		}

		wp_send_json_success(
			array(
				'translations'         => $all_translations,
				'auto_updates_enabled' => $status,
			)
		);
	}

	/**
	 * Return update log rows for the Logs screen.
	 */
	public function retrieve_logs(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-retrieve-logs', 'nonce' );

		$page = isset( $_POST['page'] ) ? absint( wp_unslash( $_POST['page'] ) ) : 1;

		// Keep the page size between 1 and 200 rows. A zero would divide by zero when counting pages below.
		$per_page = isset( $_POST['per_page'] ) ? min( 200, max( 1, absint( wp_unslash( $_POST['per_page'] ) ) ) ) : 25;

		// Sorting, search and filter inputs from the logs table.
		$sort_field     = isset( $_POST['sort_field'] ) ? sanitize_text_field( wp_unslash( $_POST['sort_field'] ) ) : 'id';
		$sort_direction = isset( $_POST['sort_direction'] ) ? sanitize_text_field( wp_unslash( $_POST['sort_direction'] ) ) : 'desc';

		$search = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';

		// Each filter arrives as a field/value pair. Keep only well-formed pairs, keyed by field.
		$filters = array();
		if ( isset( $_POST['filters'] ) && is_array( $_POST['filters'] ) ) {
			$raw_filters = map_deep( wp_unslash( $_POST['filters'] ), 'sanitize_text_field' );
			foreach ( $raw_filters as $filter ) {
				if ( ! is_array( $filter ) || ! isset( $filter['field'] ) || ! isset( $filter['value'] ) ) {
					continue;
				}
				$field             = sanitize_text_field( $filter['field'] );
				$value             = sanitize_text_field( $filter['value'] );
				$filters[ $field ] = $value;
			}
		}

		// The React table uses PascalCase column names. Map them to the database column names.
		$field_map = array(
			'Name'         => 'name',
			'User'         => 'user_id',
			'FromVersion'  => 'from_version',
			'ToVersion'    => 'to_version',
			'UpdateOffer'  => 'update_offer',
			'UpdateType'   => 'update_type',
			'UpdateStatus' => 'update_status',
			'Date'         => 'date',
		);

		if ( isset( $field_map[ $sort_field ] ) ) {
			$sort_field = $field_map[ $sort_field ];
		}

		$mapped_filters = array();
		foreach ( $filters as $key => $value ) {
			$mapped_key                    = isset( $field_map[ $key ] ) ? $field_map[ $key ] : $key;
			$mapped_filters[ $mapped_key ] = $value;
		}

		$batch_raw = isset( $_POST['batch_id'] ) ? sanitize_text_field( wp_unslash( $_POST['batch_id'] ) ) : '';
		$batch_id  = Table_Logs::sanitize_batch_id( $batch_raw );

		$result = Table_Logs::get_logs_paginated(
			array(
				'page'           => $page,
				'per_page'       => $per_page,
				'sort_field'     => $sort_field,
				'sort_direction' => $sort_direction,
				'search'         => $search,
				'filters'        => $mapped_filters,
				'batch_id'       => is_string( $batch_id ) ? $batch_id : '',
			)
		);

		$rows  = $result['logs'];
		$total = $result['total'];

		// Shape each database row into the camelCase payload the React table expects.
		$logs = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			// Show the user's nicename. Automatic updates have no user, so they show "None".
			$user_id = isset( $row['user_id'] ) ? absint( $row['user_id'] ) : 0;
			$user    = _x( 'None', 'No user found', 'updatebee' );
			if ( $user_id > 0 ) {
				$user_object = get_user_by( 'id', $user_id );
				if ( $user_object instanceof \WP_User ) {
					$user = $user_object->user_nicename;
				}
			}

			// The notes and stack trace are loaded on demand, so only report whether they exist.
			$raw        = isset( $row['raw'] ) ? (string) $row['raw'] : '';
			$stacktrace = isset( $row['stacktrace'] ) ? (string) $row['stacktrace'] : '';

			$logs[] = array(
				'Id'            => isset( $row['id'] ) ? absint( $row['id'] ) : 0,
				'Name'          => isset( $row['name'] ) ? (string) $row['name'] : '',
				'Slug'          => isset( $row['slug'] ) ? (string) $row['slug'] : '',
				'UserId'        => $user_id,
				'User'          => $user,
				'FromVersion'   => isset( $row['from_version'] ) ? (string) $row['from_version'] : '',
				'ToVersion'     => isset( $row['to_version'] ) ? (string) $row['to_version'] : '',
				'UpdateOffer'   => isset( $row['update_offer'] ) ? (string) $row['update_offer'] : '',
				'UpdateType'    => isset( $row['update_type'] ) ? (string) $row['update_type'] : '',
				'UpdateStatus'  => isset( $row['update_status'] ) ? (string) $row['update_status'] : '',
				'Date'          => isset( $row['date'] ) ? (string) $row['date'] : '',
				'HasNotes'      => '' !== trim( $raw ),
				'HasStacktrace' => '' !== trim( $stacktrace ),
			);
		}

		$total_pages = (int) ceil( $total / $per_page );

		wp_send_json_success(
			array(
				'logs'           => $logs,
				'paginationInfo' => array(
					'totalItems' => $total,
					'totalPages' => $total_pages,
				),
			)
		);
	}

	/**
	 * Return notes and formatted stack trace for a single log row.
	 */
	public function retrieve_log_detail(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-retrieve-log-detail', 'nonce' );

		$log_id = isset( $_POST['log_id'] ) ? absint( wp_unslash( $_POST['log_id'] ) ) : 0;
		if ( $log_id < 1 ) {
			wp_send_json_error(
				array(
					'message' => __( 'Invalid log entry.', 'updatebee' ),
				)
			);
		}

		$row = Table_Logs::get_log_by_id( $log_id );
		if ( null === $row ) {
			wp_send_json_error(
				array(
					'message' => __( 'Log entry not found.', 'updatebee' ),
				)
			);
		}

		$raw        = isset( $row['raw'] ) ? (string) $row['raw'] : '';
		$stacktrace = isset( $row['stacktrace'] ) ? (string) $row['stacktrace'] : '';

		wp_send_json_success(
			array(
				'Notes'      => Functions::strip_skip_reason( $raw ),
				'Stacktrace' => Logs::format_stacktrace_for_display( $stacktrace ),
			)
		);
	}

	/**
	 * Download filtered log rows as CSV.
	 */
	public function export_logs(): void {
		if ( ! Functions::can_access_options() ) {
			wp_die( esc_html__( 'You do not have permission to export logs.', 'updatebee' ) );
		}

		check_ajax_referer( 'updatebee-export-logs', 'nonce' );

		$update_offer = isset( $_GET['update_offer'] ) ? sanitize_text_field( wp_unslash( $_GET['update_offer'] ) ) : 'all';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized below.
		$update_type_raw = isset( $_GET['update_type'] ) ? wp_unslash( $_GET['update_type'] ) : 'all';
		if ( is_array( $update_type_raw ) ) {
			$update_type = array();
			foreach ( $update_type_raw as $type ) {
				if ( ! is_string( $type ) ) {
					continue;
				}
				$update_type[] = sanitize_text_field( $type );
			}
		} else {
			$update_type = sanitize_text_field( (string) $update_type_raw );
		}
		$update_status = isset( $_GET['update_status'] ) ? sanitize_text_field( wp_unslash( $_GET['update_status'] ) ) : 'all';
		$date_from     = isset( $_GET['date_from'] ) ? sanitize_text_field( wp_unslash( $_GET['date_from'] ) ) : '';
		$date_to       = isset( $_GET['date_to'] ) ? sanitize_text_field( wp_unslash( $_GET['date_to'] ) ) : '';

		$rows = Table_Logs::get_logs_for_export(
			array(
				'update_offer'  => $update_offer,
				'update_type'   => $update_type,
				'update_status' => $update_status,
				'date_from'     => $date_from,
				'date_to'       => $date_to,
			)
		);

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=updatebee-update-logs.csv' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Stream CSV to the browser.
		$output = fopen( 'php://output', 'w' );
		if ( false === $output ) {
			wp_die( esc_html__( 'Could not export logs.', 'updatebee' ) );
		}

		fputcsv(
			$output,
			array(
				'Name',
				'Slug',
				'User',
				'Version From',
				'Version To',
				'Update Offer',
				'Update Type',
				'Status',
				'Date',
			)
		);

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$user_id = isset( $row['user_id'] ) ? absint( $row['user_id'] ) : 0;
			$user    = _x( 'None', 'No user found', 'updatebee' );
			if ( $user_id > 0 ) {
				$user_object = get_user_by( 'id', $user_id );
				if ( $user_object instanceof \WP_User ) {
					$user = $user_object->user_nicename;
				}
			}

			fputcsv(
				$output,
				array(
					isset( $row['name'] ) ? (string) $row['name'] : '',
					isset( $row['slug'] ) ? (string) $row['slug'] : '',
					$user,
					isset( $row['from_version'] ) ? (string) $row['from_version'] : '',
					isset( $row['to_version'] ) ? (string) $row['to_version'] : '',
					isset( $row['update_offer'] ) ? (string) $row['update_offer'] : '',
					isset( $row['update_type'] ) ? (string) $row['update_type'] : '',
					isset( $row['update_status'] ) ? (string) $row['update_status'] : '',
					isset( $row['date'] ) ? (string) $row['date'] : '',
				)
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the php://output stream.
		fclose( $output );
		exit;
	}

	/**
	 * Delete all log rows.
	 */
	public function clear_logs(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-clear-logs', 'nonce' );

		$cleared = Table_Logs::clear_logs();
		if ( ! $cleared ) {
			wp_send_json_error(
				array(
					'message' => __( 'Logs could not be cleared.', 'updatebee' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'message' => __( 'Logs have been cleared.', 'updatebee' ),
			)
		);
	}

	/**
	 * Save log retention and Slack notification settings.
	 */
	public function save_logs_settings(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-save-logs-settings', 'nonce' );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Days are passed through absint.
		$days = isset( $_POST['clear_logs_days'] ) ? absint( wp_unslash( $_POST['clear_logs_days'] ) ) : 0;

		$slack_enabled = false;
		if ( isset( $_POST['slack_enabled'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Boolean is sanitized below.
			$slack_enabled = Functions::sanitize_rest_boolean( wp_unslash( $_POST['slack_enabled'] ) );
		}

		$slack_skip_delayed = false;
		if ( isset( $_POST['slack_skip_delayed'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Boolean is sanitized below.
			$slack_skip_delayed = Functions::sanitize_rest_boolean( wp_unslash( $_POST['slack_skip_delayed'] ) );
		}

		$discord_enabled = false;
		if ( isset( $_POST['discord_enabled'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Boolean is sanitized below.
			$discord_enabled = Functions::sanitize_rest_boolean( wp_unslash( $_POST['discord_enabled'] ) );
		}

		$discord_skip_delayed = false;
		if ( isset( $_POST['discord_skip_delayed'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Boolean is sanitized below.
			$discord_skip_delayed = Functions::sanitize_rest_boolean( wp_unslash( $_POST['discord_skip_delayed'] ) );
		}

		$updated = Options::update_options(
			'',
			array(
				'clear_logs_days'      => $days,
				'slack_enabled'        => $slack_enabled,
				'slack_skip_delayed'   => $slack_skip_delayed,
				'discord_enabled'      => $discord_enabled,
				'discord_skip_delayed' => $discord_skip_delayed,
			)
		);
		if ( null === $updated ) {
			wp_send_json_error(
				array(
					'message' => __( 'Log settings could not be saved.', 'updatebee' ),
				)
			);
		}

		Clear_Logs::sync_schedule();

		wp_send_json_success(
			array(
				'message'              => __( 'Log settings have been saved.', 'updatebee' ),
				'clear_logs_days'      => $days,
				'slack_enabled'        => $slack_enabled,
				'slack_skip_delayed'   => $slack_skip_delayed,
				'discord_enabled'      => $discord_enabled,
				'discord_skip_delayed' => $discord_skip_delayed,
			)
		);
	}

	/**
	 * Enable or disable auto-updates for a single translation locale.
	 */
	public function toggle_translation_auto_updates(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		$locale = $this->get_posted_translation_locale();
		check_ajax_referer( 'updatebee-translation-enable-' . $locale, 'nonce' );

		if ( ! Functions::translation_locale_exists( $locale ) || ! Functions::translation_auto_updates_available() ) {
			wp_send_json_error();
		}

		$updated = Functions::set_translation_auto_update( $locale, $this->get_posted_enabled() );
		if ( null === $updated ) {
			wp_send_json_error();
		}

		wp_send_json_success();
	}

	/**
	 * Block or unblock updates for a single translation locale.
	 */
	public function toggle_translation_block_updates(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		$locale = $this->get_posted_translation_locale();
		check_ajax_referer( 'updatebee-translation-block-' . $locale, 'nonce' );

		if ( ! Functions::translation_locale_exists( $locale ) || Functions::translation_updates_fully_blocked() ) {
			wp_send_json_error();
		}

		$updated = Functions::set_translation_blocked( $locale, $this->get_posted_enabled() );
		if ( null === $updated ) {
			wp_send_json_error();
		}

		wp_send_json_success();
	}

	/**
	 * Apply a bulk action to selected translation locales.
	 */
	public function bulk_translation_action(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-translation-bulk', 'nonce' );

		$bulk_action = isset( $_POST['bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['bulk_action'] ) ) : '';
		$allowed     = array( 'enable', 'disable', 'block', 'unblock' );
		if ( ! in_array( $bulk_action, $allowed, true ) ) {
			wp_send_json_error();
		}

		$needs_auto_updates = in_array( $bulk_action, array( 'enable', 'disable' ), true );
		if ( $needs_auto_updates && ! Functions::translation_auto_updates_available() ) {
			wp_send_json_error();
		}

		$is_block_action = in_array( $bulk_action, array( 'block', 'unblock' ), true );
		if ( $is_block_action && Functions::translation_updates_fully_blocked() ) {
			wp_send_json_error();
		}

		$locales = $this->get_posted_translation_locales();
		foreach ( $locales as $locale ) {
			switch ( $bulk_action ) {
				case 'enable':
					Functions::set_translation_auto_update( $locale, true );
					break;
				case 'disable':
					Functions::set_translation_auto_update( $locale, false );
					break;
				case 'block':
					Functions::set_translation_blocked( $locale, true );
					break;
				case 'unblock':
					Functions::set_translation_blocked( $locale, false );
					break;
			}
		}

		wp_send_json_success();
	}

	/**
	 * Sanitize a posted translation locale.
	 *
	 * @return string Locale key such as `da_DK`.
	 */
	private function get_posted_translation_locale(): string {
		// Locale is required to verify the per-locale nonce in the caller.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$locale = isset( $_POST['locale'] ) ? sanitize_text_field( wp_unslash( $_POST['locale'] ) ) : '';

		return sanitize_text_field( urldecode( $locale ) );
	}

	/**
	 * Sanitize posted translation locales for a bulk action.
	 *
	 * @return array<int, string> Catalog locales.
	 */
	private function get_posted_translation_locales(): array {
		// Callers verify `updatebee-translation-bulk` before reading locales.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$locales = isset( $_POST['locales'] ) ? Functions::sanitize_array_recursive( wp_unslash( $_POST['locales'] ) ) : array();
		if ( ! is_array( $locales ) ) {
			return array();
		}

		$sanitized = array();
		foreach ( $locales as $locale ) {
			if ( ! is_string( $locale ) ) {
				continue;
			}

			$locale = sanitize_text_field( urldecode( $locale ) );
			if ( ! Functions::translation_locale_exists( $locale ) ) {
				continue;
			}

			$sanitized[] = $locale;
		}

		return array_values( array_unique( $sanitized ) );
	}

	/**
	 * Read delay_days from the posted settings JSON.
	 *
	 * The caller verifies the per-item nonce before this runs. A missing, null,
	 * or empty value means inherit the site default delay.
	 *
	 * @return int|null Delay days, or null to inherit the global delay.
	 */
	private function get_posted_delay_days(): ?int {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller verifies the nonce.
		if ( ! isset( $_POST['settings'] ) ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller verifies the nonce.
		$raw      = wp_unslash( $_POST['settings'] );
		$settings = array();
		if ( is_array( $raw ) ) {
			$settings = $raw;
		} elseif ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) ) {
				$settings = $decoded;
			}
		}

		if ( ! array_key_exists( 'delay_days', $settings ) ) {
			return null;
		}

		$value = $settings['delay_days'];
		if ( null === $value || '' === $value ) {
			return null;
		}

		return absint( $value );
	}

	/**
	 * Read allow_untested from the posted settings JSON.
	 *
	 * True allows untested updates for this item. Null inherits the site setting.
	 *
	 * @return bool|null Exemption, or null to inherit.
	 */
	private function get_posted_allow_untested(): ?bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller verifies the nonce.
		if ( ! isset( $_POST['settings'] ) ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller verifies the nonce.
		$raw      = wp_unslash( $_POST['settings'] );
		$settings = array();
		if ( is_array( $raw ) ) {
			$settings = $raw;
		} elseif ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) ) {
				$settings = $decoded;
			}
		}

		if ( ! array_key_exists( 'allow_untested', $settings ) || null === $settings['allow_untested'] || '' === $settings['allow_untested'] ) {
			return null;
		}

		return Functions::sanitize_rest_boolean( $settings['allow_untested'] ) ? true : null;
	}

	/**
	 * Sanitize a posted plugin file path.
	 *
	 * @return string Plugin basename path.
	 */
	private function get_posted_plugin_file(): string {
		// File is required to verify the per-plugin nonce in the caller.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$file = isset( $_POST['file'] ) ? sanitize_text_field( wp_unslash( $_POST['file'] ) ) : '';

		return sanitize_text_field( urldecode( $file ) );
	}

	/**
	 * Sanitize a posted theme stylesheet slug.
	 *
	 * @return string Theme stylesheet slug.
	 */
	private function get_posted_theme_stylesheet(): string {
		// Stylesheet is required to verify the per-theme nonce in the caller.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$stylesheet = isset( $_POST['stylesheet'] ) ? sanitize_text_field( wp_unslash( $_POST['stylesheet'] ) ) : '';

		return sanitize_text_field( urldecode( $stylesheet ) );
	}

	/**
	 * Sanitize a posted rollback version.
	 *
	 * @return string Version string.
	 */
	private function get_posted_rollback_version(): string {
		// Version is read after the per-item rollback nonce is verified.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$version = isset( $_POST['version'] ) ? sanitize_text_field( wp_unslash( $_POST['version'] ) ) : '';

		return sanitize_text_field( $version );
	}

	/**
	 * Directory package for a version older than the one that is installed.
	 *
	 * @param array<string, string> $versions Version to package URL map.
	 * @param string                $version  Requested version.
	 * @param string                $current  Installed version.
	 * @return string|null
	 */
	private function rollback_package( array $versions, string $version, string $current ): ?string {
		$older = Rollback::previous_versions( $versions, $current );
		if ( ! in_array( $version, $older, true ) ) {
			return null;
		}

		return Rollback::package_for_version( $versions, $version );
	}

	/**
	 * Sanitize posted theme stylesheets for a bulk action.
	 *
	 * @return array<int, string> Installed theme stylesheets.
	 */
	private function get_posted_theme_stylesheets(): array {
		// Callers verify `updatebee-theme-bulk` before reading stylesheets.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$stylesheets = isset( $_POST['stylesheets'] ) ? Functions::sanitize_array_recursive( wp_unslash( $_POST['stylesheets'] ) ) : array();
		if ( ! is_array( $stylesheets ) ) {
			return array();
		}

		$sanitized = array();
		foreach ( $stylesheets as $stylesheet ) {
			if ( ! is_string( $stylesheet ) ) {
				continue;
			}

			$stylesheet = sanitize_text_field( urldecode( $stylesheet ) );
			if ( ! Functions::theme_stylesheet_exists( $stylesheet ) ) {
				continue;
			}

			$sanitized[] = $stylesheet;
		}

		return array_values( array_unique( $sanitized ) );
	}

	/**
	 * Copy directory display fields from an update offer without exposing the package.
	 *
	 * @param array<string, mixed> $row   Asset row.
	 * @param mixed                $extra Update metadata.
	 * @return array<string, mixed>
	 */
	private function copy_update_display_fields( array $row, $extra ): array {
		if ( ! is_object( $extra ) && ! is_array( $extra ) ) {
			return $row;
		}

		$extra = (array) $extra;
		foreach ( array( 'slug', 'icons', 'id', 'url' ) as $key ) {
			if ( ! isset( $extra[ $key ] ) || isset( $row[ $key ] ) ) {
				continue;
			}

			$row[ $key ] = $extra[ $key ];
		}

		return $row;
	}

	/**
	 * Whether a manual upgrader result installed the asset.
	 *
	 * @param mixed  $result Upgrader bulk result.
	 * @param string $asset  Plugin file or theme stylesheet.
	 * @return bool
	 */
	private function manual_update_succeeded( $result, string $asset ): bool {
		if ( ! is_array( $result ) || ! array_key_exists( $asset, $result ) ) {
			return false;
		}

		$item_result = $result[ $asset ];

		return ! empty( $item_result ) && ! is_wp_error( $item_result );
	}

	/**
	 * Failure text from an upgrader result or its skin.
	 *
	 * @param mixed                  $result   Upgrader bulk result.
	 * @param string                 $asset    Plugin file or theme stylesheet.
	 * @param \WP_Ajax_Upgrader_Skin $skin     Ajax upgrader skin.
	 * @param string                 $fallback Message when the skin has no error.
	 * @return string
	 */
	private function manual_update_failure_message( $result, string $asset, \WP_Ajax_Upgrader_Skin $skin, string $fallback ): string {
		if ( is_array( $result ) && isset( $result[ $asset ] ) && is_wp_error( $result[ $asset ] ) ) {
			$message = $result[ $asset ]->get_error_message();
			if ( is_string( $message ) && '' !== $message ) {
				return $message;
			}
		}

		$errors = $skin->get_errors();
		if ( is_wp_error( $errors ) ) {
			$messages = array_filter(
				$errors->get_error_messages(),
				static function ( $message ): bool {
					return is_string( $message ) && '' !== $message;
				}
			);
			if ( ! empty( $messages ) ) {
				return implode( ' ', $messages );
			}
		}

		return $fallback;
	}

	/**
	 * Install one plugin update from the Plugins screen.
	 */
	public function update_plugin(): void {
		if ( ! Functions::can_access_options() || ! current_user_can( 'update_plugins' ) ) {
			wp_send_json_error();
		}

		$file = $this->get_posted_plugin_file();
		check_ajax_referer( 'updatebee-plugin-update-' . $file, 'nonce' );

		if ( ! Functions::plugin_file_exists( $file ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Plugin could not be updated.', 'updatebee' ),
				)
			);
		}

		if ( Functions::auto_updates_blocked( $file, 'plugin' ) || Functions::plugin_updates_fully_blocked() ) {
			wp_send_json_error(
				array(
					'message' => __( 'Plugin updates are blocked.', 'updatebee' ),
				)
			);
		}

		if ( Version_Controlled::is_plugin( $file ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'This plugin is version controlled.', 'updatebee' ),
				)
			);
		}

		$updated = $this->run_plugin_upgrade( $file );
		if ( ! $this->manual_update_succeeded( $updated['result'], $file ) ) {
			wp_send_json_error(
				array(
					'message' => $this->manual_update_failure_message(
						$updated['result'],
						$file,
						$updated['skin'],
						__( 'Plugin could not be updated.', 'updatebee' )
					),
				)
			);
		}

		wp_send_json_success(
			array(
				'version' => Functions::get_plugin_current_version( $file ),
				'message' => __( 'Plugin updated.', 'updatebee' ),
			)
		);
	}

	/**
	 * Install one theme update from the Themes screen.
	 */
	public function update_theme(): void {
		if ( ! Functions::can_access_options() || ! current_user_can( 'update_themes' ) ) {
			wp_send_json_error();
		}

		$stylesheet = $this->get_posted_theme_stylesheet();
		check_ajax_referer( 'updatebee-theme-update-' . $stylesheet, 'nonce' );

		if ( ! Functions::theme_stylesheet_exists( $stylesheet ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Theme could not be updated.', 'updatebee' ),
				)
			);
		}

		if ( Functions::auto_updates_blocked( $stylesheet, 'theme' ) || Functions::theme_updates_fully_blocked() ) {
			wp_send_json_error(
				array(
					'message' => __( 'Theme updates are blocked.', 'updatebee' ),
				)
			);
		}

		if ( Version_Controlled::is_theme( $stylesheet ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'This theme is version controlled.', 'updatebee' ),
				)
			);
		}

		$updated = $this->run_theme_upgrade( $stylesheet );
		if ( ! $this->manual_update_succeeded( $updated['result'], $stylesheet ) ) {
			wp_send_json_error(
				array(
					'message' => $this->manual_update_failure_message(
						$updated['result'],
						$stylesheet,
						$updated['skin'],
						__( 'Theme could not be updated.', 'updatebee' )
					),
				)
			);
		}

		wp_send_json_success(
			array(
				'version' => Functions::get_theme_current_version( $stylesheet ),
				'message' => __( 'Theme updated.', 'updatebee' ),
			)
		);
	}

	/**
	 * Older WordPress.org releases for one plugin.
	 */
	public function plugin_rollback_versions(): void {
		if ( ! Functions::can_access_options() || ! current_user_can( 'update_plugins' ) ) {
			wp_send_json_error();
		}

		$file = $this->get_posted_plugin_file();
		check_ajax_referer( 'updatebee-plugin-rollback-' . $file, 'nonce' );

		$context = Rollback::plugin_context( $file );
		if ( null === $context ) {
			wp_send_json_error(
				array(
					'message' => __( 'Rollback is not available for this plugin.', 'updatebee' ),
				)
			);
		}

		$map = Rollback::plugin_version_map( $context['slug'] );
		if ( null === $map ) {
			wp_send_json_error(
				array(
					'message' => __( 'WordPress.org could not be reached.', 'updatebee' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'versions' => Rollback::previous_versions( $map, Functions::get_plugin_current_version( $file ) ),
			)
		);
	}

	/**
	 * Install an older WordPress.org release of one plugin.
	 */
	public function rollback_plugin(): void {
		if ( ! Functions::can_access_options() || ! current_user_can( 'update_plugins' ) ) {
			wp_send_json_error();
		}

		$file = $this->get_posted_plugin_file();
		check_ajax_referer( 'updatebee-plugin-rollback-' . $file, 'nonce' );

		$context = Rollback::plugin_context( $file );
		if ( null === $context ) {
			wp_send_json_error(
				array(
					'message' => __( 'Rollback is not available for this plugin.', 'updatebee' ),
				)
			);
		}

		$version = $this->get_posted_rollback_version();
		$map     = Rollback::plugin_version_map( $context['slug'] );
		if ( null === $map ) {
			wp_send_json_error(
				array(
					'message' => __( 'WordPress.org could not be reached.', 'updatebee' ),
				)
			);
		}

		$package = $this->rollback_package( $map, $version, Functions::get_plugin_current_version( $file ) );
		if ( null === $package ) {
			wp_send_json_error(
				array(
					'message' => __( 'That version is not available.', 'updatebee' ),
				)
			);
		}

		$updated = $this->run_plugin_upgrade(
			$file,
			array(
				'slug'    => $context['slug'],
				'version' => $version,
				'package' => $package,
			)
		);
		if ( ! $this->manual_update_succeeded( $updated['result'], $file ) ) {
			wp_send_json_error(
				array(
					'message' => $this->manual_update_failure_message(
						$updated['result'],
						$file,
						$updated['skin'],
						__( 'Plugin could not be rolled back.', 'updatebee' )
					),
				)
			);
		}

		wp_update_plugins();

		wp_send_json_success(
			array(
				'version' => Functions::get_plugin_current_version( $file ),
				'update'  => Available_Updates::plugin_offer( $file ),
				'message' => __( 'Plugin rolled back.', 'updatebee' ),
			)
		);
	}

	/**
	 * Changelog HTML for one installed plugin.
	 */
	public function plugin_changelog(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		$file = $this->get_posted_plugin_file();
		check_ajax_referer( 'updatebee-plugin-changelog-' . $file, 'nonce' );

		if ( ! Functions::plugin_file_exists( $file ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Changelog is not available for this plugin.', 'updatebee' ),
				)
			);
		}

		$html = Changelog::plugin_html( $file );
		if ( '' === $html ) {
			wp_send_json_error(
				array(
					'message' => __( 'No changelog is available for this plugin.', 'updatebee' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'html' => $html,
			)
		);
	}

	/**
	 * Older WordPress.org releases for one theme.
	 */
	public function theme_rollback_versions(): void {
		if ( ! Functions::can_access_options() || ! current_user_can( 'update_themes' ) ) {
			wp_send_json_error();
		}

		$stylesheet = $this->get_posted_theme_stylesheet();
		check_ajax_referer( 'updatebee-theme-rollback-' . $stylesheet, 'nonce' );

		$context = Rollback::theme_context( $stylesheet );
		if ( null === $context ) {
			wp_send_json_error(
				array(
					'message' => __( 'Rollback is not available for this theme.', 'updatebee' ),
				)
			);
		}

		$map = Rollback::theme_version_map( $context['slug'] );
		if ( null === $map ) {
			wp_send_json_error(
				array(
					'message' => __( 'WordPress.org could not be reached.', 'updatebee' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'versions' => Rollback::previous_versions( $map, Functions::get_theme_current_version( $stylesheet ) ),
			)
		);
	}

	/**
	 * Install an older WordPress.org release of one theme.
	 */
	public function rollback_theme(): void {
		if ( ! Functions::can_access_options() || ! current_user_can( 'update_themes' ) ) {
			wp_send_json_error();
		}

		$stylesheet = $this->get_posted_theme_stylesheet();
		check_ajax_referer( 'updatebee-theme-rollback-' . $stylesheet, 'nonce' );

		$context = Rollback::theme_context( $stylesheet );
		if ( null === $context ) {
			wp_send_json_error(
				array(
					'message' => __( 'Rollback is not available for this theme.', 'updatebee' ),
				)
			);
		}

		$version = $this->get_posted_rollback_version();
		$map     = Rollback::theme_version_map( $context['slug'] );
		if ( null === $map ) {
			wp_send_json_error(
				array(
					'message' => __( 'WordPress.org could not be reached.', 'updatebee' ),
				)
			);
		}

		$package = $this->rollback_package( $map, $version, Functions::get_theme_current_version( $stylesheet ) );
		if ( null === $package ) {
			wp_send_json_error(
				array(
					'message' => __( 'That version is not available.', 'updatebee' ),
				)
			);
		}

		$updated = $this->run_theme_upgrade(
			$stylesheet,
			array(
				'slug'    => $context['slug'],
				'version' => $version,
				'package' => $package,
			)
		);
		if ( ! $this->manual_update_succeeded( $updated['result'], $stylesheet ) ) {
			wp_send_json_error(
				array(
					'message' => $this->manual_update_failure_message(
						$updated['result'],
						$stylesheet,
						$updated['skin'],
						__( 'Theme could not be rolled back.', 'updatebee' )
					),
				)
			);
		}

		wp_update_themes();

		wp_send_json_success(
			array(
				'version' => Functions::get_theme_current_version( $stylesheet ),
				'update'  => Available_Updates::theme_offer( $stylesheet ),
				'message' => __( 'Theme rolled back.', 'updatebee' ),
			)
		);
	}

	/**
	 * Changelog HTML for one installed theme.
	 */
	public function theme_changelog(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		$stylesheet = $this->get_posted_theme_stylesheet();
		check_ajax_referer( 'updatebee-theme-changelog-' . $stylesheet, 'nonce' );

		if ( ! Functions::theme_stylesheet_exists( $stylesheet ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Changelog is not available for this theme.', 'updatebee' ),
				)
			);
		}

		$html = Changelog::theme_html( $stylesheet );
		if ( '' === $html ) {
			wp_send_json_error(
				array(
					'message' => __( 'No changelog is available for this theme.', 'updatebee' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'html' => $html,
			)
		);
	}

	/**
	 * Run a single plugin upgrade with blocked offers still visible to the upgrader.
	 *
	 * @param string                     $file     Plugin basename.
	 * @param array<string, string>|null $rollback Directory package to install instead of the current offer.
	 * @return array{result: mixed, skin: \WP_Ajax_Upgrader_Skin}
	 */
	private function run_plugin_upgrade( string $file, ?array $rollback = null ): array {
		return Hide_Blocked_Updates::unfiltered(
			static function () use ( $file, $rollback ) {
				if ( ! class_exists( '\Plugin_Upgrader' ) ) {
					require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
				}
				wp_update_plugins();

				$upgrade = static function () use ( $file ) {
					$skin     = new \WP_Ajax_Upgrader_Skin();
					$upgrader = new \Plugin_Upgrader( $skin );

					return array(
						'result' => $upgrader->bulk_upgrade( array( $file ) ),
						'skin'   => $skin,
					);
				};

				if ( ! is_array( $rollback ) || ! isset( $rollback['slug'], $rollback['version'], $rollback['package'] ) ) {
					return $upgrade();
				}

				return Rollback::with_plugin_offer(
					$file,
					$rollback['slug'],
					$rollback['version'],
					$rollback['package'],
					$upgrade
				);
			}
		);
	}

	/**
	 * Run a single theme upgrade with blocked offers still visible to the upgrader.
	 *
	 * @param string                     $stylesheet Theme stylesheet.
	 * @param array<string, string>|null $rollback   Directory package to install instead of the current offer.
	 * @return array{result: mixed, skin: \WP_Ajax_Upgrader_Skin}
	 */
	private function run_theme_upgrade( string $stylesheet, ?array $rollback = null ): array {
		return Hide_Blocked_Updates::unfiltered(
			static function () use ( $stylesheet, $rollback ) {
				if ( ! class_exists( '\Theme_Upgrader' ) ) {
					require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
				}
				wp_update_themes();

				$upgrade = static function () use ( $stylesheet ) {
					$skin     = new \WP_Ajax_Upgrader_Skin();
					$upgrader = new \Theme_Upgrader( $skin );

					return array(
						'result' => $upgrader->bulk_upgrade( array( $stylesheet ) ),
						'skin'   => $skin,
					);
				};

				if ( ! is_array( $rollback ) || ! isset( $rollback['slug'], $rollback['version'], $rollback['package'] ) ) {
					return $upgrade();
				}

				return Rollback::with_theme_offer(
					$stylesheet,
					$rollback['slug'],
					$rollback['version'],
					$rollback['package'],
					$upgrade
				);
			}
		);
	}

	/**
	 * Force updates for core, translations, plugins, and themes with automatic updates enabled.
	 */
	public function force_updates(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-force-updates', 'nonce' );

		$skip_delay = false;
		if ( isset( $_POST['skip_delay'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Boolean is sanitized below.
			$skip_delay = Functions::sanitize_rest_boolean( wp_unslash( $_POST['skip_delay'] ) );
		}

		$ignore_automatic_updater_disabled = false;
		if ( isset( $_POST['ignore_automatic_updater_disabled'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Boolean is sanitized below.
			$ignore_automatic_updater_disabled = Functions::sanitize_rest_boolean( wp_unslash( $_POST['ignore_automatic_updater_disabled'] ) );
		}

		$run     = static function () use ( $skip_delay ): array {
			if ( Automatic_Updater_Override::is_disabled( true ) ) {
				return array(
					'status'  => 'blocked',
					'results' => array(),
				);
			}

			$outcome = Updates_Init::run_auto_updates( $skip_delay );
			if ( 'running' === $outcome['status'] || 'failed' === $outcome['status'] ) {
				return $outcome;
			}

			return array(
				'status'  => empty( $outcome['results'] ) ? 'no_updates' : 'completed',
				'results' => $outcome['results'],
			);
		};
		$outcome = $ignore_automatic_updater_disabled
			? Automatic_Updater_Override::with_one_run_override( $run )
			: $run();

		if ( 'blocked' === $outcome['status'] ) {
			$message = Force_Update_Report::blocked_message();
		} elseif ( 'running' === $outcome['status'] ) {
			$message = Force_Update_Report::running_message();
		} elseif ( 'failed' === $outcome['status'] ) {
			$message = Force_Update_Report::message( isset( $outcome['results'] ) && is_array( $outcome['results'] ) ? $outcome['results'] : array(), true );
		} else {
			$message = Force_Update_Report::message( $outcome['results'] );
		}

		wp_send_json_success(
			array(
				'status'  => $outcome['status'],
				'message' => $message,
			)
		);
	}

	/**
	 * Schedule WordPress update cron events to run immediately.
	 */
	public function trigger_update_cron(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-trigger-update-cron', 'nonce' );

		Updates_Init::schedule_update_checks();

		wp_send_json_success(
			array(
				'message' => __( 'Update cron events have been scheduled.', 'updatebee' ),
			)
		);
	}

	/**
	 * Delete the stored update lists and check WordPress.org with other updaters unhooked.
	 */
	public function refresh_updates(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-refresh-updates', 'nonce' );

		if ( ! Functions::refresh_update_lists() ) {
			wp_send_json_error(
				array(
					'message' => __( 'WordPress.org did not return update data. The lists stay empty until a later successful check.', 'updatebee' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'message' => __( 'Updates have been refreshed.', 'updatebee' ),
			)
		);
	}

	/**
	 * Migrate settings from Easy Updates Manager to UpdateBee.
	 */
	public function migrate_eum(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-migrate-eum', 'nonce' );

		$migrated = EasyUpdatesManager::run();
		if ( ! $migrated ) {
			wp_send_json_error(
				array(
					'message' => __( 'No Easy Updates Manager settings were found to migrate.', 'updatebee' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %s: Plugin name. */
					__( 'Easy Updates Manager settings have been migrated to %s.', 'updatebee' ),
					Functions::get_plugin_name()
				),
			)
		);
	}

	/**
	 * Hide the Easy Updates Manager importer on the Tools screen.
	 */
	public function hide_eum_importer(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-hide-eum-importer', 'nonce' );

		EasyUpdatesManager::hide_importer();

		wp_send_json_success(
			array(
				'message' => __( 'The Easy Updates Manager importer will no longer be shown.', 'updatebee' ),
			)
		);
	}

	/**
	 * Migrate settings from Companion Auto Update to UpdateBee.
	 */
	public function migrate_cau(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-migrate-cau', 'nonce' );

		$migrated = CompanionAutoUpdate::run();
		if ( ! $migrated ) {
			wp_send_json_error(
				array(
					'message' => __( 'No Companion Auto Update settings were found to migrate.', 'updatebee' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %s: Plugin name. */
					__( 'Companion Auto Update settings have been migrated to %s.', 'updatebee' ),
					Functions::get_plugin_name()
				),
			)
		);
	}

	/**
	 * Hide the Companion Auto Update importer on the Tools screen.
	 */
	public function hide_cau_importer(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-hide-cau-importer', 'nonce' );

		CompanionAutoUpdate::hide_importer();

		wp_send_json_success(
			array(
				'message' => __( 'The Companion Auto Update importer will no longer be shown.', 'updatebee' ),
			)
		);
	}

	/**
	 * Reset selected option groups from the Advanced screen.
	 */
	public function reset_options(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-reset-options', 'nonce' );

		$raw_items = isset( $_POST['items'] ) ? wp_unslash( $_POST['items'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! is_array( $raw_items ) ) {
			$raw_items = array();
		}

		$items    = Functions::sanitize_array_recursive( $raw_items );
		$allowed  = array(
			'plugin_auto',
			'plugin_blocked',
			'theme_auto',
			'theme_blocked',
			'translation_auto',
			'translation_blocked',
			'importers', // Importer hide flags; does not reset UpdateBee settings.
			'all',
		);
		$selected = array();

		foreach ( $items as $item ) {
			if ( ! is_string( $item ) ) {
				continue;
			}

			$item = sanitize_key( $item );
			if ( in_array( $item, $allowed, true ) ) {
				$selected[] = $item;
			}
		}

		$selected = array_values( array_unique( $selected ) );

		if ( empty( $selected ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'You did not select any options to reset.', 'updatebee' ),
				)
			);
		}

		if ( in_array( 'all', $selected, true ) ) {
			Options::reset_options();
			Clear_Logs::sync_schedule();
			wp_send_json_success(
				array(
					'message' => __( 'Options have been reset.', 'updatebee' ),
				)
			);
		}

		$handlers = array(
			'plugin_auto'         => array( Options::class, 'reset_plugin_auto_updates' ),
			'plugin_blocked'      => array( Options::class, 'reset_plugin_blocked_updates' ),
			'theme_auto'          => array( Options::class, 'reset_theme_auto_updates' ),
			'theme_blocked'       => array( Options::class, 'reset_theme_blocked_updates' ),
			'translation_auto'    => array( Options::class, 'reset_translation_auto_updates' ),
			'translation_blocked' => array( Options::class, 'reset_translation_blocked_updates' ),
			'importers'           => array( Options::class, 'reset_importer_options' ), // All hidden importers.
		);

		foreach ( $selected as $item ) {
			call_user_func( $handlers[ $item ] );
		}

		$message = __( 'Your selected options have been reset.', 'updatebee' );
		if ( array( 'importers' ) === $selected ) {
			$message = __( 'Importer settings have been reset.', 'updatebee' );
		}

		wp_send_json_success(
			array(
				'message' => $message,
			)
		);
	}

	/**
	 * Deactivate the plugin, optionally after deleting its data.
	 *
	 * The plugin files stay installed. The user deletes those from the Plugins screen.
	 */
	public function deactivate_plugin(): void {
		if ( ! Uninstall::user_can_deactivate() ) {
			wp_send_json_error(
				array(
					'message' => __( 'You cannot deactivate this plugin.', 'updatebee' ),
				)
			);
		}

		check_ajax_referer( 'updatebee-deactivate-plugin', 'nonce' );

		$clear_data = isset( $_POST['clear_data'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['clear_data'] ) );
		// Resolve while the plugin is still network-active. Deactivation clears that flag.
		$redirect = Uninstall::plugins_screen_url();

		if ( $clear_data ) {
			Uninstall::clear_data();
		}

		Uninstall::deactivate();

		wp_send_json_success(
			array(
				'redirect' => esc_url_raw( $redirect ),
			)
		);
	}

	/**
	 * Sanitize posted plugin files for a bulk action.
	 *
	 * @return array<int, string> Installed plugin files.
	 */
	private function get_posted_plugin_files(): array {
		// Callers verify `updatebee-plugin-bulk` before reading files.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$files = isset( $_POST['files'] ) ? Functions::sanitize_array_recursive( wp_unslash( $_POST['files'] ) ) : array();
		if ( ! is_array( $files ) ) {
			return array();
		}

		$sanitized = array();
		foreach ( $files as $file ) {
			if ( ! is_string( $file ) ) {
				continue;
			}

			$file = sanitize_text_field( urldecode( $file ) );
			if ( ! Functions::plugin_file_exists( $file ) ) {
				continue;
			}

			$sanitized[] = $file;
		}

		return array_values( array_unique( $sanitized ) );
	}

	/**
	 * Retrieve WordPress email toggle and report enabled flags for the Emails tab.
	 */
	public function retrieve_email_settings(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-retrieve-email-settings', 'nonce' );

		$success_options = Email_Successes::get_options();
		$failure_options = Email_Failures::get_options();

		wp_send_json_success(
			array(
				'enable_core_emails'      => Updates_Init::core_emails_enabled(),
				'email_successes_enabled' => Email_Successes::is_enabled( $success_options ),
				'email_failures_enabled'  => Email_Failures::is_enabled( $failure_options ),
			)
		);
	}

	/**
	 * Save the WordPress native automatic update email toggle.
	 */
	public function save_wordpress_email_settings(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-save-wordpress-email-settings', 'nonce' );

		$enabled    = $this->get_posted_enabled();
		$recipients = $this->get_posted_email_recipients();

		if ( $enabled && empty( $recipients ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'You must enter at least one email address.', 'updatebee' ),
				)
			);
		}

		$updated = Options::update_options(
			'enable_core_emails',
			array(
				'enable_core_emails' => $enabled,
			)
		);

		if ( null === $updated ) {
			wp_send_json_error();
		}

		$updated = Options::update_options(
			'core_email_recipients',
			array(
				'core_email_recipients' => $recipients,
			)
		);

		if ( null === $updated ) {
			wp_send_json_error();
		}

		wp_send_json_success(
			array(
				'enable_core_emails'    => Updates_Init::core_emails_enabled(),
				'core_email_recipients' => Updates_Init::get_core_email_recipients(),
				'message'               => __( 'Email settings saved.', 'updatebee' ),
			)
		);
	}

	/**
	 * Save fatal error detection and email recipients.
	 */
	public function save_fatal_email_settings(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-save-fatal-email-settings', 'nonce' );

		$enabled        = $this->get_posted_enabled();
		$recipients     = $this->get_posted_email_recipients();
		$notify_slack   = $this->get_posted_notify_slack();
		$notify_discord = $this->get_posted_notify_discord();

		if ( $enabled && empty( $recipients ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'You must enter at least one email address.', 'updatebee' ),
				)
			);
		}

		if ( $notify_slack && ! Slack_Webhook::is_configured() ) {
			$notify_slack = false;
		}

		if ( $notify_discord && ! Discord_Webhook::is_configured() ) {
			$notify_discord = false;
		}

		$updated = Options::update_options(
			'',
			array(
				'fatal_error_detection'  => $enabled,
				'fatal_email_recipients' => $recipients,
				'fatal_notify_slack'     => $notify_slack,
				'fatal_notify_discord'   => $notify_discord,
			)
		);

		if ( null === $updated ) {
			wp_send_json_error();
		}

		wp_send_json_success(
			array(
				'fatal_error_detection'  => Fatal_Detection::is_enabled(),
				'fatal_email_recipients' => Email_Fatals::get_recipients_for_display(),
				'fatal_notify_slack'     => (bool) Options::get_options( 'fatal_notify_slack' ),
				'fatal_notify_discord'   => (bool) Options::get_options( 'fatal_notify_discord' ),
				'message'                => __( 'Fatal error report settings saved.', 'updatebee' ),
			)
		);
	}

	/**
	 * Save delayed updates, keywords, Slack, untested updates, and the toolbar menu.
	 */
	public function save_advanced_settings(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-save-advanced-settings', 'nonce' );

		$to_save = array();

		if ( isset( $_POST['delay_updates'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Days are passed through absint.
			$to_save['delay_updates'] = absint( wp_unslash( $_POST['delay_updates'] ) );
		}

		if ( isset( $_POST['block_untested_updates'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Boolean is sanitized below.
			$enabled                           = Functions::sanitize_rest_boolean( wp_unslash( $_POST['block_untested_updates'] ) );
			$to_save['block_untested_updates'] = $enabled ? 'on' : 'off';
		}

		if ( isset( $_POST['upgrade_notice_keywords'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Keywords are sanitized below.
			$raw_keywords                       = wp_unslash( $_POST['upgrade_notice_keywords'] );
			$to_save['upgrade_notice_keywords'] = Upgrade_Notice_Keywords::sanitize( $raw_keywords );
		}

		if ( isset( $_POST['upgrade_notice_keywords_enabled'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Boolean is sanitized below.
			$enabled                                    = Functions::sanitize_rest_boolean( wp_unslash( $_POST['upgrade_notice_keywords_enabled'] ) );
			$to_save['upgrade_notice_keywords_enabled'] = $enabled;
		}

		if ( isset( $_POST['slack_webhook_url'] ) ) {
			$raw                          = sanitize_text_field( wp_unslash( $_POST['slack_webhook_url'] ) );
			$to_save['slack_webhook_url'] = '' !== $raw ? esc_url_raw( $raw ) : '';
		}

		if ( isset( $_POST['discord_webhook_url'] ) ) {
			$raw       = sanitize_text_field( wp_unslash( $_POST['discord_webhook_url'] ) );
			$validated = Discord_Webhook::sanitize_url( $raw );
			if ( is_wp_error( $validated ) ) {
				wp_send_json_error(
					array(
						'message' => $validated->get_error_message(),
					)
				);
			}
			$to_save['discord_webhook_url'] = $validated;
		}

		if ( isset( $_POST['hidden_features'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON is decoded and allowlisted below.
			$raw_hidden_features = wp_unslash( $_POST['hidden_features'] );
			if ( ! is_string( $raw_hidden_features ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'Features to hide could not be saved.', 'updatebee' ),
					)
				);
			}

			$hidden_features = json_decode( $raw_hidden_features );
			if ( ! is_array( $hidden_features ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'Features to hide could not be saved.', 'updatebee' ),
					)
				);
			}

			$to_save['hidden_features'] = Feature_Visibility::sanitize_hidden_features( $hidden_features );
		}

		if ( isset( $_POST['default_screen'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Screen is allowlisted below.
			$raw_default_screen = wp_unslash( $_POST['default_screen'] );
			if ( is_array( $raw_default_screen ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'The default screen could not be saved.', 'updatebee' ),
					)
				);
			}

			$to_save['default_screen'] = Feature_Visibility::sanitize_default_screen( (string) $raw_default_screen );
		}

		if (
			isset( $to_save['default_screen'], $to_save['hidden_features'] )
			&& is_array( $to_save['hidden_features'] )
		) {
			$locked_feature             = 'upcoming' === $to_save['default_screen'] ? 'upcoming' : 'settings';
			$to_save['hidden_features'] = array_values(
				array_diff( $to_save['hidden_features'], array( $locked_feature ) )
			);
		}

		$admin_bar_keys = array(
			Admin_Bar_Menu::OPTION_ENABLED,
			Admin_Bar_Menu::OPTION_SHOW_ADMIN,
			Admin_Bar_Menu::OPTION_SHOW_FRONTEND,
		);
		foreach ( $admin_bar_keys as $admin_bar_key ) {
			if ( ! isset( $_POST[ $admin_bar_key ] ) ) {
				continue;
			}

			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Boolean is sanitized below.
			$admin_bar_value = wp_unslash( $_POST[ $admin_bar_key ] );
			if ( is_array( $admin_bar_value ) ) {
				continue;
			}

			$to_save[ $admin_bar_key ] = Functions::sanitize_rest_boolean( $admin_bar_value );
		}

		if ( empty( $to_save ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Advanced settings could not be saved.', 'updatebee' ),
				)
			);
		}

		$hidden_features_to_save = null;
		if ( array_key_exists( 'hidden_features', $to_save ) ) {
			$hidden_features_to_save = $to_save['hidden_features'];
			unset( $to_save['hidden_features'] );
		}

		$updated = empty( $to_save ) ? array() : Options::update_options( '', $to_save );

		if ( null !== $updated && null !== $hidden_features_to_save ) {
			$updated                    = Options::update_options( 'hidden_features', $hidden_features_to_save );
			$to_save['hidden_features'] = $hidden_features_to_save;
		}

		if ( null === $updated ) {
			wp_send_json_error(
				array(
					'message' => __( 'Advanced settings could not be saved.', 'updatebee' ),
				)
			);
		}

		$saving_admin_bar = isset( $to_save[ Admin_Bar_Menu::OPTION_ENABLED ] )
			|| isset( $to_save[ Admin_Bar_Menu::OPTION_SHOW_ADMIN ] )
			|| isset( $to_save[ Admin_Bar_Menu::OPTION_SHOW_FRONTEND ] );

		if (
			$saving_admin_bar
			&& ! isset( $to_save['upgrade_notice_keywords'] )
			&& ! isset( $to_save['upgrade_notice_keywords_enabled'] )
			&& ! isset( $to_save['delay_updates'] )
			&& ! isset( $to_save['block_untested_updates'] )
			&& ! isset( $to_save['slack_webhook_url'] )
			&& ! isset( $to_save['discord_webhook_url'] )
		) {
			$message = __( 'Admin bar menu has been saved.', 'updatebee' );
		} elseif (
			( isset( $to_save['upgrade_notice_keywords'] ) || isset( $to_save['upgrade_notice_keywords_enabled'] ) )
			&& ! isset( $to_save['delay_updates'] )
			&& ! isset( $to_save['block_untested_updates'] )
			&& ! isset( $to_save['slack_webhook_url'] )
			&& ! isset( $to_save['discord_webhook_url'] )
		) {
			$message = __( 'Upgrade notice keywords have been saved.', 'updatebee' );
		} elseif ( isset( $to_save['block_untested_updates'] ) && ! isset( $to_save['delay_updates'] ) && ! isset( $to_save['slack_webhook_url'] ) && ! isset( $to_save['discord_webhook_url'] ) ) {
			$message = __( 'Untested updates setting has been saved.', 'updatebee' );
		} elseif ( isset( $to_save['slack_webhook_url'] ) && ! isset( $to_save['delay_updates'] ) && ! isset( $to_save['block_untested_updates'] ) && ! isset( $to_save['upgrade_notice_keywords'] ) && ! isset( $to_save['upgrade_notice_keywords_enabled'] ) && ! isset( $to_save['discord_webhook_url'] ) ) {
			$message = __( 'Slack webhook has been saved.', 'updatebee' );
		} elseif ( isset( $to_save['discord_webhook_url'] ) && ! isset( $to_save['delay_updates'] ) && ! isset( $to_save['block_untested_updates'] ) && ! isset( $to_save['upgrade_notice_keywords'] ) && ! isset( $to_save['upgrade_notice_keywords_enabled'] ) && ! isset( $to_save['slack_webhook_url'] ) ) {
			$message = __( 'Discord webhook has been saved.', 'updatebee' );
		} elseif ( isset( $to_save['hidden_features'] ) ) {
			$message = __( 'Features to hide have been saved. Reload the page to update the navigation.', 'updatebee' );
		} else {
			$message = __( 'Update delay has been saved.', 'updatebee' );
		}

		$response = array(
			'message' => $message,
		);

		if ( isset( $to_save['delay_updates'] ) ) {
			$response['delay_updates'] = $to_save['delay_updates'];
		}

		if ( isset( $to_save['block_untested_updates'] ) ) {
			$response['block_untested_updates'] = 'on' === $to_save['block_untested_updates'];
		}

		if ( isset( $to_save['upgrade_notice_keywords'] ) ) {
			$response['upgrade_notice_keywords'] = $to_save['upgrade_notice_keywords'];
		}

		if ( isset( $to_save['upgrade_notice_keywords_enabled'] ) ) {
			$response['upgrade_notice_keywords_enabled'] = (bool) $to_save['upgrade_notice_keywords_enabled'];
		}

		if ( isset( $to_save['slack_webhook_url'] ) ) {
			$response['slack_webhook_url'] = $to_save['slack_webhook_url'];
		}

		if ( isset( $to_save['discord_webhook_url'] ) ) {
			$response['discord_webhook_url'] = $to_save['discord_webhook_url'];
		}

		if ( isset( $to_save['hidden_features'] ) ) {
			$response['hidden_features'] = $to_save['hidden_features'];
		}

		if ( isset( $to_save['default_screen'] ) ) {
			$response['default_screen'] = $to_save['default_screen'];
		}

		foreach ( $admin_bar_keys as $admin_bar_key ) {
			if ( isset( $to_save[ $admin_bar_key ] ) ) {
				$response[ $admin_bar_key ] = (bool) $to_save[ $admin_bar_key ];
			}
		}

		wp_send_json_success( $response );
	}

	/**
	 * Sanitize a posted Slack notification flag.
	 *
	 * @return bool True when Slack should be notified.
	 */
	private function get_posted_notify_slack(): bool {
		return $this->get_posted_notify_flag( 'notifySlack' );
	}

	/**
	 * Sanitize a posted Discord notification flag.
	 *
	 * @return bool True when Discord should be notified.
	 */
	private function get_posted_notify_discord(): bool {
		return $this->get_posted_notify_flag( 'notifyDiscord' );
	}

	/**
	 * Sanitize a posted chat-notification flag.
	 *
	 * @param string $key Posted field name.
	 * @return bool True when that channel should be notified.
	 */
	private function get_posted_notify_flag( string $key ): bool {
		// Callers verify a nonce before reading the notification flag.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST[ $key ] ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$value = wp_unslash( $_POST[ $key ] );
		if ( is_array( $value ) ) {
			return false;
		}

		return Functions::sanitize_rest_boolean( $value );
	}

	/**
	 * Sanitize a posted version string.
	 *
	 * @return string Version, or an empty string when none was posted.
	 */
	private function get_posted_version(): string {
		// Callers verify a nonce before reading the version.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$version = isset( $_POST['version'] ) ? sanitize_text_field( wp_unslash( $_POST['version'] ) ) : '';

		return is_string( $version ) ? $version : '';
	}

	/**
	 * Sanitize a posted enabled flag.
	 *
	 * @return bool True when enabled.
	 */
	private function get_posted_enabled(): bool {
		// Callers verify a nonce before reading the enabled flag.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST['enabled'] ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$value = wp_unslash( $_POST['enabled'] );
		if ( is_array( $value ) ) {
			return false;
		}

		return Functions::sanitize_rest_boolean( $value );
	}

	/**
	 * Save branding settings.
	 */
	public function save_branding_settings(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-save-branding-settings', 'nonce' );

		if ( Branding::is_locked() ) {
			wp_send_json_error(
				array(
					'message' => __( 'Branding settings are locked.', 'updatebee' ),
				)
			);
		}

		$to_save = Branding::sanitize_settings(
			array(
				'branding_name'        => isset( $_POST['name'] ) ? wp_unslash( $_POST['name'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in Branding::sanitize_settings().
				'branding_description' => isset( $_POST['description'] ) ? wp_unslash( $_POST['description'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in Branding::sanitize_settings().
				'branding_author'      => isset( $_POST['author'] ) ? wp_unslash( $_POST['author'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in Branding::sanitize_settings().
				'branding_url'         => isset( $_POST['url'] ) ? wp_unslash( $_POST['url'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in Branding::sanitize_settings().
			)
		);

		$stored         = Branding::get_stored();
		$stored_hide    = (bool) $stored['branding_hide_license_tab'];
		$requested_hide = $stored_hide;
		if ( isset( $_POST['hide_license_tab'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Boolean is sanitized below.
			$raw_hide = wp_unslash( $_POST['hide_license_tab'] );
			if ( ! is_array( $raw_hide ) ) {
				$requested_hide = Functions::sanitize_rest_boolean( $raw_hide );
			}
		}
		$to_save['branding_hide_license_tab'] = Branding::resolve_hide_license_tab(
			$requested_hide,
			License_Details::is_active(),
			$stored_hide
		);

		$requested_header_links = (bool) $stored['branding_hide_header_links'];
		if ( isset( $_POST['hide_header_links'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Boolean is sanitized below.
			$raw_header_links = wp_unslash( $_POST['hide_header_links'] );
			if ( ! is_array( $raw_header_links ) ) {
				$requested_header_links = Functions::sanitize_rest_boolean( $raw_header_links );
			}
		}
		$to_save['branding_hide_header_links'] = $requested_header_links;

		Branding::update_stored( $to_save );

		// Name, description, author, URL, and the header links are printed with the page.
		wp_send_json_success(
			array(
				'name'            => Branding::get_saved_name(),
				'description'     => Branding::get_saved_description(),
				'author'          => Branding::get_saved_author(),
				'url'             => Branding::get_saved_url(),
				'hideLicenseTab'  => (bool) Branding::get_stored()['branding_hide_license_tab'],
				'hideHeaderLinks' => (bool) Branding::get_stored()['branding_hide_header_links'],
				'message'         => __( 'Branding settings have been saved.', 'updatebee' ),
				'reload'          => true,
			)
		);
	}

	/**
	 * Activate a posted license key, or recheck the stored key when the field is empty.
	 */
	public function activate_license(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-activate-license', 'nonce' );

		$licensing = $this->licensed_client();
		if ( null === $licensing ) {
			wp_send_json_error(
				array(
					'message' => __( 'Licensing is not available.', 'updatebee' ),
					'license' => License_Details::empty_view(),
				)
			);
		}

		if ( ! License_Details::is_configured() ) {
			wp_send_json_error(
				array(
					'message' => __( 'The license product ID is not configured.', 'updatebee' ),
					'license' => License_Details::from_stored(),
				)
			);
		}

		$license_key = isset( $_POST['license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['license_key'] ) ) : '';
		if ( '' === $license_key ) {
			$this->check_stored_license( $licensing, __( 'License checked successfully.', 'updatebee' ) );
			return;
		}

		$posted_error = License_Key::posted_key_error( $license_key );
		if ( '' !== $posted_error ) {
			wp_send_json_error(
				array(
					'message' => $posted_error,
					'license' => License_Details::from_stored(),
				)
			);
		}

		$activated = $licensing->activate( $license_key );
		if ( is_wp_error( $activated ) ) {
			wp_send_json_error(
				array(
					'message' => $activated->get_error_message(),
					'license' => License_Details::from_stored(),
				)
			);
		}

		if ( ! is_array( $activated ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'License activation failed. Please check your license key.', 'updatebee' ),
					'license' => License_Details::from_stored(),
				)
			);
		}

		$status = isset( $activated['status'] ) ? sanitize_key( (string) $activated['status'] ) : '';
		if ( ! in_array( $status, array( 'valid', 'expired' ), true ) ) {
			$licensing->deactivate();
			wp_send_json_error(
				array(
					'message' => __( 'License activation failed. Please check your license key.', 'updatebee' ),
					'license' => License_Details::empty_view(),
				)
			);
		}

		$message = 'expired' === $status
			? __( 'This license is expired.', 'updatebee' )
			: __( 'License activated successfully.', 'updatebee' );

		wp_send_json_success(
			array(
				'message' => $message,
				'license' => License_Details::present( $activated ),
			)
		);
	}

	/**
	 * Refresh the stored license from FluentCart.
	 */
	public function check_license(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-check-license', 'nonce' );

		$licensing = $this->licensed_client();
		if ( null === $licensing ) {
			wp_send_json_error(
				array(
					'message' => __( 'Licensing is not available.', 'updatebee' ),
					'license' => License_Details::empty_view(),
				)
			);
		}

		if ( ! License_Details::is_configured() ) {
			wp_send_json_error(
				array(
					'message' => __( 'The license product ID is not configured.', 'updatebee' ),
					'license' => License_Details::from_stored(),
				)
			);
		}

		if ( '' === $licensing->getCurrentLicenseKey() ) {
			wp_send_json_error(
				array(
					'message' => __( 'Please provide a valid license key.', 'updatebee' ),
					'license' => License_Details::empty_view(),
				)
			);
		}

		$this->check_stored_license( $licensing, __( 'License checked successfully.', 'updatebee' ) );
	}

	/**
	 * Remove the license from this site.
	 */
	public function revoke_license(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( 'updatebee-revoke-license', 'nonce' );

		$revoke_error = License_Key::revoke_error();
		if ( '' !== $revoke_error ) {
			wp_send_json_error(
				array(
					'message' => $revoke_error,
					'license' => License_Details::from_stored(),
				)
			);
		}

		$licensing = $this->licensed_client();
		if ( null === $licensing ) {
			wp_send_json_error(
				array(
					'message' => __( 'Licensing is not available.', 'updatebee' ),
					'license' => License_Details::empty_view(),
				)
			);
		}

		$remote  = $licensing->deactivate();
		$message = is_wp_error( $remote )
			? __( 'The license was removed from this site, but the store could not be reached.', 'updatebee' )
			: __( 'License revoked.', 'updatebee' );

		wp_send_json_success(
			array(
				'message' => $message,
				'license' => License_Details::empty_view(),
			)
		);
	}

	/**
	 * Registered FluentCart client, when the updater has booted.
	 *
	 * @return FluentLicensing|null Client, or null when licensing was not registered.
	 */
	private function licensed_client(): ?FluentLicensing {
		try {
			return FluentLicensing::getInstance();
		} catch ( \Exception $exception ) {
			unset( $exception );
			return null;
		}
	}

	/**
	 * Send a remote license check for the stored key.
	 *
	 * @param FluentLicensing $licensing Licensing client.
	 * @param string          $message   Success message.
	 */
	private function check_stored_license( FluentLicensing $licensing, string $message ): void {
		$remote = $licensing->getStatus( true );
		if ( is_wp_error( $remote ) ) {
			wp_send_json_error(
				array(
					'message' => $remote->get_error_message(),
					'license' => License_Details::from_stored(),
				)
			);
		}

		if ( ! is_array( $remote ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'The license could not be checked.', 'updatebee' ),
					'license' => License_Details::from_stored(),
				)
			);
		}

		$license = License_Details::present( $remote );
		$notice  = License_Details::check_notice( $license, $message );
		$payload = array(
			'message' => $notice['message'],
			'license' => $license,
		);

		if ( $notice['error'] ) {
			wp_send_json_error( $payload );
		}

		wp_send_json_success( $payload );
	}

	/**
	 * Sanitize posted WordPress update email recipients.
	 *
	 * @return array<int, string> Valid email addresses.
	 */
	private function get_posted_email_recipients(): array {
		// Callers verify a nonce before reading recipients.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$recipients = isset( $_POST['recipients'] ) ? wp_unslash( $_POST['recipients'] ) : array();
		if ( ! is_array( $recipients ) ) {
			return array();
		}

		$sanitized = array();
		foreach ( $recipients as $email ) {
			if ( ! is_string( $email ) ) {
				continue;
			}

			$email = sanitize_email( $email );
			if ( is_email( $email ) ) {
				$sanitized[] = $email;
			}
		}

		return array_values( array_unique( $sanitized ) );
	}
}
