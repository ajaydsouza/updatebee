<?php
/**
 * Pending plugin and theme updates for the Settings screen.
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
use UpdateBee\Tables\Table_Logs;

/**
 * Build the upcoming-updates list.
 */
class Upcoming {

	/**
	 * How many intervals to walk while looking for an allowed weekday.
	 *
	 * Hourly schedules need about a week of steps to clear a long exclusion.
	 */
	private const INSTALL_WEEKDAY_STEP_CAP = 192;

	/**
	 * Pending plugin and theme rows, the next automatic install, and the site delay.
	 *
	 * @return array<string, mixed> List payload.
	 */
	public static function get_list(): array {
		$next_run = self::next_install_timestamp();
		$rows     = array();

		foreach ( self::plugin_rows( $next_run ) as $row ) {
			$rows[] = $row;
		}

		foreach ( self::theme_rows( $next_run ) as $row ) {
			$rows[] = $row;
		}

		usort(
			$rows,
			static function ( $left, $right ): int {
				$left_name  = isset( $left['Name'] ) ? (string) $left['Name'] : '';
				$right_name = isset( $right['Name'] ) ? (string) $right['Name'] : '';

				return strcasecmp( $left_name, $right_name );
			}
		);

		$eligible = 0;
		$waiting  = 0;
		$skipped  = 0;
		foreach ( $rows as $row ) {
			$bucket = isset( $row['Readiness'] ) ? (string) $row['Readiness'] : '';
			if ( 'eligible' === $bucket ) {
				++$eligible;
			} elseif ( 'waiting' === $bucket ) {
				++$waiting;
			} elseif ( 'skipped' === $bucket || 'patch_held' === $bucket ) {
				++$skipped;
			}
		}

		return array(
			'items'         => $rows,
			'next_run'      => self::next_run_payload( $next_run ),
			'eligible'      => $eligible,
			'waiting'       => $waiting,
			'skipped'       => $skipped,
			'last_run'      => self::last_run_payload(),
			'delay_updates' => absint( Options::get_options( 'delay_updates' ) ),
		);
	}

	/**
	 * Whether a manual update can be started for this row.
	 *
	 * @param bool $has_package         Offer includes an installable package.
	 * @param bool $blocked             This item is blocked.
	 * @param bool $fully_blocked       Updates of this type are disabled.
	 * @param bool $user_can            Current user can install this update.
	 * @param bool $version_controlled  Composer or a checkout owns this item.
	 * @return bool True when Update now should be offered.
	 */
	public static function allows_manual_update( bool $has_package, bool $blocked, bool $fully_blocked, bool $user_can, bool $version_controlled ): bool {
		return $has_package && ! $blocked && ! $fully_blocked && $user_can && ! $version_controlled;
	}

	/**
	 * Pending plugin rows.
	 *
	 * Blocked plugins are omitted. They cannot be installed, so listing them
	 * looks like an update is available.
	 *
	 * @param int|null $next_run Next automatic install timestamp.
	 * @return array<int, array<string, mixed>> Rows.
	 */
	private static function plugin_rows( ?int $next_run ): array {
		if ( Functions::plugin_updates_fully_blocked() ) {
			return array();
		}

		$installed = Functions::get_installed_plugin_files();
		$rows      = array();
		$user_can  = current_user_can( 'update_plugins' );

		foreach ( $installed as $file => $plugin ) {
			if ( ! is_string( $file ) || ! is_array( $plugin ) ) {
				continue;
			}

			if ( Functions::auto_updates_blocked( $file, 'plugin' ) ) {
				continue;
			}

			$offer = Available_Updates::plugin_offer( $file );
			if ( null === $offer ) {
				continue;
			}

			$name   = isset( $plugin['Name'] ) ? (string) $plugin['Name'] : $file;
			$from   = isset( $plugin['Version'] ) ? (string) $plugin['Version'] : '';
			$rows[] = self::row(
				'plugin',
				$file,
				$name,
				__( 'Plugin', 'updatebee' ),
				$from,
				$offer,
				false,
				false,
				$user_can,
				$next_run,
				'updatebee-plugin-skip-' . $file,
				'updatebee-plugin-block-' . $file
			);
		}

		return $rows;
	}

