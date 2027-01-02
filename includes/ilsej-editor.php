<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * EDITOR INTEGRATION CLASS
 *
 * This class handles integration with both WordPress editors:
 * - Classic Editor (TinyMCE): Adds toolbar button for link suggestions
 * - Gutenberg Editor: Adds sidebar panel and toolbar modal for link suggestions
 *
 * EDITOR SUPPORT:
 * The plugin works in both editors because the WordPress community is still
 * divided between Classic and Gutenberg. This ensures all users can benefit.
 *
 * FUNCTIONALITY PROVIDED:
 * 1. Manual Anchor Text Mode: User selects text, gets suggestions for that phrase
 * 2. Bulk Auto Suggestion: AI extracts key phrases and suggests links automatically
 * 3. Filtering: Category, post type, and freshness filters for refined results
 *
 * AJAX INTEGRATION:
 * - JavaScript sends requests to WordPress admin-ajax.php
 * - PHP processes requests and returns JSON with suggestions
 * - JavaScript displays results in editor-specific UI
 *
 * SECURITY:
 * - Nonce verification on all AJAX requests
 * - Capability checks (edit_posts permission)
 * - Input sanitization before processing
 *
 * @package AISemanticInternalLinks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ILSEJ_Editor
 *
 * Integrates with TinyMCE and Gutenberg editors for link suggestions.
 */
class ILSEJ_Editor {

	/** Bulk Auto Suggestion requests one user may send per hour. Each one pays for a phrase extraction. */
	const HOURLY_BULK_BUDGET = 60;

	/** Searches for a selected text one user may send per hour. */
	const HOURLY_ANCHOR_BUDGET = 300;

	/** Characters a post may have for Bulk Auto Suggestion, about 30,000 words. */
	const MAX_BULK_LENGTH = 200000;

	/** Characters a selected text may have. */
	const MAX_ANCHOR_LENGTH = 2000;

	/**
	 * Singleton instance.
	 *
	 * @var ILSEJ_Editor
	 */
	private static $instance = null;

	/**
	 * SINGLETON GETTER
	 * Returns the single instance of ILSEJ_Editor
	 *
	 * @return ILSEJ_Editor
	 */
	public static function instance(): ILSEJ_Editor {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * CONSTRUCTOR - REGISTERS EDITOR INTEGRATIONS
	 *
	 * This method registers all WordPress hooks needed for editor functionality.
	 * It supports both Classic Editor (TinyMCE) and Gutenberg (Block Editor).
	 *
	 * HOOKS REGISTERED:
	 * 1. init: Registers TinyMCE plugin and button
	 * 2. admin_enqueue_scripts: Loads JavaScript for Classic Editor
	 * 3. enqueue_block_editor_assets: Loads JavaScript for Gutenberg
	 * 4. wp_ajax_*: Handles AJAX requests from both editors
	 *
	 * INTELLIGENT LOADING:
	 * - Gutenberg assets only load in block editor
	 * - Classic Editor assets only load in classic editor
	 * - Prevents conflicts and reduces unnecessary script loading
	 */
	private function __construct() {
		// Register TinyMCE plugin and button (Classic Editor).
		add_action( 'init', [ $this, 'register_tinymce_integration' ], 1 );

		// Load JavaScript for Classic Editor (TinyMCE).
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );

		// AJAX handlers for link suggestions.
		add_action( 'wp_ajax_ilsej_get_suggestions', [ $this, 'ajax_get_suggestions' ] );
		add_action( 'wp_ajax_ilsej_get_all_editor_filters', [ $this, 'ilsej_get_all_editor_filters_callback' ] );

		// Load JavaScript for Gutenberg (Block Editor).
		add_action( 'enqueue_block_editor_assets', [ $this, 'ilsej_enqueue_gutenberg_assets' ] );

		// Strip editor-only highlight marks — three safety nets:
		// 1. content_save_pre: strips marks during normal post save.
		// 2. wp_insert_post_data: catches autosave revisions (preview) that may bypass content_save_pre.
		// 3. the_content: output-side fallback — guarantees marks never render on the frontend.
		add_filter( 'content_save_pre', [ $this, 'strip_highlight_marks' ] );
		add_filter( 'wp_insert_post_data', [ $this, 'strip_highlight_marks_from_post_data' ] );
		add_filter( 'the_content', [ $this, 'strip_highlight_marks' ], 1 );
	}

