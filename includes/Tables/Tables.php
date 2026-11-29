<?php
/**
 * Abstract class for Todoist tables.
 *
 * @package GFHeyTodos
 */

namespace UpdateBee\Tables;

/**
 * Do not load directly.
 */
if ( ! defined( 'ABSPATH' ) ) {
	die();
}

/**
 * Abstract class for Todoist tables.
 *
 * @package GF_Todoist_Tables
 */
abstract class Tables {

	/**
	 * Table name.
	 *
	 * @var string
	 */
	protected static $table_name = '';

	/**
	 * Table Version.
	 *
	 * @var string|int
	 */
	protected static $table_version = -1;

	/**
	 * Table columns and their schema.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	protected static $columns = array();

	/**
	 * Variable to hold all the registered tables.
	 *
	 * @var array<int, Tables> Holds all the table instances.
	 */
	protected static $tables = array();

	/**
	 * Register the table.
	 *
	 * @param class-string<Tables> $class_instance The class to register.
	 *
	 * @return Tables|class-string<Tables> The registered table, or the class name when it was already stored.
	 */
	public static function register_table( $class_instance ) {

		if ( in_array( $class_instance, static::$tables, true ) ) {
			return $class_instance;
		}

		$instance = $class_instance::get_instance();

		static::$tables[] = $instance;
		return $instance;
	}

	/**
	 * Returns the table instance.
	 *
	 * @return static
	 */
	abstract public static function get_instance();

	/**
	 * Initialize the tables.
	 *
	 * @return array<int, Tables>
	 */
	public static function init_tables(): array {
		foreach ( static::$tables as $table ) {

			// Init the table.
			if ( is_callable( array( $table, 'init' ) ) ) {
				call_user_func( array( $table, 'init' ) );
			}
		}

		return self::$tables;
	}

	/**
	 * Get the registered tables.
	 *
	 * @return array<int, Tables>
	 */
	public static function get_tables() {
		$tables = array();
		foreach ( static::$tables as $table ) {
			$tables[ spl_object_id( $table ) ] = $table;
		}

		return array_values( $tables );
	}

	/**
	 * Create the table schema from columns.
	 *
	 * @return string
	 */
	protected static function get_table_schema() {
		global $wpdb;
		$charset_collate = $wpdb->get_charset_collate();
		$table_name      = $wpdb->base_prefix . static::$table_name;

		$schema = "CREATE TABLE $table_name (";

		// Add column definitions.
		foreach ( static::$columns as $column_name => $definition ) {
			$schema .= "\n$column_name {$definition['schema']},";
		}

		// Add primary key.
		$primary_keys = array_filter(
			static::$columns,
			function ( $column ) {
				return isset( $column['primary_key'] ) && $column['primary_key'];
			}
		);

		if ( ! empty( $primary_keys ) ) {
			$primary_key_columns = array_keys( $primary_keys );
			$schema             .= "\nPRIMARY KEY  (" . implode( ',', $primary_key_columns ) . ')';
		}

		// Non-unique keys share a value across rows. dbDelta expects KEY, not INDEX.
		$indexes = array_filter(
			static::$columns,
			function ( $column ) {
				return ! empty( $column['index'] ) && empty( $column['primary_key'] );
			}
		);

		// The column list already ends with a comma. A primary key does not, so the
		// first KEY needs a comma only when that primary key line is present.
		$index_prefix = ! empty( $primary_keys ) ? ',' : '';
		foreach ( array_keys( $indexes ) as $index_name ) {
			$schema      .= "{$index_prefix}\nKEY {$index_name} ({$index_name})";
			$index_prefix = ',';
		}

		$schema .= "\n) $charset_collate;";

		return $schema;
	}

