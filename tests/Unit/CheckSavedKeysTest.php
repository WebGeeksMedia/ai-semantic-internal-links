<?php
/**
 * Tests for the "Check the saved keys" button of the settings page.
 *
 * @package AISemanticInternalLinks
 */

namespace ILSEJ\Tests\Unit;

use Brain\Monkey\Functions;
use ILSEJ_Admin;
use ILSEJ_Core;
use ILSEJ_Security;

/**
 * Every saved key is asked again, and only an answer changes what is stored.
 *
 * @covers ILSEJ_Admin::ajax_check_keys
 */
class CheckSavedKeysTest extends TestCase {

	/**
	 * Invented keys, without a prefix that masking would know.
	 */
	private const KEYS = [
		'pinecone_api_key'  => 'test-pinecone-key',
		'openai_api_key'    => 'test-openai-key',
		'anthropic_api_key' => 'test-anthropic-key',
	];

	/**
	 * Options in the fake database.
	 *
	 * @var array<string, mixed>
	 */
	private $options = [];

	/**
	 * Transients in the fake database.
	 *
	 * @var array<string, mixed>
	 */
	private $transients = [];

	/**
	 * URLs that were called.
	 *
	 * @var list<string>
	 */
	private $calls = [];

	/**
	 * Answers by a part of the URL: a status with an error text, or an error for no connection.
	 *
	 * @var array<string, array{0: int, 1: string}|\WP_Error>
	 */
	private $answers = [];

	/**
	 * Whether the user may manage options.
	 *
	 * @var bool
	 */
	private $is_allowed = true;

	/**
	 * Whether the nonce is right.
	 *
	 * @var bool
	 */
	private $is_nonce_right = true;

	/**
	 * Service account key, made for this run.
	 *
	 * @var string
	 */
	private static $google_key = '';

