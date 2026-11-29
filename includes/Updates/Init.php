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

use UpdateBee\Abilities\Manual_Run;
use UpdateBee\Abilities\Receipt;
use UpdateBee\Functions;
use UpdateBee\Logs;
use UpdateBee\Options;
use UpdateBee\Tables\Table_Logs;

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
	 * @return array{status: string, results: array<string, mixed>, run_id?: string, items?: array<int, mixed>} Run status, updater results, and receipt items.
	 */
	public static function run_auto_updates( bool $skip_delay = false, ?string $batch_id = null ): array {
		if ( is_string( $batch_id ) && wp_is_uuid( $batch_id, 4 ) ) {
			if ( is_array( Manual_Run::stored_record( $batch_id ) ) ) {
				return array(
					'status'  => 'running',
					'results' => array(),
				);
			}

			$prior = Run_Record::stored( $batch_id );
			if ( is_array( $prior ) ) {
				return Run_Record::outcome( $prior, $batch_id );
			}
		}

		if ( self::update_in_progress() ) {
			return array(
				'status'  => 'running',
				'results' => array(),
			);
		}

		$claimed = null;
		if ( is_string( $batch_id ) && wp_is_uuid( $batch_id, 4 ) ) {
			if ( ! Run_Record::claim( $batch_id ) ) {
				$prior = Run_Record::stored( $batch_id );

				return is_array( $prior ) ? Run_Record::outcome( $prior, $batch_id ) : array(
					'status'  => 'running',
					'results' => array(),
				);
			}
			$claimed = $batch_id;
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
		$run_id  = '';
		$started = false;
		$failed  = null;
		try {
			// This calls the function directly, so the wp_maybe_auto_update action never fires.
			$run_id = Logs::begin_batch( 'automatic', $batch_id );
			if ( null === $claimed && is_array( Manual_Run::stored_record( $run_id ) ) ) {
				$started = false;
			} elseif ( null === $claimed ) {
				if ( ! Run_Record::claim( $run_id ) ) {
					$started = false;
				} else {
					$claimed = $run_id;
					$started = true;
				}
			} else {
				$started = true;
			}
			if ( $started ) {
				try {
					wp_maybe_auto_update();
				} catch ( \Throwable $thrown ) {
					$failed = $thrown;
				}
			}
		} finally {
			Logs::end_batch( 'automatic' );
			remove_filter( 'wp_doing_cron', '__return_true' );
			remove_action( 'automatic_updates_complete', $capture );
		}

		if ( ! $started ) {
			$prior = Run_Record::stored( $run_id );

			return is_array( $prior ) ? Run_Record::outcome( $prior, $run_id ) : array(
				'status'  => 'running',
				'results' => array(),
			);
		}

		$reported = self::reported_updates( $results );
		$rows     = Table_Logs::get_logs_by_batch_id( $run_id );
		$receipt  = Receipt::from_log_rows( $run_id, $rows, ! $reported );
		$status   = null === $failed ? 'completed' : 'failed';
		if ( 'failed' === $status ) {
			$receipt['status'] = 'failed';
		}

		return self::publish_run( $run_id, $status, $receipt, $results );
	}

	/**
	 * Store a finished automatic run and return its outcome.
	 *
	 * A failed write does not report completion. The receipt stays on the running
	 * claim so a replay of this id can save it without installing again.
	 *
	 * @param string               $run_id  Run id.
	 * @param string               $status  completed or failed.
	 * @param array<string, mixed> $receipt Receipt for that status.
	 * @param array<string, mixed> $results Updater results, including partial work.
	 * @return array{status: string, results: array<string, mixed>, run_id?: string, items?: array<int, mixed>} Outcome.
	 */
	private static function publish_run( string $run_id, string $status, array $receipt, array $results ): array {
		$saved = 'failed' === $status
			? Run_Record::fail( $run_id, $receipt, $results )
			: Run_Record::complete( $run_id, $receipt, $results );
		if ( $saved ) {
			$stored = Run_Record::stored( $run_id );

			return is_array( $stored ) ? Run_Record::outcome( $stored, $run_id ) : array(
				'status'  => $status,
				'results' => $results,
				'run_id'  => $run_id,
				'items'   => isset( $receipt['items'] ) && is_array( $receipt['items'] ) ? $receipt['items'] : array(),
			);
		}

		$stored = Run_Record::stored( $run_id );
		if ( is_array( $stored ) && in_array( $stored['status'] ?? '', array( 'completed', 'failed' ), true ) ) {
			return Run_Record::outcome( $stored, $run_id );
		}

		Run_Record::keep( $run_id, $receipt, $results, $status );

		if ( 'failed' === $status ) {
			return array(
				'status'  => 'failed',
				'results' => $results,
				'run_id'  => $run_id,
				'items'   => isset( $receipt['items'] ) && is_array( $receipt['items'] ) ? $receipt['items'] : array(),
			);
		}

		return array(
			'status'  => 'running',
			'results' => $results,
			'run_id'  => $run_id,
			'items'   => isset( $receipt['items'] ) && is_array( $receipt['items'] ) ? $receipt['items'] : array(),
		);
	}

	/**
	 * Whether the updater reported any update attempt.
	 *
	 * An empty list is a pass that installed nothing. A non-empty list happened
	 * even when this plugin did not write a log row for it.
	 *
	 * @param array<string, mixed> $results WordPress automatic update results.
	 * @return bool True when at least one type has a result.
	 */
	private static function reported_updates( array $results ): bool {
		foreach ( $results as $updates ) {
			if ( is_array( $updates ) && array() !== $updates ) {
				return true;
			}
		}

		return false;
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
