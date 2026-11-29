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

use UpdateBee\Emails\Available_Updates;
use UpdateBee\Functions;
use UpdateBee\Options;
use UpdateBee\Tables\Table_Logs;

/**
 * Build the upcoming-updates list.
 */
class Upcoming {

	/**
	 * Pending plugin and theme rows, the next automatic install, and the site delay.
	 *
	 * @return array<string, mixed> List payload.
	 */
	public static function get_list(): array {
		$next_run = Update_Plan::next_run_timestamp();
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
		$schedule         = Update_Plan::decide( $type, $id, $from_version, $offer, $blocked, $skipped, $next_run );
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
			'InstallsAt'     => self::moment_payload( $schedule['next_eligible_run'] ),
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
		return Update_Plan::is_version_controlled( $type, $id );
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
}
