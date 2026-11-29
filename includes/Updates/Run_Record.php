<?php
/**
 * Lifecycle record for one automatic update run.
 *
 * @package updatebee
 */

namespace UpdateBee\Updates;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Remember whether a run id is still going or has finished.
 *
 * The record is the run, including a pass that wrote no log rows. A second
 * caller with the same id replays this record instead of starting another pass.
 */
class Run_Record {

	/**
	 * Option prefix for one run id.
	 */
	private const OPTION_PREFIX = 'updatebee_auto_run_';

	/**
	 * Option prefix for a manual run with the same id.
	 */
	private const MANUAL_PREFIX = 'updatebee_manual_run_';

	/**
	 * Option prefix for the row that reserves an id for one namespace.
	 */
	private const OWNER_PREFIX = 'updatebee_run_owner_';

	/**
	 * Read the record for a run id.
	 *
	 * @param string $run_id Version 4 UUID.
	 * @return array<string, mixed>|null Record, or null when this id has none.
	 */
	public static function stored( string $run_id ): ?array {
		if ( ! wp_is_uuid( $run_id, 4 ) ) {
			return null;
		}

		$record = self::read_option( self::name( $run_id ) );
		if ( ! is_array( $record ) || ! isset( $record['status'] ) ) {
			return null;
		}

		return $record;
	}

	/**
	 * Reserve an id for one namespace while the other namespace's record is absent.
	 *
	 * The owner row and the other namespace's record are decided by one insert.
	 * A lost insert returns true only when this namespace already owns the id.
	 *
	 * @param string $run_id   Version 4 UUID.
	 * @param string $claimant manual or automatic.
	 * @return bool True when this namespace may write its own record.
	 */
	public static function claim_namespace( string $run_id, string $claimant ): bool {
		if ( ! wp_is_uuid( $run_id, 4 ) || ( 'manual' !== $claimant && 'automatic' !== $claimant ) ) {
			return false;
		}

		if ( self::insert_owner( $run_id, $claimant ) ) {
			return true;
		}

		$owner = self::read_option( self::OWNER_PREFIX . $run_id );

		return is_array( $owner ) && ( $owner['owner'] ?? '' ) === $claimant;
	}

	/**
	 * Claim a new run id.
	 *
	 * The insert does not update a row that already exists. A lost race returns
	 * false so the caller can read the record that won.
	 *
	 * @param string $run_id Version 4 UUID.
	 * @return bool True when this call owns the claim.
	 */
	public static function claim( string $run_id ): bool {
		if ( ! wp_is_uuid( $run_id, 4 ) ) {
			return false;
		}

		$record = array(
			'status'     => 'running',
			'updated_at' => time(),
			'receipt'    => null,
			'results'    => array(),
		);
		if ( ! self::claim_namespace( $run_id, 'automatic' ) ) {
			return false;
		}

		$name = self::name( $run_id );
		if ( self::insert_new( $name, $record ) ) {
			return true;
		}

		self::forget_cached_option( $name );

		return false;
	}

	/**
	 * Drop cached lookups for one option before reading it back.
	 *
	 * The whole notoptions cache is deleted. Writing back a copy of that array
	 * would let a concurrent update restore a marker this request removed.
	 *
	 * @param string $name Option name.
	 */
	public static function forget_cached_option( string $name ): void {
		if ( ! function_exists( 'wp_cache_delete' ) ) {
			return;
		}

		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Read one option from the database when WordPress can query it.
	 *
	 * A notoptions marker is not consulted, so a stale absence entry cannot hide
	 * a row that is already stored.
	 *
	 * @param string $name Option name.
	 * @return mixed Stored value, or false when the row is absent.
	 */
	public static function read_option( string $name ) {
		global $wpdb;

		if ( $wpdb instanceof \wpdb && '' !== $wpdb->options && method_exists( $wpdb, 'get_var' ) && method_exists( $wpdb, 'prepare' ) ) {
			$table = \esc_sql( $wpdb->options );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is escaped. The read must not honor notoptions.
			$value = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT option_value FROM `{$table}` WHERE option_name = %s LIMIT 1",
					$name
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! is_string( $value ) ) {
				return false;
			}

			return maybe_unserialize( $value );
		}

		self::forget_cached_option( $name );

		return get_option( $name, false );
	}

	/**
	 * Store the finished receipt for the claim this request owns.
	 *
	 * @param string               $run_id  Version 4 UUID.
	 * @param array<string, mixed> $receipt Completed receipt.
	 * @param array<string, mixed> $results Updater results for a later replay.
	 * @return bool True when the completed record is stored.
	 */
	public static function complete( string $run_id, array $receipt, array $results ): bool {
		return self::finish( $run_id, 'completed', $receipt, $results );
	}