	/**
	 * Pending theme rows.
	 *
	 * @param int|null $next_run Next automatic install timestamp.
	 * @return array<int, array<string, mixed>> Rows.
	 */
	private static function theme_rows( ?int $next_run ): array {
		$rows     = array();
		$fully    = Functions::theme_updates_fully_blocked();
		$user_can = current_user_can( 'update_themes' );

		foreach ( Functions::get_installed_themes() as $stylesheet => $theme ) {
			if ( ! is_string( $stylesheet ) ) {
				continue;
			}

			$offer = Available_Updates::theme_offer( $stylesheet );
			if ( null === $offer ) {
				continue;
			}

			$name = $stylesheet;
			$from = '';
			if ( is_object( $theme ) && method_exists( $theme, 'get' ) ) {
				$name = (string) $theme->get( 'Name' );
				$from = (string) $theme->get( 'Version' );
			}

			$rows[] = self::row(
				'theme',
				$stylesheet,
				$name,
				__( 'Theme', 'updatebee' ),
				$from,
				$offer,
				Functions::auto_updates_blocked( $stylesheet, 'theme' ) || $fully,
				$fully,
				$user_can,
				$next_run,
				'updatebee-theme-skip-' . $stylesheet,
				'updatebee-theme-block-' . $stylesheet
			);
		}

		return $rows;
	}

	/**
	 * One upcoming row.
	 *
	 * @param string               $type         plugin or theme.
	 * @param string               $id           Plugin file or theme stylesheet.
	 * @param string               $name         Display name.
	 * @param string               $type_label   Translated type.
	 * @param string               $from_version Installed version.
	 * @param array<string, mixed> $offer        Offer from Available_Updates.
	 * @param bool                 $blocked      Item or type is blocked.
	 * @param bool                 $fully        Type updates are disabled.
	 * @param bool                 $user_can     User can install the update.
	 * @param int|null             $next_run     Next automatic install timestamp.
	 * @param string               $skip_action  Skip nonce action.
	 * @param string               $block_action Block nonce action.
	 * @return array<string, mixed> Row.
	 */
	private static function row( string $type, string $id, string $name, string $type_label, string $from_version, array $offer, bool $blocked, bool $fully, bool $user_can, ?int $next_run, string $skip_action, string $block_action ): array {
		$to_version       = isset( $offer['new_version'] ) ? (string) $offer['new_version'] : '';
		$has_package      = ! empty( $offer['has_package'] );
		$skipped          = Skip_Version::is_skipped( $type, $id, $to_version );
		$schedule         = self::schedule_decision( $type, $id, $from_version, $offer, $blocked, $skipped, $next_run );
		$has_changelog    = 'theme' === $type ? Changelog::theme_is_available( $id ) : Changelog::plugin_is_available( $id );
		$changelog_action = 'theme' === $type ? 'updatebee-theme-changelog-' . $id : 'updatebee-plugin-changelog-' . $id;

		if ( $blocked ) {
			$status = 'blocked';
		} elseif ( $skipped ) {
			$status = 'skipped';
		} else {
			$status = 'scheduled';
		}

		return array(
			'RowId'          => $type . ':' . $id,
			'Id'             => $id,
			'Type'           => $type,
			'Name'           => $name,
			'TypeLabel'      => $type_label,
			'FromVersion'    => $from_version,
			'ToVersion'      => $to_version,
			'Schedule'       => $schedule['label'],
			'Readiness'      => $schedule['bucket'],
			'AvailableAt'    => self::moment_payload( $schedule['available_at'] ),
			'InstallsAt'     => self::moment_payload( $schedule['installs_at'] ),
			'Status'         => $status,
			'HasPackage'     => $has_package,
			'FullyBlocked'   => $fully,
			'Blocked'        => $blocked,
			'Skipped'        => $skipped,
			'CanUpdate'      => self::allows_manual_update( $has_package, $blocked, $fully, $user_can, self::is_version_controlled( $type, $id ) ),
			'SkipNonce'      => wp_create_nonce( $skip_action ),
			'BlockNonce'     => wp_create_nonce( $block_action ),
			'UpdateNonce'    => isset( $offer['nonce'] ) ? (string) $offer['nonce'] : '',
			'HasChangelog'   => $has_changelog,
			'ChangelogNonce' => $has_changelog ? wp_create_nonce( $changelog_action ) : '',
		);
	}

