<?php
/**
 * Predicted automatic-update decision for pending plugin and theme offers.
 *
 * The decision only reads options, offers, stamps, and cron. It does not log,
 * save options, delete stamps, or install updates.
 *
 * @package updatebee
 */

namespace UpdateBee\Updates;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Cron\Days_Schedule;
use UpdateBee\Cron\Updates_Cron;
use UpdateBee\Emails\Available_Updates;
use UpdateBee\Functions;
use UpdateBee\Options;

/**
 * One pure decision shared by Upcoming, the get-update-plan ability, and the auto-update filters.
 */
class Update_Plan {

	/**
	 * How many intervals to walk while looking for an allowed weekday.
	 *
	 * Hourly schedules need about a week of steps to clear a long exclusion.
	 */
	private const INSTALL_WEEKDAY_STEP_CAP = 192;

	/**
	 * Pending plugin and theme offers and the action the next automatic run would take.
	 *
	 * Blocked plugins are included. The Upcoming screen still hides them.
	 *
	 * @return array<int, array<string, mixed>> Plan rows.
	 */
	public static function items(): array {
		$next  = self::next_run_timestamp();
		$items = array();

		foreach ( Functions::get_installed_plugin_files() as $file => $plugin ) {
			if ( ! is_string( $file ) || ! is_array( $plugin ) ) {
				continue;
			}

			$offer = Available_Updates::plugin_offer( $file );
			if ( null === $offer ) {
				continue;
			}

			$from    = isset( $plugin['Version'] ) ? (string) $plugin['Version'] : '';
			$items[] = self::public_item(
				'plugin',
				$file,
				$from,
				$offer,
				Functions::auto_updates_blocked( $file, 'plugin' ) || Functions::plugin_updates_fully_blocked(),
				$next
			);
		}

		$themes_blocked = Functions::theme_updates_fully_blocked();
		foreach ( Functions::get_installed_themes() as $stylesheet => $theme ) {
			if ( ! is_string( $stylesheet ) ) {
				continue;
			}

			$offer = Available_Updates::theme_offer( $stylesheet );
			if ( null === $offer ) {
				continue;
			}

			$from = '';
			if ( is_object( $theme ) && method_exists( $theme, 'get' ) ) {
				$from = (string) $theme->get( 'Version' );
			}

			$items[] = self::public_item(
				'theme',
				$stylesheet,
				$from,
				$offer,
				Functions::auto_updates_blocked( $stylesheet, 'theme' ) || $themes_blocked,
				$next
			);
		}

		return $items;
	}

	/**
	 * Schedule decision for one offer.
	 *
	 * Upcoming uses bucket, label, available_at, and next_eligible_run. The ability
	 * uses action, reason, and next_eligible_run.
	 *
	 * @param string               $type         plugin or theme.
	 * @param string               $id           Plugin file or theme stylesheet.
	 * @param string               $from_version Installed version.
	 * @param array<string, mixed> $offer        Offer from Available_Updates.
	 * @param bool                 $blocked      Item or type is blocked.
	 * @param bool                 $skipped      This version is skipped.
	 * @param int|null             $next_run     Next automatic install timestamp.
	 * @return array{action: string, reason: string, next_eligible_run: int|null, available_at: int|null, label: string, bucket: string} Decision.
	 */
	public static function decide( string $type, string $id, string $from_version, array $offer, bool $blocked, bool $skipped, ?int $next_run ): array {
		if ( $blocked ) {
			return self::result( 'skip', 'blocked', 'blocked', __( 'Blocked', 'updatebee' ) );
		}

		if ( $skipped ) {
			return self::result( 'skip', 'skipped', 'skipped', __( 'Skipped', 'updatebee' ) );
		}

		if ( self::is_version_controlled( $type, $id ) ) {
			return self::result( 'skip', 'version_controlled', 'version_controlled', __( 'Version controlled', 'updatebee' ) );
		}

		if ( self::held_by_patch_policy( $type, $id, $from_version, $offer ) ) {
			return self::result( 'skip', 'patch_held', 'patch_held', __( 'Held by patch-only policy', 'updatebee' ) );
		}

		if ( ! self::auto_updates_enabled( $id, $type ) ) {
			return self::result( 'skip', 'not_scheduled', 'unscheduled', __( 'Not scheduled', 'updatebee' ) );
		}

		if ( empty( $offer['has_package'] ) ) {
			return self::result( 'skip', 'no_package', 'no_package', __( 'No package available', 'updatebee' ) );
		}

		if ( self::untested_blocks( $type, $id, self::untested_item( $type, $id, $offer ) ) ) {
			return self::result( 'skip', 'untested', 'untested', __( 'Untested with this WordPress version', 'updatebee' ) );
		}

		$cuts_line = self::notice_cuts_the_line( self::notice_item( $type, $id, $offer ) );
		if ( ! $cuts_line ) {
			$eligible = Delay_Updates::get_instance()->eligible_timestamp( $type, $id );
			if ( null !== $eligible && ( null === $next_run || $eligible > $next_run ) ) {
				return self::result(
					'wait',
					'delayed',
					'waiting',
					sprintf(
						/* translators: %s: date and time the update can install. */
						__( 'Delayed until %s', 'updatebee' ),
						self::format_time( $eligible )
					),
					self::install_timestamp_at_or_after( $eligible, $next_run, $type ),
					$eligible
				);
			}
		}

		if ( null === $next_run ) {
			return self::result( 'skip', 'not_scheduled', 'unscheduled', __( 'Not scheduled', 'updatebee' ) );
		}

		$anchor = self::recorded_run_timestamp();
		if ( null === $anchor ) {
			$anchor = $next_run;
		}
		$install_at = self::next_allowed_weekday( $anchor, self::scheduled_install_interval(), $type );
		if ( null === $install_at ) {
			return self::result( 'skip', 'not_scheduled', 'unscheduled', __( 'Not scheduled', 'updatebee' ) );
		}

		$now = time();
		if ( ! ( $install_at <= $now && $next_run <= $now ) && $install_at !== $next_run ) {
			return self::result(
				'wait',
				'weekday',
				'waiting',
				sprintf(
					/* translators: %s: date and time of the next permitted automatic install. */
					__( 'Scheduled for %s', 'updatebee' ),
					self::format_time( $install_at )
				),
				$install_at
			);
		}

		return self::result(
			'install',
			'ready',
			'eligible',
			sprintf(
				/* translators: %s: date and time of the next automatic install. */
				__( 'Scheduled for %s', 'updatebee' ),
				self::format_time( $next_run )
			),
			$next_run
		);
	}