	/**
	 * Create the table.
	 *
	 * @return bool|\WP_Error True if the table was created, false otherwise.
	 */
	protected static function create_table() {
		$slug           = static::get_storage_slug();
		$version_option = 'updatebee_' . $slug . '_version';
		$schema_option  = 'updatebee_' . $slug . '_schema';

		$schema      = static::get_table_schema();
		$schema_hash = md5( $schema );

		// The stored version can sit ahead of the real schema when columns change without a
		// version bump, so the schema itself is fingerprinted and checked alongside the version.
		$version            = get_option( $version_option, 0 );
		$is_current_version = version_compare( (string) $version, (string) static::$table_version, '>=' );
		$is_current_schema  = ( get_option( $schema_option, '' ) === $schema_hash );

		if ( $is_current_version && $is_current_schema ) {
			return false;
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $schema );

		// An empty dbDelta result only means there was nothing to change, so the table itself
		// is checked to decide whether the migration succeeded.
		if ( ! static::table_exists() ) {
			return new \WP_Error( 'table_creation_failed', __( 'Table creation failed.', 'updatebee' ) );
		}

		update_option( $version_option, static::$table_version );
		update_option( $schema_option, $schema_hash );

		return true;
	}

	/**
	 * Check whether the table exists in the database.
	 *
	 * @return boolean True when the table exists.
	 */
	protected static function table_exists() {
		global $wpdb;

		if ( ! is_object( $wpdb ) ) {
			return false;
		}

		$table_name = static::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema lookup for a known table name.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_name ) ) );

		return $found === $table_name;
	}

	/**
	 * Slug that follows the updatebee_ prefix on this table.
	 *
	 * @return string Storage slug such as plugins, themes, or logs.
	 */
	protected static function get_storage_slug() {
		$prefix = 'updatebee_';
		$name   = (string) static::$table_name;

		if ( str_starts_with( $name, $prefix ) ) {
			return substr( $name, strlen( $prefix ) );
		}

		return $name;
	}

	/**
	 * Check if table needs update.
	 *
	 * @return boolean
	 */
	public static function needs_update() {
		$slug            = static::get_storage_slug();
		$version_option  = 'updatebee_' . $slug . '_version';
		$schema_option   = 'updatebee_' . $slug . '_schema';
		$current_version = get_option( $version_option, 0 );

		if ( version_compare( (string) $current_version, (string) static::$table_version, '<' ) ) {
			return true;
		}

		return get_option( $schema_option, '' ) !== md5( static::get_table_schema() );
	}

	/**
	 * Get the table name With the WPDB prefix.
	 *
	 * @param boolean $with_prefix Whether to include the WPDB prefix.
	 *
	 * @return string
	 */
	public static function get_table_name( $with_prefix = true ) {
		global $wpdb;
		return $with_prefix ? $wpdb->base_prefix . static::$table_name : static::$table_name;
	}

	/**
	 * Drop the table.
	 *
	 * @return bool|\WP_Error True if the table was dropped, false otherwise.
	 */
	public static function drop_table() {
		global $wpdb;
		// Initialize the database connection.
		$table_name = \esc_sql( static::get_table_name( true ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dropping a plugin-owned table; name escaped with esc_sql.
		$result = $wpdb->query( "DROP TABLE IF EXISTS `{$table_name}`" );

		// Remove the version and schema fingerprint options.
		$slug = static::get_storage_slug();
		delete_option( 'updatebee_' . $slug . '_version' );
		delete_option( 'updatebee_' . $slug . '_schema' );
		return $result;
	}

	/**
	 * Get the table version.
	 *
	 * @return string|int
	 */
	public static function get_table_version() {
		return static::$table_version;
	}

	/**
	 * Placeholder for table initialization.
	 */
	abstract protected function init(): void;

	/**
	 * Get the count of projects.
	 *
	 * @return int
	 */
	public static function get_count() {
		global $wpdb;
		$table_name = \esc_sql( static::get_table_name() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table; name escaped with esc_sql.
		$count = $wpdb->get_var( "SELECT COUNT(*) FROM `{$table_name}`" );

		if ( is_wp_error( $count ) || ! is_numeric( $count ) ) {
			return 0;
		}

		return absint( $count );
	}

	/**
	 * Batch insert records into the table.
	 *
	 * @param array<int, array<string, mixed>> $records Array of records to insert.
	 * @return bool|\WP_Error True on success, WP_Error on failure.
	 */
	protected static function batch_insert( $records ) {
		global $wpdb;

		if ( empty( $records ) ) {
			return new \WP_Error( 'no_records', __( 'No records to insert.', 'updatebee' ) );
		}

		$table_name = \esc_sql( static::get_table_name() );

		// Remove ID from columns, as we don't need it for the insert.
		$columns = array_keys( static::$columns );
		$columns = array_diff( $columns, array( 'id' ) );

		$values = array();
		$chunks = array_chunk( $records, 50 ); // Process in chunks of 100 records.

		foreach ( $chunks as $chunk ) {
			$placeholders = array();
			$data         = array();

			foreach ( $chunk as $record ) {
				$row_placeholders = array();

				foreach ( $columns as $index => $column_name ) {
					$column = static::$columns[ $column_name ];

					// If column is mapped to a different column, use that instead.
					if ( isset( $column['mapped_column'] ) ) {
						$column_name = $column['mapped_column'];
					}

					// Get the column from the record.
					$column_value = isset( $record[ $column_name ] ) ? $record[ $column_name ] : null;

					// Apply sanitization if defined.
					if ( isset( $column['sanitize'] ) && is_callable( $column['sanitize'] ) ) {
						$column_value = call_user_func( $column['sanitize'], $column_value );
					}

					$data[]             = $column_value;
					$row_placeholders[] = $column['prepare_symbol'];
				}

				$placeholders[] = '(' . implode( ', ', $row_placeholders ) . ')';
			}

			$sql = sprintf(
				'INSERT INTO %s (`%s`) VALUES %s',
				$table_name,
				implode( '`, `', $columns ),
				implode( ', ', $placeholders )
			);

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query is prepared; table name escaped with esc_sql.
			$result = $wpdb->query( $wpdb->prepare( $sql, $data ) );

			if ( 0 === $result || false === $result ) {

				return new \WP_Error( 'insert_failed', __( 'Failed to insert records.', 'updatebee' ) );
			}
		}

		return true;
	}

	/**
	 * Batch update records in the table.
	 *
	 * @param array<int, array<string, mixed>> $records Array of records to update.
	 * @return bool|\WP_Error True on success, WP_Error on failure.
	 */
	protected static function batch_update( $records ) {
		global $wpdb;

		if ( empty( $records ) ) {
			return new \WP_Error( 'no_records', __( 'No records to update.', 'updatebee' ) );
		}

		$table_name = \esc_sql( static::get_table_name() );
		$columns    = array_keys( static::$columns );
		$columns    = array_diff( $columns, array( 'id' ) );
		$chunks     = array_chunk( $records, 50 ); // Process in chunks of 50 records.

		foreach ( $chunks as $chunk ) {
			$cases = array();
			$data  = array();
			$ids   = array();

			foreach ( $chunk as $record ) {
				if ( ! isset( $record['id'] ) ) {
					continue;
				}

				$ids[] = absint( $record['id'] );
				foreach ( $columns as $column_name ) {
					$column = static::$columns[ $column_name ];

					// If column is mapped to a different column, use that instead.
					if ( isset( $column['mapped_column'] ) ) {
						$column_name = $column['mapped_column'];
					}

					// Get the column value from the record.
					$column_value = isset( $record[ $column_name ] ) ? $record[ $column_name ] : null;

					// Apply sanitization if defined.
					if ( isset( $column['sanitize'] ) && is_callable( $column['sanitize'] ) ) {
						$column_value = call_user_func( $column['sanitize'], $column_value );
					}

					$data[]                  = $column_value;
					$cases[ $column_name ][] = sprintf( 'WHEN id = %d THEN %s', $record['id'], $column['prepare_symbol'] );
				}
			}

			if ( empty( $ids ) ) {
				continue;
			}

			// Construct the CASE statements for each column.
			$set_clauses = array();
			foreach ( $cases as $column => $when_clauses ) {
				$set_clauses[] = sprintf(
					'`%s` = (CASE %s END)',
					$column,
					implode( ' ', $when_clauses )
				);
			}

			$sql = sprintf(
				'UPDATE %s SET %s WHERE id IN (%s)',
				$table_name,
				implode( ', ', $set_clauses ),
				implode( ',', $ids )
			);

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query is prepared; table name escaped with esc_sql.
			$result = $wpdb->query( $wpdb->prepare( $sql, $data ) );

			if ( false === $result ) {
				return new \WP_Error( 'update_failed', __( 'Failed to update records.', 'updatebee' ) );
			}
		}

		return true;
	}

	/**
	 * Batch delete records from the table.
	 *
	 * @param array<int, array<string, mixed>> $records Array of records to delete.
	 * @return bool|\WP_Error True on success, WP_Error on failure.
	 */
	protected static function batch_delete( $records ) {
		global $wpdb;

		if ( empty( $records ) ) {
			return new \WP_Error( 'no_records', __( 'No records to delete.', 'updatebee' ) );
		}

		$table_name = \esc_sql( static::get_table_name() );
		$chunks     = array_chunk( $records, 50 ); // Process in chunks of 50 records.

		foreach ( $chunks as $chunk ) {
			$ids = array_map(
				function ( $record ) {
					return absint( $record['id'] );
				},
				array_filter(
					$chunk,
					function ( $record ) {
						return isset( $record['id'] );
					}
				)
			);

			if ( empty( $ids ) ) {
				continue;
			}

			$id_list = implode( ',', $ids );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- IDs are absint; table name escaped with esc_sql.
			$result = $wpdb->query( "DELETE FROM `{$table_name}` WHERE id IN ({$id_list})" );

			if ( false === $result ) {
				return new \WP_Error( 'delete_failed', __( 'Failed to delete records.', 'updatebee' ) );
			}
		}

		return true;
	}

	/**
	 * Get a project by a specific column value.
	 *
	 * @param string $column Column name.
	 * @param mixed  $value  Value to search for.
	 * @return array<string, mixed>|false Project data or false if not found.
	 */
	protected static function get_by( $column, $value ) {
		global $wpdb;

		// Verify column exists.
		if ( ! isset( static::$columns[ $column ] ) ) {
			return false;
		}

		$column_def  = static::$columns[ $column ];
		$table_name  = \esc_sql( static::get_table_name() );
		$placeholder = isset( $column_def['prepare_symbol'] ) ? (string) $column_def['prepare_symbol'] : '%s';

		// Sanitize the value using the column's sanitize callback.
		if ( is_callable( $column_def['sanitize'] ) ) {
			$value = call_user_func( $column_def['sanitize'], $value );
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table/column names are escaped or allow-listed; value is prepared.
		if ( '%d' === $placeholder ) {
			$result = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM `{$table_name}` WHERE `{$column}` = %d LIMIT 1",
					$value
				),
				ARRAY_A
			);
		} else {
			$result = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM `{$table_name}` WHERE `{$column}` = %s LIMIT 1",
					$value
				),
				ARRAY_A
			);
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return $result ? $result : false;
	}

	/**
	 * Drop all the tables.
	 */
	public static function drop_tables(): void {
		foreach ( self::$tables as $table ) {
			$table::drop_table();
		}
	}

	/**
	 * Get all records from the table.
	 *
	 * @return array<int, array<string, mixed>> Array of records.
	 */
	protected static function get_all() {
		global $wpdb;

		$table_name = \esc_sql( self::get_table_name() );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table; name escaped with esc_sql.
		$results = $wpdb->get_results( "SELECT * FROM `{$table_name}`", ARRAY_A );

		if ( empty( $results ) || is_wp_error( $results ) ) {
			return array();
		}

		return $results;
	}
}
