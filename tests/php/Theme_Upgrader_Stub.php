<?php
/**
 * Theme upgrader double for manual-install tests.
 *
 * @package updatebee
 */

if ( ! class_exists( 'Theme_Upgrader' ) ) {
	/**
	 * Theme upgrader double that records the requested theme.
	 */
	class Theme_Upgrader {
		/**
		 * Accept the skin argument used by production code.
		 *
		 * @param mixed $skin Upgrader skin.
		 */
		public function __construct( $skin ) {
			unset( $skin );
		}

		/**
		 * Record the theme and report a successful install.
		 *
		 * @param mixed $themes Theme stylesheets.
		 * @return array<string, true> Bulk result.
		 */
		public function bulk_upgrade( $themes ) {
			\UpdateBee\Tests\ManualRunProbe::$theme_upgrades[] = $themes;
			\UpdateBee\Tests\ManualRunProbe::$theme_version    = \UpdateBee\Tests\ManualRunProbe::$theme_target;
			$stylesheet                                        = is_array( $themes ) && isset( $themes[0] ) ? $themes[0] : '';
			$batch                                     = \UpdateBee\Logs::current_batch_id();
			\UpdateBee\Tests\ManualRunProbe::$batch_id = is_string( $batch ) ? $batch : '';
			if ( '' !== \UpdateBee\Tests\ManualRunProbe::$batch_id ) {
				\UpdateBee\Logs::remember_written_log_id( 42 );
				\UpdateBee\Tests\ManualRunProbe::$log_rows[ \UpdateBee\Tests\ManualRunProbe::$batch_id ][] = array(
					'id'            => 42,
					'slug'          => $stylesheet,
					'name'          => 'Twenty Twenty-Five',
					'from_version'  => '1.0',
					'to_version'    => \UpdateBee\Tests\ManualRunProbe::$theme_target,
					'update_type'   => 'theme',
					'update_status' => 'success',
					'raw'           => 'Theme updated.',
				);
			}

			return array( $stylesheet => true );
		}
	}
}
