<?php
/**
 * Tests that the editor's suggestion request reports a failed API call as an
 * error and a real empty answer as an empty list.
 *
 * @package AISemanticInternalLinks
 */

namespace ILSEJ\Tests\Unit;

use Brain\Monkey\Functions;
use ILSEJ_Core;
use ILSEJ_Editor;

/**
 * The ilsej_get_suggestions AJAX handler when Pinecone, Vertex AI or the
 * extraction providers fail.
 *
 * @covers ILSEJ_Editor::ajax_get_suggestions
 * @covers ::ilsej_flag_api_failure
 */
class EditorSuggestionFailureTest extends TestCase {

	/**
	 * Canned answers by service (vertex, pinecone, claude): [status, body].
	 *
	 * @var array<string, array{0: int, 1: string}>
	 */
	private $answers = [];

	/**
	 * Transients in the fake database.
	 *
	 * @var array<string, mixed>
	 */
	private $transients = [];

	/**
	 * Requests sent: [url, body].
	 *
	 * @var list<array{0: string, 1: string}>
	 */
	private $requests = [];

	/**
	 * Temporary PHP error log, so logged failures stay out of the test output.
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
	 * Set up a logged-in editor, working API answers and a temporary log.
	 *
	 * @return void
	 */
	protected function set_up(): void {
		parent::set_up();

		$this->settings( [] );
		$this->answers = [
			'vertex'   => [ 200, '{"predictions":[{"embeddings":{"values":[0.1,0.2]}}]}' ],
			'pinecone' => [ 200, '{"matches":[]}' ],
			'claude'   => [ 200, '{"stop_reason":"end_turn","content":[{"type":"text","text":"{\"entities\":[]}"}]}' ],
		];

		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_post' )->alias( static fn( $id ) => 9 === $id ? (object) [ 'post_status' => 'publish' ] : null );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'do_blocks' )->returnArg();
		Functions\when( 'wp_kses' )->returnArg( 1 );
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );

		// A cached Google access token, so no test needs a service account key.
		$salt = 'test-salt-for-unit-tests';
		$iv   = str_repeat( 'i', 16 );
		Functions\when( 'wp_salt' )->justReturn( $salt );
		$token = base64_encode( $iv . openssl_encrypt( 'token', 'aes-256-cbc', $salt, 0, $iv ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- same format as the plugin's token cache.

		$this->transients = [];
		Functions\when( 'get_transient' )->alias(
			fn( $name ) => str_starts_with( $name, 'ilsej_gcp_token_' ) ? $token : ( $this->transients[ $name ] ?? false )
		);
		Functions\when( 'set_transient' )->alias(
			function ( $name, $value ) {
				$this->transients[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $name ) {
				unset( $this->transients[ $name ] );
				return true;
			}
		);
		Functions\when( 'map_deep' )->alias(
			static function ( $value, $callback ) {
				if ( is_array( $value ) ) {
					array_walk_recursive(
						$value,
						static function ( &$item ) use ( $callback ) {
							$item = $callback( $item );
						}
					);
					return $value;
				}
				return $callback( (string) $value );
			}
		);

		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) {
				$this->requests[] = [ $url, $args['body'] ];
				if ( false !== strpos( $url, 'aiplatform.googleapis.com' ) ) {
					return $this->answers['vertex'];
				}
				return $this->answers[ false !== strpos( $url, 'anthropic.com' ) ? 'claude' : 'pinecone' ];
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $response ) {
				return $response[0];
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $response ) {
				return $response[1];
			}
		);
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );

