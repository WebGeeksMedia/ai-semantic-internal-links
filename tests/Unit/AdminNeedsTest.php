<?php
/**
 * Tests for what the indexing page says: the state beside the title and the
 * list of what needs a person.
 *
 * @package AISemanticInternalLinks
 */

namespace ILSEJ\Tests\Unit;

use Brain\Monkey\Functions;
use ILSEJ_Admin;

/**
 * The state follows the needs, and one button is the main one.
 *
 * @covers ILSEJ_Admin
 */
class AdminNeedsTest extends TestCase {

	/**
	 * Settings with every key saved.
	 */
	private const SETTINGS = [
		'gcp_json_key'        => 'sample-google',
		'pinecone_api_key'    => 'sample-pinecone',
		'pinecone_host'       => 'https://example-index.example.com',
		'anthropic_api_key'   => 'sample-anthropic',
		'openai_api_key'      => 'sample-openai',
		'claude_model'        => 'claude-opus-5-5',
		'extraction_primary'  => 'claude',
		'extraction_fallback' => 'openai',
	];

	/**
	 * No key for a service that picks phrases.
	 */
	private const NO_PHRASE_KEYS = [
		'anthropic_api_key' => '',
		'openai_api_key'    => '',
	];

	/**
	 * Nothing connected yet.
	 */
	private const NOT_SET_UP = [
		'gcp_json_key'      => '',
		'pinecone_api_key'  => '',
		'pinecone_host'     => '',
		'anthropic_api_key' => '',
		'openai_api_key'    => '',
	];

	/**
	 * Errors of the last key check.
	 *
	 * @var array<string, string>
	 */
	private $errors = [];

	/**
	 * What is stored as the plugin's settings.
	 *
	 * @var array<string, mixed>
	 */
	private $stored = [];

