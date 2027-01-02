<?php
/**
 * Tests for what is left after deactivating and deleting the plugin.
 *
 * @package AISemanticInternalLinks
 */

namespace ILSEJ\Tests\Unit;

use Brain\Monkey\Functions;

/**
 * Deleting the plugin on one site and on a network.
 *
 * @covers ::ilsej_uninstall_site
 */
class UninstallTest extends TestCase {

	/**
	 * Every site of a network is cleaned under its own choice, and no job stays anywhere.
	 *
	 * Uninstall.php runs once per process, so both cases are in one test.
	 *
	 * @return void
	 */
	public function test_each_site_of_a_network_is_cleaned(): void {
		$site    = 0;
		$jobs    = [];
		$options = [];
		$gone    = [];
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_sites' )->justReturn( [ 1, 2 ] );
		Functions\when( 'switch_to_blog' )->alias(
			static function ( $id ) use ( &$site ) {
				$site = $id;
			}
		);
		Functions\when( 'restore_current_blog' )->justReturn( true );
		Functions\when( 'wp_unschedule_hook' )->alias(
			static function ( $hook ) use ( &$site, &$jobs ) {
				$jobs[ $site ][] = $hook;
				return 1;
			}
		);
		Functions\when( 'get_option' )->alias(
			static function () use ( &$site ) {
				return [ 'delete_data_on_uninstall' => 2 === $site ];
			}
		);
		Functions\when( 'delete_option' )->alias(
			static function ( $name ) use ( &$site, &$options ) {
				$options[ $site ][] = $name;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			static function ( $name ) use ( &$gone ) {
				$gone[] = $name;
				return true;
			}
		);
		$GLOBALS['wpdb'] = new class() { // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress in unit tests.
			/**
			 * Options table.
			 *
			 * @var string
			 */
			public $options = 'wp_options';

			/**
			 * Queries run.
			 *
			 * @var list<string>
			 */
			public $queries = [];

			/**
			 * Return the text as it is.
			 *
			 * @param string $text Text.
			 * @return string
			 */
			public function esc_like( string $text ): string {
				return $text;
			}

			/**
			 * Put the values into the query.
			 *
			 * @param string $query   Query.
			 * @param mixed  ...$args Values.
			 * @return string
			 */
			public function prepare( string $query, ...$args ): string {
				return vsprintf( $query, $args );
			}

			/**
			 * Note a query.
			 *
			 * @param string $query Query.
			 * @return int
			 */
			public function query( string $query ): int {
				$this->queries[] = $query;
				return 1;
			}
		};

		define( 'WP_UNINSTALL_PLUGIN', 'test' );
		require ILSEJ_DIR . 'uninstall.php';

		$hooks = [ 'ilsej_async_index_event', 'ilsej_async_delete_event', 'ilsej_async_prune_event' ];
		$this->assertSame(
			[
				1 => $hooks,
				2 => $hooks,
			],
			$jobs
		);
		$this->assertSame( [ 2 ], array_keys( $options ) );
		$this->assertContains( 'ilsej_settings', $options[2] );
		$this->assertContains( 'ilsej_index_vector_count', $gone );
		$this->assertContains( 'ilsej_rate_key_check', $gone );
		$this->assertStringContainsString( '_transient_timeout_ilsej_editor_', implode( ' ', $GLOBALS['wpdb']->queries ) );
		unset( $GLOBALS['wpdb'] );
	}
}