	/**
	 * Store a terminal failure for the claim this request owns.
	 *
	 * Installations that already finished stay in the receipt and results.
	 *
	 * @param string               $run_id  Version 4 UUID.
	 * @param array<string, mixed> $receipt Failure receipt.
	 * @param array<string, mixed> $results Updater results captured before the failure.
	 * @return bool True when the failed record is stored.
	 */
	public static function fail( string $run_id, array $receipt, array $results ): bool {
		return self::finish( $run_id, 'failed', $receipt, $results );
	}

	/**
	 * Keep a finished receipt on the running claim when the terminal write lost.
	 *
	 * A later replay can store the terminal record without installing again.
	 *
	 * @param string               $run_id    Version 4 UUID.
	 * @param array<string, mixed> $receipt   Receipt to save later.
	 * @param array<string, mixed> $results   Updater results to save later.
	 * @param string               $finish_as completed or failed.
	 * @return bool True when the running record now holds that receipt.
	 */
	public static function keep( string $run_id, array $receipt, array $results, string $finish_as ): bool {
		$name    = self::name( $run_id );
		$current = get_option( $name, false );
		if ( ! is_array( $current ) || 'running' !== ( $current['status'] ?? '' ) ) {
			return false;
		}

		$next               = $current;
		$next['receipt']    = $receipt;
		$next['results']    = $results;
		$next['finish_as']  = 'failed' === $finish_as ? 'failed' : 'completed';
		$next['updated_at'] = time();

		if ( self::swap( $name, $current, $next ) ) {
			return true;
		}

		return self::matches( get_option( $name, false ), $next );
	}

	/**
	 * Replay shape for a stored run.
	 *
	 * A completed or failed record is returned as stored. A running record that
	 * already holds a receipt is finished in place, without another install.
	 * Any other record is still running, so the caller does not start another pass.
	 *
	 * @param array<string, mixed> $record Stored record.
	 * @param string               $run_id Run id.
	 * @return array{status: string, results: array<string, mixed>, run_id?: string, items?: array<int, mixed>} Outcome.
	 */
	public static function outcome( array $record, string $run_id ): array {
		$status = isset( $record['status'] ) ? (string) $record['status'] : '';
		if ( 'running' === $status && is_array( $record['receipt'] ?? null ) ) {
			$receipt   = $record['receipt'];
			$results   = isset( $record['results'] ) && is_array( $record['results'] ) ? $record['results'] : array();
			$finish_as = ( isset( $record['finish_as'] ) && 'failed' === $record['finish_as'] ) ? 'failed' : 'completed';
			if ( self::finish( $run_id, $finish_as, $receipt, $results ) ) {
				$stored = self::stored( $run_id );
				if ( is_array( $stored ) ) {
					$record = $stored;
					$status = isset( $record['status'] ) ? (string) $record['status'] : '';
				}
			} else {
				$items = isset( $receipt['items'] ) && is_array( $receipt['items'] ) ? $receipt['items'] : array();

				return array(
					'status'  => 'running',
					'results' => $results,
					'run_id'  => $run_id,
					'items'   => $items,
				);
			}
		}

		if ( 'completed' === $status || 'failed' === $status ) {
			$receipt = is_array( $record['receipt'] ?? null ) ? $record['receipt'] : array();
			$items   = isset( $receipt['items'] ) && is_array( $receipt['items'] ) ? $receipt['items'] : array();
			$results = isset( $record['results'] ) && is_array( $record['results'] ) ? $record['results'] : array();

			return array(
				'status'  => $status,
				'results' => $results,
				'run_id'  => $run_id,
				'items'   => $items,
			);
		}

		return array(
			'status'  => 'running',
			'results' => array(),
		);
	}

	/**
	 * Replace a record only while it still matches the value this request read.
	 *
	 * The option update is conditional on the stored value. A lost race returns
	 * false and leaves the other record in place.
	 *
	 * @param string               $name     Option name.
	 * @param array<string, mixed> $expected Record this request read.
	 * @param array<string, mixed> $record   Replacement.
	 * @return bool True when this call stored the replacement.
	 */
	public static function swap( string $name, array $expected, array $record ): bool {
		global $wpdb;

		if ( is_object( $wpdb ) && isset( $wpdb->options ) && is_string( $wpdb->options ) && '' !== $wpdb->options && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) ) {
			$table = \esc_sql( $wpdb->options );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is escaped. The WHERE clause is the compare-and-swap.
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE `{$table}` SET option_value = %s WHERE option_name = %s AND option_value = %s",
					maybe_serialize( $record ),
					$name,
					maybe_serialize( $expected )
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( 1 === (int) $updated ) {
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $name, 'options' );
				}

