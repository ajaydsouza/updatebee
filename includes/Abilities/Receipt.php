<?php
/**
 * Receipts for one update run.
 *
 * @package updatebee
 */

namespace UpdateBee\Abilities;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Functions;

/**
 * One shape for an install, an automatic pass, and a later lookup.
 */
class Receipt {

	/**
	 * A claim that has not written log rows yet.
	 *
	 * @param string $run_id Batch id.
	 * @return array{run_id: string, status: string, items: array<int, array<string, mixed>>} Running receipt.
	 */
	public static function running( string $run_id ): array {
		return array(
			'run_id' => $run_id,
			'status' => 'running',
			'items'  => array(),
		);
	}

	/**
	 * Receipt for one measured item that did not write a log row.
	 *
	 * @param string               $run_id            Batch id.
	 * @param string               $type              plugin or theme.
	 * @param string               $id                Plugin basename or theme stylesheet.
	 * @param string               $from_version      Installed version before this request.
	 * @param string               $to_version        Requested version.
	 * @param string               $installed_version Installed version after this request.
	 * @param string               $outcome           installed, held, failed, rolled_back, or no_changes.
	 * @param string               $reason            Why this item has this outcome.
	 * @param array<string, mixed> $checks            Checks known in this request.
	 * @param int|null             $log_id            Log row id, or null when none was written.
	 * @return array{run_id: string, status: string, items: array<int, array<string, mixed>>} Completed receipt.
	 */
	public static function for_item( string $run_id, string $type, string $id, string $from_version, string $to_version, string $installed_version, string $outcome, string $reason, array $checks, ?int $log_id ): array {
		return array(
			'run_id' => $run_id,
			'status' => 'completed',
			'items'  => array(
				self::item( $type, $id, $outcome, $from_version, $to_version, $installed_version, $reason, $checks, $log_id ),
			),
		);
	}

	/**
	 * Receipt built from the log rows of one batch.
	 *
	 * Missing rows are not proof that nothing was installed. The no_changes item
	 * is added only when the caller says this pass installed nothing.
	 *
	 * @param string                           $run_id               Batch id.
	 * @param array<int, array<string, mixed>> $rows                 Log rows for that batch.
	 * @param bool                             $empty_means_no_changes Whether an empty row list means nothing was installed.
	 * @return array{run_id: string, status: string, items: array<int, array<string, mixed>>} Completed receipt.
	 */
	public static function from_log_rows( string $run_id, array $rows, bool $empty_means_no_changes = true ): array {
		$items = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$items[] = self::item_from_row( $row );
		}

		if ( array() === $items ) {
			if ( ! $empty_means_no_changes ) {
				return array(
					'run_id' => $run_id,
					'status' => 'completed',
					'items'  => array(),
				);
			}

			$items[] = self::item(
				'',
				'',
				'no_changes',
				'',
				'',
				'',
				__( 'No updates were installed.', 'updatebee' ),
				array(),
				null
			);
		}

		return array(
			'run_id' => $run_id,
			'status' => 'completed',
			'items'  => $items,
		);
	}

	/**
	 * Normalize the checks object stored on a receipt item.
	 *
	 * @param array<string, mixed> $checks Checks known in this request.
	 * @return array{offer_matched: bool|null, has_package: bool|null, blocked: bool, version_controlled: bool, fatal: bool} Check results.
	 */
	public static function checks_from( array $checks ): array {
		return array(
			'offer_matched'      => self::nullable_bool( $checks, 'offer_matched' ),
			'has_package'        => self::nullable_bool( $checks, 'has_package' ),
			'blocked'            => ! empty( $checks['blocked'] ),
			'version_controlled' => ! empty( $checks['version_controlled'] ),
			'fatal'              => ! empty( $checks['fatal'] ),
		);
	}

	/**
	 * Map one stored log row to a receipt item.
	 *
	 * @param array<string, mixed> $row Log row.
	 * @return array<string, mixed> Receipt item.
	 */
	private static function item_from_row( array $row ): array {
		$status  = isset( $row['update_status'] ) ? (string) $row['update_status'] : '';
		$from    = isset( $row['from_version'] ) ? (string) $row['from_version'] : '';
		$to      = isset( $row['to_version'] ) ? (string) $row['to_version'] : '';
		$outcome = self::outcome( $status, $from, $to );
		if ( array_key_exists( 'installed_version', $row ) && is_string( $row['installed_version'] ) ) {
			$installed = $row['installed_version'];
		} else {
			$installed = $from;
			if ( 'installed' === $outcome || 'rolled_back' === $outcome ) {
				$installed = $to;
			}
		}

		$log_id = isset( $row['id'] ) ? (int) $row['id'] : 0;

		return self::item(
			isset( $row['update_type'] ) ? (string) $row['update_type'] : '',
			isset( $row['slug'] ) ? (string) $row['slug'] : '',
			$outcome,
			$from,
			$to,
			$installed,
			isset( $row['raw'] ) ? (string) $row['raw'] : '',
			array(
				'blocked' => 'blocked' === $status,
				'fatal'   => 'fatal' === $status,
			),
			$log_id > 0 ? $log_id : null
		);
	}

	/**
	 * Outcome for one stored log status.
	 *
	 * @param string $status Log status.
	 * @param string $from   Version before the row.
	 * @param string $to     Version recorded on the row.
	 * @return string installed, held, failed, rolled_back, or no_changes.
	 */
	private static function outcome( string $status, string $from, string $to ): string {
		if ( in_array( $status, array( 'success', 'security' ), true ) ) {
			if ( '' !== $from && '' !== $to && version_compare( $to, $from, '<' ) ) {
				return 'rolled_back';
			}

			return 'installed';
		}

		if ( in_array( $status, array( 'delayed', 'blocked', 'skipped' ), true ) ) {
			return 'held';
		}

		if ( in_array( $status, array( 'failure', 'fatal' ), true ) ) {
			return 'failed';
		}

		return 'no_changes';
	}

	/**
	 * One receipt item.
	 *
	 * @param string               $type              plugin, theme, core, translation, or empty.
	 * @param string               $id                Item id known for this row.
	 * @param string               $outcome           installed, held, failed, rolled_back, or no_changes.
	 * @param string               $from_version      Version before this item.
	 * @param string               $to_version        Version the row or request targeted.
	 * @param string               $installed_version Version left on disk.
	 * @param string               $reason            Log note or manual decision.
	 * @param array<string, mixed> $checks            Checks known for this item.
	 * @param int|null             $log_id            Log row id.
	 * @return array<string, mixed> Receipt item.
	 */
	private static function item( string $type, string $id, string $outcome, string $from_version, string $to_version, string $installed_version, string $reason, array $checks, ?int $log_id ): array {
		return array(
			'type'              => $type,
			'id'                => $id,
			'outcome'           => $outcome,
			'from_version'      => $from_version,
			'to_version'        => $to_version,
			'installed_version' => $installed_version,
			'reason'            => $reason,
			'checks'            => self::checks_from( $checks ),
			'log_id'            => $log_id,
			'log_url'           => Functions::get_settings_url( 'logs' ),
		);
	}

	/**
	 * Boolean check that may be unknown.
	 *
	 * @param array<string, mixed> $checks Check values.
	 * @param string               $key    Check name.
	 * @return bool|null Stored boolean, or null when this request did not know it.
	 */
	private static function nullable_bool( array $checks, string $key ): ?bool {
		if ( ! array_key_exists( $key, $checks ) || null === $checks[ $key ] ) {
			return null;
		}

		return (bool) $checks[ $key ];
	}
}
