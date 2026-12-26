<?php
/**
 * Tests that the key checks on the settings page never show an API key.
 *
 * @package AISemanticInternalLinks
 */

namespace ILSEJ\Tests\Unit;

use Brain\Monkey\Functions;

/**
 * Error text returned by the Pinecone and OpenAI key checks.
 *
 * @covers ::ilsej_pinecone_validate_key
 * @covers ::ilsej_openai_validate_key
 */
class KeyValidationRedactionTest extends TestCase {

	/**
	 * Key to validate: no known key prefix, so only masking the exact value can
	 * hide it.
	 */
	private const KEY = 'not-a-real-key';

	/**
	 * Response that wp_remote_get() and wp_remote_post() return.
	 *
	 * @var mixed
	 */
	private $response;

	/**
	 * Set up HTTP stubs that answer with $this->response.
	 *
	 * @return void
	 */
	protected function set_up(): void {
		parent::set_up();

		Functions\when( 'is_wp_error' )->alias(
			static function ( $thing ) {
				return is_object( $thing ) && method_exists( $thing, 'get_error_message' );
			}
		);
		$respond = function () {
			return $this->response;
		};
		Functions\when( 'wp_remote_get' )->alias( $respond );
		Functions\when( 'wp_remote_post' )->alias( $respond );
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
	}

	/**
	 * A stub WP_Error whose message carries the key.
	 *
	 * @return object
	 */
	private function connection_error() {
		return new class( 'Could not connect with ' . self::KEY ) {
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
	}

	/**
	 * A connection error in the Pinecone check is shown with the key masked.
	 *
	 * @return void
	 */
	public function test_pinecone_connection_error_masks_the_key(): void {
		$this->response = $this->connection_error();

		$this->assertSame(
			[
				'type'    => 'host',
				'message' => 'Host connectivity error: Could not connect with [redacted]',
			],
			ilsej_pinecone_validate_key( self::KEY, 'index.example.com' )
		);
	}

	/**
	 * An error message in Pinecone's answer is shown with the key masked, and an
	 * answer without a text message falls back to the HTTP status.
	 *
	 * @return void
	 */
	public function test_pinecone_error_answer_masks_the_key(): void {
		$this->response = [
			'status' => 403,
			'body'   => '{"message":"Rejected key ' . self::KEY . '"}',
		];
		$this->assertSame(
			[
				'type'    => 'host',
				'message' => 'Rejected key [redacted]',
			],
			ilsej_pinecone_validate_key( self::KEY, 'index.example.com' )
		);

		$this->response['body'] = '{"message":["not text"]}';
		$this->assertSame(
			[
				'type'    => 'host',
				'message' => 'Host validation failed (HTTP 403)',
			],
			ilsej_pinecone_validate_key( self::KEY, 'index.example.com' )
		);
	}

	/**
	 * A connection error in the OpenAI check is shown with the key masked.
	 *
	 * @return void
	 */
	public function test_openai_connection_error_masks_the_key(): void {
		$this->response = $this->connection_error();

		$this->assertSame( 'Could not connect with [redacted]', ilsej_openai_validate_key( self::KEY ) );
	}
}
