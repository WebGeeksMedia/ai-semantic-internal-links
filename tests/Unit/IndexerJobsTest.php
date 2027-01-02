<?php
/**
 * Tests for the jobs that keep the index in step with the site: which site may
 * write, what happens after a failure, and what leaves the index.
 *
 * @package AISemanticInternalLinks
 */

namespace ILSEJ\Tests\Unit;

use Brain\Monkey\Functions;
use ILSEJ_Core;
use ILSEJ_Indexer;

/**
 * Cron jobs with a fake database, a fake schedule and fake services.
 *
 * @covers ILSEJ_Indexer
 */
class IndexerJobsTest extends TestCase {

	/**
	 * Options in the fake database.
	 *
	 * @var array<string, mixed>
	 */
	private $options = [];

	/**
	 * Scheduled events: [hook, arguments, seconds from now].
	 *
	 * @var list<array{0: string, 1: array<mixed>, 2: int}>
	 */
	private $events = [];

	/**
	 * Requests sent: [url, decoded body].
	 *
	 * @var list<array{0: string, 1: mixed}>
	 */
	private $requests = [];

	/**
	 * Transients deleted.
	 *
	 * @var list<string>
	 */
	private $deleted = [];

	/**
	 * HTTP status of every answer of Pinecone.
	 *
	 * @var int
	 */
	private $status = 200;

	/**
	 * Posts by ID.
	 *
	 * @var array<int, object>
	 */
	private $posts = [];

	/**
	 * PHP's error_log setting before this test.
	 *
	 * @var string
	 */
	private $previous_log = '';