		// Both functions end the request in WordPress.
		Functions\when( 'wp_send_json_success' )->alias(
			static function ( $data ) {
				throw new \RuntimeException( 'success: ' . json_encode( $data['suggestions'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- test stub.
			}
		);
		Functions\when( 'wp_send_json_error' )->alias(
			static function ( $data ) {
				throw new \RuntimeException( 'error: ' . $data ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test stub.
			}
		);

		$this->log_file     = (string) tempnam( sys_get_temp_dir(), 'ilsej' );
		$this->previous_log = (string) ini_set( 'error_log', $this->log_file ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- capture this test's log lines.
	}

	/**
	 * Clear the request, the settings cache, the editor instance and the log.
	 *
	 * @return void
	 */
	protected function tear_down(): void {
		ini_set( 'error_log', $this->previous_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restore the setting.
		unlink( $this->log_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- no WordPress in unit tests.
		$_POST = [];
		unset( $GLOBALS['ilsej_perf_data'] );
		self::set_private_property( ILSEJ_Core::class, 'settings_cache', null );
		self::set_private_property( ILSEJ_Editor::class, 'instance', null );
		parent::tear_down();
	}

	/**
	 * Put settings with a Pinecone index into the settings cache.
	 *
	 * @param array<string, mixed> $settings Extra settings.
	 * @return void
	 */
	private function settings( array $settings ): void {
		self::set_private_property(
			ILSEJ_Core::class,
			'settings_cache',
			array_merge(
				[
					'pinecone_host'       => 'index.example.com',
					'pinecone_api_key'    => 'not-a-real-key',
					'extraction_primary'  => 'claude',
					'extraction_fallback' => 'none',
				],
				$settings
			)
		);
	}

	/**
	 * Send one suggestion request and return the JSON answer as text.
	 *
	 * @param string               $mode 'anchor' or 'bulk'.
	 * @param array<string, mixed> $post Other fields of the request.
	 * @return string 'success: <suggestions>' or 'error: <message>'.
	 */
	private function request( string $mode, array $post = [] ): string {
		$_POST = $post + [
			'content' => 'sourdough starter',
			'mode'    => $mode,
		];

		$this->requests = [];
		self::set_private_property( ILSEJ_Editor::class, 'instance', null );
		try {
			ILSEJ_Editor::instance()->ajax_get_suggestions();
		} catch ( \RuntimeException $answer ) {
			return $answer->getMessage();
		}
		return 'no answer';
	}

	/**
	 * A failed Pinecone query is an error in the editor.
	 *
	 * @return void
	 */
	public function test_failed_pinecone_query_is_an_error(): void {
		foreach ( [ 401, 429, 503 ] as $status ) {
			$this->answers['pinecone'] = [ $status, 'Rejected' ];
			$this->assertSame( 'error: Failed to fetch suggestions.', $this->request( 'anchor' ) );
		}
	}

	/**
	 * An empty answer from Pinecone stays a success, also right after a failure.
	 *
	 * @return void
	 */
	public function test_empty_pinecone_answer_is_not_an_error(): void {
		$this->answers['pinecone'] = [ 503, 'Unavailable' ];
		$this->request( 'anchor' );

		$this->answers['pinecone'] = [ 200, '{"matches":[]}' ];
		$this->assertSame( 'success: []', $this->request( 'anchor' ) );
	}

	/**
	 * A match is returned as before.
	 *
	 * @return void
	 */
	public function test_match_is_returned(): void {
		$this->answers['pinecone'] = [ 200, '{"matches":[{"id":"9","score":0.9}]}' ];
		$this->assertSame( 'success: [{"id":"9","score":0.9}]', $this->request( 'anchor' ) );
	}

	/**
	 * A failed embedding means Pinecone was never asked, so it is an error too.
	 *
	 * @return void
	 */
	public function test_failed_embedding_is_an_error(): void {
		$this->answers['vertex'] = [ 503, 'Unavailable' ];
		$this->assertSame( 'error: Failed to fetch suggestions.', $this->request( 'anchor' ) );
	}

	/**
	 * In bulk mode a failed extraction is an error, and a complete answer with no
	 * phrases is an empty list.
	 *
	 * @return void
	 */
	public function test_bulk_tells_failed_extraction_from_no_phrases(): void {
		$this->assertSame( 'error: Failed to fetch suggestions.', $this->request( 'bulk' ) );

		$this->settings( [ 'anthropic_api_key' => 'not-a-real-key' ] );
		$this->assertSame( 'success: []', $this->request( 'bulk' ) );
	}

	/**
	 * A failed batch of embeddings keeps its null entries and is flagged.
	 *
	 * @return void
	 */
	public function test_failed_embedding_batch_is_flagged(): void {
		$GLOBALS['ilsej_perf_data'] = [ 'vertex_time' => 0 ];
		$this->answers['vertex']    = [ 503, 'Unavailable' ];

		$this->assertSame( [ null, null ], ilsej_vertex_embed_batch( [ 'one', 'two' ], 'project' ) );
		$this->assertTrue( $GLOBALS['ilsej_perf_data']['api_failed'] ?? false );
	}

	/**
	 * A result whose post is gone or not published is left out.
	 *
	 * @return void
	 */
	public function test_result_without_a_published_post_is_left_out(): void {
		$this->answers['pinecone'] = [ 200, '{"matches":[{"id":"8","score":0.95},{"id":"9","score":0.9}]}' ];
		Functions\when( '_prime_post_caches' )->justReturn( null );
		$this->assertSame( 'success: [{"id":"9","score":0.9}]', $this->request( 'anchor' ) );
	}

	/**
	 * A second scan of the same user waits for the first, and the lock goes with the scan.
	 *
	 * @return void
	 */
	public function test_second_scan_is_refused_while_one_runs(): void {
		$this->settings( [ 'anthropic_api_key' => 'not-a-real-key' ] );
		$this->transients['ilsej_editor_scan_7'] = 1;
		$this->assertStringContainsString( 'still running', $this->request( 'bulk' ) );
		$this->assertSame( [], $this->requests );

		unset( $this->transients['ilsej_editor_scan_7'] );
		$this->assertSame( 'success: []', $this->request( 'bulk' ) );
		$this->assertArrayNotHasKey( 'ilsej_editor_scan_7', $this->transients );
	}

	/**
	 * One user cannot send more paid requests than the hourly budget.
	 *
	 * @return void
	 */
	public function test_hourly_budget_of_one_user(): void {
		\Brain\Monkey\Filters\expectApplied( 'ilsej_editor_hourly_budget' )->andReturn( 1 );
		$this->assertSame( 'success: []', $this->request( 'anchor' ) );
		$this->assertStringContainsString( 'next hour', $this->request( 'anchor' ) );
		$this->assertSame( [], $this->requests );
	}

	/**
	 * A text above the maximum length is refused before anything is paid.
	 *
	 * @return void
	 */
	public function test_text_that_is_too_long_is_refused(): void {
		$this->assertStringContainsString( 'too long', $this->request( 'anchor', [ 'content' => str_repeat( 'a', 2001 ) ] ) );
		$this->assertStringContainsString( 'too long', $this->request( 'bulk', [ 'content' => str_repeat( 'a', 200001 ) ] ) );
		$this->assertSame( [], $this->requests );
	}

	/**
	 * Filters arrive as one JSON field, slugs of non-Latin scripts stay whole, and unknown keys are dropped.
	 *
	 * @return void
	 */
	public function test_filters_keep_encoded_slugs_and_known_keys_only(): void {
		$filters = [
			'category'     => [ '%e0%a4%96%e0%a4%ac%e0%a4%b0' ],
			'tags'         => [],
			'publish_year' => [ '2026' ],
			'other'        => [ 'x' ],
		];
		$expect  = [
			'category'     => [ '$in' => [ '%e0%a4%96%e0%a4%ac%e0%a4%b0' ] ],
			'publish_year' => [ '$in' => [ '2026' ] ],
		];
		foreach ( [ json_encode( $filters ), $filters ] as $sent ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- test data.
			$this->request( 'anchor', [ 'filters' => $sent ] );
			$query = json_decode( $this->requests[1][1], true );
			$this->assertSame( $expect, $query['filter'] );
		}
	}
}
