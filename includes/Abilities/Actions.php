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
	 *
	 * @return array{message: string} Completion message.
	 */
	public static function run_auto_updates(): array {
		$outcome = Updates_Init::run_auto_updates();
		if ( 'running' === $outcome['status'] ) {
			return array(
				'message' => Force_Update_Report::running_message(),
			);
		}

		return array(
			'message' => Force_Update_Report::message( $outcome['results'] ),
		);
	}
}