				return true;
			}

			return false;
		}

		$current = get_option( $name, false );
		if ( ! self::matches( $current, $expected ) ) {
			return false;
		}

		$updated = update_option( $name, $record );
		if ( false === $updated ) {
			return self::matches( get_option( $name, false ), $record );
		}

		return true;
	}

	/**
	 * Whether two option values are the same record.
	 *
	 * @param mixed                $stored Stored value.
	 * @param array<string, mixed> $record Expected record.
	 * @return bool True when serialization matches.
	 */
	public static function matches( $stored, array $record ): bool {
		return is_array( $stored ) && maybe_serialize( $stored ) === maybe_serialize( $record );
	}

	/**
	 * Replace a running claim with a terminal record.
	 *
	 * @param string               $run_id  Version 4 UUID.
	 * @param string               $status  completed or failed.
	 * @param array<string, mixed> $receipt Receipt for that status.
	 * @param array<string, mixed> $results Updater results.
	 * @return bool True when the terminal record is stored.
	 */
	private static function finish( string $run_id, string $status, array $receipt, array $results ): bool {
		if ( 'completed' !== $status && 'failed' !== $status ) {
			return false;
		}

		$name    = self::name( $run_id );
		$current = get_option( $name, false );
		if ( ! is_array( $current ) || 'running' !== ( $current['status'] ?? '' ) ) {
			return false;
		}

		$next = array(
			'status'     => $status,
			'updated_at' => time(),
			'receipt'    => $receipt,
			'results'    => $results,
		);

		if ( self::swap( $name, $current, $next ) ) {
			return true;
		}

		return self::matches( get_option( $name, false ), $next );
	}

	/**
	 * Insert a claim row without changing an existing one.
	 *
	 * @param string               $name   Option name.
	 * @param array<string, mixed> $record Running record.
	 * @return bool True when this call inserted the row and the stored value is that record.
	 */
	private static function insert_new( string $name, array $record ): bool {
		global $wpdb;

		if ( $wpdb instanceof \wpdb && '' !== $wpdb->options ) {
			$table = \esc_sql( $wpdb->options );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is escaped. Duplicate keys fail the insert.
			$inserted = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO `{$table}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, %s)",
					$name,
					maybe_serialize( $record ),
					'off'
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( 1 !== (int) $inserted ) {
				return false;
			}

			self::forget_cached_option( $name );

			return self::matches( self::read_option( $name ), $record );
		}

		if ( false === add_option( $name, $record, '', false ) ) {
			self::forget_cached_option( $name );
			return false;
		}

		self::forget_cached_option( $name );

		return self::matches( self::read_option( $name ), $record );
	}

	/**
	 * Insert the namespace owner unless the other namespace already has this id.
	 *
	 * @param string $run_id   Version 4 UUID.
	 * @param string $claimant manual or automatic.
	 * @return bool True when this call inserted the owner row.
	 */
	private static function insert_owner( string $run_id, string $claimant ): bool {
		global $wpdb;

		$name  = self::OWNER_PREFIX . $run_id;
		$other = ( 'manual' === $claimant ? self::OPTION_PREFIX : self::MANUAL_PREFIX ) . $run_id;
		$row   = array(
			'owner' => $claimant,
		);

		if ( $wpdb instanceof \wpdb && '' !== $wpdb->options && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) ) {
			$table = \esc_sql( $wpdb->options );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is escaped. One statement reserves the id.
			$inserted = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO `{$table}` (`option_name`, `option_value`, `autoload`) SELECT %s, %s, %s WHERE NOT EXISTS ( SELECT 1 FROM `{$table}` WHERE `option_name` = %s )",
					$name,
					maybe_serialize( $row ),
					'off',
					$other
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( 1 !== (int) $inserted ) {
				return false;
			}

			self::forget_cached_option( $name );

			return self::matches( self::read_option( $name ), $row );
		}

		$existing = self::read_option( $other );
		if ( is_array( $existing ) ) {
			return false;
		}

		return self::insert_new( $name, $row );
	}

	/**
	 * Option name for one run id.
	 *
	 * @param string $run_id UUID.
	 * @return string Option name.
	 */
	private static function name( string $run_id ): string {
		return self::OPTION_PREFIX . $run_id;
	}
}
