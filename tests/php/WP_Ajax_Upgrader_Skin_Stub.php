<?php
/**
 * Upgrader skin double for manual-install tests.
 *
 * @package updatebee
 */

if ( ! class_exists( 'WP_Ajax_Upgrader_Skin' ) ) {
	/**
	 * Skin double that reports no errors.
	 */
	class WP_Ajax_Upgrader_Skin {
		/**
		 * Errors collected by the skin.
		 *
		 * @return \WP_Error Empty error.
		 */
		public function get_errors() {
			return new \WP_Error();
		}
	}
}