	/**
	 * Make a service account key that nobody uses.
	 *
	 * @return void
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		$pair    = openssl_pkey_new( [ 'private_key_bits' => 2048 ] );
		$private = '';
		self::assertNotFalse( $pair );
		openssl_pkey_export( $pair, $private );
		self::$google_key = (string) json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress is not loaded.
			[
				'project_id'     => 'example-project',
				'private_key_id' => 'example-key-id',
				'private_key'    => $private,
				'client_email'   => 'robot@example.com',
			]
		);
	}

	/**
	 * Set up a site with every key saved and services that accept them.
	 *
	 * @return void
	 */
	protected function set_up(): void {
		parent::set_up();
		require_once ILSEJ_DIR . 'includes/ilsej-security.php';
		if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
			define( 'MINUTE_IN_SECONDS', 60 );
		}
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->stub_wordpress();
		$this->stub_services();
		$this->save( [ 'gcp_json_key' => self::$google_key ] + self::KEYS );
	}

	/**
	 * Forget the settings and the request of a test.
	 *
	 * @return void
	 */
	protected function tear_down(): void {
		unset( $_SERVER['REQUEST_METHOD'] );
		ILSEJ_Core::invalidate_settings_cache();
		parent::tear_down();
	}

	/**
	 * Stand in for the options, the transients and the answer to the browser.
	 *
	 * @return void
	 */
	private function stub_wordpress(): void {
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'admin_url' )->alias( static fn( $path ) => 'https://example.com/wp-admin/' . $path );
		Functions\when( 'number_format_i18n' )->alias( 'strval' );
		Functions\when( '_n' )->alias( static fn( $one, $many, $count ) => 1 === $count ? $one : $many );
		Functions\when( 'wp_salt' )->justReturn( 'test-salt-for-unit-tests' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_count_posts' )->justReturn( (object) [ 'publish' => 3 ] );
		Functions\when( 'get_posts' )->justReturn( [] ); // No post has a password.
		Functions\when( 'current_user_can' )->alias( fn( $capability ) => 'manage_options' === $capability && $this->is_allowed );
		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->options[ $name ] ?? $fallback );
		Functions\when( 'get_transient' )->alias( fn( $name ) => $this->transients[ $name ] ?? false );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $name ) {
				unset( $this->options[ $name ] );
				return true;
			}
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
		// Each of these ends the request in WordPress.
		Functions\when( 'check_ajax_referer' )->alias(
			function ( $action ) {
				if ( 'ilsej_check_keys' !== $action || ! $this->is_nonce_right ) {
					throw new \RuntimeException( '-1' );
				}
			}
		);
		Functions\when( 'wp_send_json_success' )->alias( fn( $data = null ) => $this->answer( true, $data ) );
		Functions\when( 'wp_send_json_error' )->alias( fn( $data = null ) => $this->answer( false, $data ) );
	}

	/**
	 * End the request with an answer for press() to read.
	 *
	 * @param bool  $success Whether it worked.
	 * @param mixed $data    Data for the browser.
	 * @return void
	 * @throws \RuntimeException Always, with the answer as JSON.
	 */
	private function answer( bool $success, $data ): void {
		$answer = [
			'success' => $success,
			'data'    => $data,
		];
		throw new \RuntimeException( (string) json_encode( $answer ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WordPress is not loaded, and nothing is printed.
	}

	/**
	 * Stand in for the four services.
	 *
	 * @return void
	 */
	private function stub_services(): void {
		$respond = function ( $url ) {
			$this->calls[] = $url;
			foreach ( $this->answers as $part => $answer ) {
				if ( str_contains( $url, $part ) ) {
					return $answer;
				}
			}
			return [ 200, '' ];
		};
		Functions\when( 'wp_remote_get' )->alias( $respond );
		Functions\when( 'wp_remote_post' )->alias( $respond );
		Functions\when( 'is_wp_error' )->alias( static fn( $thing ) => $thing instanceof \WP_Error );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $response ) => $response[0] );
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static fn( $response ) => (string) json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress is not loaded.
				200 === $response[0]
					? [
						'access_token'     => 'test-access-token',
						'totalVectorCount' => 3,
					]
					: [
						'message' => $response[1],
						'error'   => [ 'message' => $response[1] ],
					]
			)
		);
	}

	/**
	 * Save keys, as the settings form stores them.
	 *
	 * @param array<string, string> $keys Plain keys.
	 * @return void
	 */
	private function save( array $keys ): void {
		$security                                = new ILSEJ_Security();
		$this->options[ ILSEJ_Core::OPTION_KEY ] = array_map( [ $security, 'encrypt_api_key' ], $keys ) + [
			'pinecone_host' => 'https://example-index.svc.pinecone.io',
			'post_types'    => [ 'post' ],
		];
		ILSEJ_Core::invalidate_settings_cache();
	}

	/**
	 * Press the button.
	 *
	 * @return string What the browser gets.
	 */
	private function press(): string {
		( new \ReflectionProperty( ILSEJ_Admin::class, 'instance' ) )->setValue( null, null );
		try {
			ILSEJ_Admin::instance()->ajax_check_keys();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		$this->fail( 'The request was not answered.' );
	}

	/**
	 * Press the button and read the answer.
	 *
	 * @return array<string, mixed> The data of the answer.
	 */
	private function check(): array {
		$answer = json_decode( $this->press(), true );
		$this->assertTrue( $answer['success'] );
		return $answer['data'];
	}

	/**
	 * State in words of each service, keyed by its name.
	 *
	 * @param array<string, mixed> $data Data of the answer.
	 * @return array<string, string>
	 */
	private function states( array $data ): array {
		return array_column( $data['results'], 2, 0 );
	}

	/**
	 * All four are asked, an old failure is gone, and the page says "Ready".
	 *
	 * @return void
	 */
	public function test_all_pass_and_clear_an_old_failure(): void {
		$this->options['ilsej_key_errors'] = [
			'gcp_json_key'   => 'Refused',
			'pinecone_host'  => 'Refused',
			'openai_api_key' => 'Refused',
		];
		$data                              = $this->check();

		$this->assertSame( array_fill_keys( [ 'Google Cloud', 'Pinecone', 'Anthropic', 'OpenAI' ], 'Accepted' ), $this->states( $data ) );
		$this->assertArrayNotHasKey( 'ilsej_key_errors', $this->options );
		$this->assertSame( [ 'is-live', 'Ready' ], $data['state'] );
		$this->assertSame( array_fill_keys( [ 'gcp_json_key', 'pinecone_api_key', 'anthropic_api_key', 'openai_api_key', 'pinecone_host' ], '' ), $data['fields'] );
		$this->assertSame( [ '', '' ], array_values( $data['marks'] ) );
	}

	/**
	 * A refused key is stored as failed, and list, state, field and mark say so.
	 *
	 * @return void
	 */
	public function test_one_refused_is_stored_and_shown(): void {
		$this->answers = [ 'api.openai.com' => [ 401, 'Incorrect API key provided: test-openai-key' ] ];
		$data          = $this->check();

		$this->assertSame( 'Check failed', $this->states( $data )['OpenAI'] );
		$this->assertSame( 'Accepted', $this->states( $data )['Anthropic'] );
		$this->assertSame( [ 'openai_api_key' => 'Incorrect API key provided: [redacted]' ], $this->options['ilsej_key_errors'] );
		$this->assertSame( 'Incorrect API key provided: [redacted]', $data['fields']['openai_api_key'] );
		$this->assertSame( [ 'is-bad', 'Key check failed' ], $data['state'] );
		$this->assertStringContainsString( 'The OpenAI key failed its last check', $data['needs'] );
		$this->assertStringContainsString( 'failed check', $data['marks']['phrases'] );
		$this->assertSame( '', $data['marks']['connections'] );
	}

	/**
	 * Google is asked even while an access token is still stored, on Save too.
	 *
	 * @return void
	 */
	public function test_stored_google_token_does_not_hide_a_revoked_key(): void {
		$this->check();
		$this->answers = [ 'oauth2.googleapis.com' => [ 400, 'invalid_grant' ] ];
		$data          = $this->check();

		$this->assertSame( 'Check failed', $this->states( $data )['Google Cloud'] );
		$this->assertArrayHasKey( 'gcp_json_key', $this->options['ilsej_key_errors'] );

		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post' ] );
		Functions\when( 'add_settings_error' )->justReturn( null );
		ILSEJ_Admin::instance()->sanitize_settings( [ 'keep_saved_keys' => '1' ] );
		$this->assertArrayHasKey( 'gcp_json_key', $this->options['ilsej_key_errors'] );
	}

	/**
	 * Ways a service can say nothing about a key.
	 *
	 * @return array<string, array{array{0: int, 1: string}|null}>
	 */
	public static function data_no_answer(): array {
		return [
			'no connection'     => [ null ],
			'request timeout'   => [ [ 408, 'Timeout' ] ],
			'too many requests' => [ [ 429, 'Slow down' ] ],
			'server error'      => [ [ 500, 'Oops' ] ],
			'overloaded'        => [ [ 529, 'Overloaded' ] ],
		];
	}

	/**
	 * Without an answer a good key stays good and a failed one stays failed.
	 *
	 * @dataProvider data_no_answer
	 *
	 * @param array{0: int, 1: string}|null $answer Status and text, or null for no connection.
	 * @return void
	 */
	public function test_no_answer_keeps_the_earlier_state( ?array $answer ): void {
		$this->options['ilsej_key_errors'] = [ 'openai_api_key' => 'Refused' ];
		$this->answers                     = array_fill_keys( [ 'oauth2.googleapis.com', 'pinecone.io', 'api.openai.com', 'api.anthropic.com' ], $answer ?? $this->no_connection() );
		$data                              = $this->check();

		$this->assertSame( array_fill_keys( [ 'Google Cloud', 'Pinecone', 'Anthropic', 'OpenAI' ], 'No answer' ), $this->states( $data ) );
		$this->assertSame( [ 'openai_api_key' => 'Refused' ], $this->options['ilsej_key_errors'] );
		$this->assertSame( 'Refused', $data['fields']['openai_api_key'] );
		$this->assertSame( '', $data['fields']['anthropic_api_key'] );
	}

	/**
	 * A count from before the check does not call a silent Pinecone connected.
	 *
	 * @return void
	 */
	public function test_silent_pinecone_drops_the_stored_count(): void {
		$this->transients = [ 'ilsej_index_vector_count' => 3 ];
		$this->answers    = [ 'pinecone.io' => $this->no_connection() ];
		$data             = $this->check();

		$this->assertSame( [ 'is-bad', 'No answer' ], $data['state'] );
		$this->assertArrayNotHasKey( 'ilsej_index_vector_count', $this->transients );
		$this->assertArrayNotHasKey( 'ilsej_key_errors', $this->options );
	}

	/**
	 * Only saved keys are asked, and Pinecone only with an address.
	 *
	 * @return void
	 */
	public function test_only_what_is_saved_is_checked(): void {
		$this->save( [ 'anthropic_api_key' => 'test-anthropic-key' ] );
		$this->assertSame( [ 'Anthropic' => 'Accepted' ], $this->states( $this->check() ) );
		$this->assertCount( 1, $this->calls );

		$this->save( [ 'pinecone_api_key' => 'test-pinecone-key' ] );
		$this->options[ ILSEJ_Core::OPTION_KEY ]['pinecone_host'] = '';
		$this->options['ilsej_key_errors']                        = [ 'pinecone_api_key' => 'Refused' ];
		ILSEJ_Core::invalidate_settings_cache();
		$this->assertSame( [ 'Pinecone' => 'Not checked' ], $this->states( $this->check() ) );
		$this->assertCount( 1, $this->calls );
		$this->assertSame( [ 'pinecone_api_key' => 'Refused' ], $this->options['ilsej_key_errors'] );
	}

	/**
	 * Requests that must not reach a service: what is wrong with them.
	 *
	 * @return array<string, array{string}>
	 */
	public static function data_refused_requests(): array {
		return [
			'no key saved'  => [ 'keys' ],
			'no capability' => [ 'capability' ],
			'wrong nonce'   => [ 'nonce' ],
			'not a POST'    => [ 'method' ],
			'too often'     => [ 'often' ],
		];
	}

	/**
	 * Such a request asks nobody and changes nothing.
	 *
	 * @dataProvider data_refused_requests
	 *
	 * @param string $wrong What is wrong.
	 * @return void
	 */
	public function test_refused_request_asks_nobody( string $wrong ): void {
		$this->options['ilsej_key_errors'] = [ 'openai_api_key' => 'Refused' ];
		$this->is_allowed                  = 'capability' !== $wrong;
		$this->is_nonce_right              = 'nonce' !== $wrong;
		if ( 'keys' === $wrong ) {
			$this->save( [] );
		} elseif ( 'method' === $wrong ) {
			$_SERVER['REQUEST_METHOD'] = 'GET';
		} elseif ( 'often' === $wrong ) {
			$this->transients['ilsej_rate_key_check'] = [
				'count'    => 5,
				'reset_at' => time() + 30,
			];
		}

		$this->assertStringNotContainsString( '"success":true', $this->press() );
		$this->assertSame( [], $this->calls );
		$this->assertSame( [ 'openai_api_key' => 'Refused' ], $this->options['ilsej_key_errors'] );
	}

	/**
	 * A service that repeats the key in its error does not get it into the answer or the database.
	 *
	 * @return void
	 */
	public function test_no_key_in_the_answer(): void {
		$this->answers = [
			'describe_index_stats' => [ 403, 'Forbidden for test-pinecone-key' ],
			'api.openai.com'       => [ 401, 'Wrong key test-openai-key' ],
			'api.anthropic.com'    => [ 401, 'Wrong key test-anthropic-key' ],
			'oauth2.googleapis'    => [ 400, 'invalid_grant' ],
		];
		$text          = $this->press() . json_encode( $this->options['ilsej_key_errors'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress is not loaded.

		$this->assertStringContainsString( '[redacted]', $text );
		foreach ( self::KEYS as $id => $key ) {
			$this->assertStringNotContainsString( $key, $text );
			$this->assertStringNotContainsString( $this->options[ ILSEJ_Core::OPTION_KEY ][ $id ], $text );
		}
		$this->assertStringNotContainsString( 'PRIVATE KEY', $text );
		$this->assertStringNotContainsString( 'example-key-id', $text );
	}

	/**
	 * What WordPress returns when no connection was made.
	 *
	 * @return \WP_Error
	 */
	private function no_connection() {
		$error = \Mockery::mock( 'WP_Error' );
		$error->shouldReceive( 'get_error_message' )->andReturn( 'cURL error 28: Operation timed out' );
		return $error;
	}
}
