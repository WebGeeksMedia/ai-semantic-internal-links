<?php
/**
 * Tests for how the settings form keeps, replaces, removes and checks keys.
 *
 * @package AISemanticInternalLinks
 */

namespace ILSEJ\Tests\Unit;

use Brain\Monkey\Functions;
use ILSEJ_Admin;
use ILSEJ_Core;
use ILSEJ_Security;

/**
 * A saved key is never printed, so an empty field has to keep it.
 *
 * @covers ILSEJ_Admin::sanitize_settings
 * @covers ILSEJ_Admin::field_secret
 */
class SavedKeysTest extends TestCase {

	/**
	 * Options in the fake database.
	 *
	 * @var array<string, mixed>
	 */
	private $options = [];

	/**
	 * URLs the key checks called.
	 *
	 * @var list<string>
	 */
	private $calls = [];

	/**
	 * HTTP status the key checks get.
	 *
	 * @var int
	 */
	private $status = 200;

	/**
	 * Notices added while saving.
	 *
	 * @var list<string>
	 */
	private $notices = [];

	/**
	 * Set up a fake options table and HTTP answers.
	 *
	 * @return void
	 */
	protected function set_up(): void {
		parent::set_up();
		require_once ILSEJ_DIR . 'includes/ilsej-security.php';
		ILSEJ_Core::invalidate_settings_cache();

		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'wp_salt' )->justReturn( 'test-salt-for-unit-tests' );
		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post' ] );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( '{}' );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			function () {
				return $this->status;
			}
		);
		$respond = function ( $url ) {
			$this->calls[] = $url;
			return [];
		};
		Functions\when( 'wp_remote_get' )->alias( $respond );
		Functions\when( 'wp_remote_post' )->alias( $respond );
		Functions\when( 'add_settings_error' )->alias(
			function ( $setting, $code ) {
				$this->notices[] = $code;
			}
		);
		Functions\when( 'get_option' )->alias(
			function ( $name, $fallback = false ) {
				return $this->options[ $name ] ?? $fallback;
			}
		);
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
	}

	/**
	 * Forget the settings read in a test.
	 *
	 * @return void
	 */
	protected function tear_down(): void {
		ILSEJ_Core::invalidate_settings_cache();
		parent::tear_down();
	}

	/**
	 * A new admin object, as in a new request.
	 *
	 * @return ILSEJ_Admin
	 */
	private function admin(): ILSEJ_Admin {
		( new \ReflectionProperty( ILSEJ_Admin::class, 'instance' ) )->setValue( null, null );
		return ILSEJ_Admin::instance();
	}

	/**
	 * Store an encrypted OpenAI key.
	 *
	 * @return string The stored value.
	 */
	private function store_openai_key(): string {
		$stored                                  = ( new ILSEJ_Security() )->encrypt_api_key( 'sample-saved-key' );
		$this->options[ ILSEJ_Core::OPTION_KEY ] = [ 'openai_api_key' => $stored ];
		return $stored;
	}

	/**
	 * An empty field of the form keeps the saved key as it is stored, unchecked.
	 *
	 * @return void
	 */
	public function test_empty_field_keeps_the_saved_key(): void {
		$stored = $this->store_openai_key();
		$result = $this->admin()->sanitize_settings(
			[
				'keep_saved_keys' => '1',
				'openai_api_key'  => '',
			]
		);

		$this->assertSame( $stored, $result['openai_api_key'] );
		$this->assertSame( [], $this->calls );
		$this->assertArrayNotHasKey( 'keep_saved_keys', $result );
		$this->assertArrayNotHasKey( 'remove_keys', $result );
	}

	/**
	 * A folded field is not sent at all; that keeps the key too.
	 *
	 * @return void
	 */
	public function test_field_that_is_not_sent_keeps_the_saved_key(): void {
		$stored = $this->store_openai_key();
		$result = $this->admin()->sanitize_settings( [ 'keep_saved_keys' => '1' ] );

		$this->assertSame( $stored, $result['openai_api_key'] );
	}

	/**
	 * A key that no longer decrypts is kept, not wiped: the old salts may return.
	 *
	 * @return void
	 */
	public function test_key_that_does_not_decrypt_is_kept(): void {
		$stored                                  = 'encrypted:' . base64_encode( str_repeat( 'x', 40 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Builds a broken stored key.
		$this->options[ ILSEJ_Core::OPTION_KEY ] = [ 'openai_api_key' => $stored ];
		$result                                  = $this->admin()->sanitize_settings( [ 'keep_saved_keys' => '1' ] );

		$this->assertSame( $stored, $result['openai_api_key'] );
		$this->assertSame( [], $this->calls );
	}

	/**
	 * The tick box removes the key.
	 *
	 * @return void
	 */
	public function test_tick_box_removes_the_key(): void {
		$this->store_openai_key();
		$result = $this->admin()->sanitize_settings(
			[
				'keep_saved_keys' => '1',
				'remove_keys'     => [ 'openai_api_key' ],
			]
		);

		$this->assertSame( '', $result['openai_api_key'] );
	}

	/**
	 * Other callers of update_option() still clear a key with an empty value.
	 *
	 * @return void
	 */
	public function test_empty_value_outside_the_form_clears_the_key(): void {
		$this->store_openai_key();
		$result = $this->admin()->sanitize_settings( [ 'openai_api_key' => '' ] );

		$this->assertSame( '', $result['openai_api_key'] );
	}

	/**
	 * A new key replaces the saved one and is checked.
	 *
	 * @return void
	 */
	public function test_new_key_replaces_and_is_checked(): void {
		$stored = $this->store_openai_key();
		$result = $this->admin()->sanitize_settings(
			[
				'keep_saved_keys' => '1',
				'openai_api_key'  => 'sample-new-key',
			]
		);

		$this->assertNotSame( $stored, $result['openai_api_key'] );
		$this->assertSame( 'sample-new-key', ( new ILSEJ_Security() )->decrypt_api_key( $result['openai_api_key'] ) );
		$this->assertSame( [ 'https://api.openai.com/v1/models' ], $this->calls );
		$this->assertSame( [ 'ilsej_settings_saved' ], $this->notices );
	}

	/**
	 * A failed check is remembered, repeated on the next save and then cleared.
	 *
	 * @return void
	 */
	public function test_failed_check_is_remembered_until_it_passes(): void {
		$this->status = 401;
		$result       = $this->admin()->sanitize_settings(
			[
				'keep_saved_keys' => '1',
				'openai_api_key'  => 'sample-bad-key',
			]
		);
		$this->assertSame( [ 'openai_api_key' ], array_keys( $this->options['ilsej_key_errors'] ) );
		$this->assertSame( [ 'ilsej_api_error' ], $this->notices );

		$this->options[ ILSEJ_Core::OPTION_KEY ] = $result;
		$this->status                            = 200;
		$this->admin()->sanitize_settings( [ 'keep_saved_keys' => '1' ] );
		$this->assertCount( 2, $this->calls );
		$this->assertArrayNotHasKey( 'ilsej_key_errors', $this->options );
	}

	/**
	 * WordPress sanitizes a first save twice. The second pass gets stored keys:
	 * it must not send them to the service, nor add a second notice.
	 *
	 * @return void
	 */
	public function test_first_save_is_checked_once(): void {
		$admin  = $this->admin();
		$first  = $admin->sanitize_settings(
			[
				'keep_saved_keys' => '1',
				'openai_api_key'  => 'sample-new-key',
			]
		);
		$second = $admin->sanitize_settings( $first );

		$this->assertSame( $first['openai_api_key'], $second['openai_api_key'] );
		$this->assertCount( 1, $this->calls );
		$this->assertSame( [ 'ilsej_settings_saved' ], $this->notices );
	}

	/**
	 * A changed Pinecone address is checked with the saved key.
	 *
	 * @return void
	 */
	public function test_new_pinecone_address_is_checked_with_the_saved_key(): void {
		$this->options[ ILSEJ_Core::OPTION_KEY ] = [
			'pinecone_api_key' => ( new ILSEJ_Security() )->encrypt_api_key( 'sample-saved-key' ),
			'pinecone_host'    => 'https://old.pinecone.io',
		];
		$this->admin()->sanitize_settings(
			[
				'keep_saved_keys' => '1',
				'pinecone_host'   => 'https://new.pinecone.io',
			]
		);

		$this->assertNotEmpty( $this->calls );
		$this->assertStringContainsString( 'pinecone.io', $this->calls[0] );
	}

	/**
	 * A mistyped Pinecone address is refused and the saved one stays in use.
	 *
	 * @dataProvider wrong_addresses
	 *
	 * @param string $typed Address typed in the form.
	 * @return void
	 */
	public function test_wrong_pinecone_address_keeps_the_saved_one( string $typed ): void {
		Functions\when( 'sanitize_text_field' )->alias( 'strip_tags' );
		$this->options[ ILSEJ_Core::OPTION_KEY ] = [
			'pinecone_api_key' => ( new ILSEJ_Security() )->encrypt_api_key( 'sample-saved-key' ),
			'pinecone_host'    => 'https://old.pinecone.io',
		];
		$result                                  = $this->admin()->sanitize_settings(
			[
				'keep_saved_keys' => '1',
				'pinecone_host'   => $typed,
			]
		);

		$this->assertSame( 'https://old.pinecone.io', $result['pinecone_host'] );
		$this->assertSame( [ 'ilsej_pinecone_host_kept', 'ilsej_settings_saved' ], $this->notices );
		$this->assertArrayNotHasKey( 'ilsej_key_errors', $this->options );
		$this->assertSame( [], $this->calls );
	}

	/**
	 * Addresses that are not Pinecone addresses.
	 *
	 * @return array<string, array{string}>
	 */
	public static function wrong_addresses(): array {
		return [
			'another site'      => [ 'https://example.com' ],
			'in angle brackets' => [ '<https://new.pinecone.io>' ],
		];
	}

	/**
	 * An empty Pinecone address still clears the saved one.
	 *
	 * @return void
	 */
	public function test_empty_pinecone_address_clears_the_saved_one(): void {
		$this->options[ ILSEJ_Core::OPTION_KEY ] = [ 'pinecone_host' => 'https://old.pinecone.io' ];
		$result                                  = $this->admin()->sanitize_settings(
			[
				'keep_saved_keys' => '1',
				'pinecone_host'   => '',
			]
		);

		$this->assertSame( '', $result['pinecone_host'] );
	}

	/**
	 * Neither the saved key nor its stored form reaches the page.
	 *
	 * @return void
	 */
	public function test_saved_key_is_never_printed(): void {
		$stored = $this->store_openai_key();
		Functions\when( 'esc_html__' )->returnArg();
		ob_start();
		$this->admin()->field_secret(
			[
				'id'          => 'openai_api_key',
				'label'       => 'OpenAI key',
				'description' => '',
			]
		);
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Saved', $html );
		$this->assertStringContainsString( 'value=""', $html );
		$this->assertStringNotContainsString( 'sample-saved-key', $html );
		$this->assertStringNotContainsString( $stored, $html );
	}

	/**
	 * The second pass of a first save keeps a failed check and does not repeat it.
	 *
	 * @return void
	 */
	public function test_first_save_keeps_failed_checks(): void {
		$this->status = 401;
		$admin        = $this->admin();
		$first        = $admin->sanitize_settings(
			[
				'keep_saved_keys' => '1',
				'openai_api_key'  => 'sample-bad-key',
				'pinecone_host'   => 'https://example.com',
			]
		);
		$errors       = $this->options['ilsej_key_errors'];
		$second       = $admin->sanitize_settings( $first );

		$this->assertSame( $first, $second );
		$this->assertSame( [ 'pinecone_host', 'openai_api_key' ], array_keys( $errors ) );
		$this->assertSame( $errors, $this->options['ilsej_key_errors'] );
		$this->assertCount( 1, $this->calls );
	}

	/**
	 * Emptying the address does not clear the failed check of a key that stays.
	 *
	 * @return void
	 */
	public function test_failed_pinecone_key_stays_failed_without_an_address(): void {
		$this->options = [
			ILSEJ_Core::OPTION_KEY => [
				'pinecone_api_key' => ( new ILSEJ_Security() )->encrypt_api_key( 'sample-saved-key' ),
				'pinecone_host'    => 'https://old.pinecone.io',
			],
			'ilsej_key_errors'     => [ 'pinecone_api_key' => 'Refused' ],
		];
		$this->admin()->sanitize_settings( [ 'keep_saved_keys' => '1' ] );

		$this->assertSame( [ 'pinecone_api_key' => 'Refused' ], $this->options['ilsej_key_errors'] );
	}

	/**
	 * With every post type off, the form saves none; other callers get the default.
	 *
	 * @return void
	 */
	public function test_no_post_type_is_saved_as_none(): void {
		$from_form = $this->admin()->sanitize_settings( [ 'keep_saved_keys' => '1' ] );
		$other     = $this->admin()->sanitize_settings( [] );

		$this->assertSame( [], $from_form['post_types'] );
		$this->assertSame( [ 'post', 'page' ], $other['post_types'] );
	}

	/**
	 * A stored key that no longer decrypts can still be removed.
	 *
	 * @return void
	 */
	public function test_unreadable_key_offers_removal(): void {
		// Too short to hold a key. A wrong salt would do, but by chance it decrypts to noise once in a few hundred runs.
		$this->options[ ILSEJ_Core::OPTION_KEY ] = [ 'openai_api_key' => 'encrypted:' . base64_encode( 'short' ) ]; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the stored format.
		Functions\when( 'esc_html__' )->returnArg();
		ILSEJ_Core::invalidate_settings_cache();
		ob_start();
		$this->admin()->field_secret(
			[
				'id'          => 'openai_api_key',
				'label'       => 'OpenAI key',
				'description' => '',
			]
		);
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'cannot be read any more', $html );
		$this->assertStringContainsString( '[remove_keys][]', $html );
		$this->assertStringNotContainsString( 'ilsej-saved', $html );
	}
}
