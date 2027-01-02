<?php
/**
 * Tests that a failed Pinecone query is logged and never looks like a real empty answer.
 *
 * @package AISemanticInternalLinks
 */

namespace ILSEJ\Tests\Unit;

use Brain\Monkey\Functions;
use ILSEJ_Core;

/**
 * HTTP errors from the single, by-ID and parallel Pinecone queries.
 *
 * @covers ::ilsej_pinecone_query
 * @covers ::ilsej_pinecone_query_by_id
 * @covers ::ilsej_pinecone_query_parallel
 * @covers ::ilsej_get_related_posts
 */
class PineconeQueryFailureTest extends TestCase {

	/**
	 * Pinecone key in the settings: no known key prefix, so only masking the
	 * exact value can hide it.
	 */
	private const KEY = 'not-a-real-key';

	/**
	 * Response that wp_remote_post() returns.
	 *
	 * @var mixed
	 */
	private $response;

	/**
	 * Transients written: key => [value, lifetime in seconds].
	 *
	 * @var array<string, array{0: mixed, 1: int}>
	 */
	private $transients = [];

	/**
	 * Temporary PHP error log, so a test can read the lines written.
	 *
	 * @var string
	 */
	private $log_file = '';

	/**
	 * PHP's error_log setting before this test.
	 *
	 * @var string
	 */
	private $previous_log = '';

	/**
	 * Set up settings, HTTP and transient stubs, and a temporary log.
	 *
	 * @return void
	 */
	protected function set_up(): void {
		parent::set_up();

		if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
			define( 'MINUTE_IN_SECONDS', 60 );
		}
		if ( ! defined( 'WEEK_IN_SECONDS' ) ) {
			define( 'WEEK_IN_SECONDS', 604800 );
		}

