<?php
/**
 * Operational ability callbacks.
 *
 * @package updatebee
 */

namespace UpdateBee\Abilities;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Functions;
use UpdateBee\Tables\Table_Logs;
use UpdateBee\Updates\Force_Update_Report;
use UpdateBee\Updates\Init as Updates_Init;

/**
 * Update checks and automatic updates shared with the tools screen.
 */
class Actions {

	/**
	 * Delete the stored update lists and check WordPress.org with other updaters unhooked.
	 *
	 * A failed check leaves the lists empty until the next successful check.
	 * This does not install updates.
	 *
	 * @return array{message: string}|\WP_Error Completion message, or an error when the directory lists were not stored.
	 */
	public static function refresh_updates(): array|\WP_Error {
		if ( ! Functions::refresh_update_lists() ) {
			return new \WP_Error(
				'updatebee_update_check_failed',
				__( 'WordPress.org did not return update data. The lists stay empty until a later successful check.', 'updatebee' )
			);
		}

		return array(
			'message' => __( 'Updates have been refreshed.', 'updatebee' ),
		);
	}

	/**
	 * Schedule plugin, theme, and core version checks.
	 *
	 * @return array{message: string} Completion message.
	 */
	public static function schedule_update_checks(): array {
		Updates_Init::schedule_update_checks();

		return array(
			'message' => __( 'Update cron events have been scheduled.', 'updatebee' ),
		);
	}

	/**
	 * Run automatic updates allowed by the current policy.
	 *
	 * This can change the site by updating core, plugins, themes, and translations.
	 * A held WordPress updater lock does not start another run.
	 * Otherwise the message summarizes the updater results, including when nothing was installed.
	 * An optional request_id is the run id. A request_id that already belongs to a run
	 * replays that run instead of starting another pass. Omitting it generates a new id.
	 * The response adds that id and the receipt items. An empty item list means the
	 * updater reported work that was not written to the log. A no_changes item is
	 * used only when the pass installed nothing.
	 *
	 * @param mixed $input Optional request_id.
	 * @return array<string, mixed>|\WP_Error Completion message and receipt, or an error.
	 */
	public static function run_auto_updates( $input = null ) {
		$request_id = self::request_id_from_input( $input );
		if ( is_wp_error( $request_id ) ) {
			return $request_id;
		}

		$outcome = Updates_Init::run_auto_updates( false, $request_id );
		if ( 'running' === $outcome['status'] ) {
			return array(
				'message' => Force_Update_Report::running_message(),
			);
		}

		$run_id = isset( $outcome['run_id'] ) && is_string( $outcome['run_id'] ) ? $outcome['run_id'] : '';
		if ( isset( $outcome['items'] ) && is_array( $outcome['items'] ) ) {
			$items = $outcome['items'];
		} else {
			$reported = false;
			foreach ( $outcome['results'] as $updates ) {
				if ( is_array( $updates ) && array() !== $updates ) {
					$reported = true;
					break;
				}
			}
			$receipt = Receipt::from_log_rows( $run_id, Table_Logs::get_logs_by_batch_id( $run_id ), ! $reported );
			$items   = $receipt['items'];
		}

		$results = isset( $outcome['results'] ) && is_array( $outcome['results'] ) ? $outcome['results'] : array();
		if ( 'failed' === ( $outcome['status'] ?? '' ) ) {
			return array(
				'status'  => 'failed',
				'message' => Force_Update_Report::message( $results, true ),
				'run_id'  => $run_id,
				'items'   => $items,
			);
		}

		return array(
			'message' => Force_Update_Report::message( $results ),
			'run_id'  => $run_id,
			'items'   => $items,
		);
	}

	/**
	 * Optional version 4 UUID for an automatic run.
	 *
	 * @param mixed $input Ability input.
	 * @return string|null|\WP_Error UUID, null when it was omitted, or an error.
	 */
	private static function request_id_from_input( $input ) {
		if ( null === $input || array() === $input ) {
			return null;
		}

		if ( ! is_array( $input ) ) {
			return new \WP_Error( 'updatebee_invalid_run', __( 'Automatic update input must be an object.', 'updatebee' ) );
		}

		$unknown = array_diff( array_keys( $input ), array( 'request_id' ) );
		if ( array() !== $unknown ) {
			return new \WP_Error( 'updatebee_invalid_run', __( 'Automatic update input contains unknown fields.', 'updatebee' ) );
		}

		if ( ! array_key_exists( 'request_id', $input ) || null === $input['request_id'] || '' === $input['request_id'] ) {
			return null;
		}

		$request_id = $input['request_id'];
		if ( ! is_string( $request_id ) || ! wp_is_uuid( $request_id, 4 ) ) {
			return new \WP_Error( 'updatebee_invalid_run', __( 'request_id must be a version 4 UUID.', 'updatebee' ) );
		}

		return $request_id;
	}
}
