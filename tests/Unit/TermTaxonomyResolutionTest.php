<?php
/**
 * Tests for the category-like / tag-like taxonomy resolution per post type.
 *
 * @package AISemanticInternalLinks
 */

namespace ILSEJ\Tests\Unit;

use Brain\Monkey\Functions;

/**
 * Test suite for taxonomy resolution and the indexer's term metadata.
 *
 * @covers ::ilsej_term_taxonomy_for_post_type
 * @covers ::ilsej_category_taxonomy_for_post_type
 * @covers ::ilsej_tag_taxonomy_for_post_type
 * @covers ::ilsej_term_taxonomies_for_post_types
 * @covers ILSEJ_Indexer::get_primary_cat
 * @covers ILSEJ_Indexer::get_post_tags
 */
class TermTaxonomyResolutionTest extends TestCase {

	/**
	 * Set up — taxonomies registered per post type, as WordPress would report them.
	 *
	 * @return void
	 */
	protected function set_up(): void {
		parent::set_up();
		$tax = static function ( bool $hierarchical, bool $is_public = true ) {
			return (object) [
				'hierarchical' => $hierarchical,
				'public'       => $is_public,
			];
		};
		$map = [
			'post'    => [
				'category'    => $tax( true ),
				'post_tag'    => $tax( false ),
				'post_format' => $tax( false ),
			],
			'page'    => [],
			'product' => [
				'product_type'       => $tax( false, false ),
				'product_visibility' => $tax( false, false ),
				'product_cat'        => $tax( true ),
				'product_tag'        => $tax( false ),
			],
			'recipe'  => [
				'post_format' => $tax( false ),
				'cuisine'     => $tax( true ),
				'ingredient'  => $tax( false ),
			],
			'note'    => [
				'post_format' => $tax( false ),
				'internal'    => $tax( true, false ),
			],
		];
		Functions\when( 'get_object_taxonomies' )->alias(
			static function ( $post_type ) use ( $map ) {
				return $map[ $post_type ] ?? [];
			}
		);
	}

	/**
	 * A type with no taxonomies resolves to nothing.
	 *
	 * @return void
	 */
	public function test_type_without_taxonomies_resolves_to_nothing(): void {
		$this->assertSame( '', ilsej_category_taxonomy_for_post_type( 'page' ) );
		$this->assertSame( '', ilsej_tag_taxonomy_for_post_type( 'page' ) );
		$this->assertSame( '', ilsej_category_taxonomy_for_post_type( 'unregistered' ) );
		$this->assertSame( '', ilsej_category_taxonomy_for_post_type( '' ) );
	}

	/**
	 * Non-public taxonomies and post_format are never picked.
	 *
	 * @return void
	 */
	public function test_private_taxonomies_and_post_format_are_skipped(): void {
		$this->assertSame( '', ilsej_category_taxonomy_for_post_type( 'note' ) );
		$this->assertSame( '', ilsej_tag_taxonomy_for_post_type( 'note' ) );
	}

	/**
	 * Non-public product taxonomies do not win over product_tag.
	 *
	 * @return void
	 */
	public function test_product_hidden_taxonomies_do_not_win(): void {
		$this->assertNotSame( 'product_type', ilsej_tag_taxonomy_for_post_type( 'product' ) );
		$this->assertNotSame( 'product_visibility', ilsej_tag_taxonomy_for_post_type( 'product' ) );
	}

	/**
	 * Posts keep category / post_tag.
	 *
	 * @return void
	 */
	public function test_post_resolves_to_core_taxonomies(): void {
		$this->assertSame( 'category', ilsej_category_taxonomy_for_post_type( 'post' ) );
		$this->assertSame( 'post_tag', ilsej_tag_taxonomy_for_post_type( 'post' ) );
	}

	/**
	 * Products resolve to product_cat / product_tag.
	 *
	 * @return void
	 */
	public function test_product_resolves_to_product_taxonomies(): void {
		$this->assertSame( 'product_cat', ilsej_category_taxonomy_for_post_type( 'product' ) );
		$this->assertSame( 'product_tag', ilsej_tag_taxonomy_for_post_type( 'product' ) );
	}

	/**
	 * A custom type uses its first public taxonomy of each shape.
	 *
	 * @return void
	 */
	public function test_custom_type_uses_first_public_taxonomy_of_each_shape(): void {
		$this->assertSame( 'cuisine', ilsej_category_taxonomy_for_post_type( 'recipe' ) );
		$this->assertSame( 'ingredient', ilsej_tag_taxonomy_for_post_type( 'recipe' ) );
	}

	/**
	 * The settings and filter lists keep the core taxonomy first and add the rest once.
	 *
	 * @return void
	 */
	public function test_taxonomy_lists_for_post_types(): void {
		$this->assertSame( [ 'category' ], ilsej_term_taxonomies_for_post_types( [ 'post', 'page' ], true ) );
		$this->assertSame( [ 'category' ], ilsej_term_taxonomies_for_post_types( [ 'page' ], true ) );
		$this->assertSame( [ 'category', 'product_cat' ], ilsej_term_taxonomies_for_post_types( [ 'post', 'page', 'product', 'product' ], true ) );
		$this->assertSame( [ 'post_tag', 'product_tag' ], ilsej_term_taxonomies_for_post_types( [ 'post', 'product', 7 ], false ) );
	}