	/**
	 * Strip ilsej-highlight marks from post content string.
	 *
	 * The plugin highlights suggested keywords in the editor: with <mark> in the
	 * block editor, with <span> in the Classic Editor. These are visual aids only
	 * and must never be persisted to the database or appear on the frontend.
	 *
	 * Used by content_save_pre (save-side) and the_content (output-side). A theme
	 * or another plugin may send something else than text through those filters,
	 * so there is no parameter type: it goes back as it came.
	 *
	 * @param mixed $content Post content being saved or rendered.
	 * @return mixed Content with highlight marks stripped.
	 */
	public function strip_highlight_marks( $content ) {
		if ( ! is_string( $content ) || false === strpos( $content, 'ilsej-highlight' ) ) {
			return $content;
		}

		// Each closing tag is paired with its opening one, because the writer may
		// have put a <span> of their own inside a highlight.
		$open     = [
			'mark' => [],
			'span' => [],
		];
		$stripped = preg_replace_callback(
			'/<(\/?)(mark|span)\b((?:"[^"]*"|\'[^\']*\'|[^\'">])*)>/i',
			static function ( $tag ) use ( &$open ) {
				$name = strtolower( $tag[2] );
				if ( '' === $tag[1] ) {
					// Filters before a save get slashed content, hence the optional backslash.
					$is_ours         = 1 === preg_match( '/\sclass\s*=\s*\\\\?["\'](?:[^"\']*\s)?ilsej-highlight[\s"\'\\\\]/i', $tag[3] );
					$open[ $name ][] = $is_ours;
				} else {
					$is_ours = (bool) array_pop( $open[ $name ] );
				}
				return $is_ours ? '' : $tag[0];
			},
			$content
		);
		return $stripped ?? $content;
	}

	/**
	 * Strip ilsej-highlight marks from post data array before database write.
	 *
	 * Catches autosave revisions (used for preview) that may bypass content_save_pre.
	 *
	 * @param array<string, mixed> $data Post data array.
	 * @return array<string, mixed> Post data with highlight marks stripped from content.
	 */
	public function strip_highlight_marks_from_post_data( array $data ): array {
		if ( isset( $data['post_content'] ) ) {
			$data['post_content'] = $this->strip_highlight_marks( $data['post_content'] );
		}
		return $data;
	}

