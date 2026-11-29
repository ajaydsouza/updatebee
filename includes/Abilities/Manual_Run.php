<?php
/**
 * One-off manual plugin and theme installs for the Abilities API.
 *
 * @package updatebee
 */

namespace UpdateBee\Abilities;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Functions;
use UpdateBee\Logs;
use UpdateBee\Tables\Table_Logs;
use UpdateBee\Updates\Fatal_Detection;
use UpdateBee\Updates\Hide_Blocked_Updates;
use UpdateBee\Updates\Init as Updates_Init;
use UpdateBee\Updates\Run_Record;
use UpdateBee\Updates\Upcoming;
use UpdateBee\Updates\Version_Controlled;

/**
 * Installs one approved plugin or theme when the live offer still matches.
 */
class Manual_Run {

	/**
	 * Option prefix for one request id.
	 */
	private const OPTION_PREFIX = 'updatebee_manual_run_';

	/**
	 * Record status while the upgrader is running.
	 */
	private const RECORD_RUNNING = 'running';

	/**
	 * Record status after a finished attempt.
	 */
	private const RECORD_COMPLETED = 'completed';

	/**
	 * Record status after an attempt that did not install.
	 */
	private const RECORD_FAILED = 'failed';

	/**
	 * Install one plugin at the offered version.
	 *
	 * @param mixed $input file, version, and request_id.
	 * @return array<string, mixed>|\WP_Error Install result, or an error.
	 */
	public static function install_plugin( $input = null ) {
		return self::install( 'plugin', $input, 'file' );
	}

	/**
	 * Install one theme at the offered version.
	 *
	 * @param mixed $input stylesheet, version, and request_id.
	 * @return array<string, mixed>|\WP_Error Install result, or an error.
	 */
	public static function install_theme( $input = null ) {
		return self::install( 'theme', $input, 'stylesheet' );
	}

	/**
	 * Install one item after the offer and manual-update policy are rechecked.
	 *
	 * @param string $type   plugin or theme.
	 * @param mixed  $input  Request fields.
	 * @param string $id_key file or stylesheet.
	 * @return array<string, mixed>|\WP_Error Install result, or an error.
	 */
	private static function install( string $type, $input, string $id_key ) {
		$parsed = self::parse_input( $input, $id_key );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		$id         = $parsed['id'];
		$version    = $parsed['version'];
		$request_id = $parsed['request_id'];
		$name       = self::option_name( $request_id );
		$existing   = self::read_record( $name );

		if ( null !== $existing ) {
			if ( self::identity_differs( $existing, $type, $id, $version ) ) {
				return self::conflict();
			}

			if ( self::is_fresh_completion( $existing ) ) {
				return self::replay( $existing );
			}

			if ( self::is_fresh_running( $existing ) ) {
				return self::busy();
			}
		}

		$owned = self::acquire_updater_lock();
		if ( false === $owned ) {
			return self::busy();
		}

		try {
			return self::install_locked( $type, $id, $version, $request_id, $name, $existing );
		} finally {
			if ( is_string( $owned ) ) {
				self::release_updater_lock( $owned );
			}
		}
	}

	/**
	 * Install after this request holds the shared updater lock.
	 *
	 * @param string                    $type       plugin or theme.
	 * @param string                    $id         Plugin basename or theme stylesheet.
	 * @param string                    $version    Requested version.
	 * @param string                    $request_id Request id.
	 * @param string                    $name       Option name.
	 * @param array<string, mixed>|null $existing   Record read before the lock, or null.
	 * @return array<string, mixed>|\WP_Error Install result, or an error.
	 */
	private static function install_locked( string $type, string $id, string $version, string $request_id, string $name, ?array $existing ) {
		$decision = self::guarded_decision( $type, $id, $version );
		if ( is_wp_error( $decision ) ) {
			return $decision;
		}

		$from_version = $decision['from_version'];
		$checks       = isset( $decision['checks'] ) && is_array( $decision['checks'] ) ? $decision['checks'] : array();
		$offer        = isset( $decision['offer'] ) && is_array( $decision['offer'] ) ? $decision['offer'] : null;
		if ( $decision['already'] ) {
			$result             = Receipt::for_item(
				$request_id,
				$type,
				$id,
				$from_version,
				$version,
				$version,
				'no_changes',
				__( 'The installed version already matches this request.', 'updatebee' ),
				$checks,
				null
			);
			$result['replayed'] = false;
			$saved              = self::finish( $name, $existing, null !== $existing, $type, $id, $version, $result );
			if ( is_wp_error( $saved ) || is_array( $saved ) ) {
				return $saved;
			}

			return $result;
		}

		$claimed = self::claim( $name, null !== $existing, $existing, $type, $id, $version );
		if ( ! self::owns_claim( $claimed ) ) {
			return $claimed;
		}

		try {
			$upgraded = self::upgrade( $type, $id, $version, $request_id, $offer );
		} catch ( \Throwable ) {
			self::mark_failed( $name, $claimed, $type, $id, $version );
			return self::failure( $type );
		}
		if ( is_wp_error( $upgraded ) ) {
			self::mark_failed( $name, $claimed, $type, $id, $version );
			return $upgraded;
		}

		$installed = self::installed_version( $type, $id );
		if ( $installed !== $version ) {
			self::mark_failed( $name, $claimed, $type, $id, $version );
			return self::failure( $type );
		}

		$result             = self::installed_receipt( $request_id, $type, $id, $from_version, $version, $installed, $checks );
		$result['replayed'] = false;
		$saved              = self::finish( $name, $claimed, true, $type, $id, $version, $result );
		if ( is_wp_error( $saved ) || is_array( $saved ) ) {
			return $saved;
		}

		return $result;
	}

