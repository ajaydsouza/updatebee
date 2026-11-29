<?php
/**
 * Plugin upgrader double for manual-install tests.
 *
 * @package updatebee
 */

if ( ! class_exists( 'Plugin_Upgrader' ) ) {
	/**
	 * Plugin upgrader double that records the requested plugin.
	 */
	class Plugin_Upgrader {
		/**
		 * Accept the skin argument used by production code.
		 *
		 * @param mixed $skin Upgrader skin.
		 */
		public function __construct( $skin ) {
			unset( $skin );
		}

		/**
		 * Record the plugin and report a successful install.
		 *
		 * @param mixed $plugins Plugin basenames.
		 * @return array<string, true> Bulk result.
		 */
		public function bulk_upgrade( $plugins ) {
			if ( is_callable( \UpdateBee\Tests\ManualRunProbe::$during_upgrade ) ) {
				call_user_func( \UpdateBee\Tests\ManualRunProbe::$during_upgrade );
			}

			\UpdateBee\Tests\ManualRunProbe::$plugin_upgrades[] = $plugins;
			\UpdateBee\Tests\ManualRunProbe::$plugin_version    = \UpdateBee\Tests\ManualRunProbe::$plugin_target;
			$file                                      = is_array( $plugins ) && isset( $plugins[0] ) ? $plugins[0] : '';
			$batch                                     = \UpdateBee\Logs::current_batch_id();
			\UpdateBee\Tests\ManualRunProbe::$batch_id = is_string( $batch ) ? $batch : '';
			if ( '' !== \UpdateBee\Tests\ManualRunProbe::$batch_id ) {
				\UpdateBee\Logs::remember_written_log_id( 41 );
				\UpdateBee\Tests\ManualRunProbe::$log_rows[ \UpdateBee\Tests\ManualRunProbe::$batch_id ][] = array(
					'id'            => 41,
					'slug'          => $file,
					'name'          => 'Hello Dolly',
					'from_version'  => '1.0',
					'to_version'    => \UpdateBee\Tests\ManualRunProbe::$plugin_target,
					'update_type'   => 'plugin',
					'update_status' => 'success',
					'raw'           => 'Plugin updated.',
				);
			}

			return array( $file => true );
		}
	}
}