	/**
	 * Return localized UI strings shared across Classic, TinyMCE, and Gutenberg editor scripts.
	 *
	 * @return array<string, string> Map of translation keys to translated strings.
	 */
	private function get_editor_i18n_strings(): array {
		return [
			'all'                    => __( 'All', 'webgeeksmedia-ai-semantic-internal-links' ),
			/* translators: %d: number of years */
			'upToYearsOld'           => __( 'Up to %d year(s) old', 'webgeeksmedia-ai-semantic-internal-links' ),
			'primaryCategoryFilter'  => __( 'Primary Category Filter', 'webgeeksmedia-ai-semantic-internal-links' ),
			'primaryCategoriesLabel' => __( 'Primary Categories', 'webgeeksmedia-ai-semantic-internal-links' ),
			'primaryCategoriesUpper' => __( 'Primary Categories Filter', 'webgeeksmedia-ai-semantic-internal-links' ),
			'tagsFilter'             => __( 'Tags Filter', 'webgeeksmedia-ai-semantic-internal-links' ),
			'tagsLabel'              => __( 'Tags', 'webgeeksmedia-ai-semantic-internal-links' ),
			'postTypeFilter'         => __( 'Post Type Filter', 'webgeeksmedia-ai-semantic-internal-links' ),
			'postTypesLabel'         => __( 'Post Types', 'webgeeksmedia-ai-semantic-internal-links' ),
			'postTypesFilter'        => __( 'Post Types Filter', 'webgeeksmedia-ai-semantic-internal-links' ),
			'articleAgeFilterColon'  => __( 'Article Age Filter:', 'webgeeksmedia-ai-semantic-internal-links' ),
			'articleAgeFilter'       => __( 'Article Age Filter', 'webgeeksmedia-ai-semantic-internal-links' ),
			'freshnessColon'         => __( 'Freshness:', 'webgeeksmedia-ai-semantic-internal-links' ),
			'internalLinkSuggest'    => __( 'Internal Link Suggestions', 'webgeeksmedia-ai-semantic-internal-links' ),
			'internalLinksPanel'     => __( 'Internal Links Suggestions', 'webgeeksmedia-ai-semantic-internal-links' ),
			'anchorModalTitle'       => __( 'Internal Link Based on Anchor', 'webgeeksmedia-ai-semantic-internal-links' ),
			'suggestLinks'           => __( 'Suggest Links', 'webgeeksmedia-ai-semantic-internal-links' ),
			'bulkAutoSuggestion'     => __( 'Bulk Auto Suggestion', 'webgeeksmedia-ai-semantic-internal-links' ),
			'close'                  => __( 'Close', 'webgeeksmedia-ai-semantic-internal-links' ),
			'runBulkSuggestions'     => __( 'Run Bulk Suggestions', 'webgeeksmedia-ai-semantic-internal-links' ),
			'runBulkAutoSuggestion'  => __( 'Run Bulk Auto Suggestion', 'webgeeksmedia-ai-semantic-internal-links' ),
			'analyzingContent'       => __( 'Analyzing content and retrieving suggestions...', 'webgeeksmedia-ai-semantic-internal-links' ),
			'noSuggestionsFiltered'  => __( 'No suggestions found for these filters.', 'webgeeksmedia-ai-semantic-internal-links' ),
			'noSuggestionsFound'     => __( 'No suggestions found.', 'webgeeksmedia-ai-semantic-internal-links' ),
			'noSuggestionsShort'     => __( 'No suggestions.', 'webgeeksmedia-ai-semantic-internal-links' ),
			'failedFetchSuggestions' => __( 'Failed to fetch suggestions.', 'webgeeksmedia-ai-semantic-internal-links' ),
			'errorFetchSuggestions'  => __( 'Error fetching suggestions.', 'webgeeksmedia-ai-semantic-internal-links' ),
			'searching'              => __( 'Searching...', 'webgeeksmedia-ai-semantic-internal-links' ),
			'scanning'               => __( 'Scanning...', 'webgeeksmedia-ai-semantic-internal-links' ),
			'errorShort'             => __( 'Error.', 'webgeeksmedia-ai-semantic-internal-links' ),
			'networkError'           => __( 'Network error — please try again.', 'webgeeksmedia-ai-semantic-internal-links' ),
			'noTitle'                => __( 'No Title', 'webgeeksmedia-ai-semantic-internal-links' ),
			'clickToFind'            => __( 'Click to find in editor', 'webgeeksmedia-ai-semantic-internal-links' ),
			'contextEmbeddingTitle'  => __( 'An embedding was generated from the context text for the suggested phrase.', 'webgeeksmedia-ai-semantic-internal-links' ),
			/* translators: %s: numeric relevance score */
			'relevanceScore'         => __( 'Relevance Score: %s', 'webgeeksmedia-ai-semantic-internal-links' ),
			'apply'                  => __( 'Apply', 'webgeeksmedia-ai-semantic-internal-links' ),
			'applied'                => __( 'Applied', 'webgeeksmedia-ai-semantic-internal-links' ),
			'copyUrl'                => __( 'Copy URL', 'webgeeksmedia-ai-semantic-internal-links' ),
			'copy'                   => __( 'Copy', 'webgeeksmedia-ai-semantic-internal-links' ),
			'copied'                 => __( 'Copied!', 'webgeeksmedia-ai-semantic-internal-links' ),
			'clearHighlights'        => __( 'Clear Highlights', 'webgeeksmedia-ai-semantic-internal-links' ),
			'clearAllHighlights'     => __( 'Clear All Highlights', 'webgeeksmedia-ai-semantic-internal-links' ),
			'restoreHighlights'      => __( 'Restore Highlights', 'webgeeksmedia-ai-semantic-internal-links' ),
			'highlightsCleared'      => __( 'Highlights cleared.', 'webgeeksmedia-ai-semantic-internal-links' ),
			'highlightsClearedAuto'  => __( 'Highlights cleared (auto).', 'webgeeksmedia-ai-semantic-internal-links' ),
			/* translators: %d: number of highlighted matches */
			'foundMatches'           => __( 'Found %d matches.', 'webgeeksmedia-ai-semantic-internal-links' ),
			'changeText'             => __( 'Change Text', 'webgeeksmedia-ai-semantic-internal-links' ),
			'searchSuggestions'      => __( 'Search Suggestions', 'webgeeksmedia-ai-semantic-internal-links' ),
			'perfScanDetails'        => __( 'Performance Scan Details', 'webgeeksmedia-ai-semantic-internal-links' ),
			'perfStats'              => __( 'Performance Stats', 'webgeeksmedia-ai-semantic-internal-links' ),
			'callsUnit'              => __( 'calls', 'webgeeksmedia-ai-semantic-internal-links' ),
			'notPlainText'           => __( 'Not found as plain text in a paragraph or list. Use Copy URL.', 'webgeeksmedia-ai-semantic-internal-links' ),
			'scanRunning'            => __( 'A scan is still running. Its result shows here when it is done.', 'webgeeksmedia-ai-semantic-internal-links' ),
		];
	}