	/**
	 * Require the identifier, exact version, and request id.
	 *
	 * @param mixed  $input  Raw ability input.
	 * @param string $id_key file or stylesheet.
	 * @return array{id: string, version: string, request_id: string}|\WP_Error Parsed input, or an error.
	 */
	private static function parse_input( $input, string $id_key ) {
		if ( ! is_array( $input ) ) {
			return new \WP_Error( 'updatebee_invalid_run', __( 'Update request input must be an object.', 'updatebee' ) );
		}

		$allowed = array( $id_key, 'version', 'request_id' );
		$unknown = array_diff( array_keys( $input ), $allowed );
		if ( array() !== $unknown ) {
			return new \WP_Error( 'updatebee_invalid_run', __( 'Update request contains unknown fields.', 'updatebee' ) );
		}

		$id = isset( $input[ $id_key ] ) && is_string( $input[ $id_key ] ) ? $input[ $id_key ] : '';
		if ( '' === $id || str_contains( $id, '..' ) ) {
			return new \WP_Error( 'updatebee_invalid_run', __( 'Update request is missing the item to install.', 'updatebee' ) );
		}

		$version = isset( $input['version'] ) && is_string( $input['version'] ) ? sanitize_text_field( $input['version'] ) : '';
		if ( '' === $version ) {
			return new \WP_Error( 'updatebee_invalid_run', __( 'Update request is missing the offered version.', 'updatebee' ) );
		}

		$request_id = isset( $input['request_id'] ) && is_string( $input['request_id'] ) ? $input['request_id'] : '';
		if ( ! wp_is_uuid( $request_id, 4 ) ) {
			return new \WP_Error( 'updatebee_invalid_run', __( 'request_id must be a version 4 UUID.', 'updatebee' ) );
		}

		return array(
			'id'         => $id,
			'version'    => $version,
			'request_id' => $request_id,
		);
	}

	/**
	 * Recheck the offer and manual-update policy with blocked offers still visible.
	 *
	 * @param string $type    plugin or theme.
	 * @param string $id      Plugin basename or theme stylesheet.
	 * @param string $version Requested version.
	 * @return array{from_version: string, already: bool, checks: array<string, mixed>, offer: array<string, mixed>|null}|\WP_Error Decision, or an error.
	 */
	private static function guarded_decision( string $type, string $id, string $version ) {
		$decision = Hide_Blocked_Updates::unfiltered(
			static function () use ( $type, $id, $version ) {
				return self::decision( $type, $id, $version );
			}
		);

		if ( is_wp_error( $decision ) ) {
			return $decision;
		}

		if ( ! is_array( $decision ) || ! isset( $decision['from_version'], $decision['already'], $decision['checks'] ) || ! is_string( $decision['from_version'] ) || ! is_array( $decision['checks'] ) ) {
			return self::offer_mismatch();
		}

		return array(
			'from_version' => $decision['from_version'],
			'already'      => (bool) $decision['already'],
			'checks'       => $decision['checks'],
			'offer'        => isset( $decision['offer'] ) && is_array( $decision['offer'] ) ? $decision['offer'] : null,
		);
	}

	/**
	 * Decide whether this item can be installed at the requested version.
	 *
	 * The caller reads the update transient with blocked offers visible.
	 * This does not refresh that transient.
	 *
	 * @param string $type    plugin or theme.
	 * @param string $id      Plugin basename or theme stylesheet.
	 * @param string $version Requested version.
	 * @return array{from_version: string, already: bool, checks: array<string, mixed>, offer: array<string, mixed>|null}|\WP_Error Decision, or an error.
	 */
	private static function decision( string $type, string $id, string $version ) {
		if ( ! self::exists( $type, $id ) ) {
			return self::not_found( $type, $id );
		}

		$version_controlled = self::is_version_controlled( $type, $id );
		$blocked            = self::is_item_blocked( $type, $id );
		$fully              = self::is_fully_blocked( $type );
		$user_can           = self::user_can( $type );
		$from               = self::installed_version( $type, $id );
		$offer              = self::offer( $type, $id );
		$version_matches    = is_array( $offer ) && $offer['version'] === $version;
		$has_package        = $version_matches && ! empty( $offer['has_package'] );

		$checks = self::decision_checks( $type, $id, $version_matches, $has_package, $blocked || $fully, $version_controlled );

		if ( $from === $version && ! $version_controlled && ! $blocked && ! $fully && $user_can ) {
			return array(
				'from_version' => $from,
				'already'      => true,
				'checks'       => $checks,
				'offer'        => $offer,
			);
		}

		if ( ! Upcoming::allows_manual_update( $has_package, $blocked, $fully, $user_can, $version_controlled ) ) {
			if ( $version_controlled ) {
				return self::version_controlled_error( $type );
			}

			if ( $blocked || $fully ) {
				return self::blocked_error( $type );
			}

			if ( ! $user_can ) {
				return new \WP_Error( 'updatebee_update_forbidden', __( 'You are not allowed to install this update.', 'updatebee' ) );
			}

			return self::offer_mismatch();
		}

		if ( ! $version_matches ) {
			return self::offer_mismatch();
		}

		return array(
			'from_version' => $from,
			'already'      => false,
			'checks'       => $checks,
			'offer'        => $offer,
		);
	}

	/**
	 * Checks known before this request installs.
	 *
	 * @param string $type               plugin or theme.
	 * @param string $id                 Plugin basename or theme stylesheet.
	 * @param bool   $offer_matched      Whether the offer still matches the requested version.
	 * @param bool   $has_package        Whether that offer includes a package.
	 * @param bool   $blocked            Whether policy blocks the item or its type.
	 * @param bool   $version_controlled Whether the item is version controlled.
	 * @return array<string, mixed> Check results.
	 */
	private static function decision_checks( string $type, string $id, bool $offer_matched, bool $has_package, bool $blocked, bool $version_controlled ): array {
		return array(
			'offer_matched'      => $offer_matched,
			'has_package'        => $has_package,
			'blocked'            => $blocked,
			'version_controlled' => $version_controlled,
			'fatal'              => self::fatal_recorded( $type, $id ),
		);
	}