	/**
	 * Whether Composer or a checkout owns this item.
	 *
	 * @param string $type plugin or theme.
	 * @param string $id   Plugin file or theme stylesheet.
	 * @return bool True when automatic installs stay off.
	 */
	private static function is_version_controlled( string $type, string $id ): bool {
		if ( 'plugin' === $type ) {
			return Version_Controlled::is_plugin( $id );
		}

		if ( 'theme' === $type ) {
			return Version_Controlled::is_theme( $id );
		}

		return false;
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
	 * @param array<string, mixed> $offer        Offer from Available_Updates.
	 * @return bool True when automatic installs stay off.
	 */
	private static function held_by_patch_policy( string $type, string $id, string $from_version, array $offer ): bool {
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

		if ( self::offer_cuts_the_line( $type, $id, $offer ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Whether this offer's upgrade notice bypasses the patch-only limit.
	 *
	 * @param string               $type  plugin or theme.
	 * @param string               $id    Plugin file or theme stylesheet.
	 * @param array<string, mixed> $offer Offer from Available_Updates.
	 * @return bool True when the notice cuts the line.
	 */
	private static function offer_cuts_the_line( string $type, string $id, array $offer ): bool {
		$notice = isset( $offer['upgrade_notice'] ) ? (string) $offer['upgrade_notice'] : '';
		if ( '' === $notice ) {
			return false;
		}

		$item = (object) array(
			'upgrade_notice' => $notice,
			'new_version'    => isset( $offer['new_version'] ) ? (string) $offer['new_version'] : '',
		);
		if ( 'plugin' === $type ) {
			$item->plugin = $id;
		} else {
			$item->theme = $id;
		}

		return Upgrade_Notice_Keywords::cuts_the_line( $item );
	}

	/**
	 * Schedule sentence, readiness bucket, and the timestamps for the table columns.
	 *
	 * @param string               $type         plugin or theme.
	 * @param string               $id           Plugin file or theme stylesheet.
	 * @param string               $from_version Installed version.
	 * @param array<string, mixed> $offer        Offer from Available_Updates.
	 * @param bool                 $blocked      Item is blocked.
	 * @param bool                 $skipped      This version is skipped.
	 * @param int|null             $next_run     Next automatic install timestamp.
	 * @return array{bucket: string, label: string, available_at: int|null, installs_at: int|null} Readiness, label, and column timestamps.
	 */
	private static function schedule_decision( string $type, string $id, string $from_version, array $offer, bool $blocked, bool $skipped, ?int $next_run ): array {
		if ( $blocked ) {
			return self::schedule_result( 'blocked', __( 'Blocked', 'updatebee' ) );
		}

		if ( $skipped ) {
			return self::schedule_result( 'skipped', __( 'Skipped', 'updatebee' ) );
		}

		if ( self::is_version_controlled( $type, $id ) ) {
			return self::schedule_result( 'version_controlled', __( 'Version controlled', 'updatebee' ) );
		}

		if ( self::held_by_patch_policy( $type, $id, $from_version, $offer ) ) {
			return self::schedule_result( 'patch_held', __( 'Held by patch-only policy', 'updatebee' ) );
		}

		if ( ! Functions::auto_updates_enabled( $id, $type ) ) {
			return self::schedule_result( 'unscheduled', __( 'Not scheduled', 'updatebee' ) );
		}

		if ( empty( $offer['has_package'] ) ) {
			return self::schedule_result( 'no_package', __( 'No package available', 'updatebee' ) );
		}

		$run      = $next_run;
		$eligible = Delay_Updates::get_instance()->eligible_timestamp( $type, $id );
		if ( null !== $eligible && ( null === $run || $eligible > $run ) ) {
			return self::schedule_result(
				'waiting',
				sprintf(
					/* translators: %s: date and time the update can install. */
					__( 'Delayed until %s', 'updatebee' ),
					self::format_time( $eligible )
				),
				$eligible,
				self::install_timestamp_at_or_after( $eligible, $run, $type )
			);
		}

		if ( null === $run ) {
			return self::schedule_result( 'unscheduled', __( 'Not scheduled', 'updatebee' ) );
		}

		$install_at = self::next_allowed_weekday( $run, self::scheduled_install_interval(), $type );
		if ( null === $install_at ) {
			return self::schedule_result( 'unscheduled', __( 'Not scheduled', 'updatebee' ) );
		}

		if ( $install_at !== $run ) {
			return self::schedule_result(
				'waiting',
				sprintf(
					/* translators: %s: date and time of the next permitted automatic install. */
					__( 'Scheduled for %s', 'updatebee' ),
					self::format_time( $install_at )
				),
				null,
				$install_at
			);
		}

		return self::schedule_result(
			'eligible',
			sprintf(
				/* translators: %s: date and time of the next automatic install. */
				__( 'Scheduled for %s', 'updatebee' ),
				self::format_time( $run )
			),
			null,
			$run
		);
	}

	/**
	 * Readiness bucket, schedule sentence, and the timestamps behind the columns.
	 *
	 * @param string   $bucket       Readiness bucket.
	 * @param string   $label        Schedule sentence kept for existing callers.
	 * @param int|null $available_at Unix time the delay expires, or null when it is not waiting.
	 * @param int|null $installs_at  Unix time of the automatic install, or null when it will not auto-install.
	 * @return array{bucket: string, label: string, available_at: int|null, installs_at: int|null} Decision.
	 */
	private static function schedule_result( string $bucket, string $label, ?int $available_at = null, ?int $installs_at = null ): array {
		return array(
			'bucket'       => $bucket,
			'label'        => $label,
			'available_at' => $available_at,
			'installs_at'  => $installs_at,
		);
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
		if ( null === $next_run ) {
			return null;
		}

		if ( $after <= $next_run ) {
			return self::next_allowed_weekday( $next_run, self::scheduled_install_interval(), $type );
		}

		$interval = self::scheduled_install_interval();
		if ( $interval <= 0 ) {
			return null;
		}

		$steps     = (int) ceil( ( $after - $next_run ) / $interval );
		$timestamp = $next_run + ( max( 1, $steps ) * $interval );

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
			return $timestamp;
		}

		if ( array() === $allowed ) {
			return null;
		}

		for ( $step = 0; $step <= self::INSTALL_WEEKDAY_STEP_CAP; $step++ ) {
			if ( in_array( self::weekday_number( $timestamp ), $allowed, true ) ) {
				return $timestamp;
			}

			if ( $interval <= 0 ) {
				return null;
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
	 * Next wp_version_check timestamp.
	 *
	 * @return int|null Timestamp, or null when the event is not scheduled.
	 */
	private static function next_install_timestamp(): ?int {
		$crons = Init::get_update_crons();
		$event = $crons['version_check'] ?? false;
		if ( ! is_object( $event ) || ! isset( $event->timestamp ) ) {
			return null;
		}

		return (int) $event->timestamp;
	}

	/**
	 * Date and time for the next automatic install.
	 *
	 * @param int|null $timestamp Next install timestamp.
	 * @return array{date: string, time: string}|null Parts, or null when unscheduled.
	 */
	private static function next_run_payload( ?int $timestamp ): ?array {
		if ( null === $timestamp ) {
			return null;
		}

		return array(
			'date' => self::format_part( 'date_format', 'F j, Y', $timestamp ),
			'time' => self::format_part( 'time_format', 'g:i a', $timestamp ),
		);
	}

	/**
	 * Date, time, and unix time for one column value.
	 *
	 * @param int|null $timestamp Unix timestamp, or null when the column is empty.
	 * @return array{date: string, time: string, timestamp: int}|null Parts, or null when empty.
	 */
	private static function moment_payload( ?int $timestamp ): ?array {
		$parts = self::next_run_payload( $timestamp );
		if ( null === $parts || null === $timestamp ) {
			return null;
		}

		$parts['timestamp'] = $timestamp;

		return $parts;
	}

	/**
	 * Newest logged install, with each row marked success, failure, or a skip reason.
	 *
	 * Log dates are stored with current_time( 'mysql' ), which is already in
	 * the site timezone. mysql2date() formats that value through wp_date().
	 * mysql2date( 'U' ) adds the offset a second time, so it is not used here.
	 *
	 * @return array<string, mixed>|null Summary, or null when no install batch exists.
	 */
	private static function last_run_payload(): ?array {
		$batch = Table_Logs::get_latest_outcome_batch();
		if ( null === $batch ) {
			return null;
		}

		$stored = isset( $batch['date'] ) ? (string) $batch['date'] : '';
		$items  = isset( $batch['items'] ) && is_array( $batch['items'] ) ? $batch['items'] : array();

		$batch_id = isset( $batch['batch_id'] ) ? Table_Logs::sanitize_batch_id( $batch['batch_id'] ) : null;

		return array(
			'date'       => self::format_mysql_local( $stored, 'date_format', 'F j, Y' ),
			'time'       => self::format_mysql_local( $stored, 'time_format', 'g:i a' ),
			'successful' => isset( $batch['successful'] ) ? absint( $batch['successful'] ) : 0,
			'failed'     => isset( $batch['failed'] ) ? absint( $batch['failed'] ) : 0,
			'skipped'    => isset( $batch['skipped'] ) ? absint( $batch['skipped'] ) : 0,
			'batch_id'   => is_string( $batch_id ) ? $batch_id : '',
			'items'      => $items,
		);
	}

	/**
	 * Format one part of a Unix timestamp in the site timezone.
	 *
	 * @param string $option   date_format or time_format.
	 * @param string $fallback Format used when the option is empty.
	 * @param int    $timestamp Unix timestamp.
	 * @return string Formatted part.
	 */
	private static function format_part( string $option, string $fallback, int $timestamp ): string {
		$format = trim( (string) get_option( $option ) );
		if ( '' === $format ) {
			$format = $fallback;
		}

		return wp_date( $format, $timestamp );
	}

	/**
	 * Format one part of a site-local MySQL datetime.
	 *
	 * @param string $mysql    Datetime stored by current_time( 'mysql' ).
	 * @param string $option   date_format or time_format.
	 * @param string $fallback Format used when the option is empty.
	 * @return string Formatted part, or the stored value when it cannot be parsed.
	 */
	private static function format_mysql_local( string $mysql, string $option, string $fallback ): string {
		$format = trim( (string) get_option( $option ) );
		if ( '' === $format ) {
			$format = $fallback;
		}

		if ( '' === $mysql || ! function_exists( 'mysql2date' ) ) {
			return $mysql;
		}

		$formatted = mysql2date( $format, $mysql, true );
		if ( ! is_string( $formatted ) || '' === $formatted ) {
			return $mysql;
		}

		return $formatted;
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
