<?php
/**
 * Tests for ilsej_anchor_slug_from_url(): only the URL path becomes the slug.
 *
 * @package AISemanticInternalLinks
 */

namespace ILSEJ\Tests\Unit;

use Brain\Monkey\Functions;

/**
 * Test suite for the slug extractor used by the anchor relevance gate.
 *
 * @covers ::ilsej_anchor_slug_from_url
 */
class AnchorSlugFromUrlTest extends TestCase {

	/**
	 * Set up — pass-through apply_filters so default lists win.
	 *
	 * @return void
	 */
	protected function set_up(): void {
		parent::set_up();
		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) {
				return $value;
			}
		);
	}

	/**
	 * A plain permalink has no path slug, so the slug is empty, never the query string.
	 *
	 * @return void
	 */
	public function test_plain_permalink_gives_empty_slug(): void {
		$this->assertSame( '', ilsej_anchor_slug_from_url( 'https://example.com/?p=123' ) );
		$this->assertSame( '', ilsej_anchor_slug_from_url( 'https://example.com/index.php?p=123' ) );
		$this->assertSame( '', ilsej_anchor_slug_from_url( 'https://example.com' ) );
	}

	/**
	 * Query arguments after a pretty path are dropped.
	 *
	 * @return void
	 */
	public function test_query_args_are_dropped(): void {
		$this->assertSame( 'hoodie', ilsej_anchor_slug_from_url( 'https://example.com/product/hoodie/?attribute_pa_color=blue' ) );
		$this->assertSame( 'hoodie', ilsej_anchor_slug_from_url( 'https://example.com/product/hoodie?attribute_pa_color=blue&utm_source=x' ) );
	}

	/**
	 * A fragment is dropped.
	 *
	 * @return void
	 */
	public function test_fragment_is_dropped(): void {
		$this->assertSame( 'bitcoin-fees', ilsej_anchor_slug_from_url( 'https://example.com/guides/bitcoin-fees/#how-fees-work' ) );
		$this->assertSame( 'bitcoin-fees', ilsej_anchor_slug_from_url( 'https://example.com/guides/bitcoin-fees?x=1#top' ) );
	}

	/**
	 * Empty input gives an empty slug.
	 *
	 * @return void
	 */
	public function test_empty_url_gives_empty_slug(): void {
		$this->assertSame( '', ilsej_anchor_slug_from_url( '' ) );
	}

	/**
	 * Pretty permalinks, paths and bare slugs keep their previous result.
	 *
	 * @return void
	 */
	public function test_pretty_permalink_unchanged(): void {
		$this->assertSame( 'cve-2026-8452', ilsej_anchor_slug_from_url( 'https://example.com/news/cve-2026-8452/' ) );
		$this->assertSame( 'cve-2026-8452', ilsej_anchor_slug_from_url( 'https://example.com/news/cve-2026-8452' ) );
		$this->assertSame( 'pump-fun', ilsej_anchor_slug_from_url( '/guides/pump-fun/' ) );
		$this->assertSame( 'pump-fun', ilsej_anchor_slug_from_url( 'pump-fun' ) );
	}

	/**
	 * The relevance gate reads the real slug when the target URL carries query args.
	 *
	 * Before the fix the "slug" was "?attribute_pa_color=blue", so a lowercase
	 * word found only in the slug was rejected.
	 *
	 * @return void
	 */
	public function test_gate_reads_slug_behind_query_args(): void {
		$this->assertTrue(
			ilsej_is_anchor_relevant( 'hoodie', '', 'Winter Collection', 'https://example.com/product/hoodie/?attribute_pa_color=blue' )
		);
		$this->assertFalse(
			ilsej_is_anchor_relevant( 'hoodie', '', 'Winter Collection', 'https://example.com/?p=123' )
		);
	}
}