	/**
	 * Set up a live site at example.com with two posts and a page.
	 *
	 * @return void
	 */
	protected function set_up(): void {
		parent::set_up();
		$this->options = [
			'home'                 => 'https://www.example.com',
			ILSEJ_Core::OPTION_KEY => [
				'pinecone_host'        => 'https://demo-index.svc.pinecone.io',
				'pinecone_api_key'     => 'not-a-real-key',
				'post_types'           => [ 'post' ],
				'enable_retry'         => false,
				'enable_rate_limiting' => false,
			],
		];
		$this->posts   = [
			1 => $this->make_post( 'post' ),
			2 => $this->make_post( 'post', 'secret' ),
			3 => $this->make_post( 'page' ),
		];
		self::set_private_property( ILSEJ_Core::class, 'settings_cache', $this->options[ ILSEJ_Core::OPTION_KEY ] );

		Functions\when( 'untrailingslashit' )->alias( static fn( $text ) => rtrim( $text, '/' ) );
		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->options[ $name ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'get_post' )->alias( fn( $id ) => $this->posts[ $id ] ?? null );
		Functions\when( 'get_posts' )->alias(
			fn( $args ) => array_keys( array_filter( $this->posts, static fn( $post ) => in_array( $post->post_type, (array) $args['post_type'], true ) ) )
		);
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( $time, $hook, $args ) {
				$this->events[] = [ $hook, $args, $time - time() ];
				return true;
			}
		);
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'delete_transient' )->alias(
			function ( $name ) {
				$this->deleted[] = $name;
				return true;
			}
		);
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) {
				$this->requests[] = [ $url, json_decode( $args['body'], true ) ];
				if ( false !== strpos( $url, 'googleapis' ) ) {
					return [ 200, '{"predictions":[{"embeddings":{"values":[0.1]}}]}' ];
				}
				return [ $this->status, 200 === $this->status ? '{"upsertedCount":1}' : 'Error' ];
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $response ) => $response[0] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $response ) => $response[1] );

		// A cached Google access token, so no test needs a service account key.
		$iv    = str_repeat( 'i', 16 );
		$token = base64_encode( $iv . openssl_encrypt( 'token', 'aes-256-cbc', 'salt', 0, $iv ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- same format as the plugin's token cache.
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		Functions\when( 'get_transient' )->alias( static fn( $name ) => 0 === strpos( $name, 'ilsej_gcp_token_' ) ? $token : false );

		Functions\when( 'get_the_title' )->justReturn( 'Title' );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_the_excerpt' )->justReturn( '' );
		Functions\when( 'get_permalink' )->justReturn( 'https://www.example.com/a/' );
		Functions\when( 'get_post_time' )->justReturn( '2026-01-01' );
		Functions\when( 'get_post_type' )->justReturn( 'post' );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );

		$this->previous_log = (string) ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- the failures of these tests are wanted.
	}

	/**
	 * Forget the settings of a test.
	 *
	 * @return void
	 */
	protected function tear_down(): void {
		ini_set( 'error_log', $this->previous_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restore the setting.
		self::set_private_property( ILSEJ_Core::class, 'settings_cache', null );
		parent::tear_down();
	}

	/**
	 * A published post.
	 *
	 * @param string $type     Post type.
	 * @param string $password Password, or an empty string.
	 * @return object
	 */
	private function make_post( string $type, string $password = '' ): object {
		return (object) [
			'post_status'   => 'publish',
			'post_type'     => $type,
			'post_password' => $password,
			'post_content'  => '',
		];
	}

	/**
	 * Requests sent to one endpoint of Pinecone.
	 *
	 * @param string $path End of the address.
	 * @return list<mixed> Bodies.
	 */
	private function sent( string $path ): array {
		return array_column( array_filter( $this->requests, static fn( $request ) => str_ends_with( $request[0], $path ) ), 1 );
	}

	/**
	 * An install from before this version goes on, and its site becomes the one that writes.
	 *
	 * @return void
	 */
	public function test_first_site_goes_on_and_is_noted(): void {
		ILSEJ_Indexer::cron_handle_index( 1 );

		$this->assertCount( 1, $this->sent( '/vectors/upsert' ) );
		$this->assertSame( '', ILSEJ_Indexer::get_other_site() );
		$this->assertStringNotContainsString( 'example.com', $this->options[ ILSEJ_Indexer::SITE_OPTION ]['site'] );
	}

	/**
	 * A copy of the site changes nothing in the index, by cron or by a run.
	 *
	 * @return void
	 */
	public function test_copy_of_the_site_does_not_write(): void {
		ILSEJ_Indexer::claim_index();
		$this->options['home'] = 'https://staging.example.com';

		ILSEJ_Indexer::claim_index();
		ILSEJ_Indexer::cron_handle_index( 1 );
		ILSEJ_Indexer::cron_handle_index( 2 );
		ILSEJ_Indexer::cron_handle_delete( 1 );
		ILSEJ_Indexer::cron_handle_prune( [ 'page' ], [ 1 ] );

		$this->assertFalse( ILSEJ_Indexer::init_queue() );
		$this->assertSame( [], $this->requests );
		$this->assertSame( 'example.com', ILSEJ_Indexer::get_other_site() );
	}

	/**
	 * A change of scheme or "www." is the same site.
	 *
	 * @return void
	 */
	public function test_scheme_and_www_do_not_make_another_site(): void {
		ILSEJ_Indexer::claim_index();
		$this->options['home'] = 'http://example.com/';

		$this->assertSame( '', ILSEJ_Indexer::get_other_site() );
	}

	/**
	 * A site that moved takes the index over, and a copy with an index of its own may write.
	 *
	 * @return void
	 */
	public function test_take_over_and_own_index(): void {
		ILSEJ_Indexer::claim_index();
		$this->options['home'] = 'https://example.org';
		ILSEJ_Indexer::claim_index( true );
		$this->assertSame( '', ILSEJ_Indexer::get_other_site() );

		$this->options['home'] = 'https://staging.example.org';
		$this->assertSame( 'example.org', ILSEJ_Indexer::get_other_site() );
		$this->options[ ILSEJ_Core::OPTION_KEY ]['pinecone_host'] = 'https://test-index.svc.pinecone.io';
		$this->assertSame( '', ILSEJ_Indexer::get_other_site() );
	}

	/**
	 * A job that met a busy service runs again with growing waits, then stays on the list.
	 *
	 * @return void
	 */
	public function test_busy_service_reschedules_the_job(): void {
		$this->status = 503;
		for ( $i = 0; $i < 6; $i++ ) {
			ILSEJ_Indexer::cron_handle_index( 1 );
		}

		$this->assertSame( array_fill( 0, 5, ILSEJ_Indexer::CRON_INDEX_HOOK ), array_column( $this->events, 0 ) );
		$this->assertSame( [ [ 1 ], [ 1 ], [ 1 ], [ 1 ], [ 1 ] ], array_column( $this->events, 1 ) );
		$this->assertSame( [ 60, 300, 1800, 7200, 43200 ], array_column( $this->events, 2 ) );
		$this->assertSame( [ 1 ], array_keys( ILSEJ_Indexer::get_failed_posts( true ) ) );

		$this->status = 200;
		ILSEJ_Indexer::cron_handle_index( 1 );
		$this->assertSame( [], ILSEJ_Indexer::get_failed_posts() );
	}

	/**
	 * A failed delete runs again too, and an error that will not go away does not.
	 *
	 * @return void
	 */
	public function test_failed_delete_and_lasting_error(): void {
		$this->posts[1]->post_status = 'draft';

		$this->status = 429;
		ILSEJ_Indexer::cron_handle_delete( 1 );
		$this->assertSame( [ [ ILSEJ_Indexer::CRON_DELETE_HOOK, [ 1 ], 60 ] ], $this->events );
		$this->assertSame( [], ILSEJ_Indexer::get_failed_posts( true ) );

		$this->events = [];
		$this->status = 401;
		ILSEJ_Indexer::cron_handle_delete( 3 );
		$this->assertSame( [], $this->events );
		$this->assertSame( [ 3 ], array_keys( ILSEJ_Indexer::get_failed_posts( true ) ) );
	}

	/**
	 * More failures than the list shows do not make a waiting job start over.
	 *
	 * @return void
	 */
	public function test_many_failures_keep_the_count_of_waiting_jobs(): void {
		$this->status = 503;
		ILSEJ_Indexer::cron_handle_index( 1 );
		for ( $id = 1001; $id <= 1250; $id++ ) {
			$this->posts[ $id ] = $this->make_post( 'post' );
			ILSEJ_Indexer::cron_handle_index( $id );
		}
		$this->events = [];
		ILSEJ_Indexer::cron_handle_index( 1 );
		$this->assertSame( [ [ ILSEJ_Indexer::CRON_INDEX_HOOK, [ 1 ], 300 ] ], $this->events, 'The second wait, not the first again.' );

		// Jobs that were given up are cut to the newest 200, and take no waiting job with them.
		$this->status = 401;
		for ( $id = 2001; $id <= 2250; $id++ ) {
			ILSEJ_Indexer::cron_handle_delete( $id );
		}
		$this->assertSame( range( 2051, 2250 ), array_keys( ILSEJ_Indexer::get_failed_posts( true ) ) );
		$this->assertSame( 2, ILSEJ_Indexer::get_failed_posts()[1]['tries'] );
	}

	/**
	 * A delete that runs again leaves the vector of a post that is public again.
	 *
	 * @return void
	 */
	public function test_late_delete_spares_a_post_that_is_public_again(): void {
		$this->posts[1]->post_status = 'draft';
		$this->status                = 503;
		ILSEJ_Indexer::cron_handle_delete( 1 );
		$this->assertSame( [ ILSEJ_Indexer::CRON_DELETE_HOOK ], array_column( $this->events, 0 ) );

		$this->posts[1]->post_status = 'publish';
		$this->status                = 200;
		$this->requests              = [];
		ILSEJ_Indexer::cron_handle_delete( 1 );
		$this->assertSame( [], $this->requests );
		$this->assertSame( [], ILSEJ_Indexer::get_failed_posts() );

		// The count of an index job that waits for its next try stays.
		$this->status = 503;
		ILSEJ_Indexer::cron_handle_index( 1 );
		ILSEJ_Indexer::cron_handle_delete( 1 );
		$this->assertSame( 'index', ILSEJ_Indexer::get_failed_posts()[1]['action'] );
	}

	/**
	 * An index job that runs again after its post type was unticked does not bring the vector back.
	 *
	 * @return void
	 */
	public function test_late_index_job_of_an_unticked_type_removes_the_vector(): void {
		ILSEJ_Indexer::cron_handle_index( 3 ); // A page, which is not indexed.

		$this->assertSame( [], $this->sent( '/vectors/upsert' ) );
		$this->assertSame( [ [ 'ids' => [ '3' ] ] ], $this->sent( '/vectors/delete' ) );
	}

	/**
	 * An extra page that got a password leaves the index at the next run, and the count stays right.
	 *
	 * @return void
	 */
	public function test_extra_page_with_a_password_leaves_the_index(): void {
		$this->posts[3] = $this->make_post( 'page', 'secret' );
		$settings       = [ 'indexed_page_ids' => [ 3, 99 ] ] + $this->options[ ILSEJ_Core::OPTION_KEY ];
		self::set_private_property( ILSEJ_Core::class, 'settings_cache', $settings );
		Functions\when( 'wp_generate_uuid4' )->justReturn( 'run' );
		Functions\when( 'get_posts' )->alias( static fn( $args ) => $args['has_password'] ? [ 2 ] : [ 1 ] );
		Functions\when( 'wp_count_posts' )->justReturn( (object) [ 'publish' => 2 ] );

		$this->assertTrue( ILSEJ_Indexer::init_queue() );
		$this->assertSame( [ [ ILSEJ_Indexer::CRON_PRUNE_HOOK, [ [], [ 2, 3 ], 1 ], 10 ] ], $this->events );
		$this->assertSame( 1, ILSEJ_Indexer::get_total_post_count() );

		ILSEJ_Indexer::cron_handle_prune( ...$this->events[0][1] );
		$this->assertSame( [ [ 'ids' => [ '2', '3' ] ] ], $this->sent( '/vectors/delete' ) );
	}

	/**
	 * A new vector makes the stored list of related posts old.
	 *
	 * @return void
	 */
	public function test_related_posts_are_cleared_after_the_upsert(): void {
		ILSEJ_Indexer::cron_handle_index( 1 );

		$this->assertContains( 'ilsej_related_1_post', $this->deleted );
	}

	/**
	 * The text of a post with a password is not sent, and its vector goes.
	 *
	 * @return void
	 */
	public function test_post_with_a_password_leaves_the_index(): void {
		ILSEJ_Indexer::cron_handle_index( 2 );

		$this->assertSame( [], $this->sent( ':predict' ) );
		$this->assertSame( [ [ 'ids' => [ '2' ] ] ], $this->sent( '/vectors/delete' ) );
	}

	/**
	 * A published post that is deleted without the trash loses its vector.
	 *
	 * @return void
	 */
	public function test_post_deleted_for_good_leaves_the_index(): void {
		ILSEJ_Indexer::handle_before_delete_post( 1 );
		ILSEJ_Indexer::handle_before_delete_post( 3 ); // A page, which is not indexed.

		$this->assertSame( [ [ ILSEJ_Indexer::CRON_DELETE_HOOK, [ 1 ], 10 ] ], $this->events );
	}

	/**
	 * Unticking a post type or removing an extra page removes the vectors, if it is still so five minutes later.
	 *
	 * @return void
	 */
	public function test_unticked_post_type_leaves_the_index(): void {
		$new = $this->options[ ILSEJ_Core::OPTION_KEY ];
		$old = [
			'post_types'       => [ 'post', 'page' ],
			'indexed_page_ids' => [ 1 ],
		] + $new;
		Functions\when( 'post_type_exists' )->alias( static fn( $type ) => in_array( $type, [ 'post', 'page' ], true ) );
		ILSEJ_Indexer::handle_settings_change( $new, $new );
		$this->assertSame( [], $this->events );

		// Products have no box on the page while their plugin is switched off.
		ILSEJ_Indexer::handle_settings_change( [ 'post_types' => [ 'post', 'product' ] ] + $new, $new );
		$this->assertSame( [], $this->events, 'The type of a switched-off plugin stays in the index.' );

		ILSEJ_Indexer::handle_settings_change( $old, $new );
		$this->assertSame( [ [ ILSEJ_Indexer::CRON_PRUNE_HOOK, [ [ 'page' ], [ 1 ], 1 ], 300 ] ], $this->events );

		ILSEJ_Indexer::cron_handle_prune( ...$this->events[0][1] );
		$this->assertSame( [ [ 'ids' => [ '3' ] ] ], $this->sent( '/vectors/delete' ), 'Post 1 is indexed by its type and stays.' );

		$this->requests = [];
		self::set_private_property( ILSEJ_Core::class, 'settings_cache', $old );
		ILSEJ_Indexer::cron_handle_prune( [ 'page' ], [] );
		$this->assertSame( [], $this->requests );
	}
}
