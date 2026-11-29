<?php
/**
 * Init class for all update runtime hooks.
 *
 * @package updatebee
 */

namespace UpdateBee\Updates;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Functions;
use UpdateBee\Logs;
use UpdateBee\Options;

/**
 * Bootstrap update filters and cron fallbacks.
 */
class Init {

	/**
	 * Class runner.
	 */
	public function run(): void {
		add_action( 'init', array( $this, 'init' ) );
		if ( Automatic_Updater_Override::is_enabled() ) {
			add_filter( 'automatic_updater_disabled', array( Automatic_Updater_Override::class, 'filter_disabled' ), Automatic_Updater_Override::FILTER_PRIORITY );
		}

		Core::get_instance();
		Plugins::get_instance();
		Themes::get_instance();
		Translations::get_instance();
		Delay_Updates::get_instance();
		Hide_Blocked_Updates::get_instance();
		Upgrade_Notice_Keywords::get_instance();
		Skip_Version::get_instance();
		Untested_Updates::get_instance();

		add_filter( 'auto_update_plugin', array( Version_Controlled::class, 'veto_plugin' ), PHP_INT_MAX, 2 );
		add_filter( 'auto_update_theme', array( Version_Controlled::class, 'veto_theme' ), PHP_INT_MAX, 2 );

		if ( ! self::core_emails_enabled() ) {
			$priority = Functions::get_highest_priority( 10 );
			add_filter( 'auto_core_update_send_email', '__return_false', $priority );
			add_filter( 'send_core_update_notification_email', '__return_false', $priority );
			add_filter( 'automatic_updates_send_debug_email', '__return_false', $priority );
			add_filter( 'auto_theme_update_send_email', '__return_false', $priority );
			add_filter( 'auto_plugin_update_send_email', '__return_false', $priority );
		} else {
			add_filter( 'auto_core_update_email', array( $this, 'filter_update_email_recipients' ) );
			add_filter( 'auto_plugin_theme_update_email', array( $this, 'filter_update_email_recipients' ) );
			add_filter( 'automatic_updates_debug_email', array( $this, 'filter_update_email_recipients' ) );
		}
	}

	/**
	 * Whether WordPress default auto-update emails should be sent.
	 *
	 * @return bool True when core emails are enabled in plugin options.
	 */
	public static function core_emails_enabled(): bool {
		$value = Options::get_options( 'enable_core_emails' );

		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_string( $value ) ) {
			return 'on' === $value || '1' === $value || 'true' === $value;
		}