	/**
	 * The indexer reads posts through get_the_category() / get_the_tags(), as before.
	 *
	 * @return void
	 */
	public function test_indexer_post_metadata_unchanged(): void {
		Functions\when( 'get_post_type' )->justReturn( 'post' );
		Functions\expect( 'get_the_category' )->once()->with( 10 )->andReturn(
			[ (object) [ 'slug' => 'guides' ], (object) [ 'slug' => 'news' ] ]
		);
		Functions\expect( 'get_the_tags' )->once()->with( 10 )->andReturn(
			[ (object) [ 'slug' => 'fees' ], (object) [ 'slug' => 'wallets' ] ]
		);
		Functions\expect( 'get_the_terms' )->never();

		$this->assertSame( 'guides', self::invoke_private( 'ILSEJ_Indexer', 'get_primary_cat', [ 10 ] ) );
		$this->assertSame( [ 'fees', 'wallets' ], self::invoke_private( 'ILSEJ_Indexer', 'get_post_tags', [ 10 ] ) );
	}

	/**
	 * The indexer reads product_cat / product_tag for products.
	 *
	 * @return void
	 */
	public function test_indexer_product_metadata_uses_product_taxonomies(): void {
		Functions\when( 'get_post_type' )->justReturn( 'product' );
		Functions\expect( 'get_the_category' )->never();
		Functions\expect( 'get_the_tags' )->never();
		Functions\when( 'get_the_terms' )->alias(
			static function ( $post_id, $taxonomy ) {
				$terms = [
					'product_cat' => [ (object) [ 'slug' => 'apparel' ] ],
					'product_tag' => [ (object) [ 'slug' => 'winter' ], (object) [ 'slug' => 'cotton' ] ],
				];
				return $terms[ $taxonomy ] ?? false;
			}
		);

		$this->assertSame( 'apparel', self::invoke_private( 'ILSEJ_Indexer', 'get_primary_cat', [ 20 ] ) );
		$this->assertSame( [ 'winter', 'cotton' ], self::invoke_private( 'ILSEJ_Indexer', 'get_post_tags', [ 20 ] ) );
	}

	/**
	 * A type with no taxonomies gets empty metadata and no term lookups.
	 *
	 * @return void
	 */
	public function test_indexer_type_without_taxonomies_gets_empty_metadata(): void {
		Functions\when( 'get_post_type' )->justReturn( 'page' );
		Functions\expect( 'get_the_category' )->never();
		Functions\expect( 'get_the_tags' )->never();
		Functions\expect( 'get_the_terms' )->never();

		$this->assertSame( '', self::invoke_private( 'ILSEJ_Indexer', 'get_primary_cat', [ 30 ] ) );
		$this->assertSame( [], self::invoke_private( 'ILSEJ_Indexer', 'get_post_tags', [ 30 ] ) );
	}

	/**
	 * Excluded-term sanitizing accepts product categories once products are indexed.
	 *
	 * @return void
	 */
	public function test_settings_accept_product_category_when_products_indexed(): void {
		Functions\when( 'get_terms' )->alias(
			static function ( $args ) {
				$terms = [
					'category'    => [ 1 => 'press-releases' ],
					'product_cat' => [ 2 => 'clearance' ],
				];
				return $terms[ $args['taxonomy'] ] ?? [];
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );

		$admin  = \ILSEJ_Admin::instance();
		$method = new \ReflectionMethod( \ILSEJ_Admin::class, 'sanitize_term_slugs' );

		$this->assertSame(
			[ 'press-releases' ],
			$method->invoke( $admin, [ 'press-releases', 'clearance' ], [ 'post' ], true )
		);
		$this->assertSame(
			[ 'press-releases', 'clearance' ],
			$method->invoke( $admin, [ 'press-releases', 'clearance' ], [ 'post', 'product' ], true )
		);
	}

	/**
	 * A slug in a non-Latin script is stored percent-encoded and stays whole.
	 *
	 * @return void
	 */
	public function test_sanitize_term_slugs_keeps_encoded_slugs(): void {
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'get_terms' )->justReturn( [ 4 => '%e0%a4%96%e0%a4%ac%e0%a4%b0' ] );
		Functions\when( 'is_wp_error' )->justReturn( false );

		$method = new \ReflectionMethod( \ILSEJ_Admin::class, 'sanitize_term_slugs' );
		$this->assertSame(
			[ '%e0%a4%96%e0%a4%ac%e0%a4%b0' ],
			$method->invoke( \ILSEJ_Admin::instance(), [ '%e0%a4%96%e0%a4%ac%e0%a4%b0' ], [ 'post' ], true )
		);
	}
}
