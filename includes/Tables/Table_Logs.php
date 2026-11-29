<?php
/**
 * Logs table for UpdateBee.
 *
 * @package UpdateBee
 */

namespace UpdateBee\Tables;

use UpdateBee\Functions;

/**
 * Do not load directly.
 */
if ( ! defined( 'ABSPATH' ) ) {
	die();
}

/**
 * Class for the update logs table.
 *
 * @package UpdateBee
 */
class Table_Logs extends Tables {

	/**
	 * Instance of the table.
	 *
	 * @var Table_Logs
	 */
	private static $instance;

	/**
	 * Returns an instance of this class.
	 *
	 * @since 1.0.0
	 *
	 * @return Table_Logs $instance
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Table name.
	 *
	 * @var string
	 */
	protected static $table_name = 'updatebee_logs';

	/**
	 * Table Version.
	 *
	 * @var string
	 */
	protected static $table_version = '1.3.0';

	/**
	 * Table columns and their schema.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	protected static $columns = array(
		'id'                => array(
			'name'           => 'id',
			'schema'         => 'BIGINT(20) NOT NULL AUTO_INCREMENT',
			'sanitize'       => 'absint',
			'validate'       => 'is_int',
			'prepare_symbol' => '%d',
			'primary_key'    => true,
			'mapped_column'  => null,
		),
		'name'              => array(
			'name'           => 'name',
			'schema'         => "VARCHAR(255) NOT NULL DEFAULT ''",
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'slug'              => array(
			'name'           => 'slug',
			'schema'         => "VARCHAR(255) NOT NULL DEFAULT ''",
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'user_id'           => array(
			'name'           => 'user_id',
			'schema'         => 'BIGINT(20) NOT NULL DEFAULT 0',
			'sanitize'       => 'absint',
			'validate'       => 'is_int',
			'prepare_symbol' => '%d',
			'mapped_column'  => null,
		),
		'from_version'      => array(
			'name'           => 'from_version',
			'schema'         => "VARCHAR(255) NOT NULL DEFAULT ''",
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'to_version'        => array(
			'name'           => 'to_version',
			'schema'         => "VARCHAR(255) NOT NULL DEFAULT ''",
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'installed_version' => array(
			'name'           => 'installed_version',
			'schema'         => 'VARCHAR(255) NULL',
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'update_offer'      => array(
			'name'           => 'update_offer',
			'schema'         => "VARCHAR(255) NOT NULL DEFAULT ''",
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'update_type'       => array(
			'name'           => 'update_type',
			'schema'         => "VARCHAR(255) NOT NULL DEFAULT ''",
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'update_status'     => array(
			'name'           => 'update_status',
			'schema'         => "VARCHAR(255) NOT NULL DEFAULT ''",
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'raw'               => array(
			'name'           => 'raw',
			'schema'         => 'TEXT NOT NULL',
			'sanitize'       => 'sanitize_textarea_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'stacktrace'        => array(
			'name'           => 'stacktrace',
			'schema'         => 'TEXT NULL',
			'sanitize'       => 'sanitize_textarea_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'date'              => array(
			'name'           => 'date',
			'schema'         => 'DATETIME NOT NULL',
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'batch_id'          => array(
			'name'           => 'batch_id',
			'schema'         => 'CHAR(36) NULL',
			'sanitize'       => array( self::class, 'sanitize_batch_id' ),
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
			'index'          => true,
		),
	);

	/**
	 * Keep a version-4 UUID, or null when the value is not one.
	 *
	 * Empty and invalid values stay null so historical rows and events outside
	 * a run are not stored as empty strings.
	 *
	 * @param mixed $value Raw batch ID.
	 * @return string|null Sanitized UUID, or null.
	 */
	public static function sanitize_batch_id( $value ) {
		if ( ! is_string( $value ) || ! wp_is_uuid( $value, 4 ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * Get the table version.
	 *
	 * @return string
	 */
	public static function get_table_version() {
		return self::$table_version;
	}

	/**
	 * Initialize the table.
	 */
	public function init(): void {

		// Drop the table when action is triggered.
		add_action(
			'updatebee_drop_table_logs',
			static function (): void {
				self::drop_table();
			}
		);

		// Filter the resource count.
		add_filter( 'updatebee_get_count_logs', array( self::class, 'get_count' ) );

		self::create_table();
	}

	/**
	 * Get recent log rows, newest first.
	 *
	 * @return array<int, array<string, mixed>> Log rows.
	 */
	public static function get_logs(): array {
		global $wpdb;

		$table_name = \esc_sql( static::get_table_name() );
		$limit      = absint( apply_filters( 'updatebee_log_table_limit', 500 ) );
		if ( $limit < 1 ) {
			$limit = 500;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name escaped with esc_sql.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM `{$table_name}` ORDER BY id DESC LIMIT %d",
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( empty( $results ) || is_wp_error( $results ) ) {
			return array();
		}

		return $results;
	}

	/**
	 * Get paginated, filtered, and sorted log rows.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<string, mixed> Logs and total count.
	 */
	public static function get_logs_paginated( array $args ): array {
		global $wpdb;

		$defaults = array(
			'page'           => 1,
			'per_page'       => 20,
			'sort_field'     => 'id',
			'sort_direction' => 'desc',
			'search'         => '',
			'filters'        => array(),
			'batch_id'       => '',
		);

		$args = wp_parse_args( $args, $defaults );

		$page     = max( 1, absint( $args['page'] ) );
		$per_page = max( 1, absint( $args['per_page'] ) );
		$offset   = ( $page - 1 ) * $per_page;

		$allowed_sort_fields = array( 'id', 'name', 'slug', 'user_id', 'from_version', 'to_version', 'update_offer', 'update_type', 'update_status', 'date' );
		$sort_field          = in_array( $args['sort_field'], $allowed_sort_fields, true ) ? $args['sort_field'] : 'id';
		$sort_direction      = 'asc' === strtolower( $args['sort_direction'] ) ? 'ASC' : 'DESC';

		$table_name = \esc_sql( static::get_table_name() );

		$where  = array( '1=1' );
		$values = array();

		$search = is_string( $args['search'] ) ? trim( $args['search'] ) : '';
		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = "( name LIKE %s OR slug LIKE %s OR user_id IN ( SELECT ID FROM {$wpdb->users} WHERE user_nicename LIKE %s OR display_name LIKE %s ) )";
			$values[] = $like;
			$values[] = $like;
			$values[] = $like;
			$values[] = $like;
		}

		$filters        = is_array( $args['filters'] ) ? $args['filters'] : array();
		$allowed_values = array(
			'update_offer'  => array( 'automatic', 'manual' ),
			'update_type'   => array( 'core', 'plugin', 'theme', 'translation' ),
			'update_status' => array( 'success', 'security', 'failure', 'fatal', 'blocked', 'skipped', 'delayed' ),
		);

		foreach ( $allowed_values as $column => $valid ) {
			if ( isset( $filters[ $column ] ) && is_string( $filters[ $column ] ) && in_array( $filters[ $column ], $valid, true ) ) {
				$where[]  = "{$column} = %s";
				$values[] = $filters[ $column ];
			}
		}

		$batch_id = '';
		if ( isset( $args['batch_id'] ) && is_string( $args['batch_id'] ) && '' !== $args['batch_id'] ) {
			$sanitized = self::sanitize_batch_id( $args['batch_id'] );
			$batch_id  = is_string( $sanitized ) ? $sanitized : '';
		}
		if ( '' !== $batch_id ) {
			$where[]  = 'batch_id = %s';
			$values[] = $batch_id;
		}

		$where_sql = implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table/column names are escaped or allow-listed; values are prepared.
		if ( ! empty( $values ) ) {
			$total = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM `{$table_name}` WHERE {$where_sql}",
					...$values
				)
			);
		} else {
			$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table_name}` WHERE {$where_sql}" );
		}

		$query_values   = $values;
		$query_values[] = $per_page;
		$query_values[] = $offset;

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM `{$table_name}` WHERE {$where_sql} ORDER BY {$sort_field} {$sort_direction} LIMIT %d OFFSET %d",
				...$query_values
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( empty( $results ) || is_wp_error( $results ) ) {
			$results = array();
		}

		return array(
			'logs'  => $results,
			'total' => $total,
		);
	}

	/**
	 * Get a single log row by ID.
	 *
	 * @param int $id Log row ID.
	 * @return array<string, mixed>|null Log row or null when not found.
	 */
	public static function get_log_by_id( int $id ): ?array {
		global $wpdb;

		if ( $id < 1 ) {
			return null;
		}

		$table_name = \esc_sql( static::get_table_name() );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name escaped with esc_sql.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM `{$table_name}` WHERE id = %d LIMIT 1",
				$id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( empty( $row ) || ! is_array( $row ) ) {
			return null;
		}

		return $row;
	}

	/**
	 * Every row written for one batch.
	 *
	 * A run is one batch, so this reads the whole batch rather than one page.
	 *
	 * @param string $batch_id Batch UUID.
	 * @return array<int, array<string, mixed>> Log rows, oldest first.
	 */
	public static function get_logs_by_batch_id( string $batch_id ): array {
		global $wpdb;

		$batch_id = self::sanitize_batch_id( $batch_id );
		if ( ! is_string( $batch_id ) || ! is_object( $wpdb ) || ! isset( $wpdb->base_prefix ) ) {
			return array();
		}

		if ( ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return array();
		}

		$table_name = \esc_sql( static::get_table_name() );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name escaped with esc_sql.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM `{$table_name}` WHERE batch_id = %s ORDER BY id ASC",
				$batch_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! is_array( $results ) ) {
			return array();
		}

		return $results;
	}

	/**
	 * Statuses that mean an update was installed or attempted.
	 *
	 * @var array<int, string>
	 */
	private const OUTCOME_STATUSES = array( 'success', 'security', 'failure', 'fatal', 'rollback' );

	/**
	 * Statuses counted as a successful install.
	 *
	 * @var array<int, string>
	 */
	private const SUCCESS_STATUSES = array( 'success', 'security' );

	/**
	 * Statuses recorded when an update was passed over in a run.
	 *
	 * @var array<int, string>
	 */
	private const SKIP_STATUSES = array( 'skipped', 'delayed' );

	/**
	 * Newest batch that installed or failed an update, with normalized rows.
	 *
	 * Skipped and delayed rows from that same batch are included. A newer batch
	 * that only recorded those rows does not hide an earlier install. Blocked
	 * rows stay out.
	 *
	 * @return array<string, mixed>|null Batch summary, or null when none exists.
	 */
	public static function get_latest_outcome_batch(): ?array {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return null;
		}

		if ( ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return null;
		}

		$table_name   = \esc_sql( static::get_table_name() );
		$placeholders = implode( ', ', array_fill( 0, count( self::OUTCOME_STATUSES ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name escaped with esc_sql; statuses are a fixed list.
		$batch_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT batch_id FROM `{$table_name}` WHERE batch_id IS NOT NULL AND update_status IN ({$placeholders}) ORDER BY id DESC LIMIT 1",
				self::OUTCOME_STATUSES
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! is_string( $batch_id ) || ! wp_is_uuid( $batch_id, 4 ) ) {
			return null;
		}

		$row_statuses     = array_merge( self::OUTCOME_STATUSES, self::SKIP_STATUSES );
		$row_placeholders = implode( ', ', array_fill( 0, count( $row_statuses ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name escaped with esc_sql; statuses are a fixed list.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT name, from_version, to_version, update_type, update_status, raw, date FROM `{$table_name}` WHERE batch_id = %s AND update_status IN ({$row_placeholders}) ORDER BY id ASC",
				array_merge( array( $batch_id ), $row_statuses )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( empty( $rows ) || ! is_array( $rows ) ) {
			return null;
		}

		$items      = array();
		$successful = 0;
		$failed     = 0;
		$skipped    = 0;
		$date       = '';

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$status = isset( $row['update_status'] ) ? (string) $row['update_status'] : '';
			$raw    = isset( $row['raw'] ) ? (string) $row['raw'] : '';
			$result = self::outcome_result( $status, $raw );
			if ( null === $result ) {
				continue;
			}

			if ( 'success' === $result ) {
				++$successful;
			} elseif ( 'failure' === $result ) {
				++$failed;
			} else {
				++$skipped;
			}

			$items[] = array(
				'name'         => isset( $row['name'] ) ? (string) $row['name'] : '',
				'from_version' => isset( $row['from_version'] ) ? (string) $row['from_version'] : '',
				'to_version'   => isset( $row['to_version'] ) ? (string) $row['to_version'] : '',
				'update_type'  => isset( $row['update_type'] ) ? (string) $row['update_type'] : '',
				'result'       => $result,
			);

			$stored_date = isset( $row['date'] ) ? $row['date'] : '';
			if ( in_array( $result, array( 'success', 'failure' ), true ) && is_string( $stored_date ) && '' !== $stored_date ) {
				$date = $stored_date;
			}
		}

		if ( empty( $items ) ) {
			return null;
		}

		return array(
			'batch_id'   => $batch_id,
			'date'       => $date,
			'successful' => $successful,
			'failed'     => $failed,
			'skipped'    => $skipped,
			'items'      => $items,
		);
	}

	/**
	 * Result label for one row in the latest install batch.
	 *
	 * @param string $status Stored update_status.
	 * @param string $raw    Stored notes, used to tell a version skip from a patch hold.
	 * @return string|null success, failure, skipped, delayed, patches, or null when the row is left out.
	 */
	private static function outcome_result( string $status, string $raw ): ?string {
		if ( in_array( $status, self::SUCCESS_STATUSES, true ) ) {
			return 'success';
		}

		if ( in_array( $status, array( 'failure', 'fatal', 'rollback' ), true ) ) {
			return 'failure';
		}

		if ( 'delayed' === $status ) {
			return 'delayed';
		}

		if ( 'skipped' === $status ) {
			return Functions::skip_result_from_notes( $raw );
		}

		return null;
	}

	/**
	 * Delete all log rows.
	 *
	 * @return bool True when the query succeeds.
	 */
	public static function clear_logs(): bool {
		global $wpdb;

		$table_name = \esc_sql( static::get_table_name() );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name escaped with esc_sql.
		$result = $wpdb->query( "DELETE FROM `{$table_name}`" );

		return false !== $result;
	}

	/**
	 * Delete log rows older than the given number of days.
	 *
	 * @param int $days Retention window in days.
	 * @return bool True when the query succeeds.
	 */
	public static function clear_logs_older_than( int $days ): bool {
		if ( $days < 1 ) {
			return false;
		}

		global $wpdb;

		$table_name = \esc_sql( static::get_table_name() );
		$cutoff     = wp_date( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
		if ( ! is_string( $cutoff ) || '' === $cutoff ) {
			return false;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name escaped with esc_sql.
		$result = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM `{$table_name}` WHERE date < %s",
				$cutoff
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return false !== $result;
	}

	/**
	 * Get log rows for CSV export.
	 *
	 * @param array<string, mixed> $args Export filters.
	 * @return array<int, array<string, mixed>> Log rows.
	 */
	public static function get_logs_for_export( array $args ): array {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'update_offer'  => 'all',
				'update_type'   => 'all',
				'update_status' => 'all',
				'date_from'     => '',
				'date_to'       => '',
			)
		);

		$table_name = \esc_sql( static::get_table_name() );
		$limit      = absint( apply_filters( 'updatebee_export_log_limit', 500 ) );
		if ( $limit < 1 ) {
			$limit = 500;
		}

		$where  = array( '1=1' );
		$values = array();

		$update_offer = is_string( $args['update_offer'] ) ? $args['update_offer'] : 'all';
		if ( in_array( $update_offer, array( 'automatic', 'manual' ), true ) ) {
			$where[]  = 'update_offer = %s';
			$values[] = $update_offer;
		}

		$allowed_types = array( 'core', 'plugin', 'theme', 'translation' );
		$update_type   = $args['update_type'];
		if ( is_array( $update_type ) ) {
			$types = array();
			foreach ( $update_type as $type ) {
				if ( is_string( $type ) && in_array( $type, $allowed_types, true ) ) {
					$types[] = $type;
				}
			}
			$types = array_values( array_unique( $types ) );
			if ( empty( $types ) ) {
				return array();
			}

			$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
			$where[]      = 'update_type IN (' . $placeholders . ')';
			foreach ( $types as $type ) {
				$values[] = $type;
			}
		} elseif ( is_string( $update_type ) && in_array( $update_type, $allowed_types, true ) ) {
			$where[]  = 'update_type = %s';
			$values[] = $update_type;
		}

		$update_status = is_string( $args['update_status'] ) ? $args['update_status'] : 'all';
		if ( in_array( $update_status, array( 'success', 'security', 'failure', 'fatal', 'blocked', 'skipped', 'delayed' ), true ) ) {
			$where[]  = 'update_status = %s';
			$values[] = $update_status;
		}

		$date_from = self::sanitize_export_date( $args['date_from'] );
		if ( '' !== $date_from ) {
			$where[]  = 'date >= %s';
			$values[] = $date_from . ' 00:00:00';
		}

		$date_to = self::sanitize_export_date( $args['date_to'] );
		if ( '' !== $date_to ) {
			$where[]  = 'date <= %s';
			$values[] = $date_to . ' 23:59:59';
		}

		$where_sql = implode( ' AND ', $where );
		$values[]  = $limit;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name escaped; WHERE fragments are allow-listed.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT name, slug, user_id, from_version, to_version, update_offer, update_type, update_status, date FROM `{$table_name}` WHERE {$where_sql} ORDER BY id ASC LIMIT %d",
				...$values
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( empty( $results ) || is_wp_error( $results ) ) {
			return array();
		}

		return $results;
	}

	/**
	 * Sanitize a Y-m-d export date.
	 *
	 * @param mixed $value Submitted date.
	 * @return string Valid Y-m-d date or empty string.
	 */
	private static function sanitize_export_date( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$value = sanitize_text_field( $value );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return '';
		}

		$date = \DateTime::createFromFormat( 'Y-m-d', $value );
		if ( ! $date instanceof \DateTime || $date->format( 'Y-m-d' ) !== $value ) {
			return '';
		}

		return $value;
	}
}