		return (bool) $value;
	}

	/**
	 * Stored recipients for WordPress automatic update emails.
	 *
	 * An empty list means WordPress should keep its own admin address.
	 *
	 * @return array<int, string> Valid email addresses.
	 */
	public static function get_core_email_recipients(): array {
		$value = Options::get_options( 'core_email_recipients' );
		if ( ! is_array( $value ) ) {
			return array();
		}

		$recipients = array();
		foreach ( $value as $email ) {
			if ( ! is_string( $email ) ) {
				continue;
			}

			$email = sanitize_email( $email );
			if ( is_email( $email ) ) {
				$recipients[] = $email;
			}
		}

		return array_values( array_unique( $recipients ) );
	}

	/**
	 * Recipients shown on the WordPress email card.
	 *
	 * Falls back to the site admin email when none are stored.
	 *
	 * @return array<int, string> Valid email addresses.
	 */
	public static function get_core_email_recipients_for_display(): array {
		$recipients = self::get_core_email_recipients();
		if ( ! empty( $recipients ) ) {
			return $recipients;
		}

		$admin_email = sanitize_email( (string) get_site_option( 'admin_email' ) );
		if ( is_email( $admin_email ) ) {
			return array( $admin_email );
		}

		return array();
	}

	/**
	 * Replace the WordPress update email recipient list.
	 *
	 * @param array<string, mixed> $email Email arguments passed to wp_mail().
	 * @return array<string, mixed> Email arguments.
	 */
	public function filter_update_email_recipients( array $email ): array {
		$recipients = self::get_core_email_recipients();
		if ( ! empty( $recipients ) ) {
			$email['to'] = $recipients;
		}

		return $email;
	}

	/**
	 * Return scheduled events for core update crons.
	 *
	 * @return array<string, object|false> Cron events keyed by context.
	 */
	public static function get_update_crons(): array {
		return array(
			'update_plugins' => wp_get_scheduled_event( 'wp_update_plugins' ),
			'update_themes'  => wp_get_scheduled_event( 'wp_update_themes' ),
			'version_check'  => wp_get_scheduled_event( 'wp_version_check' ),
		);
	}

	/**
	 * Queue plugin, theme, and core version checks for the next cron pass.
	 *
	 * Shared by the tools screen and the updatebee/schedule-update-checks ability.
	 * The callbacks run later under real WP-Cron, which defines DOING_CRON itself.
	 */
	public static function schedule_update_checks(): void {
		wp_schedule_single_event( time(), 'wp_update_plugins' );
		wp_schedule_single_event( time(), 'wp_update_themes' );
		wp_schedule_single_event( time(), 'wp_version_check', array( array(), true ) );
	}

	/**
	 * Run automatic updates for items the current policy allows.
	 *
	 * Shared by the tools screen and the updatebee/run-auto-updates ability.
	 * This can change the site by updating core, plugins, themes, and translations.
	 * A held WordPress updater lock does not start another run.
	 *
	 * @param bool        $skip_delay Whether to ignore the plugin and theme update delay.
	 * @param string|null $batch_id   Version 4 UUID for this run, or null to generate one.
	 * @return array{status: string, results: array<string, list<object>>, run_id?: string} Run status and WordPress update results.
	 */
	public static function run_auto_updates( bool $skip_delay = false, ?string $batch_id = null ): array {
		if ( self::update_in_progress() ) {
			return array(
				'status'  => 'running',
				'results' => array(),
			);
		}

		if ( $skip_delay ) {
			Delay_Updates::skip_for_request();
		}

		if ( ! defined( 'UPDATEBEE_DOING_FORCE_UPDATES' ) ) {
			define( 'UPDATEBEE_DOING_FORCE_UPDATES', true );
		}

		$results = array();
		$capture = static function ( array $update_results ) use ( &$results ): void {
			$results = $update_results;
		};

		add_action( 'automatic_updates_complete', $capture );
		add_filter( 'wp_doing_cron', '__return_true' );
		// The check above cached auto_updater.lock. create_lock() must read the current
		// row so it can reclaim an expired lock, and must not delete a newer lock.
		wp_cache_delete( 'auto_updater.lock', 'options' );
		$run_id = '';
		try {
			// This calls the function directly, so the wp_maybe_auto_update action never fires.
			$run_id = Logs::begin_batch( 'automatic', $batch_id );
			wp_maybe_auto_update();
		} finally {
			Logs::end_batch( 'automatic' );
			remove_filter( 'wp_doing_cron', '__return_true' );
			remove_action( 'automatic_updates_complete', $capture );
		}

		return array(
			'status'  => 'completed',
			'results' => $results,
			'run_id'  => $run_id,
		);
	}

	/**
	 * Whether WordPress still holds a valid automatic updater lock.
	 *
	 * Matches WP_Upgrader::create_lock(): auto_updater.lock stores a Unix timestamp
	 * and stays valid for one hour. An expired lock is left for WordPress to reclaim.
	 * That read is cached, so an expired timestamp is dropped before this returns.
	 * Manual plugin and theme installs check this same lock before they claim a request.
	 *
	 * @return bool True when another update run is still in progress.
	 */
	public static function update_in_progress(): bool {
		$lock = get_option( 'auto_updater.lock' );
		if ( ! $lock ) {
			return false;
		}

		if ( $lock > ( time() - HOUR_IN_SECONDS ) ) {
			return true;
		}

		wp_cache_delete( 'auto_updater.lock', 'options' );

		return false;
	}

	/**
	 * Checks to ensure that the Core cron is unmodified.
	 *
	 * @return bool True if scheduled, false if not.
	 */
	private function is_core_version_check_valid(): bool {
		if ( ! has_action( 'wp_version_check', 'wp_version_check' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Run on the init action.
	 */
	public function init(): void {
		if ( ! $this->is_core_version_check_valid() && ! wp_doing_ajax() ) {
			add_action( 'wp_update_plugins', array( $this, 'auto_update' ), 20 );
		}
	}

	/**
	 * Forces WordPress to run auto-updates manually during cron.
	 */
	public function auto_update(): void {
		if ( wp_doing_cron() && ! doing_action( 'wp_maybe_auto_update' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core action.
			do_action( 'wp_maybe_auto_update' );
		}
	}
}
