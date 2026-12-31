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
	 * Errors of the last key check.
	 *
	 * @var array<string, string>
	 */
	private $errors = [];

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
	 * @param array<string, mixed> $settings  Settings that differ.
	 * @param int                  $missing   Posts that are not in the index.
	 * @param bool                 $no_answer Whether Pinecone did not answer.
	 * @return string HTML.
	 */
	private function render( array $settings, int $missing, bool $no_answer = false ): string {
		$needs = $this->call( 'get_needs', array_merge( self::SETTINGS, $settings ), $no_answer );
		ob_start();
		$this->call( 'render_needs', $needs, $missing, 428 );
		return (string) ob_get_clean();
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
			'Google key failed'                => [ [ 'gcp_json_key' ], [], false, 16, 'is-bad', 'Check failed' ],
			'Pinecone key failed, no answer'   => [ [ 'pinecone_api_key' ], [], true, 0, 'is-bad', 'Check failed' ],
			'Pinecone address failed'          => [ [ 'pinecone_host' ], [], false, 0, 'is-bad', 'Check failed' ],
			'no answer'                        => [ [], [], true, 0, 'is-bad', 'No answer' ],
			'Google key failed and no answer'  => [ [ 'gcp_json_key' ], [], true, 0, 'is-bad', 'Check failed' ],
			'OpenAI key failed'                => [ [ 'openai_api_key' ], [], false, 0, 'is-wait', 'Needs attention' ],
			'OpenAI key failed, posts missing' => [ [ 'openai_api_key' ], [], false, 16, 'is-wait', '16 posts missing' ],
			'error of a key removed since'     => [ [ 'openai_api_key' ], [ 'openai_api_key' => '' ], false, 0, 'is-live', 'Ready' ],
			'no phrase key was ever entered'   => [ [], self::NO_PHRASE_KEYS, false, 0, 'is-live', 'Ready' ],
			'the only phrase key failed'       => [ [ 'anthropic_api_key' ], [ 'openai_api_key' => '' ], false, 0, 'is-wait', 'Needs attention' ],
		];
	}

	/**
	 * Green shows only when nothing is open, and red when indexing cannot work.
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
	 * The line about Pinecone is on the page for the script, and shows without an answer only.
	 *
	 * @return void
	 */
	public function test_no_answer_line_shows_only_without_an_answer(): void {
		$this->assertStringContainsString( '<li id="ilsej-need-answer" hidden>', $this->render( [], 0 ) );
		$this->assertStringContainsString( 'id="ilsej-need" hidden', $this->render( [], 0 ) );
		$this->assertStringContainsString( '<li id="ilsej-need-answer">', $this->render( [], 0, true ) );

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
		$this->assertSame( 'OpenAI steps in when it fails', $figure( [ 'anthropic_api_key' => '' ] )[1] );
		$this->assertNotSame( $nobody, $figure( array_merge( self::NO_PHRASE_KEYS, [ 'extraction_primary' => 'wp_ai_client' ] ) ), 'The service of WordPress needs no key here.' );
	}

	/**
	 * A key that was entered and failed its check stays a red line, and the figure names its service.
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
		$this->assertNotSame( 'Nobody yet', $this->call( 'get_phrase_figure', array_merge( self::SETTINGS, $settings ) )[0] );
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
}
