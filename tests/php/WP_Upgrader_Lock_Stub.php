<?php
/**
 * Updater lock double for manual-install tests.
 *
 * @package updatebee
 */

if ( ! class_exists( 'WP_Upgrader' ) ) {
	/**
	 * Records auto_updater.lock through the option API for the current blog.
	 */
	class WP_Upgrader {
		/**
		 * Store a lock unless the current blog already holds a fresh one.
		 *
		 * @param string   $lock_name       Lock name without the .lock suffix.
		 * @param int|null $release_timeout Seconds a stored timestamp stays valid.
		 * @return bool True when this call stored the lock.
		 */
		public static function create_lock( $lock_name, $release_timeout = null ) {
			$option  = $lock_name . '.lock';
			$current = get_option( $option );
			if ( ! is_numeric( $release_timeout ) || (int) $release_timeout <= 0 ) {
				$release_timeout = HOUR_IN_SECONDS;
			}

			if ( is_numeric( $current ) && (int) $current > time() - (int) $release_timeout ) {
				return false;
			}

			update_option( $option, time(), false );

			return true;
		}

		/**
		 * Delete a lock without checking its owner.
		 *
		 * Production release compares the stored value before deleting. This
		 * method remains so tests can see the core entry point.
		 *
		 * @param string $lock_name Lock name without the .lock suffix.
		 * @return bool True when delete_option reports success.
		 */
		public static function release_lock( $lock_name ) {
			return (bool) delete_option( $lock_name . '.lock' );
		}
	}
}