	/**
	 * Set up each test.
	 *
	 * @return void
	 */
	protected function set_up(): void {
		parent::set_up();
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'number_format_i18n' )->alias( 'strval' );
		Functions\when( 'admin_url' )->alias( static fn( $path ) => 'https://example.com/wp-admin/' . $path );
		Functions\when( '_n' )->alias( static fn( $one, $many, $count ) => 1 === $count ? $one : $many );
		Functions\when( 'get_option' )->alias(
			function ( $name ) {
				if ( \ILSEJ_Core::OPTION_KEY === $name ) {
					return $this->stored;
				}
				return 'ilsej_key_errors' === $name ? $this->errors : false;
			}
		);
	}

	/**
	 * Call a private method of a new admin object.
	 *
	 * @param string $method Method name.
	 * @param mixed  ...$args Arguments.
	 * @return mixed
	 */
	private function call( string $method, ...$args ) {
		( new \ReflectionProperty( ILSEJ_Admin::class, 'instance' ) )->setValue( null, null );
		return ( new \ReflectionMethod( ILSEJ_Admin::class, $method ) )->invoke( ILSEJ_Admin::instance(), ...$args );
	}

	/**
	 * Print the needs.
	 *
	 * @param array<string, mixed> $settings    Settings that differ.
	 * @param int                  $missing     Posts that are not in the index.
	 * @param bool                 $no_answer   Whether Pinecone did not answer.
	 * @param bool                 $in_settings Whether this is the settings page.
	 * @return string HTML.
	 */
	private function render( array $settings, int $missing, bool $no_answer = false, bool $in_settings = false ): string {
		$needs = $this->call( 'get_needs', array_merge( self::SETTINGS, $settings ), $no_answer );
		ob_start();
		$this->call( 'render_needs', $needs, $missing, 428, $in_settings );
		return (string) ob_get_clean();
	}

	/**
	 * A saved key that no longer decrypts is a need, although its setting reads as empty.
	 *
	 * @return void
	 */
	public function test_an_unreadable_key_is_never_called_ready(): void {
		$this->stored = [ 'openai_api_key' => 'cannot-be-decrypted' ];
		$settings     = array_merge( self::SETTINGS, [ 'openai_api_key' => '' ] );
		$needs        = $this->call( 'get_needs', $settings, false );

		$this->assertSame( [ 'is-bad', 'Key check failed' ], $this->call( 'get_state', $needs, 0 ) );
		$this->assertSame( 1, substr_count( $this->render( [ 'openai_api_key' => '' ], 0 ), 'The saved OpenAI key cannot be read any more' ) );
		$this->assertSame( 'failed', $this->call( 'get_provider_state', 'openai', $settings ) );
	}

	/**
	 * An unreadable Google key is a failed key, and not a step of the setup as well.
	 *
	 * @return void
	 */
	public function test_an_unreadable_google_key_is_listed_once(): void {
		$this->stored = [ 'gcp_json_key' => 'cannot-be-decrypted' ];
		$needs        = $this->call( 'get_needs', array_merge( self::SETTINGS, [ 'gcp_json_key' => '' ] ), true );
		$this->assertSame( [ 'The saved Google Cloud key cannot be read any more' ], array_column( $needs, 'title' ) );
		$this->assertSame( [ 'is-bad', 'Key check failed' ], $this->call( 'get_state', $needs, 0 ) );
	}

	/**
	 * Failed checks, settings that differ, answer, missing posts, expected state.
	 *
	 * @return array<string, array{0: list<string>, 1: array<string, mixed>, 2: bool, 3: int, 4: string, 5: string}>
	 */
	public static function data_state(): array {
		return [
			'nothing open'                     => [ [], [], false, 0, 'is-live', 'Ready' ],
			'posts missing'                    => [ [], [], false, 16, 'is-wait', '16 posts missing' ],
			'one post missing'                 => [ [], [], false, 1, 'is-wait', '1 post missing' ],
			'Google key failed'                => [ [ 'gcp_json_key' ], [], false, 16, 'is-bad', 'Key check failed' ],
			'Pinecone key failed, no answer'   => [ [ 'pinecone_api_key' ], [], true, 0, 'is-bad', 'Key check failed' ],
			'Pinecone address failed'          => [ [ 'pinecone_host' ], [], false, 0, 'is-bad', 'Address check failed' ],
			'no answer'                        => [ [], [], true, 0, 'is-bad', 'No answer' ],
			'Google key failed and no answer'  => [ [ 'gcp_json_key' ], [], true, 0, 'is-bad', 'Key check failed' ],
			'OpenAI key failed'                => [ [ 'openai_api_key' ], [], false, 0, 'is-bad', 'Key check failed' ],
			'OpenAI key failed, posts missing' => [ [ 'openai_api_key' ], [], false, 16, 'is-bad', 'Key check failed' ],
			'OpenAI key failed and no answer'  => [ [ 'openai_api_key' ], [], true, 0, 'is-bad', 'No answer' ],
			'nothing connected'                => [ [], self::NOT_SET_UP, true, 0, 'is-wait', 'Not set up' ],
			'one key failed, one is missing'   => [ [ 'gcp_json_key' ], [ 'pinecone_api_key' => '' ], true, 0, 'is-bad', 'Key check failed' ],
			'error of a key removed since'     => [ [ 'openai_api_key' ], [ 'openai_api_key' => '' ], false, 0, 'is-live', 'Ready' ],
			'no phrase key was ever entered'   => [ [], self::NO_PHRASE_KEYS, false, 0, 'is-live', 'Ready' ],
			'the only phrase key failed'       => [ [ 'anthropic_api_key' ], [ 'openai_api_key' => '' ], false, 0, 'is-bad', 'Key check failed' ],
		];
	}

	/**
	 * Green shows only when nothing is open, and a failure goes before missing posts.
	 *
	 * @dataProvider data_state
	 *
	 * @param array<int, string>   $failed    Keys that failed their check.
	 * @param array<string, mixed> $settings  Settings that differ.
	 * @param bool                 $no_answer Whether Pinecone did not answer.
	 * @param int                  $missing   Posts that are not in the index.
	 * @param string               $css_class Expected class.
	 * @param string               $text      Expected text.
	 * @return void
	 */
	public function test_state_follows_the_needs( array $failed, array $settings, bool $no_answer, int $missing, string $css_class, string $text ): void {
		$this->errors = array_fill_keys( $failed, 'Refused' );
		$needs        = $this->call( 'get_needs', array_merge( self::SETTINGS, $settings ), $no_answer );

		$this->assertSame( [ $css_class, $text ], $this->call( 'get_state', $needs, $missing ) );
	}

	/**
	 * A run that cannot work has no blue button; the first fix has it.
	 *
	 * @return void
	 */
	public function test_a_failed_google_check_takes_the_main_button(): void {
		$this->errors = [
			'gcp_json_key'     => 'Refused',
			'pinecone_api_key' => 'Refused',
		];
		$html         = $this->render( [], 16 );

		$this->assertSame( 1, substr_count( $html, 'button-primary' ) );
		$this->assertStringContainsString( '<a class="button button-primary" href="https://example.com/wp-admin/admin.php?page=ilsej-settings#ilsej-gcp_json_key">Fix it</a>', $html );
		$this->assertStringContainsString( 'class="button ilsej-start"', $html );
	}

	/**
	 * Indexing does not need OpenAI, so its button stays the main one.
	 *
	 * @return void
	 */
	public function test_a_failed_openai_check_leaves_the_main_button(): void {
		$this->errors = [ 'openai_api_key' => 'Refused' ];
		$html         = $this->render( [], 16 );

		$this->assertStringContainsString( '<a class="button" href="https://example.com/wp-admin/admin.php?page=ilsej-settings#ilsej-openai_api_key">', $html );
		$this->assertStringContainsString( 'class="button button-primary ilsej-start"', $html );
		$this->assertStringContainsString( 'id="ilsej-need-count">2<', $html );
	}

	/**
	 * With nothing else to do, the first line has the blue button.
	 *
	 * @return void
	 */
	public function test_a_failed_openai_check_alone_has_the_main_button(): void {
		$this->errors = [ 'openai_api_key' => 'Refused' ];
		$html         = $this->render( [], 0 );

		$this->assertStringContainsString( '<a class="button button-primary" href="https://example.com/wp-admin/admin.php?page=ilsej-settings#ilsej-openai_api_key">', $html );
		$this->assertStringContainsString( '<li id="ilsej-need-index" hidden>', $html );
	}

	/**
	 * The settings page shows the same list, without a blue button beside Save and without a run.
	 *
	 * @return void
	 */
	public function test_settings_show_the_same_needs_without_a_main_button(): void {
		$this->errors = [ 'openai_api_key' => 'Refused' ];
		$html         = $this->render( [], 16, false, true );

		$this->assertStringContainsString( 'id="ilsej-need-count">2<', $html );
		$this->assertStringContainsString( '#ilsej-openai_api_key">Fix it</a>', $html );
		$this->assertStringContainsString( 'Indexing sends all 428 published posts again.', $html );
		$this->assertStringContainsString( 'href="https://example.com/wp-admin/admin.php?page=ilsej-indexing">Go to Articles Indexing</a>', $html );
		$this->assertStringNotContainsString( 'button-primary', $html );
		$this->assertStringNotContainsString( 'ilsej-start', $html );
	}

	/**
	 * Before the setup is done the two services wait for a person, with the order in words.
	 *
	 * @return void
	 */
	public function test_setup_counts_the_two_services_and_says_where_to_start(): void {
		$html = $this->render( self::NOT_SET_UP, 0, true );

		$this->assertStringContainsString( 'id="ilsej-need-count">2<', $html );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ) );
		$this->assertStringContainsString( '<b>Google Cloud is not connected</b> Start here.', $html );
		$this->assertStringContainsString( '#ilsej-gcp_json_key">Add the Google key</a>', $html );
		$this->assertStringContainsString( '#ilsej-pinecone_api_key">Add Pinecone</a>', $html );

		$html = $this->render( [ 'pinecone_host' => '' ], 0, true );
		$this->assertStringContainsString( 'id="ilsej-need-count">1<', $html );
		$this->assertStringNotContainsString( 'Start here.', $html );
		$this->assertStringContainsString( '#ilsej-pinecone_host">Add Pinecone</a>', $html );
	}

	/**
	 * The line about a failed phrase key and the figure tell the same story.
	 *
	 * @return void
	 */
	public function test_a_failed_phrase_key_says_what_it_means_for_its_role(): void {
		$text   = fn( $provider, $settings = [] ) => $this->call( 'get_phrase_need_text', $provider, array_merge( self::SETTINGS, $settings ) );
		$figure = fn( $settings = [] ) => $this->call( 'get_phrase_figure', array_merge( self::SETTINGS, $settings ) );

		$this->errors = [ 'openai_api_key' => 'Refused' ];
		$this->assertSame( 'Claude still picks the phrases, but OpenAI cannot step in if Claude fails.', $text( 'openai' ) );
		$this->assertSame( [ 'Claude Opus 5.5', 'OpenAI cannot step in, its key failed the check' ], $figure() );
		$this->assertStringContainsString( 'OpenAI is not chosen', $text( 'openai', [ 'extraction_fallback' => 'none' ] ) );
		$this->assertStringContainsString( 'does not work until a key works', $text( 'openai', [ 'anthropic_api_key' => '' ] ) );

		$this->errors = [ 'anthropic_api_key' => 'Refused' ];
		$this->assertSame( 'OpenAI picks the phrases until Claude works.', $text( 'claude' ) );
		$this->assertSame( [ 'OpenAI', 'Claude comes first, but its key failed the check' ], $figure() );
		$this->assertStringContainsString( 'does not work until a key works', $text( 'claude', [ 'extraction_fallback' => 'none' ] ) );

		$this->errors['openai_api_key'] = 'Refused';
		$this->assertStringContainsString( 'does not work until a key works', $text( 'claude' ) );
		$this->assertSame( 'Nobody now', $figure()[0] );
	}

	/**
	 * The switch that deletes data says in words whether it is on.
	 *
	 * @return void
	 */
	public function test_delete_switch_says_whether_it_is_on(): void {
		Functions\when( 'checked' )->justReturn( '' );
		$this->assertMatchesRegularExpression( '~<p id="ilsej-delete-off"><b>Off.</b>.*<p id="ilsej-delete-warning" class="ilsej-error" hidden>~', $this->render_delete_switch( false ) );
		$this->assertMatchesRegularExpression( '~<p id="ilsej-delete-off" hidden>.*<p id="ilsej-delete-warning" class="ilsej-error"><span><b>On.</b>~', $this->render_delete_switch( true ) );
	}

	/**
	 * Print the switch that deletes data.
	 *
	 * @param bool $is_on Stored value.
	 * @return string HTML.
	 */
	private function render_delete_switch( bool $is_on ): string {
		( new \ReflectionProperty( \ILSEJ_Core::class, 'settings_cache' ) )->setValue( null, [ 'delete_data_on_uninstall' => $is_on ] );
		ob_start();
		$this->call( 'field_delete_data_on_uninstall' );
		return (string) ob_get_clean();
	}

	/**
	 * The line about Pinecone is on the page for the script, and shows without an answer only.
	 *
	 * @return void
	 */
	public function test_no_answer_line_shows_only_without_an_answer(): void {
		$this->assertStringContainsString( '<li id="ilsej-need-answer" hidden data-ilsej-stops>', $this->render( [], 0 ) );
		$this->assertStringContainsString( 'id="ilsej-need" hidden', $this->render( [], 0 ) );
		$this->assertStringContainsString( '<li id="ilsej-need-answer" data-ilsej-stops>', $this->render( [], 0, true ) );

		$this->errors = [ 'pinecone_host' => 'Refused' ];
		$this->assertStringNotContainsString( 'ilsej-need-answer', $this->render( [], 0, true ) );
	}

	/**
	 * A run sends every post, and the page says so before the press.
	 *
	 * @return void
	 */
	public function test_missing_posts_say_that_all_are_sent_again(): void {
		$this->assertStringContainsString( 'Indexing sends all 428 published posts again.', $this->render( [], 16 ) );
		$this->assertStringNotContainsString( 'again', $this->render( [], 428 ) );
	}

	/**
	 * A service that picks phrases is optional: without any key the figure says it, and nothing asks for one.
	 *
	 * @return void
	 */
	public function test_no_phrase_key_is_said_in_the_figure_only(): void {
		$figure  = fn( $settings ) => $this->call( 'get_phrase_figure', array_merge( self::SETTINGS, $settings ) );
		$nobody  = [ 'Nobody yet', 'Bulk Auto Suggestion needs a key. You can still select the text yourself.' ];
		$neither = [
			'extraction_primary'  => 'none',
			'extraction_fallback' => 'none',
		];

		$this->assertStringContainsString( 'id="ilsej-need" hidden', $this->render( self::NO_PHRASE_KEYS, 0 ) );
		$this->assertSame( $nobody, $figure( self::NO_PHRASE_KEYS ) );
		$this->assertSame( $nobody, $figure( $neither ) );
		$this->assertSame(
			$nobody,
			$figure(
				[
					'anthropic_api_key'   => '',
					'extraction_fallback' => 'none',
				]
			),
			'A key of a service that is not chosen does not count.'
		);
		$this->assertSame( [ 'Claude Opus 5.5', 'OpenAI steps in when it fails' ], $figure( [] ) );
		$this->assertSame( [ 'OpenAI', 'Claude comes first, but has no key' ], $figure( [ 'anthropic_api_key' => '' ] ) );
		$this->assertNotSame( $nobody, $figure( array_merge( self::NO_PHRASE_KEYS, [ 'extraction_primary' => 'wp_ai_client' ] ) ), 'The service of WordPress needs no key here.' );
	}

	/**
	 * A key that was entered and failed its check stays a red line, also when it is the only one.
	 *
	 * @return void
	 */
	public function test_a_failed_phrase_key_still_needs_you(): void {
		$this->errors = [ 'anthropic_api_key' => 'Refused' ];
		$settings     = [ 'openai_api_key' => '' ];
		$html         = $this->render( $settings, 0 );

		$this->assertStringContainsString( 'The Anthropic key failed its last check', $html );
		$this->assertStringContainsString( 'id="ilsej-need-count">1<', $html );
		$this->assertStringNotContainsString( 'id="ilsej-need" hidden', $html );
		$this->assertSame( 'Nobody now', $this->call( 'get_phrase_figure', array_merge( self::SETTINGS, $settings ) )[0] );
	}

	/**
	 * A fallback without a usable key is not promised.
	 *
	 * @return void
	 */
	public function test_fallback_text_needs_a_usable_key(): void {
		$text = fn( $fallback, $settings = [] ) => $this->call( 'get_fallback_text', $fallback, array_merge( self::SETTINGS, $settings ) );

		$this->assertSame( 'OpenAI steps in when it fails', $text( 'openai' ) );
		$this->assertSame( 'OpenAI cannot step in without a key', $text( 'openai', [ 'openai_api_key' => '' ] ) );
		$this->assertSame( 'WordPress AI Client steps in when it fails', $text( 'wp_ai_client' ) );
		$this->assertSame( 'Nothing steps in when it fails', $text( 'none' ) );

		$this->errors = [ 'openai_api_key' => 'Refused' ];
		$this->assertSame( 'OpenAI cannot step in, its key failed the check', $text( 'openai' ) );
	}

	/**
	 * Terms with one name show their slug; the others do not.
	 *
	 * @return void
	 */
	public function test_terms_with_the_same_name_show_their_slug(): void {
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'checked' )->justReturn( '' );
		Functions\when( 'get_terms' )->justReturn(
			[
				(object) [
					'name' => 'Reviews',
					'slug' => 'reviews',
				],
				(object) [
					'name' => 'Guides',
					'slug' => 'guides',
				],
				(object) [
					'name' => 'reviews',
					'slug' => 'phones-reviews',
				],
			]
		);
		ob_start();
		$this->call( 'render_term_checkbox_list', [ 'category' ], 'excluded_categories', [ 'phones-reviews' ], 'List', 'Find', 'Help' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<span>Reviews <span class="ak-muted">(reviews)</span></span>', $html );
		$this->assertStringContainsString( '<span>reviews <span class="ak-muted">(phones-reviews)</span></span>', $html );
		$this->assertStringContainsString( '<span>Guides</span>', $html );
	}

	/**
	 * A service without a saved key says that it needs one.
	 *
	 * @return void
	 */
	public function test_the_choice_says_which_key_is_missing(): void {
		Functions\when( 'checked' )->justReturn( '' );
		Functions\when( 'get_option' )->justReturn( [ 'openai_api_key' => 'sample-openai' ] );
		( new \ReflectionProperty( \ILSEJ_Core::class, 'settings_cache' ) )->setValue( null, self::SETTINGS );
		ob_start();
		$this->call( 'field_extraction_primary' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Needs an Anthropic key.', $html );
		$this->assertStringContainsString( 'Uses your OpenAI key.', $html );
	}
}
