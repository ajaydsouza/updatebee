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
	 * Read the record for a run id.
	 *
	 * @param string $run_id Version 4 UUID.
	 * @return array<string, mixed>|null Record, or null when this id has none.
	 */
	public static function stored( string $run_id ): ?array {
		if ( ! wp_is_uuid( $run_id, 4 ) ) {
			return null;
		}

		$record = get_option( self::name( $run_id ), false );
		if ( ! is_array( $record ) || ! isset( $record['status'] ) ) {
			return null;
		}

		return $record;
	}

	/**
	 * Claim a new run id.
	 *
	 * The first claim uses add_option(). A lost race leaves the earlier record in place.
	 *
	 * @param string $run_id Version 4 UUID.
	 * @return bool True when this call owns the claim.
	 */
	public static function claim( string $run_id ): bool {
		$record = array(
			'status'     => 'running',
			'updated_at' => time(),
			'receipt'    => null,
			'results'    => array(),
		);

		return false !== add_option( self::name( $run_id ), $record, '', false );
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
		$name    = self::name( $run_id );
		$current = get_option( $name, false );
		if ( ! is_array( $current ) || 'running' !== ( $current['status'] ?? '' ) ) {
			return false;
		}

		$next = array(
			'status'     => 'completed',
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
	 * Replay shape for a stored run.
	 *
	 * A record that is not completed is still running, so the caller does not
	 * start another pass on this id.
	 *
	 * @param array<string, mixed> $record Stored record.
	 * @param string               $run_id Run id.
	 * @return array{status: string, results: array<string, mixed>, run_id?: string, items?: array<int, mixed>} Outcome.
	 */
	public static function outcome( array $record, string $run_id ): array {
		if ( 'completed' === ( $record['status'] ?? '' ) ) {
			$receipt = is_array( $record['receipt'] ?? null ) ? $record['receipt'] : array();
			$items   = isset( $receipt['items'] ) && is_array( $receipt['items'] ) ? $receipt['items'] : array();
			$results = isset( $record['results'] ) && is_array( $record['results'] ) ? $record['results'] : array();

			return array(
				'status'  => 'completed',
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
	 * Option name for one run id.
	 *
	 * @param string $run_id UUID.
	 * @return string Option name.
	 */
	private static function name( string $run_id ): string {
		return self::OPTION_PREFIX . $run_id;
	}
}