		self::set_private_property(
			ILSEJ_Core::class,
			'settings_cache',
			[
				'pinecone_host'    => 'index.example.com',
				'pinecone_api_key' => self::KEY,
			]
		);

		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'is_wp_error' )->alias(
			static function ( $thing ) {
				return is_object( $thing ) && method_exists( $thing, 'get_error_message' );
			}
		);
		Functions\when( 'wp_remote_post' )->alias(
			function () {
				return $this->response;
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $response ) {
				return $response['status'];
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $response ) {
				return $response['body'];
			}
		);

		$this->transients = [];
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value, $lifetime ) {
				$this->transients[ $key ] = [ $value, $lifetime ];
				return true;
			}
		);

		$this->log_file     = (string) tempnam( sys_get_temp_dir(), 'ilsej' );
		$this->previous_log = (string) ini_set( 'error_log', $this->log_file ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- capture this test's log lines.
	}

	/**
	 * Clear the settings cache and remove the temporary log.
	 *
	 * @return void
	 */
	protected function tear_down(): void {
		ini_set( 'error_log', $this->previous_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restore the setting.
		unlink( $this->log_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- no WordPress in unit tests.
		self::set_private_property( ILSEJ_Core::class, 'settings_cache', null );
		unset( $GLOBALS['ilsej_perf_data'] );
		parent::tear_down();
	}

	/**
	 * The lines logged so far.
	 *
	 * @return string
	 */
	private function log_contents(): string {
		return (string) file_get_contents( $this->log_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local temp file.
	}

	/**
	 * A rejected key, a rate limit and a server error each return no matches and
	 * log the status, with the key masked.
	 *
	 * @return void
	 */
	public function test_single_queries_log_http_errors(): void {
		foreach ( [ 401, 429, 503 ] as $status ) {
			$this->response = [
				'status' => $status,
				'body'   => 'Rejected key ' . self::KEY,
			];

			$this->assertSame( [], ilsej_pinecone_query( [ 0.1 ] ) );
			$this->assertSame( [], ilsej_pinecone_query_by_id( '7' ) );

			$log = $this->log_contents();
			$this->assertStringContainsString( 'ILSEJ Pinecone query error: HTTP ' . $status . ': Rejected key [redacted]', $log );
			$this->assertStringContainsString( 'ILSEJ Pinecone query-by-id error: HTTP ' . $status . ': Rejected key [redacted]', $log );
			$this->assertStringNotContainsString( self::KEY, $log );
		}
	}

	/**
	 * A connection error is logged with the key masked.
	 *
	 * @return void
	 */
	public function test_single_queries_redact_connection_errors(): void {
		$this->response = new class( 'Could not connect with ' . self::KEY ) {
			/**
			 * Error text.
			 *
			 * @var string
			 */
			private $message;

			/**
			 * Store the error text.
			 *
			 * @param string $message Error text.
			 */
			public function __construct( string $message ) {
				$this->message = $message;
			}

			/**
			 * Stub error message.
			 *
			 * @return string
			 */
			public function get_error_message(): string {
				return $this->message;
			}
		};

		$this->assertSame( [], ilsej_pinecone_query( [ 0.1 ] ) );
		$this->assertSame( [], ilsej_pinecone_query_by_id( '7' ) );

		$log = $this->log_contents();
		$this->assertStringContainsString( 'ILSEJ Pinecone query error: Could not connect with [redacted]', $log );
		$this->assertStringContainsString( 'ILSEJ Pinecone query-by-id error: Could not connect with [redacted]', $log );
		$this->assertStringNotContainsString( self::KEY, $log );
	}

	/**
	 * A real empty answer is not a failure: nothing is logged.
	 *
	 * @return void
	 */
	public function test_empty_answer_is_not_logged(): void {
		$this->response = [
			'status' => 200,
			'body'   => '{"matches":[]}',
		];

		$this->assertSame( [], ilsej_pinecone_query( [ 0.1 ] ) );
		$this->assertSame( [], ilsej_pinecone_query_by_id( '7' ) );
		$this->assertSame( '', $this->log_contents() );
	}

	/**
	 * After a failed query no page asks for related posts for five minutes, and
	 * the failure is not kept as the answer of that post.
	 *
	 * @return void
	 */
	public function test_failed_query_pauses_related_posts_on_the_whole_site(): void {
		$this->response = [
			'status' => 429,
			'body'   => 'Too many requests',
		];

		$this->assertSame( [], ilsej_get_related_posts( 7 ) );
		$this->assertSame( [ 'ilsej_related_pause' => [ 1, 5 * MINUTE_IN_SECONDS ] ], $this->transients );
		$this->assertStringContainsString( 'HTTP 429', $this->log_contents() );

		Functions\when( 'get_transient' )->alias( static fn( $name ) => 'ilsej_related_pause' === $name ? 1 : false );
		Functions\expect( 'wp_remote_post' )->never();
		$this->assertSame( [], ilsej_get_related_posts( 8 ) );
	}

	/**
	 * A page view waits for Pinecone for three seconds at most.
	 *
	 * @return void
	 */
	public function test_related_posts_wait_three_seconds(): void {
		$timeout = 0;
		Functions\when( 'wp_remote_post' )->alias(
			static function ( $url, $args ) use ( &$timeout ) {
				$timeout = $args['timeout'];
				return [
					'status' => 200,
					'body'   => '{"matches":[]}',
				];
			}
		);

		ilsej_get_related_posts( 7 );
		$this->assertSame( 3, $timeout );
		$this->assertSame( [ [], 15 * MINUTE_IN_SECONDS ], $this->transients['ilsej_related_7_post'] );
	}

	/**
	 * A cached list leaves out posts that are gone, unpublished or behind a password by now.
	 *
	 * @return void
	 */
	public function test_cached_related_posts_leave_out_what_cannot_be_read(): void {
		$posts = [
			1 => (object) [ 'post_status' => 'publish' ],
			2 => (object) [ 'post_status' => 'draft' ],
			3 => (object) [
				'post_status'   => 'publish',
				'post_password' => 'secret',
			],
		];
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'get_post' )->alias( static fn( $id ) => $posts[ $id ] ?? null );
		Functions\when( 'get_transient' )->justReturn(
			array_map(
				static fn( $id ) => [
					'id'    => $id,
					'score' => 0.9,
				],
				[ 4, 3, 2, 1 ]
			)
		);

		$this->assertSame( [ 1 ], array_column( ilsej_get_related_posts( 7 ), 'id' ) );
	}

	/**
	 * A write that fails carries the HTTP status, also when the body is no JSON.
	 *
	 * @return void
	 */
	public function test_failed_write_carries_the_status(): void {
		$this->response = [
			'status' => 503,
			'body'   => '<html>Service Unavailable ' . self::KEY . '</html>',
		];
		$vector         = [
			'id'       => '1',
			'values'   => [ 0.1 ],
			'metadata' => [],
		];
		foreach ( [
			static fn() => ilsej_pinecone_upsert( '1', [ 0.1 ], [], self::KEY, 'index.example.com' ),
			static fn() => ilsej_pinecone_upsert_batch( [ $vector ], self::KEY, 'index.example.com' ),
		] as $write ) {
			try {
				$write();
				$this->fail( 'A 503 must throw.' );
			} catch ( \Exception $e ) {
				$this->assertSame( 503, $e->getCode() );
				$this->assertStringNotContainsString( self::KEY, $e->getMessage() );
			}
		}
	}

	/**
	 * Failed queries in a parallel batch keep their position as empty results,
	 * are logged in one line, with the key masked, and are flagged for the editor.
	 *
	 * @return void
	 */
	public function test_parallel_query_logs_failures_once_and_keeps_order(): void {
		$match = [
			'id'    => '9',
			'score' => 0.9,
		];

		$requests = \Mockery::mock( 'alias:WpOrg\Requests\Requests' );
		$requests->shouldReceive( 'request_multiple' )->once()->andReturn(
			[
				(object) [
					'status_code' => 429,
					'body'        => 'Too many requests for ' . self::KEY,
				],
				(object) [
					'status_code' => 200,
					'body'        => wp_json_encode( [ 'matches' => [ $match ] ] ),
				],
				new \Exception( 'Timed out with ' . self::KEY ),
			]
		);

		$GLOBALS['ilsej_perf_data'] = [
			'pinecone_time'  => 0,
			'pinecone_calls' => 0,
		];
		$this->assertSame( [ [], [ $match ], [] ], ilsej_pinecone_query_parallel( [ [ 0.1 ], [ 0.2 ], [ 0.3 ] ] ) );
		$this->assertTrue( $GLOBALS['ilsej_perf_data']['api_failed'] ?? false, 'The editor must learn that a query failed.' );

		$log = $this->log_contents();
		$this->assertSame( 1, substr_count( $log, 'ILSEJ Pinecone parallel query error' ) );
		$this->assertStringContainsString( '2 of 3 queries failed: HTTP 429: Too many requests for [redacted] | Timed out with [redacted]', $log );
		$this->assertStringNotContainsString( self::KEY, $log );
	}
}