	/**
	 * Register the script that finds and marks phrases. Both editors use it.
	 *
	 * @return void
	 */
	private function register_highlight_script(): void {
		wp_register_script( 'ilsej-highlight', ILSEJ_URL . 'assets/js/ilsej-highlight.js', [], (string) filemtime( ILSEJ_DIR . 'assets/js/ilsej-highlight.js' ), true );
	}

	/**
	 * Enqueue Gutenberg editor assets.
	 *
	 * @return void
	 */
	public function ilsej_enqueue_gutenberg_assets() {
		$this->register_highlight_script();
		wp_enqueue_script(
			'ilsej-gutenberg-js',
			ILSEJ_URL . 'assets/js/ilsej-gutenberg.js',
			[ 'wp-plugins', 'wp-editor', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data', 'wp-rich-text', 'wp-block-editor', 'wp-compose', 'wp-i18n', 'wp-a11y', 'ilsej-highlight' ],
			(string) filemtime( ILSEJ_DIR . 'assets/js/ilsej-gutenberg.js' ),
			true
		);
		wp_set_script_translations( 'ilsej-gutenberg-js', 'webgeeksmedia-ai-semantic-internal-links' );

		// Get current post ID for Gutenberg.
		$post_id = 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading post ID from URL for script localization only.
		if ( isset( $_GET['post'] ) ) {
			$post_id = absint( wp_unslash( $_GET['post'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		} elseif ( isset( $_GET['post_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$post_id = absint( wp_unslash( $_GET['post_id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		$settings = ILSEJ_Core::get_settings();

		wp_localize_script(
			'ilsej-gutenberg-js',
			'ILSEJ',
			[
				'ajaxUrl'              => admin_url( 'admin-ajax.php' ),
				'nonce'                => wp_create_nonce( 'ilsej_suggest' ),
				'postId'               => $post_id,
				'enableCategoryFilter' => ! empty( $settings['enable_category_filter'] ),
				'enableTagFilter'      => ! empty( $settings['enable_tag_filter'] ),
				'i18n'                 => $this->get_editor_i18n_strings(),
			]
		);
	}

	/**
	 * AJAX HANDLER: GET EDITOR FILTERS (CATEGORIES AND POST TYPES)
	 *
	 * This function provides filter options to the editor interfaces (both
	 * Classic and Gutenberg). It returns lists of categories and post types
	 * that users can select to filter link suggestions.
	 *
	 * WHAT IT RETURNS:
	 * - Categories and tags: the terms with published posts, for each filter that is switched on
	 * - Post Types: Only post types configured for indexing in plugin settings (for post type filtering)
	 *
	 * WHY EXCLUDE ATTACHMENT:
	 * - Media files aren't suitable for internal linking
	 * - Reduces clutter in filter options
	 * - Improves user experience
	 *
	 * DATA FORMAT:
	 * - Each item has 'text' (display name) and 'value' (slug/name)
	 * - Includes "All" option for each filter type
	 * - JavaScript uses this to populate filter checkboxes/dropdowns
	 *
	 * USED BY:
	 * - TinyMCE editor (ilsej-tinymce.js)
	 * - Gutenberg editor (ilsej-gutenberg.js)
	 * - Classic editor (ilsej-editor.js)
	 *
	 * SECURITY:
	 * - check_ajax_referer(): Verifies nonce
	 * - No sensitive data exposed (only public taxonomies and post types)
	 *
	 * @return void Sends JSON response with categories and post types
	 */
	public function ilsej_get_all_editor_filters_callback() {
		// Security checks.
		check_ajax_referer( 'ilsej_suggest', 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( __( 'Permission denied', 'webgeeksmedia-ai-semantic-internal-links' ) );
		}

		// Indexed product or custom types store their own category-like terms
		// (for example product_cat) under the same "category" metadata key.
		require_once ILSEJ_DIR . 'includes/functions-internal-links.php';
		$settings         = ILSEJ_Core::get_settings();
		$index_post_types = isset( $settings['post_types'] ) && is_array( $settings['post_types'] ) ? $settings['post_types'] : [ 'post', 'page' ];

		// A list that is switched off is not shown, so its terms are not read.
		$category_options = $this->get_term_options( ! empty( $settings['enable_category_filter'] ) ? ilsej_term_taxonomies_for_post_types( $index_post_types, true ) : [] );
		$tag_options      = $this->get_term_options( ! empty( $settings['enable_tag_filter'] ) ? ilsej_term_taxonomies_for_post_types( $index_post_types, false ) : [] );

		// Get Post Types - Only show post types that are configured for indexing in settings.
		$allowed_post_types = $index_post_types;

		// Get all public post types to access their labels.
		$public_post_types = get_post_types( [ 'public' => true ], 'objects' );
		$post_type_options = [];
		// Default "All" option.
		$post_type_options[] = [
			'text'  => __( 'All', 'webgeeksmedia-ai-semantic-internal-links' ),
			'value' => 'all',
		];

		// Only include post types that are configured for indexing.
		foreach ( $public_post_types as $post_type ) {
			// Only include if it's in the allowed list and not attachment.
			if ( in_array( $post_type->name, $allowed_post_types, true ) && 'attachment' !== $post_type->name ) {
				$post_type_options[] = [
					'text'  => $post_type->label,
					'value' => $post_type->name,
				];
			}
		}

		// Return categories, tags, post types, and filter settings.
		wp_send_json_success(
			[
				'categories' => $category_options,
				'tags'       => $tag_options,
				'post_types' => $post_type_options,
				'settings'   => [
					'enable_category_filter' => ! empty( $settings['enable_category_filter'] ),
					'enable_tag_filter'      => ! empty( $settings['enable_tag_filter'] ),
				],
			]
		);
	}

	/**
	 * Filter options for the terms of some taxonomies: "All" first, and each slug once.
	 *
	 * Terms without a published post are left out, because no suggestion can have them.
	 *
	 * @param array<int, string> $taxonomies Taxonomy names.
	 * @return list<array{text: string, value: string}> Options.
	 */
	private function get_term_options( array $taxonomies ): array {
		$options = [
			[
				'text'  => __( 'All', 'webgeeksmedia-ai-semantic-internal-links' ),
				'value' => 'all',
			],
		];
		$seen    = [];
		foreach ( $taxonomies as $taxonomy ) {
			$terms = get_terms(
				[
					'taxonomy'   => $taxonomy,
					'orderby'    => 'name',
					'order'      => 'ASC',
					'hide_empty' => true,
				]
			);
			if ( is_wp_error( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				if ( isset( $seen[ $term->slug ] ) ) {
					continue;
				}
				$seen[ $term->slug ] = true;
				$options[]           = [
					'text'  => $term->name,
					'value' => $term->slug,
				];
			}
		}
		return $options;
	}

	/**
	 * Hook TinyMCE filters only when rich editing is on.
	 *
	 * @return void
	 */
	public function register_tinymce_integration() {
		if ( get_user_option( 'rich_editing' ) !== 'true' ) {
			return;
		}

		add_filter( 'mce_external_plugins', [ $this, 'add_tinymce_plugin' ] );
		add_filter( 'mce_buttons', [ $this, 'register_button' ] );
	}

	/**
	 * Register the TinyMCE JavaScript plugin.
	 *
	 * @param array<string, string> $plugins Registered TinyMCE plugins.
	 * @return array<string, string> Modified plugins array.
	 */
	public function add_tinymce_plugin( $plugins ) {
		$plugins['ilsej'] = ILSEJ_URL . 'assets/js/ilsej-tinymce.js?ver=' . (string) filemtime( ILSEJ_DIR . 'assets/js/ilsej-tinymce.js' );
		return $plugins;
	}

	/**
	 * Register the TinyMCE toolbar button.
	 *
	 * @param array<int, string> $buttons Registered TinyMCE buttons.
	 * @return array<int, string> Modified buttons array.
	 */
	public function register_button( $buttons ) {
		array_push( $buttons, 'ilsejSuggestLinks' );
		return $buttons;
	}

	/**
	 * Enqueue editor scripts on post edit screens.
	 *
	 * @param string $hook The current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook ) {
		// Only enqueue on post editor pages.
		if ( in_array( $hook, [ 'post.php', 'post-new.php' ], true ) ) {
			// Get current post ID.
			$post_id = 0;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading post ID from URL for script localization only.
			if ( isset( $_GET['post'] ) ) {
				$post_id = absint( wp_unslash( $_GET['post'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			} elseif ( isset( $_GET['post_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$post_id = absint( wp_unslash( $_GET['post_id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}

			// The block editor gets it too: its Classic block has the same toolbar button.
			$this->register_highlight_script();
			wp_enqueue_script( 'ilsej-suggestions', ILSEJ_URL . 'assets/js/ilsej-editor.js', [ 'jquery', 'wp-i18n', 'wp-a11y', 'ilsej-highlight' ], (string) filemtime( ILSEJ_DIR . 'assets/js/ilsej-editor.js' ), true );
			wp_set_script_translations( 'ilsej-suggestions', 'webgeeksmedia-ai-semantic-internal-links' );

			$settings = ILSEJ_Core::get_settings();

			wp_localize_script(
				'ilsej-suggestions',
				'ILSEJ',
				[
					'ajaxUrl'              => admin_url( 'admin-ajax.php' ),
					'nonce'                => wp_create_nonce( 'ilsej_suggest' ),
					'postId'               => $post_id,
					'enableCategoryFilter' => ! empty( $settings['enable_category_filter'] ),
					'enableTagFilter'      => ! empty( $settings['enable_tag_filter'] ),
					'i18n'                 => $this->get_editor_i18n_strings(),
				]
			);
		}
	}

	/* ----------- AJAX ----------- */
	/**
	 * AJAX HANDLER: GET INTERNAL LINK SUGGESTIONS
	 *
	 * This is the main AJAX endpoint that processes link suggestion requests
	 * from both Classic and Gutenberg editors. It handles two modes:
	 *
	 * MODES:
	 * 1. 'anchor' mode: User-selected phrase (manual anchor text)
	 *    - Converts phrase to vector → searches Pinecone → returns matches
	 * 2. 'bulk' mode: AI-extracted phrases (automatic suggestions)
	 *    - Uses the primary AI provider (fallback on failure) to extract key phrases → converts each to vector → searches → returns matches
	 *
	 * PROCESSING FLOW:
	 * 1. Security checks (nonce verification, capability check)
	 * 2. Get content from AJAX request (selected text or full article)
	 * 3. Apply WordPress content filters (process blocks, shortcodes)
	 * 4. Set up Pinecone connection settings
	 * 5. Process filters (category, post type, publish year)
	 * 6. Get current post ID (to exclude from suggestions)
	 * 7. Call appropriate function based on mode:
	 *    - ilsej_internal_link_by_kw(): For anchor mode (keyword-based)
	 *    - ilsej_internal_links_by_content(): For bulk mode (content-based with AI extraction)
	 * 8. Return JSON response with suggestions
	 *
	 * FILTERING:
	 * - Category filter: Only suggest posts from selected categories
	 * - Post type filter: Only suggest posts of selected types
	 * - Publish year filter: Only suggest posts from selected years (freshness)
	 * - Negative filter: Excludes current post from suggestions (prevents self-linking)
	 *
	 * RESPONSE FORMAT:
	 * - Success: JSON array of suggestion objects, empty when nothing matched
	 * - Error: a message, also when an API call failed and there is nothing to show
	 * - Each suggestion contains: metadata (title, URL, category, date), similarity score
	 * - JavaScript displays these in editor-specific UI
	 *
	 * SECURITY:
	 * - check_ajax_referer(): Verifies nonce (CSRF protection)
	 * - current_user_can('edit_posts'): Ensures user can edit posts
	 * - wp_kses_post(): Sanitizes content input
	 * - refuse_paid_request(): Limits what one user can spend
	 *
	 * @return void Sends JSON response (success with data or error message)
	 */
	public function ajax_get_suggestions() {
		$GLOBALS['ilsej_perf_data'] = [
			'extraction_time'     => 0,
			// Set by ilsej_extract_entities(); stays '' in anchor mode, where no extraction runs.
			'extraction_provider' => '',
			'vertex_time'         => 0,
			'vertex_method'       => '',
			'pinecone_time'       => 0,
			'pinecone_calls'      => 0,
			// Set by ilsej_flag_api_failure() when an API call behind this request fails.
			'api_failed'          => false,
		];

		check_ajax_referer( 'ilsej_suggest', 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( __( 'Permission denied', 'webgeeksmedia-ai-semantic-internal-links' ) );
		}

		$content = isset( $_POST['content'] ) ? wp_kses_post( wp_unslash( $_POST['content'] ) ) : '';
		$mode    = isset( $_POST['mode'] ) ? sanitize_text_field( wp_unslash( $_POST['mode'] ) ) : 'bulk';
		if ( empty( $content ) ) {
			wp_send_json_error( __( 'No content provided', 'webgeeksmedia-ai-semantic-internal-links' ) );
		}
		$content = do_blocks( $content );
		require_once ILSEJ_DIR . 'includes/functions-internal-links.php';

		// The filters come as one JSON field. An editor that was open during an
		// update still sends them as form fields.
		$raw_filters = [];
		if ( isset( $_POST['filters'] ) && is_array( $_POST['filters'] ) ) {
			$raw_filters = map_deep( wp_unslash( $_POST['filters'] ), 'sanitize_title' );
		} elseif ( isset( $_POST['filters'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON; every value is sanitized right after decoding.
			$raw_filters = map_deep( json_decode( (string) wp_unslash( $_POST['filters'] ), true ), 'sanitize_title' );
		}
		// sanitize_title() keeps the percent-encoded slugs of non-Latin scripts,
		// which sanitize_key() and sanitize_text_field() break.
		$filters = array_intersect_key( is_array( $raw_filters ) ? $raw_filters : [], array_flip( [ 'category', 'tags', 'post_type', 'publish_year' ] ) );

		// Get current post ID to exclude from suggestions.
		$current_post_id = 0;
		if ( isset( $_POST['post_id'] ) ) {
			$current_post_id = absint( wp_unslash( $_POST['post_id'] ) );
		} elseif ( isset( $_GET['post'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$current_post_id = absint( wp_unslash( $_GET['post'] ) );
		}

		// Set up negative filters to exclude current post.
		$negative_filters = [];
		if ( $current_post_id > 0 ) {
			$negative_filters['ID'] = [ (string) $current_post_id ];
		}

		$mode    = 'anchor' === $mode ? 'anchor' : 'bulk';
		$refusal = $this->refuse_paid_request( $mode, $content );
		if ( '' !== $refusal ) {
			wp_send_json_error( $refusal );
		}

		if ( 'anchor' === $mode ) {
			$suggestions = ilsej_internal_link_by_kw( $content, 5, $filters, $negative_filters );
		} else {
			$lock = 'ilsej_editor_scan_' . get_current_user_id();
			set_transient( $lock, 1, 2 * MINUTE_IN_SECONDS );
			try {
				$suggestions = ilsej_internal_links_by_content( $content, $filters, $negative_filters );
			} finally {
				delete_transient( $lock );
			}
		}

		// Filter out suggestions whose target URL is already linked in the post content.
		if ( ! empty( $suggestions ) ) {
			preg_match_all( '/<a\s[^>]*href=["\']([^"\']+)["\'][^>]*>/i', $content, $link_matches );
			if ( ! empty( $link_matches[1] ) ) {
				$existing_urls = array_map( 'trailingslashit', array_map( 'strtolower', $link_matches[1] ) );
				$suggestions   = array_values(
					array_filter(
						$suggestions,
						function ( $item ) use ( $existing_urls ) {
							$url = strtolower( trailingslashit( $item['api']['metadata']['url'] ?? '' ) );
							return ! in_array( $url, $existing_urls, true );
						}
					)
				);
			}
		}

		// Nothing to show and an API call failed: an empty list would read as "no
		// matches". The cause is in the PHP error log, which editors may not see.
		if ( empty( $suggestions ) && ! empty( $GLOBALS['ilsej_perf_data']['api_failed'] ) ) {
			wp_send_json_error( __( 'Failed to fetch suggestions.', 'webgeeksmedia-ai-semantic-internal-links' ) );
		}

		wp_send_json_success(
			[
				'suggestions' => $suggestions,
				'perf'        => $GLOBALS['ilsej_perf_data'],
			]
		);
	}

	/**
	 * Why a suggestion request may not go to the paid services now.
	 *
	 * Every user who can write posts may send these requests, so each has a budget
	 * per clock hour, one Bulk Auto Suggestion runs at a time, and the text has a
	 * maximum length. Reading and writing the count is not atomic: a small overrun
	 * is accepted, as for the public search budget.
	 *
	 * @param string $mode    'anchor' or 'bulk'.
	 * @param string $content Text to send.
	 * @return string Message for the editor, or an empty string when the request may go on.
	 */
	private function refuse_paid_request( string $mode, string $content ): string {
		$user_id = get_current_user_id();
		if ( 'bulk' === $mode && false !== get_transient( 'ilsej_editor_scan_' . $user_id ) ) {
			return __( 'Your last scan is still running. Try again when it has finished.', 'webgeeksmedia-ai-semantic-internal-links' );
		}

		/**
		 * Filters how many characters one request may send.
		 *
		 * @param int    $max_length Number of characters. For 'bulk' it counts the text and the basic tags that are sent.
		 * @param string $mode       'anchor' for a selected text, 'bulk' for the whole post.
		 */
		$max_length = (int) apply_filters( 'ilsej_editor_max_length', 'bulk' === $mode ? self::MAX_BULK_LENGTH : self::MAX_ANCHOR_LENGTH, $mode );
		if ( mb_strlen( 'bulk' === $mode ? ilsej_prepare_extraction_content( $content ) : $content ) > $max_length ) {
			return 'bulk' === $mode
				? __( 'This post is too long for Bulk Auto Suggestion. Select a phrase and search for that one.', 'webgeeksmedia-ai-semantic-internal-links' )
				: __( 'The selected text is too long. Select a shorter phrase.', 'webgeeksmedia-ai-semantic-internal-links' );
		}

		/**
		 * Filters how many requests one user may send per hour.
		 *
		 * @param int    $budget  Number of requests.
		 * @param string $mode    'anchor' or 'bulk'.
		 * @param int    $user_id User who asks.
		 */
		$budget = (int) apply_filters( 'ilsej_editor_hourly_budget', 'bulk' === $mode ? self::HOURLY_BULK_BUDGET : self::HOURLY_ANCHOR_BUDGET, $mode, $user_id );
		$key    = 'ilsej_editor_' . $mode . '_' . $user_id . '_' . gmdate( 'YmdH' );
		$used   = (int) get_transient( $key );
		if ( $used >= $budget ) {
			return __( 'You have used all suggestion requests of this hour. Try again in the next hour.', 'webgeeksmedia-ai-semantic-internal-links' );
		}
		set_transient( $key, $used + 1, 2 * HOUR_IN_SECONDS );
		return '';
	}
}
