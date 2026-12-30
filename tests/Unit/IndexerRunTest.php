<?php
/**
 * Tests for a batch that is still working when its run is stopped or restarted.
 *
 * @package AISemanticInternalLinks
 */

namespace ILSEJ\Tests\Unit;

use Brain\Monkey\Functions;
use ILSEJ_Core;
use ILSEJ_Indexer;

/**
 * A late batch must not touch the queue or the count of a newer run.
 *
 * @covers ILSEJ_Indexer::process_next_batch
 * @covers ILSEJ_Indexer::init_queue
 * @covers ILSEJ_Indexer::stop
 */
class IndexerRunTest extends TestCase {

	/**
	 * Transients in the fake database.
	 *
	 * @var array<string, mixed>
	 */
	private $stored = [];

	/**
	 * Transients this request has read, as WordPress keeps them in memory.
	 *
	 * @var array<string, mixed>
	 */
	private $memory = [];

	/**
	 * Names of the transients the code wrote.
	 *
	 * @var list<string>
	 */
	private $writes = [];

	/**
	 * What another request does while the batch is working.
	 *
	 * @var callable|null
	 */
	private $meanwhile = null;

	/**
	 * Set up fake transients with the memory copy WordPress keeps.
	 *
	 * @return void
	 */
	protected function set_up(): void {
		parent::set_up();
		ILSEJ_Core::invalidate_settings_cache();

		Functions\when( 'get_option' )->justReturn(
			[
				'post_types'           => [ 'post' ],
				'batch_size'           => 10,
				'enable_retry'         => false,
				'enable_rate_limiting' => false,
			]
		);
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( 'wp_cache_delete' )->alias(
			function ( $key ) {
				if ( 'notoptions' === $key ) {
					$this->memory = array_filter(
						$this->memory,
						function ( $value ) {
							return false !== $value;
						}
					);
				} elseif ( false !== ( $this->memory[ str_replace( '_transient_', '', $key ) ] ?? false ) ) {
					// As in WordPress, this drops a value but not the note that there was none.
					unset( $this->memory[ str_replace( '_transient_', '', $key ) ] );
				}
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias(
			function ( $name ) {
				if ( ! array_key_exists( $name, $this->memory ) ) {
					$this->memory[ $name ] = $this->stored[ $name ] ?? false;
				}
				return $this->memory[ $name ];
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $name, $value ) {
				$this->writes[]        = $name;
				$this->stored[ $name ] = $value;
				$this->memory[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $name ) {
				unset( $this->stored[ $name ], $this->memory[ $name ] );
				return true;
			}
		);
		Functions\when( 'get_post' )->alias(
			function () {
				if ( $this->meanwhile ) {
					( $this->meanwhile )();
					$this->meanwhile = null;
				}
				return null;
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
	 * Put a run with 15 posts in the database.
	 *
	 * @return void
	 */
	private function store_run(): void {
		$this->stored = [
			'ilsej_index_run'       => 'first',
			'ilsej_index_queue'     => range( 1, 15 ),
			'ilsej_index_total'     => 15,
			'ilsej_index_processed' => 0,
		];
	}

	/**
	 * Values a second run stores from another request.
	 *
	 * @return array<string, mixed>
	 */
	private function second_run(): array {
		return [
			'ilsej_index_run'       => 'second',
			'ilsej_index_queue'     => range( 1, 20 ),
			'ilsej_index_total'     => 20,
			'ilsej_index_processed' => 0,
		];
	}

	/**
	 * Without a restart a batch counts its posts.
	 *
	 * @return void
	 */
	public function test_batch_of_the_current_run_is_counted(): void {
		$this->store_run();
		$answer = ILSEJ_Indexer::process_next_batch();

		$this->assertSame( 10, $answer['processed'] );
		$this->assertSame( range( 11, 15 ), $this->stored['ilsej_index_queue'] );
	}

	/**
	 * A late batch adds nothing to a run started in the meantime.
	 *
	 * @return void
	 */
	public function test_late_batch_does_not_count_in_a_new_run(): void {
		$this->store_run();
		$this->meanwhile = function () {
			$this->stored = $this->second_run();
		};
		$answer          = ILSEJ_Indexer::process_next_batch();

		$this->assertSame( $this->second_run(), $this->stored );
		$this->assertFalse( $answer['finished'] );
		$this->assertTrue( $answer['stale'] );
		$this->assertSame( 20, $answer['total'] );
	}

	/**
	 * A batch of a run without an id is still told apart from a run that has one.
	 *
	 * @return void
	 */
	public function test_late_batch_without_a_run_id_does_not_count_in_a_new_run(): void {
		$this->store_run();
		unset( $this->stored['ilsej_index_run'] );
		$this->meanwhile = function () {
			$this->stored = $this->second_run();
		};
		ILSEJ_Indexer::process_next_batch();

		$this->assertSame( $this->second_run(), $this->stored );
	}

	/**
	 * No batch writes the run id, so a late one cannot bring an old id back.
	 *
	 * @return void
	 */
	public function test_batch_never_writes_the_run_id(): void {
		$this->store_run();
		ILSEJ_Indexer::process_next_batch();

		$this->assertContains( 'ilsej_index_queue', $this->writes );
		$this->assertNotContains( 'ilsej_index_run', $this->writes );
	}

	/**
	 * A late batch that fails does not put the old queue back.
	 *
	 * @return void
	 */
	public function test_late_failure_does_not_replace_the_new_queue(): void {
		$this->store_run();
		Functions\when( 'get_post' )->justReturn(
			(object) [
				'post_status'  => 'publish',
				'post_content' => '',
				'post_type'    => 'post',
			]
		);
		Functions\when( 'get_the_title' )->justReturn( 'Title' );
		Functions\when( 'get_post_time' )->justReturn( '2026-01-01' );
		Functions\when( 'get_the_category' )->justReturn( [] );
		Functions\when( 'get_post_type' )->justReturn( 'post' );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_the_excerpt' )->justReturn( '' );
		Functions\when( 'get_object_taxonomies' )->justReturn( [ 'category', 'post_tag' ] );
		Functions\when( 'get_permalink' )->alias(
			function () {
				$this->stored = $this->second_run();
				return 'https://example.com/a/';
			}
		);
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		// The run is restarted while the batch is prepared. Without a Google Cloud key the batch then fails.
		$answer = ILSEJ_Indexer::process_next_batch();

		$this->assertSame( $this->second_run(), $this->stored );
		$this->assertArrayNotHasKey( 'skipped', $answer );
	}

	/**
	 * A late batch leaves nothing behind after a stop.
	 *
	 * @return void
	 */
	public function test_late_batch_after_stop_writes_nothing(): void {
		$this->store_run();
		$this->meanwhile = function () {
			$this->stored = [];
		};
		ILSEJ_Indexer::process_next_batch();

		$this->assertSame( [], $this->stored );
	}

	/**
	 * Each start gets its own run id, and a stop removes it.
	 *
	 * @return void
	 */
	public function test_start_sets_a_run_id_and_stop_removes_it(): void {
		Functions\when( 'wp_generate_uuid4' )->justReturn( 'new-run' );
		Functions\when( 'get_posts' )->justReturn( [ 1, 2 ] );
		ILSEJ_Indexer::init_queue();
		$this->assertSame( 'new-run', $this->stored['ilsej_index_run'] );

		ILSEJ_Indexer::stop();
		$this->assertSame( [], $this->stored );
	}

	/**
	 * With an object cache the id is read past the copy in memory.
	 *
	 * @return void
	 */
	public function test_object_cache_is_read_with_force(): void {
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		Functions\expect( 'wp_cache_get' )->once()->with( 'ilsej_index_run', 'transient', true )->andReturn( 'abc' );

		$this->assertSame( 'abc', self::invoke_private( ILSEJ_Indexer::class, 'get_run_id' ) );
	}
}