	/**
	 * Whether fatal detection has a finding for this item.
	 *
	 * @param string $type plugin or theme.
	 * @param string $id   Plugin basename or theme stylesheet.
	 * @return bool True when a finding is stored for this request.
	 */
	private static function fatal_recorded( string $type, string $id ): bool {
		if ( null !== Fatal_Detection::get_finding( $type, $id ) ) {
			return true;
		}

		if ( 'plugin' !== $type ) {
			return false;
		}

		$slug = $id;
		if ( str_contains( $id, '/' ) ) {
			$directory = dirname( $id );
			if ( '.' !== $directory && '' !== $directory ) {
				$slug = $directory;
			}
		} elseif ( str_ends_with( $id, '.php' ) ) {
			$slug = basename( $id, '.php' );
		}

		return $slug !== $id && null !== Fatal_Detection::get_finding( $type, $slug );
	}

	/**
	 * Install the offer captured by the decision.
	 *
	 * A second read compares version and package. A different offer is rejected
	 * before the upgrader touches the filesystem. The upgrader then receives
	 * the captured offer, not a fresh lookup by item id.
	 *
	 * @param string                    $type       plugin or theme.
	 * @param string                    $id         Plugin basename or theme stylesheet.
	 * @param string                    $version    Requested version.
	 * @param string                    $request_id Request id, used as the log batch id.
	 * @param array<string, mixed>|null $offer      Offer captured during the decision.
	 * @return true|\WP_Error True when the upgrader reports success.
	 */
	private static function upgrade( string $type, string $id, string $version, string $request_id, ?array $offer ) {
		unset( $version );

		if ( ! is_array( $offer ) ) {
			return self::offer_mismatch();
		}

		$result = Hide_Blocked_Updates::unfiltered(
			static function () use ( $type, $id, $request_id, $offer ) {
				$live = self::offer( $type, $id );
				if ( ! self::offers_match( $offer, $live ) ) {
					return self::offer_mismatch();
				}

				return self::run_upgrader( $type, $id, $request_id, $offer );
			}
		);

		if ( true === $result ) {
			return true;
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return self::failure( $type );
	}

	/**
	 * Run the WordPress upgrader for one plugin or theme.
	 *
	 * @param string               $type       plugin or theme.
	 * @param string               $id         Plugin basename or theme stylesheet.
	 * @param string               $request_id Request id, used as the log batch id.
	 * @param array<string, mixed> $offer      Offer captured during the decision.
	 * @return true|\WP_Error True when that item installed.
	 */
	private static function run_upgrader( string $type, string $id, string $request_id, array $offer ) {
		if ( ! class_exists( '\Plugin_Upgrader' ) || ! class_exists( '\Theme_Upgrader' ) || ! class_exists( '\WP_Ajax_Upgrader_Skin' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}

		// REST requests do not load the admin filesystem API. The upgrader calls it directly.
		$filesystem = ABSPATH . 'wp-admin/includes/file.php';
		if ( ! function_exists( 'request_filesystem_credentials' ) && is_readable( $filesystem ) ) {
			require_once $filesystem;
		}

		$skin = new \WP_Ajax_Upgrader_Skin();
		if ( 'theme' === $type ) {
			$upgrader = new \Theme_Upgrader( $skin );
		} else {
			$upgrader = new \Plugin_Upgrader( $skin );
		}

		$item = self::pinned_item( $type, $offer );
		$hook = 'theme' === $type ? 'site_transient_update_themes' : 'site_transient_update_plugins';
		$pin  = static function ( $updates ) use ( $id, $item ) {
			if ( null === $item ) {
				return $updates;
			}
			if ( ! is_object( $updates ) ) {
				$updates = new \stdClass();
			}
			if ( ! isset( $updates->response ) || ! is_array( $updates->response ) ) {
				$updates->response = array();
			}
			$updates->response[ $id ] = $item;

			return $updates;
		};

		Logs::begin_batch( 'manual', $request_id );
		add_filter( $hook, $pin, PHP_INT_MAX );
		try {
			$upgraded = $upgrader->bulk_upgrade( array( $id ) );
		} finally {
			remove_filter( $hook, $pin, PHP_INT_MAX );
			Logs::end_batch( 'manual' );
		}

		if ( ! self::upgrade_succeeded( $upgraded, $id ) ) {
			return self::failure( $type, $upgraded, $skin );
		}

		return true;
	}

	/**
	 * Whether a manual upgrader result installed the asset.
	 *
	 * @param mixed  $result Upgrader bulk result.
	 * @param string $asset  Plugin file or theme stylesheet.
	 * @return bool True when that asset installed.
	 */
	private static function upgrade_succeeded( $result, string $asset ): bool {
		if ( ! is_array( $result ) || ! array_key_exists( $asset, $result ) ) {
			return false;
		}

		$item_result = $result[ $asset ];

		return ! empty( $item_result ) && ! is_wp_error( $item_result );
	}

	/**
	 * Claim this request id before the upgrader starts.
	 *
	 * @param string                    $name     Option name.
	 * @param bool                      $replace  Whether an older record for this id already exists.
	 * @param array<string, mixed>|null $expected Record this request read, when replacing one.
	 * @param string                    $type     plugin or theme.
	 * @param string                    $id       Plugin basename or theme stylesheet.
	 * @param string                    $version  Requested version.
	 * @return array<string, mixed>|\WP_Error The running record when this call owns the claim.
	 */
	private static function claim( string $name, bool $replace, ?array $expected, string $type, string $id, string $version ) {
		if ( ! $replace ) {
			$run_id = substr( $name, strlen( self::OPTION_PREFIX ) );
			if ( ! Run_Record::claim_namespace( $run_id, 'manual' ) ) {
				return self::conflict();
			}
		}

		$record = self::record( $type, $id, $version, self::RECORD_RUNNING, null );
		$saved  = self::persist( $name, $replace, $record, $expected );
		if ( true === $saved ) {
			return $record;
		}

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return self::respond_to_existing( $name, $type, $id, $version );
	}

	/**
	 * Store a completed result.
	 *
	 * @param string                    $name     Option name.
	 * @param array<string, mixed>|null $expected Record this request owns, or the record it read.
	 * @param bool                      $replace  Whether the option already exists.
	 * @param string                    $type     plugin or theme.
	 * @param string                    $id       Plugin basename or theme stylesheet.
	 * @param string                    $version  Requested version.
	 * @param array<string, mixed>      $result   Result to replay later.
	 * @return true|array<string, mixed>|\WP_Error True when this call stored the result.
	 */
	private static function finish( string $name, ?array $expected, bool $replace, string $type, string $id, string $version, array $result ) {
		$record = self::record( $type, $id, $version, self::RECORD_COMPLETED, $result );
		$saved  = self::persist( $name, $replace, $record, $expected );
		if ( true === $saved ) {
			return true;
		}

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$stored = get_option( $name, false );
		if ( is_array( $expected ) && Run_Record::matches( $stored, $expected ) ) {
			return new \WP_Error( 'updatebee_run_not_stored', __( 'The update result could not be saved.', 'updatebee' ) );
		}

		return self::respond_to_existing( $name, $type, $id, $version );
	}

	/**
	 * Whether claim() returned the running record this request just acquired.
	 *
	 * A replay of an existing completion is also an array. That result is not a claim.
	 *
	 * @param mixed $claimed Claim return value.
	 * @return bool True when this request owns a running claim.
	 */
	private static function owns_claim( $claimed ): bool {
		return is_array( $claimed ) && self::RECORD_RUNNING === ( $claimed['status'] ?? '' ) && array_key_exists( 'type', $claimed );
	}

	/**
	 * Remember that this request id did not install.
	 *
	 * @param string               $name     Option name.
	 * @param array<string, mixed> $expected Running record this request owns.
	 * @param string               $type     plugin or theme.
	 * @param string               $id       Plugin basename or theme stylesheet.
	 * @param string               $version  Requested version.
	 */
	private static function mark_failed( string $name, array $expected, string $type, string $id, string $version ): void {
		self::persist( $name, true, self::record( $type, $id, $version, self::RECORD_FAILED, null ), $expected );
	}

	/**
	 * Write a request record.
	 *
	 * The first write does not replace a record that already exists. The stored
	 * value is read after the option caches are cleared, so a stale notoptions
	 * entry cannot make this request look like the owner. A replacement is
	 * stored only while the option still matches the record this request read.
	 * update_option() returning false is success when the stored value already
	 * matches, and a persistence error when it does not and no other record won.
	 *
	 * @param string                    $name     Option name.
	 * @param bool                      $replace  Whether to overwrite a record this request already read.
	 * @param array<string, mixed>      $record   Record payload.
	 * @param array<string, mixed>|null $expected Record the replacement is conditional on.
	 * @return bool|\WP_Error True when stored, false when another record won, or an error when the write failed.
	 */
	private static function persist( string $name, bool $replace, array $record, ?array $expected = null ) {
		if ( ! $replace ) {
			add_option( $name, $record, '', false );
			Run_Record::forget_cached_option( $name );
			$stored = Run_Record::read_option( $name );
			if ( Run_Record::matches( $stored, $record ) ) {
				return true;
			}

			return is_array( $stored ) ? false : new \WP_Error( 'updatebee_run_not_stored', __( 'The update result could not be saved.', 'updatebee' ) );
		}

		if ( ! is_array( $expected ) ) {
			return new \WP_Error( 'updatebee_run_not_stored', __( 'The update result could not be saved.', 'updatebee' ) );
		}

		if ( Run_Record::swap( $name, $expected, $record ) ) {
			return true;
		}

		$stored = get_option( $name, false );
		if ( Run_Record::matches( $stored, $record ) ) {
			return true;
		}

		if ( is_array( $stored ) ) {
			return false;
		}

		return new \WP_Error( 'updatebee_run_not_stored', __( 'The update result could not be saved.', 'updatebee' ) );
	}

	/**
	 * Answer a request id that another call stored first.
	 *
	 * @param string $name    Option name.
	 * @param string $type    plugin or theme.
	 * @param string $id      Plugin basename or theme stylesheet.
	 * @param string $version Requested version.
	 * @return array<string, mixed>|\WP_Error Replay, conflict, or busy.
	 */
	private static function respond_to_existing( string $name, string $type, string $id, string $version ) {
		$existing = self::read_record( $name );
		if ( null === $existing ) {
			return self::busy();
		}

		if ( self::identity_differs( $existing, $type, $id, $version ) ) {
			return self::conflict();
		}

		if ( self::is_fresh_completion( $existing ) ) {
			return self::replay( $existing );
		}

		return self::busy();
	}

	/**
	 * Build a stored request record.
	 *
	 * @param string                    $type    plugin or theme.
	 * @param string                    $id      Plugin basename or theme stylesheet.
	 * @param string                    $version Requested version.
	 * @param string                    $status  running, completed, or failed.
	 * @param array<string, mixed>|null $result  Completed result.
	 * @return array<string, mixed> Record.
	 */
	private static function record( string $type, string $id, string $version, string $status, ?array $result ): array {
		return array(
			'type'       => $type,
			'id'         => $id,
			'version'    => $version,
			'status'     => $status,
			'updated_at' => time(),
			'result'     => $result,
		);
	}

	/**
	 * Read a request record.
	 *
	 * @param string $name Option name.
	 * @return array<string, mixed>|null Record, or null when this id has none.
	 */
	private static function read_record( string $name ): ?array {
		$record = get_option( $name, false );
		if ( ! is_array( $record ) ) {
			return null;
		}

		foreach ( array( 'type', 'id', 'version', 'status', 'updated_at' ) as $key ) {
			if ( ! array_key_exists( $key, $record ) ) {
				return null;
			}
		}

		return $record;
	}

	/**
	 * Whether a stored request belongs to a different install.
	 *
	 * @param array<string, mixed> $record  Stored record.
	 * @param string               $type    plugin or theme.
	 * @param string               $id      Plugin basename or theme stylesheet.
	 * @param string               $version Requested version.
	 * @return bool True when the id was used for something else.
	 */
	private static function identity_differs( array $record, string $type, string $id, string $version ): bool {
		return ( $record['type'] ?? '' ) !== $type || ( $record['id'] ?? '' ) !== $id || ( $record['version'] ?? '' ) !== $version;
	}

	/**
	 * Whether a completed result can still be replayed.
	 *
	 * @param array<string, mixed> $record Stored record.
	 * @return bool True during the day after the result was stored.
	 */
	private static function is_fresh_completion( array $record ): bool {
		if ( self::RECORD_COMPLETED !== $record['status'] || ! is_array( $record['result'] ?? null ) ) {
			return false;
		}

		return (int) $record['updated_at'] >= ( time() - DAY_IN_SECONDS );
	}

	/**
	 * Whether a running record is still inside the updater lock window.
	 *
	 * @param array<string, mixed> $record Stored record.
	 * @return bool True when the attempt should be treated as in progress.
	 */
	private static function is_fresh_running( array $record ): bool {
		if ( self::RECORD_RUNNING !== $record['status'] ) {
			return false;
		}

		return (int) $record['updated_at'] > ( time() - HOUR_IN_SECONDS );
	}

	/**
	 * Return a stored result for a repeated request id.
	 *
	 * @param array<string, mixed> $record Completed record.
	 * @return array<string, mixed>|\WP_Error Stored result with replayed set.
	 */
	private static function replay( array $record ) {
		$result = $record['result'] ?? null;
		if ( ! is_array( $result ) ) {
			return self::busy();
		}

		$result['replayed'] = true;

		return $result;
	}

	/**
	 * Receipt for an install that the upgrader finished.
	 *
	 * Log rows for this request win. The measured version is applied to the row
	 * this invocation stored. An empty installed version is logged as 0.00, so
	 * the row is chosen by that stored id rather than by the version pair.
	 * Earlier rows for the same item keep their measured versions. When this
	 * invocation stored no row, its result is added and earlier rows stay as logged.
	 *
	 * @param string               $request_id Request id and batch id.
	 * @param string               $type       plugin or theme.
	 * @param string               $id         Plugin basename or theme stylesheet.
	 * @param string               $from       Installed version before this request.
	 * @param string               $to         Requested version.
	 * @param string               $installed  Installed version after this request.
	 * @param array<string, mixed> $checks     Checks known in this request.
	 * @return array<string, mixed> Receipt without the replayed flag.
	 */
	private static function installed_receipt( string $request_id, string $type, string $id, string $from, string $to, string $installed, array $checks ): array {
		$rows = Table_Logs::get_logs_by_batch_id( $request_id );
		if ( array() === $rows ) {
			$reason = 'theme' === $type ? __( 'Theme updated.', 'updatebee' ) : __( 'Plugin updated.', 'updatebee' );

			return Receipt::for_item( $request_id, $type, $id, $from, $to, $installed, 'installed', $reason, $checks, null );
		}

		$receipt = Receipt::from_log_rows( $request_id, $rows );
		$current = self::written_row_index( $receipt['items'], $type, $id );
		if ( null === $current ) {
			$reason             = 'theme' === $type ? __( 'Theme updated.', 'updatebee' ) : __( 'Plugin updated.', 'updatebee' );
			$own                = Receipt::for_item( $request_id, $type, $id, $from, $to, $installed, 'installed', $reason, $checks, null );
			$receipt['items'][] = $own['items'][0];

			return $receipt;
		}

		foreach ( $receipt['items'] as $index => $item ) {
			if ( ! is_array( $item ) || ! self::same_logged_item( $item, $type, $id ) ) {
				continue;
			}

			$receipt['items'][ $index ]['id'] = $id;
			if ( $index !== $current ) {
				continue;
			}

			$receipt['items'][ $index ]['installed_version'] = $installed;
			$receipt['items'][ $index ]['checks']            = Receipt::checks_from( $checks );
		}

		return $receipt;
	}

	/**
	 * Receipt row stored by this invocation.
	 *
	 * The newest written id wins when one install stored more than one row for
	 * the same item. Version text is not compared: an empty installed version
	 * is stored as 0.00.
	 *
	 * @param array<int, mixed> $items Receipt items.
	 * @param string            $type  plugin or theme.
	 * @param string            $id    Plugin basename or theme stylesheet.
	 * @return int|null Item index, or null when this invocation stored no row.
	 */
	private static function written_row_index( array $items, string $type, string $id ): ?int {
		$written = array();
		foreach ( Logs::written_log_ids() as $log_id ) {
			$written[ (int) $log_id ] = true;
		}

		$current = null;
		foreach ( $items as $index => $item ) {
			if ( ! is_int( $index ) || ! is_array( $item ) || ! self::same_logged_item( $item, $type, $id ) ) {
				continue;
			}

			$log_id = isset( $item['log_id'] ) ? (int) $item['log_id'] : 0;
			if ( $log_id > 0 && isset( $written[ $log_id ] ) ) {
				$current = $index;
			}
		}

		return $current;
	}

	/**
	 * Whether a receipt row refers to this plugin or theme.
	 *
	 * A log row may store the plugin directory or file slug instead of the
	 * basename this request used.
	 *
	 * @param array<string, mixed> $item Receipt item.
	 * @param string               $type plugin or theme.
	 * @param string               $id   Plugin basename or theme stylesheet.
	 * @return bool True when the row is this item.
	 */
	private static function same_logged_item( array $item, string $type, string $id ): bool {
		if ( ( $item['type'] ?? '' ) !== $type ) {
			return false;
		}

		$logged = isset( $item['id'] ) && is_string( $item['id'] ) ? $item['id'] : '';

		return in_array( $logged, self::logged_item_ids( $type, $id ), true );
	}

	/**
	 * Ids a log row may use for this plugin or theme.
	 *
	 * @param string $type plugin or theme.
	 * @param string $id   Plugin basename or theme stylesheet.
	 * @return array<int, string> Request id and the slugs a log row may store.
	 */
	private static function logged_item_ids( string $type, string $id ): array {
		$ids = array( $id );
		if ( 'plugin' !== $type ) {
			return $ids;
		}

		if ( str_contains( $id, '/' ) ) {
			$directory = dirname( $id );
			if ( '.' !== $directory && '' !== $directory && '\\' !== $directory ) {
				$ids[] = $directory;
			}
		}

		$slug = basename( $id, '.php' );
		if ( '' !== $slug ) {
			$ids[] = $slug;
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Stored manual-run record for one request id.
	 *
	 * @param string $request_id Version 4 UUID.
	 * @return array<string, mixed>|null Record, or null when none is stored.
	 */
	public static function stored_record( string $request_id ): ?array {
		if ( ! wp_is_uuid( $request_id, 4 ) ) {
			return null;
		}

		$record = get_option( self::option_name( $request_id ), false );

		return is_array( $record ) ? $record : null;
	}

	/**
	 * Option name for one request id.
	 *
	 * @param string $request_id UUID.
	 * @return string Option name.
	 */
	private static function option_name( string $request_id ): string {
		return self::OPTION_PREFIX . $request_id;
	}

	/**
	 * Whether the plugin or theme is installed.
	 *
	 * @param string $type plugin or theme.
	 * @param string $id   Plugin basename or theme stylesheet.
	 * @return bool True when it is installed.
	 */
	private static function exists( string $type, string $id ): bool {
		if ( 'theme' === $type ) {
			return Functions::theme_stylesheet_exists( $id );
		}

		return Functions::plugin_file_exists( $id );
	}

	/**
	 * Installed version.
	 *
	 * @param string $type plugin or theme.
	 * @param string $id   Plugin basename or theme stylesheet.
	 * @return string Installed version.
	 */
	private static function installed_version( string $type, string $id ): string {
		if ( 'theme' === $type ) {
			return Functions::get_theme_current_version( $id );
		}

		return Functions::get_plugin_current_version( $id );
	}

	/**
	 * Whether Composer or a checkout owns the item.
	 *
	 * @param string $type plugin or theme.
	 * @param string $id   Plugin basename or theme stylesheet.
	 * @return bool True when manual installs stay off.
	 */
	private static function is_version_controlled( string $type, string $id ): bool {
		if ( 'theme' === $type ) {
			return Version_Controlled::is_theme( $id );
		}

		return Version_Controlled::is_plugin( $id );
	}

	/**
	 * Whether this item is on the block list.
	 *
	 * @param string $type plugin or theme.
	 * @param string $id   Plugin basename or theme stylesheet.
	 * @return bool True when the item is blocked.
	 */
	private static function is_item_blocked( string $type, string $id ): bool {
		return Functions::auto_updates_blocked( $id, $type );
	}

	/**
	 * Whether updates of this type are disabled.
	 *
	 * @param string $type plugin or theme.
	 * @return bool True when the type is fully blocked.
	 */
	private static function is_fully_blocked( string $type ): bool {
		if ( 'theme' === $type ) {
			return Functions::theme_updates_fully_blocked();
		}

		return Functions::plugin_updates_fully_blocked();
	}

	/**
	 * Whether the current user can install this type.
	 *
	 * @param string $type plugin or theme.
	 * @return bool True when the matching update capability is granted.
	 */
	private static function user_can( string $type ): bool {
		$capability = 'theme' === $type ? 'update_themes' : 'update_plugins';

		return current_user_can( $capability );
	}

	/**
	 * Offered version and package flag from the stored update list.
	 *
	 * @param string $type plugin or theme.
	 * @param string $id   Plugin basename or theme stylesheet.
	 * @return array{version: string, package: string, has_package: bool, item: array<string, mixed>}|null Offer, or null when none is stored.
	 */
	private static function offer( string $type, string $id ): ?array {
		$transient = 'theme' === $type ? 'update_themes' : 'update_plugins';
		$updates   = get_site_transient( $transient );
		if ( ! is_object( $updates ) || empty( $updates->response ) || ! is_array( $updates->response ) || ! isset( $updates->response[ $id ] ) ) {
			return null;
		}

		$item    = $updates->response[ $id ];
		$version = '';
		$package = '';
		if ( is_object( $item ) ) {
			$version = isset( $item->new_version ) ? (string) $item->new_version : '';
			$package = isset( $item->package ) && is_string( $item->package ) ? $item->package : '';
		} elseif ( is_array( $item ) ) {
			$version = isset( $item['new_version'] ) ? (string) $item['new_version'] : '';
			$package = isset( $item['package'] ) && is_string( $item['package'] ) ? $item['package'] : '';
		}

		$version = sanitize_text_field( $version );
		if ( '' === $version ) {
			return null;
		}

		return array(
			'version'     => $version,
			'package'     => $package,
			'has_package' => '' !== $package,
			'item'        => self::snapshot_item( $item ),
		);
	}

	/**
	 * Copy offer fields so a later provider change cannot alter this request.
	 *
	 * @param mixed $item Live plugin object or theme array.
	 * @return array<string, mixed> Independent field list.
	 */
	private static function snapshot_item( $item ): array {
		if ( is_object( $item ) ) {
			$item = get_object_vars( $item );
		}
		if ( ! is_array( $item ) ) {
			return array();
		}

		$copy = array();
		foreach ( $item as $key => $value ) {
			if ( ! is_string( $key ) ) {
				continue;
			}
			if ( is_array( $value ) ) {
				$copy[ $key ] = self::snapshot_item( $value );
				continue;
			}
			if ( is_scalar( $value ) || null === $value ) {
				$copy[ $key ] = $value;
			}
		}

		return $copy;
	}

	/**
	 * Upgrader entry built from the captured offer.
	 *
	 * Plugins receive an object and themes receive an array. Package and
	 * compatibility fields come from the snapshot, not the live provider value.
	 *
	 * @param string               $type  plugin or theme.
	 * @param array<string, mixed> $offer Offer captured during the decision.
	 * @return object|array<string, mixed>|null Item for the upgrader, or null when the offer has no package.
	 */
	private static function pinned_item( string $type, array $offer ) {
		$fields                = isset( $offer['item'] ) && is_array( $offer['item'] ) ? $offer['item'] : array();
		$fields['new_version'] = isset( $offer['version'] ) && is_string( $offer['version'] ) ? $offer['version'] : '';
		$fields['package']     = isset( $offer['package'] ) && is_string( $offer['package'] ) ? $offer['package'] : '';
		if ( '' === $fields['package'] ) {
			return null;
		}

		if ( 'theme' === $type ) {
			return $fields;
		}

		return (object) $fields;
	}

	/**
	 * Whether two offers are the same version and package.
	 *
	 * @param array<string, mixed>      $captured Offer captured during the decision.
	 * @param array<string, mixed>|null $live     Offer read immediately before install.
	 * @return bool True when version and package still match.
	 */
	private static function offers_match( array $captured, ?array $live ): bool {
		if ( ! is_array( $live ) ) {
			return false;
		}

		return ( $captured['version'] ?? '' ) === ( $live['version'] ?? '' ) && ( $captured['package'] ?? '' ) === ( $live['package'] ?? '' );
	}

	/**
	 * Take the shared automatic updater lock.
	 *
	 * WordPress core's create_lock() inserts auto_updater.lock on the main site.
	 * Manual installs use that same row so they cannot overlap an automatic pass.
	 * When the upgrader class is not loaded, the read-only lock check is the fallback.
	 * The owned value stays on this call. A nested install that is denied the lock
	 * cannot clear it.
	 *
	 * @return string|false|null Owned lock value, false when the lock is held, or null when no row was written.
	 */
	private static function acquire_updater_lock(): string|false|null {
		$acquired = self::in_main_site_context(
			static function (): string|false|null {
				if ( ! class_exists( '\WP_Upgrader' ) ) {
					$file = ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
					if ( is_readable( $file ) ) {
						require_once $file;
					}
				}

				if ( class_exists( '\WP_Upgrader' ) && is_callable( array( '\WP_Upgrader', 'create_lock' ) ) ) {
					if ( function_exists( 'wp_cache_delete' ) ) {
						wp_cache_delete( 'auto_updater.lock', 'options' );
					}

					if ( ! \WP_Upgrader::create_lock( 'auto_updater' ) ) {
						return false;
					}

					$stored = get_option( 'auto_updater.lock' );
					if ( ! is_scalar( $stored ) || '' === (string) $stored ) {
						return false;
					}

					return (string) $stored;
				}

				if ( Updates_Init::update_in_progress() ) {
					return false;
				}

				return null;
			}
		);

		if ( is_string( $acquired ) || false === $acquired || null === $acquired ) {
			return $acquired;
		}

		return false;
	}

	/**
	 * Release the updater lock when this request still owns the stored value.
	 *
	 * The delete matches the option name and this request's value together, so a
	 * replacement lock is kept when the options cache is stale. An expired lock
	 * may already belong to a later run. That value is left in place.
	 *
	 * @param string $owned Lock value returned by the acquisition for this request.
	 */
	private static function release_updater_lock( string $owned ): void {
		if ( '' === $owned ) {
			return;
		}

		self::in_main_site_context(
			static function () use ( $owned ): void {
				global $wpdb;

				if ( $wpdb instanceof \wpdb && '' !== $wpdb->options ) {
					$table = \esc_sql( $wpdb->options );
					// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is escaped. The value match is the conditional delete.
					$wpdb->query(
						$wpdb->prepare(
							"DELETE FROM `{$table}` WHERE option_name = %s AND option_value = %s",
							'auto_updater.lock',
							$owned
						)
					);
					// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					Run_Record::forget_cached_option( 'auto_updater.lock' );
					return;
				}

				$current = get_option( 'auto_updater.lock' );
				if ( ! is_scalar( $current ) || (string) $current !== $owned ) {
					return;
				}

				delete_option( 'auto_updater.lock' );
			}
		);
	}

	/**
	 * Run one lock operation on the main site.
	 *
	 * Automatic updates create the lock there. The caller's site is restored
	 * before policy checks and request records continue.
	 *
	 * @param callable $operation Lock acquisition or release.
	 * @return mixed Operation result.
	 */
	private static function in_main_site_context( callable $operation ) {
		if ( ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
			return $operation();
		}

		if (
			! function_exists( 'get_main_site_id' )
			|| ! function_exists( 'get_current_blog_id' )
			|| ! function_exists( 'switch_to_blog' )
			|| ! function_exists( 'restore_current_blog' )
		) {
			return $operation();
		}

		$main_site_id = function_exists( 'get_main_network_id' )
			? (int) get_main_site_id( (int) get_main_network_id() )
			: (int) get_main_site_id();
		if ( $main_site_id <= 0 || get_current_blog_id() === $main_site_id ) {
			return $operation();
		}

		switch_to_blog( $main_site_id );
		try {
			return $operation();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Error when another update owns the updater lock or this request id.
	 *
	 * @return \WP_Error Busy error with HTTP 409.
	 */
	private static function busy(): \WP_Error {
		return new \WP_Error(
			'updatebee_update_in_progress',
			__( 'An update is already in progress.', 'updatebee' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Error when a request id is reused for a different install.
	 *
	 * @return \WP_Error Conflict error with HTTP 409.
	 */
	private static function conflict(): \WP_Error {
		return new \WP_Error(
			'updatebee_request_conflict',
			__( 'This request ID was already used for a different update.', 'updatebee' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Error when the live offer is not the requested version.
	 *
	 * @return \WP_Error Mismatch error.
	 */
	private static function offer_mismatch(): \WP_Error {
		return new \WP_Error(
			'updatebee_offer_mismatch',
			__( 'The offered version does not match this request.', 'updatebee' )
		);
	}

	/**
	 * Error when the item is not installed.
	 *
	 * @param string $type plugin or theme.
	 * @param string $id   Plugin basename or theme stylesheet.
	 * @return \WP_Error Not-found error.
	 */
	private static function not_found( string $type, string $id ): \WP_Error {
		if ( 'theme' === $type ) {
			return new \WP_Error(
				'updatebee_theme_not_found',
				sprintf(
					/* translators: %s: theme stylesheet. */
					__( 'Theme stylesheet %s was not found.', 'updatebee' ),
					$id
				)
			);
		}

		return new \WP_Error(
			'updatebee_plugin_not_found',
			sprintf(
				/* translators: %s: plugin basename. */
				__( 'Plugin file %s was not found.', 'updatebee' ),
				$id
			)
		);
	}

	/**
	 * Error when updates for the item are blocked.
	 *
	 * @param string $type plugin or theme.
	 * @return \WP_Error Blocked error.
	 */
	private static function blocked_error( string $type ): \WP_Error {
		if ( 'theme' === $type ) {
			return new \WP_Error( 'updatebee_update_blocked', __( 'Theme updates are blocked.', 'updatebee' ) );
		}

		return new \WP_Error( 'updatebee_update_blocked', __( 'Plugin updates are blocked.', 'updatebee' ) );
	}

	/**
	 * Error when version control owns the item.
	 *
	 * @param string $type plugin or theme.
	 * @return \WP_Error Version-control error.
	 */
	private static function version_controlled_error( string $type ): \WP_Error {
		if ( 'theme' === $type ) {
			return new \WP_Error( 'updatebee_version_controlled', __( 'This theme is version controlled.', 'updatebee' ) );
		}

		return new \WP_Error( 'updatebee_version_controlled', __( 'This plugin is version controlled.', 'updatebee' ) );
	}

	/**
	 * Error when the upgrader did not install the requested version.
	 *
	 * @param string                      $type   plugin or theme.
	 * @param mixed                       $result Upgrader bulk result.
	 * @param \WP_Ajax_Upgrader_Skin|null $skin   Upgrader skin.
	 * @return \WP_Error Failure error.
	 */
	private static function failure( string $type, $result = null, ?\WP_Ajax_Upgrader_Skin $skin = null ): \WP_Error {
		$fallback = 'theme' === $type
			? __( 'Theme could not be updated.', 'updatebee' )
			: __( 'Plugin could not be updated.', 'updatebee' );
		$code     = 'theme' === $type ? 'updatebee_theme_update_failed' : 'updatebee_plugin_update_failed';
		$message  = self::failure_message( $result, $skin, $fallback );

		return new \WP_Error( $code, $message );
	}

	/**
	 * Failure text from an upgrader result or its skin.
	 *
	 * @param mixed                       $result   Upgrader bulk result.
	 * @param \WP_Ajax_Upgrader_Skin|null $skin     Upgrader skin.
	 * @param string                      $fallback Message when the upgrader has no error.
	 * @return string Failure message.
	 */
	private static function failure_message( $result, ?\WP_Ajax_Upgrader_Skin $skin, string $fallback ): string {
		if ( is_array( $result ) ) {
			foreach ( $result as $item_result ) {
				if ( ! is_wp_error( $item_result ) ) {
					continue;
				}

				$message = $item_result->get_error_message();
				if ( is_string( $message ) && '' !== $message ) {
					return $message;
				}
			}
		}

		if ( null !== $skin ) {
			$errors = $skin->get_errors();
			if ( is_wp_error( $errors ) ) {
				$messages = array_filter(
					$errors->get_error_messages(),
					static function ( $message ): bool {
						return is_string( $message ) && '' !== $message;
					}
				);
				if ( array() !== $messages ) {
					return implode( ' ', $messages );
				}
			}
		}

		return $fallback;
	}
}