	/**
	 * Whether automatic updates are enabled for this asset.
	 *
	 * @param string $id   Plugin file or theme stylesheet.
	 * @param string $type plugin or theme.
	 * @return bool True when the site policy would auto-update it.
	 */
	public static function auto_updates_enabled( string $id, string $type ): bool {
		if ( self::wordpress_automatic_updates_disabled() ) {
			return false;
		}

		return Functions::auto_updates_enabled( $id, $type );
	}

	/**
	 * Whether WordPress itself will refuse this automatic run.
	 *
	 * The UpdateBee override can allow updates while AUTOMATIC_UPDATER_DISABLED
	 * is set. The constant alone is not the decision.
	 *
	 * @return bool True when the effective updater policy is disabled.
	 */
	private static function wordpress_automatic_updates_disabled(): bool {
		$class = ABSPATH . 'wp-admin/includes/class-wp-automatic-updater.php';
		if ( is_readable( $class ) ) {
			return Automatic_Updater_Override::is_disabled( true );
		}

		if ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( 'automatic_updater' ) ) {
			return true;
		}

		return Automatic_Updater_Override::is_constant_active() && ! Automatic_Updater_Override::is_enabled();
	}

	/**
	 * Whether Composer or a checkout owns this asset.
	 *
	 * @param string $type plugin or theme.
	 * @param string $id   Plugin file or theme stylesheet.
	 * @return bool True when automatic installs stay off.
	 */
	public static function is_version_controlled( string $type, string $id ): bool {
		if ( 'plugin' === $type ) {
			return Version_Controlled::is_plugin( $id );
		}

		if ( 'theme' === $type ) {
			return Version_Controlled::is_theme( $id );
		}

		return false;
	}

	/**
	 * Whether this exact offered version is skipped.
	 *
	 * @param string $type    plugin or theme.
	 * @param string $id      Plugin file or theme stylesheet.
	 * @param string $version Offered version.
	 * @return bool True when the stored skip matches.
	 */
	public static function version_is_skipped( string $type, string $id, string $version ): bool {
		return Skip_Version::is_skipped( $type, $id, $version );
	}

	/**
	 * Whether the patch-only policy keeps this offer off the schedule.
	 *
	 * A matching upgrade notice still installs, so that offer is not held.
	 * Unparseable versions are held, matching the updater.
	 *
	 * @param string               $type         plugin or theme.
	 * @param string               $id           Plugin file or theme stylesheet.
	 * @param string               $from_version Installed version.
	 * @param array<string, mixed> $offer        Offer fields. new_version and upgrade_notice are read.
	 * @return bool True when automatic installs stay off.
	 */
	public static function held_by_patch_policy( string $type, string $id, string $from_version, array $offer ): bool {
		if ( 'plugin' !== $type && 'theme' !== $type ) {
			return false;
		}

		if ( ! Functions::auto_updates_patches_only( $id, $type ) ) {
			return false;
		}

		$to_version = isset( $offer['new_version'] ) ? (string) $offer['new_version'] : '';
		if ( Functions::is_patch_update( $from_version, $to_version ) ) {
			return false;
		}

		if ( self::notice_cuts_the_line( self::notice_item( $type, $id, $offer ) ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Whether a matching upgrade notice skips the delay and the patches-only limit.
	 *
	 * @param object $item Plugin or theme update item.
	 * @return bool True when the notice bypasses those restrictions.
	 */
	public static function notice_cuts_the_line( object $item ): bool {
		return Upgrade_Notice_Keywords::cuts_the_line( $item );
	}

	/**
	 * Whether the delay window is still open for this asset.
	 *
	 * @param string $type plugin or theme.
	 * @param string $id   Plugin file or theme stylesheet.
	 * @return bool True when the first-seen stamp plus the delay is still ahead.
	 */
	public static function delay_window_open( string $type, string $id ): bool {
		return null !== Delay_Updates::get_instance()->eligible_timestamp( $type, $id );
	}

	/**
	 * Whether this offer is blocked because it is untested with this WordPress version.
	 *
	 * Site Health fakes are not decided here. The filters keep that exception.
	 *
	 * @param string                $type plugin or theme.
	 * @param string                $id   Plugin file or theme stylesheet.
	 * @param object                $item    Update item. The tested property is read.
	 * @param Untested_Updates|null $checker Checker to use. Null uses the shared instance.
	 * @return bool True when automatic installs stay off.
	 */
	public static function untested_blocks( string $type, string $id, object $item, ?Untested_Updates $checker = null ): bool {
		if ( null === $checker && 'on' !== Options::get_options( 'block_untested_updates' ) ) {
			return false;
		}

		$checker = $checker ?? Untested_Updates::get_instance();

		return $checker->blocks_update( $type, $id, $item );
	}

	/**
	 * Whether the asset schedule excludes the current weekday.
	 *
	 * @param string $type plugin or theme.
	 * @return bool True when an automatic install should wait for another day.
	 */
	public static function weekday_blocks_now( string $type ): bool {
		$allowed = self::allowed_install_days( $type );
		if ( null === $allowed ) {
			return false;
		}

		return ! in_array( self::weekday_number( time() ), $allowed, true );
	}

	/**
	 * Next wp_version_check timestamp.
	 *
	 * @return int|null Timestamp, or null when the event is not scheduled.
	 */
	public static function next_run_timestamp(): ?int {
		$recorded = self::recorded_run_timestamp();
		if ( null === $recorded ) {
			return null;
		}

		$now = time();

		return $recorded < $now ? $now : $recorded;
	}

	/**
	 * Recorded wp_version_check timestamp.
	 *
	 * Recurrence stays on this grid. An overdue event is executed no earlier than now.
	 *
	 * @return int|null Timestamp, or null when the event is not scheduled.
	 */
	private static function recorded_run_timestamp(): ?int {
		$crons = Init::get_update_crons();
		$event = $crons['version_check'] ?? false;
		if ( ! is_object( $event ) || ! isset( $event->timestamp ) ) {
			return null;
		}

		return (int) $event->timestamp;
	}

	/**
	 * Ability row for one offer.
	 *
	 * @param string               $type         plugin or theme.
	 * @param string               $id           Plugin file or theme stylesheet.
	 * @param string               $from_version Installed version.
	 * @param array<string, mixed> $offer        Offer from Available_Updates.
	 * @param bool                 $blocked      Item or type is blocked.
	 * @param int|null             $next_run     Next automatic install timestamp.
	 * @return array<string, mixed> Public plan row.
	 */
	private static function public_item( string $type, string $id, string $from_version, array $offer, bool $blocked, ?int $next_run ): array {
		$to_version = isset( $offer['new_version'] ) ? (string) $offer['new_version'] : '';
		$decision   = self::decide(
			$type,
			$id,
			$from_version,
			$offer,
			$blocked,
			self::version_is_skipped( $type, $id, $to_version ),
			$next_run
		);

		return array(
			'type'              => $type,
			'id'                => $id,
			'from_version'      => $from_version,
			'to_version'        => $to_version,
			'action'            => $decision['action'],
			'reason'            => $decision['reason'],
			'next_eligible_run' => $decision['next_eligible_run'],
		);
	}

	/**
	 * Action, reason, Upcoming bucket, and the timestamps behind both.
	 *
	 * @param string   $action       install, wait, or skip.
	 * @param string   $reason       Stable reason code.
	 * @param string   $bucket       Upcoming readiness bucket.
	 * @param string   $label        Schedule sentence for the Upcoming screen.
	 * @param int|null $next_run     Unix time of the automatic install, or null when it will not auto-install.
	 * @param int|null $available_at Unix time the delay expires, or null when it is not waiting on a delay.
	 * @return array{action: string, reason: string, next_eligible_run: int|null, available_at: int|null, label: string, bucket: string} Decision.
	 */
	private static function result( string $action, string $reason, string $bucket, string $label, ?int $next_run = null, ?int $available_at = null ): array {
		return array(
			'action'            => $action,
			'reason'            => $reason,
			'next_eligible_run' => $next_run,
			'available_at'      => $available_at,
			'label'             => $label,
			'bucket'            => $bucket,
		);
	}

	/**
	 * Update item used for the untested check.
	 *
	 * @param string               $type  plugin or theme.
	 * @param string               $id    Plugin file or theme stylesheet.
	 * @param array<string, mixed> $offer Offer from Available_Updates.
	 * @return object Update item.
	 */
	private static function untested_item( string $type, string $id, array $offer ): object {
		$item = (object) array(
			'tested'      => self::tested_version( $type, $id, $offer ),
			'new_version' => isset( $offer['new_version'] ) ? (string) $offer['new_version'] : '',
		);
		if ( 'plugin' === $type ) {
			$item->plugin = $id;
		} else {
			$item->theme = $id;
		}

		return $item;
	}

	/**
	 * Tested-up-to version for an offer.
	 *
	 * @param string               $type  plugin or theme.
	 * @param string               $id    Plugin file or theme stylesheet.
	 * @param array<string, mixed> $offer Offer from Available_Updates.
	 * @return string Tested version, or an empty string when the offer has none.
	 */
	private static function tested_version( string $type, string $id, array $offer ): string {
		if ( isset( $offer['tested'] ) ) {
			return (string) $offer['tested'];
		}

		$transient = 'theme' === $type ? 'update_themes' : 'update_plugins';
		$updates   = Delay_Updates::without_stamps(
			static function () use ( $transient ) {
				return Hide_Blocked_Updates::unfiltered(
					static function () use ( $transient ) {
						return get_site_transient( $transient );
					}
				);
			}
		);
		if ( ! is_object( $updates ) || empty( $updates->response ) || ! is_array( $updates->response ) || ! isset( $updates->response[ $id ] ) ) {
			return '';
		}

		$item = $updates->response[ $id ];
		if ( is_object( $item ) && isset( $item->tested ) ) {
			return (string) $item->tested;
		}

		if ( is_array( $item ) && isset( $item['tested'] ) ) {
			return (string) $item['tested'];
		}

		return '';
	}

	/**
	 * Update item used for an upgrade-notice check.
	 *
	 * @param string               $type  plugin or theme.
	 * @param string               $id    Plugin file or theme stylesheet.
	 * @param array<string, mixed> $offer Offer from Available_Updates.
	 * @return object Update item.
	 */
	private static function notice_item( string $type, string $id, array $offer ): object {
		$item = (object) array(
			'upgrade_notice' => isset( $offer['upgrade_notice'] ) ? (string) $offer['upgrade_notice'] : '',
			'new_version'    => isset( $offer['new_version'] ) ? (string) $offer['new_version'] : '',
		);
		if ( 'plugin' === $type ) {
			$item->plugin = $id;
		} else {
			$item->theme = $id;
		}

		return $item;
	}

	/**
	 * Next automatic install at or after a delay expires.
	 *
	 * Steps forward by the core check's interval, then skips weekdays the asset
	 * schedule excludes. A delay that ends before the next check uses that check
	 * when the check falls on an allowed weekday.
	 *
	 * @param int      $after    Unix time when the item may install.
	 * @param int|null $next_run Next wp_version_check timestamp.
	 * @param string   $type     plugin or theme.
	 * @return int|null Install timestamp, or null when it cannot be projected.
	 */
	private static function install_timestamp_at_or_after( int $after, ?int $next_run, string $type ): ?int {
		$recorded = self::recorded_run_timestamp();
		$anchor   = $recorded ?? $next_run;
		if ( null === $anchor ) {
			return null;
		}

		$interval  = self::scheduled_install_interval();
		$execution = $anchor < time() ? time() : $anchor;
		if ( $after <= $execution ) {
			return self::next_allowed_weekday( $anchor, $interval, $type );
		}

		if ( $interval <= 0 ) {
			return null;
		}

		$steps     = (int) ceil( ( $after - $anchor ) / $interval );
		$timestamp = $anchor + ( max( 1, $steps ) * $interval );

		return self::next_allowed_weekday( $timestamp, $interval, $type );
	}

	/**
	 * Repeat interval for the scheduled core version check.
	 *
	 * @return int Seconds, or 0 when the event does not repeat.
	 */
	private static function scheduled_install_interval(): int {
		$crons = Init::get_update_crons();
		$event = $crons['version_check'] ?? false;
		if ( ! is_object( $event ) || ! isset( $event->interval ) ) {
			return 0;
		}

		return max( 0, (int) $event->interval );
	}

	/**
	 * Move a timestamp onto a weekday the asset schedule allows.
	 *
	 * @param int    $timestamp Candidate install timestamp.
	 * @param int    $interval  Seconds between cron occurrences.
	 * @param string $type      plugin or theme.
	 * @return int|null Allowed timestamp, or null when none is found within the step cap.
	 */
	private static function next_allowed_weekday( int $timestamp, int $interval, string $type ): ?int {
		$allowed = self::allowed_install_days( $type );
		if ( null === $allowed ) {
			return $timestamp < time() ? time() : $timestamp;
		}

		if ( array() === $allowed ) {
			return null;
		}

		for ( $step = 0; $step <= self::INSTALL_WEEKDAY_STEP_CAP; $step++ ) {
			$execution = $timestamp < time() ? time() : $timestamp;
			if ( in_array( self::weekday_number( $execution ), $allowed, true ) ) {
				return $execution;
			}

			if ( $interval <= 0 ) {
				return null;
			}

			if ( $timestamp < time() ) {
				$jump       = (int) ceil( ( time() - $timestamp ) / $interval );
				$timestamp += max( 1, $jump ) * $interval;
				if ( $timestamp <= time() ) {
					$timestamp += $interval;
				}
				continue;
			}

			$timestamp += $interval;
		}

		return null;
	}

	/**
	 * Weekdays the asset schedule allows automatic installs.
	 *
	 * Plugins use the plugin schedule and themes use the theme schedule, matching
	 * the updater's weekday policy. Null when every weekday is allowed, including
	 * schedules that do not use a day list. Days are numbered 1 (Sunday) through
	 * 7 (Saturday). A daily schedule stores the days to skip.
	 *
	 * @param string $type plugin or theme.
	 * @return int[]|null Allowed days, or null when none are excluded.
	 */
	private static function allowed_install_days( string $type ): ?array {
		$options  = Updates_Cron::get_cron_options( self::cron_context_for_type( $type ) );
		$schedule = isset( $options['schedule'] ) ? (string) $options['schedule'] : '';
		if ( ! Days_Schedule::schedule_uses_weekdays( $schedule ) ) {
			return null;
		}

		$listed = isset( $options['days_list'] ) && is_array( $options['days_list'] ) ? $options['days_list'] : array();
		if ( 'daily' === $schedule ) {
			$allowed = array_values(
				array_diff(
					array( 1, 2, 3, 4, 5, 6, 7 ),
					array_map( 'absint', $listed )
				)
			);
		} else {
			$allowed = array_values( array_unique( array_map( 'absint', $listed ) ) );
		}

		sort( $allowed );
		if ( array( 1, 2, 3, 4, 5, 6, 7 ) === $allowed ) {
			return null;
		}

		return $allowed;
	}

	/**
	 * Cron context whose weekday policy applies to an asset.
	 *
	 * @param string $type plugin or theme.
	 * @return string plugins or themes.
	 */
	private static function cron_context_for_type( string $type ): string {
		if ( 'theme' === $type ) {
			return Updates_Cron::CONTEXT_THEMES;
		}

		return Updates_Cron::CONTEXT_PLUGINS;
	}

	/**
	 * Weekday number for a timestamp, 1 (Sunday) through 7 (Saturday).
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return int Weekday number.
	 */
	private static function weekday_number( int $timestamp ): int {
		// phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- Same GMT string the cron scheduler passes to get_date_from_gmt().
		return (int) get_date_from_gmt( gmdate( 'Y-m-d H:i', $timestamp ), 'w' ) + 1;
	}

	/**
	 * Format a timestamp in the site timezone.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string Formatted date and time.
	 */
	private static function format_time( int $timestamp ): string {
		$format = trim( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ) );
		if ( '' === $format ) {
			$format = 'Y-m-d H:i';
		}

		return wp_date( $format, $timestamp );
	}
}
