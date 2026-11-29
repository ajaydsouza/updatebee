<?php
/**
 * Tests for the logs table query helpers.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use UpdateBee\Tables\Table_Logs;

/**
 * Table_Logs test case.
 */
class TableLogsTest extends TestCase {

	/**
	 * Assign a mock wpdb instance for table name resolution.
	 *
	 * @param object $wpdb Mock database object.
	 */
	private function set_mock_wpdb( object $wpdb ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test mock.
		$GLOBALS['wpdb'] = $wpdb;
	}

	/**
	 * Stub WordPress helpers used by Table_Logs queries.
	 */
	private function stub_table_helpers(): void {
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		MonkeyFunctions\when( 'absint' )->alias(
			static function ( $value ) {
				return (int) $value;
			}
		);
		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_parse_args' )->alias(
			static function ( $args, $defaults ) {
				return array_merge( (array) $defaults, (array) $args );
			}
		);
	}

	/**
	 * Create a wpdb mock that records queries.
	 *
	 * @param array<int, array<string, mixed>> $results Query results.
	 * @return object
	 */
	private function create_wpdb_mock( array $results = array() ): object {
		return new class( $results ) {
			/**
			 * Table prefix.
			 *
			 * @var string
			 */
			public $base_prefix = 'wp_';

			/**
			 * Last SQL query.
			 *
			 * @var string
			 */
			public $query_ran = '';

			/**
			 * Query results.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public $results;

			/**
			 * Constructor.
			 *
			 * @param array<int, array<string, mixed>> $results Query results.
			 */
			public function __construct( array $results ) {
				$this->results = $results;
			}

			/**
			 * Mock wpdb prepare.
			 *
			 * @param string $query Query.
			 * @param mixed  ...$args Args.
			 * @return string
			 */
			public function prepare( $query, ...$args ) {
				if ( isset( $args[0] ) && is_array( $args[0] ) && 1 === count( $args ) ) {
					$args = $args[0];
				}

				foreach ( $args as $arg ) {
					if ( is_int( $arg ) ) {
						$query = preg_replace( '/%d/', (string) $arg, $query, 1 );
						continue;
					}

					$query = preg_replace( '/%s/', "'" . $arg . "'", $query, 1 );
				}

				return $query;
			}

			/**
			 * Mock wpdb get_results.
			 *
			 * @param string $query Query.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_results( $query ) {
				$this->query_ran = $query;
				return $this->results;
			}

			/**
			 * Mock wpdb query.
			 *
			 * @param string $query Query.
			 * @return int
			 */
			public function query( $query ) {
				$this->query_ran = $query;
				return 4;
			}
		};
	}

	/**
	 * Test clear_logs issues a delete against the logs table.
	 */
	public function test_clear_logs_deletes_all_rows(): void {
		$this->stub_table_helpers();
		$wpdb = $this->create_wpdb_mock();
		$this->set_mock_wpdb( $wpdb );

		$cleared = Table_Logs::clear_logs();

		$this->assertTrue( $cleared );
		$this->assertStringContainsString( 'DELETE FROM', $wpdb->query_ran );
		$this->assertStringContainsString( Table_Logs::get_table_name(), $wpdb->query_ran );
	}

	/**
	 * Test aged clear deletes rows older than the cutoff.
	 */
	public function test_clear_logs_older_than_deletes_rows_before_cutoff(): void {
		$this->stub_table_helpers();
		$cutoff = '2023-10-14 12:00:00';
		MonkeyFunctions\expect( 'wp_date' )
			->once()
			->with( 'Y-m-d H:i:s', \Mockery::type( 'int' ) )
			->andReturn( $cutoff );

		$wpdb = $this->create_wpdb_mock();
		$this->set_mock_wpdb( $wpdb );

		$cleared = Table_Logs::clear_logs_older_than( 7 );

		$this->assertTrue( $cleared );
		$this->assertStringContainsString( 'DELETE FROM', $wpdb->query_ran );
		$this->assertStringContainsString( Table_Logs::get_table_name(), $wpdb->query_ran );
		$this->assertStringContainsString( "date < '" . $cutoff . "'", $wpdb->query_ran );
	}

	/**
	 * Test aged clear does not query for zero or negative days.
	 */
	public function test_clear_logs_older_than_skips_non_positive_days(): void {
		$this->stub_table_helpers();
		$wpdb = $this->create_wpdb_mock();
		$this->set_mock_wpdb( $wpdb );

		$this->assertFalse( Table_Logs::clear_logs_older_than( 0 ) );
		$this->assertSame( '', $wpdb->query_ran );

		$this->assertFalse( Table_Logs::clear_logs_older_than( -3 ) );
		$this->assertSame( '', $wpdb->query_ran );
	}

	/**
	 * Test export query applies categorical filters and a date range.
	 */
	public function test_get_logs_for_export_applies_filters_and_date_range(): void {
		$this->stub_table_helpers();
		$wpdb = $this->create_wpdb_mock(
			array(
				array(
					'name' => 'Akismet',
				),
			)
		);
		$this->set_mock_wpdb( $wpdb );

		$results = Table_Logs::get_logs_for_export(
			array(
				'update_offer'  => 'automatic',
				'update_type'   => 'plugin',
				'update_status' => 'success',
				'date_from'     => '2026-01-01',
				'date_to'       => '2026-01-31',
			)
		);

		$this->assertCount( 1, $results );
		$this->assertStringContainsString( Table_Logs::get_table_name(), $wpdb->query_ran );
		$this->assertStringContainsString( "update_offer = 'automatic'", $wpdb->query_ran );
		$this->assertStringContainsString( "update_type = 'plugin'", $wpdb->query_ran );
		$this->assertStringContainsString( "update_status = 'success'", $wpdb->query_ran );
		$this->assertStringContainsString( "date >= '2026-01-01 00:00:00'", $wpdb->query_ran );
		$this->assertStringContainsString( "date <= '2026-01-31 23:59:59'", $wpdb->query_ran );
		$this->assertStringContainsString( 'ORDER BY id ASC', $wpdb->query_ran );
		$this->assertStringContainsString( 'LIMIT 500', $wpdb->query_ran );
	}

	/**
	 * Test export query ignores default all filters and invalid dates.
	 */
	public function test_get_logs_for_export_ignores_all_filters_and_invalid_dates(): void {
		$this->stub_table_helpers();
		$wpdb = $this->create_wpdb_mock();
		$this->set_mock_wpdb( $wpdb );

		Table_Logs::get_logs_for_export(
			array(
				'update_offer'  => 'all',
				'update_type'   => 'not-a-type',
				'update_status' => 'all',
				'date_from'     => '01-01-2026',
				'date_to'       => 'invalid',
			)
		);

		$this->assertStringNotContainsString( 'update_offer =', $wpdb->query_ran );
		$this->assertStringNotContainsString( 'update_type =', $wpdb->query_ran );
		$this->assertStringNotContainsString( 'update_status =', $wpdb->query_ran );
		$this->assertStringNotContainsString( 'date >=', $wpdb->query_ran );
		$this->assertStringNotContainsString( 'date <=', $wpdb->query_ran );
	}

	/**
	 * Test export query accepts several update types.
	 */
	public function test_get_logs_for_export_filters_multiple_update_types(): void {
		$this->stub_table_helpers();
		$wpdb = $this->create_wpdb_mock();
		$this->set_mock_wpdb( $wpdb );

		Table_Logs::get_logs_for_export(
			array(
				'update_type' => array( 'plugin', 'theme', 'not-a-type' ),
			)
		);

		$this->assertStringContainsString( "update_type IN ('plugin', 'theme')", $wpdb->query_ran );
	}

	/**
	 * Test an empty type list exports nothing.
	 */
	public function test_get_logs_for_export_empty_type_list_returns_no_rows(): void {
		$this->stub_table_helpers();
		$wpdb = $this->create_wpdb_mock(
			array(
				array(
					'name' => 'Akismet',
				),
			)
		);
		$this->set_mock_wpdb( $wpdb );

		$results = Table_Logs::get_logs_for_export(
			array(
				'update_type' => array(),
			)
		);

		$this->assertSame( array(), $results );
		$this->assertSame( '', $wpdb->query_ran );
	}

	/**
	 * Test paginated logs accept skipped and delayed status filters.
	 */
	public function test_get_logs_paginated_accepts_skipped_and_delayed_status_filters(): void {
		$this->stub_table_helpers();

		$wpdb = new class() {
			/**
			 * Table prefix.
			 *
			 * @var string
			 */
			public $base_prefix = 'wp_';

			/**
			 * Last SQL query.
			 *
			 * @var string
			 */
			public $query_ran = '';

			/**
			 * Mock esc_like.
			 *
			 * @param string $text Text.
			 * @return string
			 */
			public function esc_like( $text ) {
				return $text;
			}

			/**
			 * Mock prepare.
			 *
			 * @param string $query Query.
			 * @param mixed  ...$args Args.
			 * @return string
			 */
			public function prepare( $query, ...$args ) {
				if ( isset( $args[0] ) && is_array( $args[0] ) && 1 === count( $args ) ) {
					$args = $args[0];
				}

				foreach ( $args as $arg ) {
					if ( is_int( $arg ) ) {
						$query = preg_replace( '/%d/', (string) $arg, $query, 1 );
						continue;
					}

					$query = preg_replace( '/%s/', "'" . $arg . "'", $query, 1 );
				}

				return $query;
			}

			/**
			 * Mock get_var.
			 *
			 * @param string $query Query.
			 * @return int
			 */
			public function get_var( $query ) {
				$this->query_ran = $query;
				return 0;
			}

			/**
			 * Mock get_results.
			 *
			 * @param string $query Query.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_results( $query ) {
				$this->query_ran = $query;
				return array();
			}
		};

		$this->set_mock_wpdb( $wpdb );

		Table_Logs::get_logs_paginated(
			array(
				'filters' => array(
					'update_status' => 'skipped',
				),
			)
		);

		$this->assertStringContainsString( "update_status = 'skipped'", $wpdb->query_ran );

		Table_Logs::get_logs_paginated(
			array(
				'filters' => array(
					'update_status' => 'delayed',
				),
			)
		);

		$this->assertStringContainsString( "update_status = 'delayed'", $wpdb->query_ran );
	}

	/**
	 * A valid batch id narrows the page, and an invalid id does not.
	 */
	public function test_get_logs_paginated_filters_by_a_valid_batch_id(): void {
		$this->stub_table_helpers();
		MonkeyFunctions\when( 'wp_is_uuid' )->alias(
			static function ( $value, $version = null ) {
				unset( $version );

				return is_string( $value ) && (bool) preg_match(
					'/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
					$value
				);
			}
		);

		$wpdb = new class() {
			/**
			 * Table prefix.
			 *
			 * @var string
			 */
			public $base_prefix = 'wp_';

			/**
			 * Last SQL query.
			 *
			 * @var string
			 */
			public $query_ran = '';

			/**
			 * Mock prepare.
			 *
			 * @param string $query Query.
			 * @param mixed  ...$args Args.
			 * @return string
			 */
			public function prepare( $query, ...$args ) {
				if ( isset( $args[0] ) && is_array( $args[0] ) && 1 === count( $args ) ) {
					$args = $args[0];
				}

				foreach ( $args as $arg ) {
					if ( is_int( $arg ) ) {
						$query = preg_replace( '/%d/', (string) $arg, $query, 1 );
						continue;
					}

					$query = preg_replace( '/%s/', "'" . $arg . "'", $query, 1 );
				}

				return $query;
			}

			/**
			 * Mock get_var.
			 *
			 * @param string $query Query.
			 * @return int
			 */
			public function get_var( $query ) {
				$this->query_ran = $query;
				return 0;
			}

			/**
			 * Mock get_results.
			 *
			 * @param string $query Query.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_results( $query ) {
				$this->query_ran = $query;
				return array();
			}
		};

		$this->set_mock_wpdb( $wpdb );

		$batch_id = '11111111-1111-4111-8111-111111111111';
		Table_Logs::get_logs_paginated(
			array(
				'batch_id' => $batch_id,
			)
		);

		$this->assertStringContainsString( "batch_id = '" . $batch_id . "'", $wpdb->query_ran );

		Table_Logs::get_logs_paginated(
			array(
				'batch_id' => 'not-a-uuid',
			)
		);

		$this->assertStringNotContainsString( 'batch_id =', $wpdb->query_ran );
	}

	/**
	 * Paginated logs and exports accept the security status filter.
	 */
	public function test_log_queries_accept_security_status_filter(): void {
		$this->stub_table_helpers();

		$wpdb = new class() {
			/**
			 * Table prefix.
			 *
			 * @var string
			 */
			public $base_prefix = 'wp_';

			/**
			 * Last SQL query.
			 *
			 * @var string
			 */
			public $query_ran = '';

			/**
			 * Mock esc_like.
			 *
			 * @param string $text Text.
			 * @return string
			 */
			public function esc_like( $text ) {
				return $text;
			}

			/**
			 * Mock prepare.
			 *
			 * @param string $query Query.
			 * @param mixed  ...$args Args.
			 * @return string
			 */
			public function prepare( $query, ...$args ) {
				return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
			}

			/**
			 * Mock get_var.
			 *
			 * @param string $query Query.
			 * @return int
			 */
			public function get_var( $query ) {
				$this->query_ran = $query;
				return 0;
			}

			/**
			 * Mock get_results.
			 *
			 * @param string $query Query.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_results( $query ) {
				$this->query_ran = $query;
				return array();
			}
		};

		$this->set_mock_wpdb( $wpdb );

		Table_Logs::get_logs_paginated(
			array(
				'filters' => array(
					'update_status' => 'security',
				),
			)
		);

		$this->assertStringContainsString( "update_status = 'security'", $wpdb->query_ran );

		Table_Logs::get_logs_for_export(
			array(
				'update_status' => 'security',
			)
		);

		$this->assertStringContainsString( "update_status = 'security'", $wpdb->query_ran );
	}

	/**
	 * The logs schema stores a nullable, non-unique batch ID.
	 */
	public function test_schema_includes_nullable_batch_id_index(): void {
		$wpdb = new class() {
			/**
			 * Table prefix.
			 *
			 * @var string
			 */
			public $base_prefix = 'wp_';

			/**
			 * Mock charset clause.
			 *
			 * @return string
			 */
			public function get_charset_collate() {
				return 'DEFAULT CHARSET=utf8mb4';
			}
		};
		$this->set_mock_wpdb( $wpdb );

		$method = new \ReflectionMethod( Table_Logs::class, 'get_table_schema' );
		$method->setAccessible( true );
		$schema = $method->invoke( null );

		$this->assertSame( '1.3.0', Table_Logs::get_table_version() );
		$this->assertStringContainsString( 'installed_version VARCHAR(255) NULL', $schema );
		$this->assertIsString( $schema );
		$this->assertStringContainsString( 'batch_id CHAR(36) NULL', $schema );
		$this->assertStringContainsString( "\nKEY batch_id (batch_id)", $schema );
		$this->assertStringNotContainsString( 'UNIQUE KEY batch_id', $schema );
	}

	/**
	 * The latest install batch ignores a newer batch that only skipped or delayed updates.
	 */
	public function test_latest_outcome_batch_skips_a_newer_skipped_only_batch(): void {
		$this->stub_table_helpers();
		MonkeyFunctions\when( 'wp_is_uuid' )->alias(
			static function ( $value, $version = null ) {
				unset( $version );

				return is_string( $value ) && (bool) preg_match(
					'/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
					$value
				);
			}
		);

		$outcome = '11111111-1111-4111-8111-111111111111';
		$skipped = '22222222-2222-4222-8222-222222222222';
		$wpdb    = new class( $outcome, $skipped ) {
			/**
			 * Table prefix.
			 *
			 * @var string
			 */
			public $base_prefix = 'wp_';

			/**
			 * Queries sent to the database.
			 *
			 * @var array<int, string>
			 */
			public $queries = array();

			/**
			 * Batch that contains an install outcome.
			 *
			 * @var string
			 */
			private $outcome;

			/**
			 * Newer batch that never installed anything.
			 *
			 * @var string
			 */
			private $skipped;

			/**
			 * Constructor.
			 *
			 * @param string $outcome Outcome batch ID.
			 * @param string $skipped Skipped batch ID.
			 */
			public function __construct( string $outcome, string $skipped ) {
				$this->outcome = $outcome;
				$this->skipped = $skipped;
			}

			/**
			 * Mock wpdb prepare.
			 *
			 * @param string $query Query.
			 * @param mixed  ...$args Args.
			 * @return string
			 */
			public function prepare( $query, ...$args ) {
				if ( isset( $args[0] ) && is_array( $args[0] ) && 1 === count( $args ) ) {
					$args = $args[0];
				}

				foreach ( $args as $arg ) {
					if ( is_int( $arg ) ) {
						$query = preg_replace( '/%d/', (string) $arg, $query, 1 );
						continue;
					}

					$query = preg_replace( '/%s/', "'" . $arg . "'", $query, 1 );
				}

				return $query;
			}

			/**
			 * Return the outcome batch only when the query asks for install statuses.
			 *
			 * @param string $query Query.
			 * @return string
			 */
			public function get_var( $query ) {
				$this->queries[] = $query;
				foreach ( array( 'success', 'security', 'failure', 'fatal', 'rollback' ) as $status ) {
					if ( ! str_contains( $query, "'" . $status . "'" ) ) {
						return $this->skipped;
					}
				}

				return $this->outcome;
			}

			/**
			 * Return outcome rows only for the outcome batch.
			 *
			 * @param string $query Query.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_results( $query ) {
				$this->queries[] = $query;
				if ( ! str_contains( $query, "'" . $this->outcome . "'" ) ) {
					return array(
						array(
							'name'          => 'Skipped Plugin',
							'from_version'  => '1.0.0',
							'to_version'    => '1.1.0',
							'update_type'   => 'plugin',
							'update_status' => 'skipped',
							'date'          => '2026-11-28 04:30:00',
						),
					);
				}

				return array(
					array(
						'name'          => 'Hello Dolly',
						'from_version'  => '1.0.0',
						'to_version'    => '1.1.0',
						'update_type'   => 'plugin',
						'update_status' => 'success',
						'date'          => '2026-11-28 03:15:00',
					),
					array(
						'name'          => 'Akismet',
						'from_version'  => '5.0',
						'to_version'    => '5.1',
						'update_type'   => 'plugin',
						'update_status' => 'failure',
						'date'          => '2026-11-28 03:16:00',
					),
					array(
						'name'          => 'WordPress',
						'from_version'  => '6.7',
						'to_version'    => '6.7.1',
						'update_type'   => 'core',
						'update_status' => 'security',
						'date'          => '2026-11-28 03:17:00',
					),
					array(
						'name'          => 'Patch Plugin',
						'from_version'  => '3.0.0',
						'to_version'    => '4.0.0',
						'update_type'   => 'plugin',
						'update_status' => 'skipped',
						'raw'           => '',
						'date'          => '2026-11-28 03:18:00',
					),
					array(
						'name'          => 'Version Plugin',
						'from_version'  => '1.0.0',
						'to_version'    => '1.2.0',
						'update_type'   => 'plugin',
						'update_status' => 'skipped',
						'raw'           => "updatebee-reason:version\nThis version was skipped.",
						'date'          => '2026-11-28 03:19:00',
					),
					array(
						'name'          => 'Waiting Plugin',
						'from_version'  => '2.0.0',
						'to_version'    => '2.1.0',
						'update_type'   => 'plugin',
						'update_status' => 'delayed',
						'raw'           => '',
						'date'          => '2026-11-28 04:00:00',
					),
				);
			}
		};
		$this->set_mock_wpdb( $wpdb );

		$batch = Table_Logs::get_latest_outcome_batch();

		$this->assertIsArray( $batch );
		$this->assertSame( $outcome, $batch['batch_id'] );
		$this->assertSame( '2026-11-28 03:17:00', $batch['date'] );
		$this->assertSame( 2, $batch['successful'] );
		$this->assertSame( 1, $batch['failed'] );
		$this->assertSame( 3, $batch['skipped'] );
		$this->assertSame(
			array( 'Hello Dolly', 'Akismet', 'WordPress', 'Patch Plugin', 'Version Plugin', 'Waiting Plugin' ),
			array_column( $batch['items'], 'name' )
		);
		$this->assertSame(
			array( 'success', 'failure', 'success', 'patches', 'skipped', 'delayed' ),
			array_column( $batch['items'], 'result' )
		);
		$this->assertStringContainsString( 'ORDER BY id DESC LIMIT 1', $wpdb->queries[0] );
		$this->assertStringNotContainsString( $skipped, $wpdb->queries[0] );
		$this->assertStringContainsString( "batch_id = '" . $outcome . "'", $wpdb->queries[1] );
		$this->assertStringContainsString( 'ORDER BY id ASC', $wpdb->queries[1] );
	}
}
