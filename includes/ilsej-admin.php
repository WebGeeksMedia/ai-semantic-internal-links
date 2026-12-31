<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * ADMIN INTERFACE CLASS
 *
 * This class handles all WordPress admin area functionality:
 * - Settings page for API configuration (Pinecone, Google Vertex AI, OpenAI)
 * - Article indexing management interface
 * - AJAX handlers for batch indexing operations
 *
 * WordPress SETTINGS API:
 * This class uses WordPress's built-in Settings API, which provides:
 * - Automatic form handling and validation
 * - Secure nonce verification
 * - Settings storage in wp_options table
 * - Consistent UI with WordPress admin design
 *
 * @package AISemanticInternalLinks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ILSEJ_Admin
 *
 * Manages WordPress admin pages, settings, and AJAX batch indexing.
 *
 * @phpstan-type Need array{mark: string, title: string, text: string, target: string, button: string, stops: bool, id: string, is_open: bool}
 */
class ILSEJ_Admin {
	/**
	 * Singleton instance.
	 *
	 * @var ILSEJ_Admin
	 */
	private static $instance = null;

	/**
	 * Option with the errors of the last key check, keyed by settings key.
	 */
	const KEY_ERRORS_OPTION = 'ilsej_key_errors';

	/**
	 * Whether this request has its "saved" notice. WordPress sanitizes an
	 * option twice when it is saved for the first time.
	 *
	 * @var bool
	 */
	private $save_notice_added = false;

	/**
	 * What the last save returned, to recognize the second pass of a first save.
	 *
	 * @var array<string, mixed>|null
	 */
	private $last_output = null;

	/**
	 * SINGLETON GETTER
	 * Returns the single instance of ILSEJ_Admin
	 *
	 * @return ILSEJ_Admin
	 */
	public static function instance(): ILSEJ_Admin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * CONSTRUCTOR - REGISTERS WordPress HOOKS
	 *
	 * This method registers all WordPress actions needed for the admin interface.
	 * WordPress hooks allow us to "hook into" WordPress's execution flow at specific points.
	 *
	 * HOOKS REGISTERED:
	 * 1. admin_menu - Adds menu items to WordPress admin sidebar
	 * 2. admin_init - Registers settings fields (WordPress Settings API)
	 * 3. admin_enqueue_scripts - Loads JavaScript/CSS only on plugin pages
	 * 4. wp_ajax_* - Handles AJAX requests from JavaScript (admin-ajax.php)
	 *
	 * WHY HOOKS:
	 * - Keeps code organized and modular
	 * - Allows WordPress to manage execution order
	 * - Enables other plugins to modify behavior if needed
	 */
	private function __construct() {
		// Register admin menu items (Settings page, Indexing page).
		add_action( 'admin_menu', [ $this, 'add_menus' ] );

		// Register settings fields using WordPress Settings API.
		add_action( 'admin_init', [ $this, 'register_settings' ] );

		// Load JavaScript/CSS assets only on plugin admin pages.
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );

		// AJAX handlers for batch indexing operations.
		// These handle requests from the JavaScript frontend (ilsej-admin.js).
		add_action( 'wp_ajax_ilsej_start_indexing', [ $this, 'ajax_start_indexing' ] );
		add_action( 'wp_ajax_ilsej_process_batch', [ $this, 'ajax_process_batch' ] );
		add_action( 'wp_ajax_ilsej_stop_indexing', [ $this, 'ajax_stop_indexing' ] );
		add_action( 'wp_ajax_ilsej_index_stats', [ $this, 'ajax_index_stats' ] );
	}

	/**
	 * ADD ADMIN MENU ITEMS
	 *
	 * Creates the plugin's menu structure in WordPress admin sidebar.
	 * This method is called by the 'admin_menu' hook.
	 *
	 * MENU STRUCTURE:
	 * - Top-level menu: "Internal Linking" (with link icon)
	 *   - Submenu: "Settings" (API keys, post types configuration)
	 *   - Submenu: "Article Indexing" (batch indexing interface)
	 *
	 * WHY TWO SUBMENUS:
	 * - Settings: For initial configuration (one-time setup)
	 * - Article Indexing: For ongoing content management (re-indexing)
	 *
	 * CAPABILITY CHECK:
	 * - 'manage_options': Only administrators can access
	 * - Prevents unauthorized users from viewing/changing API keys
	 *
	 * ICON:
	 * - 'dashicons-admin-links': WordPress built-in icon (link symbol)
	 * - No need for custom icon files
	 *
	 * @return void
	 */
	public function add_menus() {
		// Top-level menu item in WordPress admin sidebar.
		add_menu_page(
			__( 'Internal Linking', 'webgeeksmedia-ai-semantic-internal-links' ),   // Browser page title.
			__( 'Internal Linking', 'webgeeksmedia-ai-semantic-internal-links' ),   // Menu label in sidebar.
			'manage_options',                                    // Required user capability (admin only).
			'ilsej-settings',                                    // Unique menu slug.
			[ $this, 'render_settings_page' ],                   // Function to render page content.
			'dashicons-admin-links',                             // WordPress icon (link symbol).
			80                                                   // Menu position (lower = appears later).
		);

		// Settings submenu (reuses same slug as parent for highlighting).
		// This ensures WordPress highlights the parent menu when on settings page.
		add_submenu_page(
			'ilsej-settings',                                    // Parent menu slug.
			__( 'Settings', 'webgeeksmedia-ai-semantic-internal-links' ),            // Page title.
			__( 'Settings', 'webgeeksmedia-ai-semantic-internal-links' ),            // Submenu label.
			'manage_options',                                    // Capability check.
			'ilsej-settings',                                    // Same slug as parent (for highlighting).
			[ $this, 'render_settings_page' ]                    // Render function.
		);

		// Articles Indexing submenu (batch indexing interface).
		add_submenu_page(
			'ilsej-settings',                                    // Parent menu slug.
			__( 'Articles Indexing', 'webgeeksmedia-ai-semantic-internal-links' ),   // Page title.
			__( 'Articles Indexing', 'webgeeksmedia-ai-semantic-internal-links' ),   // Submenu label.
			'manage_options',                                    // Capability check.
			'ilsej-indexing',                                   // Unique slug for indexing page.
			[ $this, 'render_indexing_page' ]                   // Render function.
		);
	}

	/**
	 * REGISTER SETTINGS USING WordPress SETTINGS API
	 *
	 * This method uses WordPress's built-in Settings API to create a secure,
	 * standardized settings form. The Settings API handles:
	 * - Automatic form submission processing
	 * - Nonce verification (CSRF protection)
	 * - Data sanitization via callback
	 * - Consistent WordPress admin styling
	 *
	 * HOW IT WORKS:
	 * 1. register_setting() - Registers the option group and sanitization callback
	 * 2. add_settings_section() - Creates logical groupings of fields
	 * 3. add_settings_field() - Adds individual input fields to sections
	 *
	 * SETTINGS SECTIONS:
	 * - API Configuration: External service credentials (Pinecone, Google, OpenAI)
	 * - Indexing Settings: Content selection (which post types to index)
	 *
	 * SECURITY:
	 * - All user input is sanitized via sanitize_settings() callback
	 * - Nonces prevent CSRF attacks
	 * - Capability checks ensure only admins can save
	 *
	 * This method is called by the 'admin_init' hook, which fires before
	 * any admin page is rendered, ensuring settings are registered early.
	 *
	 * @return void
	 */
	public function register_settings() {
		// Register the main settings group with sanitization callback.
		// WordPress will automatically call sanitize_settings() when form is submitted.
		register_setting(
			'ilsej_settings_group',                              // Settings group name.
			ILSEJ_Core::OPTION_KEY,                              // Option name in database.
			[
				'sanitize_callback' => [ $this, 'sanitize_settings' ], // Sanitization callback function.
			]
		);

		foreach ( $this->get_settings_parts() as $part => $title ) {
			add_settings_section( 'ilsej_' . $part . '_section', $title, '__return_null', 'ilsej-settings' );
		}

		// Google and Pinecone.
		$this->add_field(
			'connections',
			'gcp_json_key',
			__( 'Google Cloud key', 'webgeeksmedia-ai-semantic-internal-links' ),
			'field_secret',
			[
				'json'        => true,
				'description' => sprintf(
					/* translators: 1: opening anchor tag to Google Cloud docs, 2: closing anchor tag */
					__( 'The JSON key of a %1$sGoogle Cloud service account%2$s with access to Vertex AI. Required: Vertex AI turns each post into a vector.', 'webgeeksmedia-ai-semantic-internal-links' ),
					'<a href="https://developers.google.com/workspace/guides/create-credentials#service-account" target="_blank" rel="noopener noreferrer">',
					'</a>'
				),
			]
		);
		$this->add_field(
			'connections',
			'pinecone_api_key',
			__( 'Pinecone key', 'webgeeksmedia-ai-semantic-internal-links' ),
			'field_secret',
			[
				'description' => sprintf(
					/* translators: 1: opening anchor tag to Pinecone console, 2: closing anchor tag */
					__( 'From your %1$sPinecone console%2$s. Required: Pinecone stores the vectors.', 'webgeeksmedia-ai-semantic-internal-links' ),
					'<a href="https://app.pinecone.io" target="_blank" rel="noopener noreferrer">',
					'</a>'
				),
			]
		);
		$this->add_field( 'connections', 'pinecone_host', __( 'Pinecone address', 'webgeeksmedia-ai-semantic-internal-links' ), 'field_pinecone_host' );

		// Phrase picking.
		$providers = ILSEJ_Core::get_extraction_providers();
		$this->add_field( 'phrases', 'extraction_primary', __( 'Picked by', 'webgeeksmedia-ai-semantic-internal-links' ), 'field_extraction_primary', [], false );
		$this->add_field(
			'phrases',
			'claude_model',
			__( 'Claude model', 'webgeeksmedia-ai-semantic-internal-links' ),
			'field_select',
			[
				'options'     => ILSEJ_Core::CLAUDE_MODELS,
				'description' => __( 'Used when Claude picks the phrases. Opus is the most capable. Sonnet and Haiku cost less per article. Claude Opus 5.6 needs an Anthropic account with 30-day data retention.', 'webgeeksmedia-ai-semantic-internal-links' ),
			]
		);
		$this->add_field(
			'phrases',
			'anthropic_api_key',
			__( 'Anthropic key', 'webgeeksmedia-ai-semantic-internal-links' ),
			'field_secret',
			[
				'description' => sprintf(
					/* translators: 1: opening anchor tag to Claude Console, 2: closing anchor tag */
					__( 'From the %1$sClaude Console%2$s. Needed only when Claude picks the phrases or steps in.', 'webgeeksmedia-ai-semantic-internal-links' ),
					'<a target="_blank" rel="noopener noreferrer" href="https://platform.claude.com/settings/keys">',
					'</a>'
				),
			]
		);
		$this->add_field(
			'phrases',
			'extraction_fallback',
			__( 'If it fails, use', 'webgeeksmedia-ai-semantic-internal-links' ),
			'field_select',
			[
				'options'     => array_merge( $providers, [ 'none' => __( 'Nothing', 'webgeeksmedia-ai-semantic-internal-links' ) ] ),
				'description' => __( 'Steps in after a missing key, an error, a timeout, a refusal or an unusable answer. The article text is then sent to this service too. Choose Nothing to send it to one service only.', 'webgeeksmedia-ai-semantic-internal-links' ),
			]
		);
		$this->add_field(
			'phrases',
			'openai_api_key',
			__( 'OpenAI key', 'webgeeksmedia-ai-semantic-internal-links' ),
			'field_secret',
			[
				'description' => sprintf(
					/* translators: 1: opening anchor tag to OpenAI Dashboard, 2: closing anchor tag */
					__( 'From the %1$sOpenAI dashboard%2$s. Needed only when OpenAI picks the phrases or steps in.', 'webgeeksmedia-ai-semantic-internal-links' ),
					'<a target="_blank" rel="noopener noreferrer" href="https://platform.openai.com/api-keys">',
					'</a>'
				),
			]
		);

		// Suggestions.
		$this->add_field( 'suggestions', 'min_relevance_score', __( 'Lowest match shown', 'webgeeksmedia-ai-semantic-internal-links' ), 'field_min_relevance_score' );
		$this->add_field( 'suggestions', 'editor_filters', __( 'Filters in the editor', 'webgeeksmedia-ai-semantic-internal-links' ), 'field_editor_filters', [], false );
		$this->add_field( 'suggestions', 'excluded_categories', __( 'Never suggest these categories', 'webgeeksmedia-ai-semantic-internal-links' ), 'field_excluded_categories', [], false );
		$this->add_field( 'suggestions', 'excluded_tags', __( 'Never suggest these tags', 'webgeeksmedia-ai-semantic-internal-links' ), 'field_excluded_tags', [], false );

		// Indexing.
		$this->add_field( 'indexing', 'post_types', __( 'What is indexed', 'webgeeksmedia-ai-semantic-internal-links' ), 'field_post_types', [], false );
		$this->add_field( 'indexing', 'indexed_page_ids', __( 'Extra pages', 'webgeeksmedia-ai-semantic-internal-links' ), 'field_indexed_page_ids' );
		$this->add_field( 'indexing', 'batch_size', __( 'Posts at a time', 'webgeeksmedia-ai-semantic-internal-links' ), 'field_batch_size' );
		$this->add_field( 'indexing', 'busy', __( 'When a service is busy', 'webgeeksmedia-ai-semantic-internal-links' ), 'field_busy', [], false );

		// Removing the plugin.
		$this->add_field( 'removal', 'delete_data_on_uninstall', __( 'Saved data', 'webgeeksmedia-ai-semantic-internal-links' ), 'field_delete_data_on_uninstall', [], false );
	}

	/**
	 * The parts of the settings form, in the order they show.
	 *
	 * @return array<string, string> Titles keyed by part.
	 */
	private function get_settings_parts(): array {
		return [
			'connections' => __( 'Google and Pinecone', 'webgeeksmedia-ai-semantic-internal-links' ),
			'phrases'     => __( 'Phrase picking', 'webgeeksmedia-ai-semantic-internal-links' ),
			'suggestions' => __( 'Suggestions', 'webgeeksmedia-ai-semantic-internal-links' ),
			'indexing'    => __( 'Indexing', 'webgeeksmedia-ai-semantic-internal-links' ),
			'removal'     => __( 'Removing the plugin', 'webgeeksmedia-ai-semantic-internal-links' ),
		];
	}

	/**
	 * Register one settings field.
	 *
	 * @param string               $part      Part of the form.
	 * @param string               $id        Settings key.
	 * @param string               $label     Field label.
	 * @param string               $method    Method of this class that renders it.
	 * @param array<string, mixed> $args      Extra arguments for the method.
	 * @param bool                 $one_input Whether the label belongs to a single input with the id "ilsej-{$id}".
	 * @return void
	 */
	private function add_field( string $part, string $id, string $label, string $method, array $args = [], bool $one_input = true ): void {
		$args += [
			'id'    => $id,
			'label' => $label,
		];
		if ( $one_input ) {
			$args['label_for'] = 'ilsej-' . $id;
		}
		$callback = [ $this, $method ];
		if ( is_callable( $callback ) ) {
			add_settings_field( $id, $label, $callback, 'ilsej-settings', 'ilsej_' . $part . '_section', $args );
		}
	}

	/**
	 * SANITIZE SETTINGS INPUT
	 *
	 * This function is called automatically by WordPress when the settings form
	 * is submitted. It sanitizes all user input before saving to the database.
	 *
	 * SECURITY IMPORTANCE:
	 * - Prevents XSS (Cross-Site Scripting) attacks
	 * - Prevents SQL injection (though WordPress handles this, extra layer)
	 * - Validates data types and formats
	 * - Removes malicious code from user input
	 *
	 * SANITIZATION METHODS USED:
	 * - wp_kses_post(): Allows safe HTML tags for JSON (Google service account JSON)
	 * - sanitize_text_field(): Strips HTML, removes line breaks, trims whitespace
	 * - array_intersect(): Validates post types against WordPress's registered types
	 *
	 * WHY VALIDATE POST TYPES:
	 * - Prevents users from indexing non-existent post types
	 * - Ensures only public post types are selectable (security)
	 * - Prevents errors when iterating over post types later
	 *
	 * @param array<string, mixed> $input Raw user input from form submission.
	 * @return array<string, mixed> Sanitized settings array ready for database storage.
	 */
	public function sanitize_settings( $input ) {
		$output   = [];
		$errors   = [];
		$existing = get_option( ILSEJ_Core::OPTION_KEY, [] );
		$existing = is_array( $existing ) ? $existing : [];

		// WordPress sanitizes an option twice when it is saved for the first time.
		// The second pass gets the finished settings, so nothing is checked again.
		if ( null !== $this->last_output && $input === $this->last_output ) {
			return $input;
		}

		// Note: WordPress options.php already calls wp_unslash() before update_option(),
		// so the input arrives already unslashed. Do NOT call wp_unslash() again here
		// as double-unslashing corrupts values containing backslashes.

		// 1. Sanitize Inputs.
		// For API keys: sanitize_text_field() then strip invisible Unicode characters
		// (zero-width spaces, non-breaking spaces, BOM, etc.) that can be introduced
		// when copy-pasting keys from websites, emails, or rich text documents.
		// These invisible characters cause API validation to fail while the key
		// appears correct visually in the form field.
		// Strip ASCII control characters (except tab/newline) while preserving raw JSON structure.
		// The JSON key is encrypted at rest and escaped via esc_textarea() on output.
		$raw_gcp_json                = isset( $input['gcp_json_key'] ) && is_string( $input['gcp_json_key'] ) ? $input['gcp_json_key'] : '';
		$output['gcp_json_key']      = trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $raw_gcp_json ) );
		$output['pinecone_api_key']  = isset( $input['pinecone_api_key'] ) ? preg_replace( '/[^\x21-\x7E]/', '', sanitize_text_field( $input['pinecone_api_key'] ) ) : '';
		$output['openai_api_key']    = isset( $input['openai_api_key'] ) ? preg_replace( '/[^\x21-\x7E]/', '', sanitize_text_field( $input['openai_api_key'] ) ) : '';
		$output['anthropic_api_key'] = isset( $input['anthropic_api_key'] ) ? preg_replace( '/[^\x21-\x7E]/', '', sanitize_text_field( $input['anthropic_api_key'] ) ) : '';

		// Provider and model choices: anything outside the allowed lists becomes
		// the default, and a fallback equal to the primary becomes 'none'.
		$output = array_merge(
			$output,
			array_intersect_key(
				ILSEJ_Core::normalize_extraction_settings(
					[
						'claude_model'        => isset( $input['claude_model'] ) ? sanitize_text_field( (string) $input['claude_model'] ) : '',
						'extraction_primary'  => isset( $input['extraction_primary'] ) ? sanitize_key( (string) $input['extraction_primary'] ) : '',
						'extraction_fallback' => isset( $input['extraction_fallback'] ) ? sanitize_key( (string) $input['extraction_fallback'] ) : '',
					]
				),
				array_flip( [ 'claude_model', 'extraction_primary', 'extraction_fallback' ] )
			)
		);

		// "Empty" is decided on what was typed: an address in angle brackets sanitizes to nothing.
		$typed_host = isset( $input['pinecone_host'] ) && is_string( $input['pinecone_host'] ) ? trim( $input['pinecone_host'] ) : '';
		$raw_host   = sanitize_text_field( $typed_host );
		if ( '' !== $typed_host && ! preg_match( '/^(https:\/\/)?[a-z0-9-]+(\.[a-z0-9-]+)*\.pinecone\.io\/?$/i', $raw_host ) ) {
			$raw_host = isset( $existing['pinecone_host'] ) && is_string( $existing['pinecone_host'] ) ? $existing['pinecone_host'] : '';
			if ( '' === $raw_host ) {
				$errors['pinecone_host'] = __( 'Pinecone host must be a valid *.pinecone.io URL.', 'webgeeksmedia-ai-semantic-internal-links' );
			} else {
				// The saved address still works, so this is a notice and not a failed check.
				add_settings_error( 'ilsej_settings_group', 'ilsej_pinecone_host_kept', __( 'The new Pinecone address was not saved, because it is not a *.pinecone.io URL. The old one is still in use.', 'webgeeksmedia-ai-semantic-internal-links' ), 'error' );
			}
		}
		$output['pinecone_host'] = $raw_host;

		// 2. Keys that did not change keep their stored form.
		//
		// The form never prints a saved key, so an empty key field means "keep the
		// saved one" and a key is removed only through its own tick box. Every other
		// caller of update_option() still clears a key with an empty value. A value
		// that is encrypted already is a stored one too.
		require_once ILSEJ_DIR . 'includes/ilsej-security.php';
		$security  = new ILSEJ_Security();
		$from_form = ! empty( $input['keep_saved_keys'] );
		$remove    = $from_form && isset( $input['remove_keys'] ) && is_array( $input['remove_keys'] ) ? $input['remove_keys'] : [];
		$plain     = [];
		$is_new    = [];
		foreach ( ILSEJ_Core::ENCRYPTED_KEYS as $key ) {
			$value = (string) $output[ $key ];
			if ( '' === $value && $from_form && ! in_array( $key, $remove, true ) && ! empty( $existing[ $key ] ) && is_string( $existing[ $key ] ) ) {
				$value          = $existing[ $key ];
				$is_new[ $key ] = false;
				$output[ $key ] = $value;
				$plain[ $key ]  = (string) $security->decrypt_api_key( $value );
				continue;
			}
			$is_new[ $key ] = '' !== $value && ! $security->is_encrypted( $value );
			$plain[ $key ]  = (string) $security->decrypt_api_key( $value );
		}

		// 3. Check the keys that are new, and those that failed their last check.
		// Each call is wrapped in try/catch so a timeout on one API doesn't
		// block the others or prevent settings from saving.
		require_once ILSEJ_DIR . 'includes/google-vertex-ai.php';
		require_once ILSEJ_DIR . 'includes/functions-internal-links.php';
		$old_errors = $this->get_key_errors();

		if ( '' !== $plain['gcp_json_key'] && ( $is_new['gcp_json_key'] || isset( $old_errors['gcp_json_key'] ) ) ) {
			$errors += $this->check_key( 'gcp_json_key', $plain['gcp_json_key'], 'ilsej_vertex_validate_key' );
		}

		$host_changed = $output['pinecone_host'] !== ( $existing['pinecone_host'] ?? '' );
		if ( '' !== $plain['pinecone_api_key'] && '' !== $output['pinecone_host']
			&& ( $is_new['pinecone_api_key'] || $host_changed || isset( $old_errors['pinecone_api_key'] ) || isset( $old_errors['pinecone_host'] ) ) ) {
			try {
				$v_res = ilsej_pinecone_validate_key( $plain['pinecone_api_key'], $output['pinecone_host'] );
				if ( true !== $v_res ) {
					if ( 'key' === $v_res['type'] || 'both' === $v_res['type'] ) {
						$errors['pinecone_api_key'] = $v_res['message'];
					}
					if ( 'host' === $v_res['type'] || 'both' === $v_res['type'] ) {
						$errors['pinecone_host'] = $v_res['message'];
					}
				}
			} catch ( Exception $e ) {
				$errors['pinecone_api_key'] = $this->get_timeout_message();
			}
		}

		if ( '' !== $plain['openai_api_key'] && ( $is_new['openai_api_key'] || isset( $old_errors['openai_api_key'] ) ) ) {
			$errors += $this->check_key( 'openai_api_key', $plain['openai_api_key'], 'ilsej_openai_validate_key' );
		}

		if ( '' !== $plain['anthropic_api_key'] && ( $is_new['anthropic_api_key'] || isset( $old_errors['anthropic_api_key'] ) ) ) {
			$errors += $this->check_key( 'anthropic_api_key', $plain['anthropic_api_key'], 'ilsej_anthropic_validate_key' );
		}

		// Without an address the Pinecone key cannot be checked, so its last result stands.
		if ( '' !== $plain['pinecone_api_key'] && '' === $output['pinecone_host'] && isset( $old_errors['pinecone_api_key'] ) ) {
			$errors['pinecone_api_key'] = $old_errors['pinecone_api_key'];
		}

		// The cached count belongs to the old key or address.
		if ( $host_changed || $is_new['pinecone_api_key'] || '' === $plain['pinecone_api_key'] ) {
			delete_transient( 'ilsej_index_vector_count' );
		}

		// The result stays until the next check, so both screens can show it.
		if ( ! empty( $errors ) ) {
			update_option( self::KEY_ERRORS_OPTION, array_map( 'ilsej_redact_sensitive_message', $errors ), false );
		} else {
			delete_option( self::KEY_ERRORS_OPTION );
		}

		if ( ! $this->save_notice_added ) {
			$this->save_notice_added = true;
			if ( ! empty( $errors ) ) {
				add_settings_error( 'ilsej_settings_group', 'ilsej_api_error', __( 'Settings saved, but a check failed. The part with the problem is marked below.', 'webgeeksmedia-ai-semantic-internal-links' ), 'error' );
			} else {
				add_settings_error( 'ilsej_settings_group', 'ilsej_settings_saved', __( 'Settings saved.', 'webgeeksmedia-ai-semantic-internal-links' ), 'updated' );
			}
		}

		// 4. Post Types.
		if ( isset( $input['post_types'] ) && is_array( $input['post_types'] ) ) {
			$sanitized_types      = array_map( 'sanitize_key', $input['post_types'] );
			$public_post_types    = get_post_types( [ 'public' => true ], 'names' );
			$output['post_types'] = array_intersect( $sanitized_types, $public_post_types );
		} else {
			// A browser sends nothing when every box is off, so from the form it means none.
			$output['post_types'] = $from_form ? [] : [ 'post', 'page' ];
		}

		// 4b. Extra indexed page IDs (comma/space separated).
		if ( isset( $input['indexed_page_ids'] ) ) {
			$raw                        = is_array( $input['indexed_page_ids'] )
				? $input['indexed_page_ids']
				: preg_split( '/[\\s,]+/', (string) $input['indexed_page_ids'], -1, PREG_SPLIT_NO_EMPTY );
			$output['indexed_page_ids'] = array_values( array_filter( array_map( 'absint', (array) $raw ) ) );
		} else {
			$output['indexed_page_ids'] = [];
		}

		// 5. Everything else.
		$output['batch_size']               = isset( $input['batch_size'] ) ? max( 10, min( 100, (int) $input['batch_size'] ) ) : 50;
		$output['enable_retry']             = ! empty( $input['enable_retry'] );
		$output['enable_rate_limiting']     = ! empty( $input['enable_rate_limiting'] );
		$output['enable_category_filter']   = ! empty( $input['enable_category_filter'] );
		$output['enable_tag_filter']        = ! empty( $input['enable_tag_filter'] );
		$output['min_relevance_score']      = isset( $input['min_relevance_score'] ) ? max( 0.0, min( 1.0, (float) $input['min_relevance_score'] ) ) : 0.60;
		$output['excluded_categories']      = $this->sanitize_term_slugs( $input['excluded_categories'] ?? null, $output['post_types'], true );
		$output['excluded_tags']            = $this->sanitize_term_slugs( $input['excluded_tags'] ?? null, $output['post_types'], false );
		$output['delete_data_on_uninstall'] = ! empty( $input['delete_data_on_uninstall'] );

		// 6. Encrypt new API keys. A stored one passes through unchanged.
		foreach ( ILSEJ_Core::ENCRYPTED_KEYS as $key ) {
			if ( ! empty( $output[ $key ] ) ) {
				$output[ $key ] = $security->encrypt_api_key( $output[ $key ] );
			}
		}

		// Preserve internal flags from existing settings.
		if ( ! empty( $existing['_v2_migrated'] ) ) {
			$output['_v2_migrated'] = true;
		}

		// 7. Invalidate the settings cache so subsequent get_settings() reads fresh data.
		ILSEJ_Core::invalidate_settings_cache();

		$this->last_output = $output;
		return $output;
	}

	/**
	 * Errors of the last key check, keyed by settings key.
	 *
	 * @return array<string, string>
	 */
	private function get_key_errors(): array {
		$stored = get_option( self::KEY_ERRORS_OPTION, [] );
		$errors = [];
		foreach ( is_array( $stored ) ? $stored : [] as $key => $message ) {
			if ( is_string( $key ) && is_string( $message ) && '' !== $message ) {
				$errors[ $key ] = $message;
			}
		}
		return $errors;
	}

	/**
	 * Run one key check and return its error, if any, keyed by settings key.
	 *
	 * @param string                 $id        Settings key.
	 * @param string                 $key       Plain key.
	 * @param callable(string):mixed $validator Function that returns true or an error text.
	 * @return array<string, string>
	 */
	private function check_key( string $id, string $key, callable $validator ): array {
		try {
			$result = $validator( $key );
			return true === $result ? [] : [ $id => (string) $result ];
		} catch ( Exception $e ) {
			return [ $id => $this->get_timeout_message() ];
		}
	}

	/**
	 * Text for a key check that got no answer.
	 *
	 * @return string
	 */
	private function get_timeout_message(): string {
		return __( 'The check got no answer in time. The key is saved; save again to repeat the check.', 'webgeeksmedia-ai-semantic-internal-links' );
	}

	/**
	 * Print the error of a field.
	 *
	 * @param string $id    Settings key.
	 * @param string $error Error text, or an empty string.
	 * @return void
	 */
	private function render_field_error( string $id, string $error ): void {
		if ( '' === $error ) {
			return;
		}
		printf(
			'<p class="ilsej-error" id="ilsej-%1$s-error"><span><b>%2$s</b> %3$s</span></p>',
			esc_attr( $id ),
			esc_html__( 'The last check failed.', 'webgeeksmedia-ai-semantic-internal-links' ),
			esc_html( $error )
		);
	}

	/**
	 * Attributes that tie an input to its error.
	 *
	 * @param string $id    Settings key.
	 * @param string $error Error text, or an empty string.
	 * @return string Attributes, escaped.
	 */
	private function get_error_attributes( string $id, string $error ): string {
		return '' === $error ? '' : sprintf( ' aria-invalid="true" aria-describedby="ilsej-%s-error"', esc_attr( $id ) );
	}

	/**
	 * Render a key field. A saved key is never printed.
	 *
	 * With a saved key the input is folded behind a "Replace" button. An empty
	 * input keeps the saved key; the tick box removes it. Without JavaScript the
	 * input simply shows below the "Saved" mark.
	 *
	 * @param array<string, mixed> $args Field arguments: 'id', 'label', 'description' and optional 'json'.
	 * @return void
	 */
	public function field_secret( $args ) {
		$settings = ILSEJ_Core::get_settings();
		$id       = (string) $args['id'];
		$label    = (string) $args['label'];
		$is_json  = ! empty( $args['json'] );
		$value    = is_string( $settings[ $id ] ?? null ) ? $settings[ $id ] : '';
		$error    = $this->get_key_errors()[ $id ] ?? '';
		$stored   = get_option( ILSEJ_Core::OPTION_KEY, [] );
		$is_saved = is_array( $stored ) && ! empty( $stored[ $id ] );
		if ( $is_saved && '' === $value ) {
			$error = __( 'The saved key cannot be read any more. Paste it again or remove it.', 'webgeeksmedia-ai-semantic-internal-links' );
		}
		$folded   = $is_saved && '' === $error;
		$name     = ILSEJ_Core::OPTION_KEY . '[' . $id . ']';
		$input_id = 'ilsej-' . $id;

		echo '<div class="ilsej-key">';
		if ( $folded ) {
			echo '<div class="ilsej-saved"><span class="ak-pill is-ok">' . esc_html__( 'Saved', 'webgeeksmedia-ai-semantic-internal-links' ) . '</span>';
			$project = $is_json ? $this->get_project_id( $value ) : '';
			if ( '' !== $project ) {
				/* translators: %s: Google Cloud project ID */
				echo '<span class="ak-muted">' . esc_html( sprintf( __( 'Project %s', 'webgeeksmedia-ai-semantic-internal-links' ), $project ) ) . '</span>';
			}
			printf(
				'<button type="button" class="button ak-needs-script" data-ilsej-replace>%1$s<span class="screen-reader-text">: %2$s</span></button></div>',
				esc_html__( 'Replace or remove', 'webgeeksmedia-ai-semantic-internal-links' ),
				esc_html( $label )
			);
		}

		echo '<div class="ilsej-new' . ( $folded ? ' is-folded' : '' ) . '">';
		$placeholder = $is_json ? __( 'Paste the whole JSON key', 'webgeeksmedia-ai-semantic-internal-links' ) : __( 'Paste the key', 'webgeeksmedia-ai-semantic-internal-links' );
		if ( $is_json ) {
			printf(
				'<textarea id="%1$s" name="%2$s" rows="5" class="code" spellcheck="false" autocomplete="off" placeholder="%3$s"%4$s></textarea>',
				esc_attr( $input_id ),
				esc_attr( $name ),
				esc_attr( $placeholder ),
				$this->get_error_attributes( $id, $error ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in get_error_attributes().
			);
		} else {
			printf(
				'<input type="password" class="ilsej-text" id="%1$s" name="%2$s" value="" spellcheck="false" autocomplete="new-password" placeholder="%3$s"%4$s />',
				esc_attr( $input_id ),
				esc_attr( $name ),
				esc_attr( $placeholder ),
				$this->get_error_attributes( $id, $error ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in get_error_attributes().
			);
		}
		$this->render_field_error( $id, $error );
		if ( $is_saved ) {
			printf(
				'<label><input type="checkbox" name="%1$s[remove_keys][]" value="%2$s" /> %3$s</label>',
				esc_attr( ILSEJ_Core::OPTION_KEY ),
				esc_attr( $id ),
				esc_html__( 'Remove the saved key', 'webgeeksmedia-ai-semantic-internal-links' )
			);
		}
		echo '<div class="ak-actions ak-needs-script">';
		if ( $is_json ) {
			// The file is read in the browser and never uploaded.
			echo '<button type="button" class="button" id="ilsej-load-json-file">' . esc_html__( 'Choose the JSON file', 'webgeeksmedia-ai-semantic-internal-links' ) . '</button>';
			echo '<input type="file" id="ilsej-json-file-input" accept=".json,application/json" hidden />';
		}
		printf(
			'<button type="button" class="button" data-ilsej-show aria-pressed="false">%1$s<span class="screen-reader-text">: %2$s</span></button>',
			esc_html__( 'Show what I typed', 'webgeeksmedia-ai-semantic-internal-links' ),
			esc_html( $label )
		);
		if ( $folded ) {
			echo '<button type="button" class="button" data-ilsej-keep>' . esc_html__( 'Keep the saved key', 'webgeeksmedia-ai-semantic-internal-links' ) . '</button>';
		}
		echo '</div>';
		if ( $is_json ) {
			echo '<p class="ilsej-error" id="ilsej-json-error" role="alert" hidden></p>';
		}
		echo '</div></div>';
		echo '<p class="description">' . wp_kses_post( (string) $args['description'] ) . '</p>';
	}

	/**
	 * Project ID named in a service account key.
	 *
	 * @param string $json Service account JSON.
	 * @return string Project ID, or an empty string.
	 */
	private function get_project_id( string $json ): string {
		$data = json_decode( $json, true );
		return is_array( $data ) && is_string( $data['project_id'] ?? null ) ? $data['project_id'] : '';
	}

	/**
	 * Render the Pinecone host field.
	 *
	 * @return void
	 */
	public function field_pinecone_host() {
		$settings = ILSEJ_Core::get_settings();
		$error    = $this->get_key_errors()['pinecone_host'] ?? '';
		printf(
			'<input type="text" id="ilsej-pinecone_host" class="ilsej-wide" name="%1$s[pinecone_host]" value="%2$s" inputmode="url" spellcheck="false" autocomplete="off" placeholder="https://your-index.pinecone.io"%3$s />',
			esc_attr( ILSEJ_Core::OPTION_KEY ),
			esc_attr( (string) ( $settings['pinecone_host'] ?? '' ) ),
			$this->get_error_attributes( 'pinecone_host', $error ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in get_error_attributes().
		);
		$this->render_field_error( 'pinecone_host', $error );
		echo '<p class="description">' . wp_kses_post(
			sprintf(
				/* translators: 1: opening anchor tag to Pinecone docs, 2: closing anchor tag */
				__( 'The %1$shost of your index%2$s, from the Pinecone console. It must belong to the same project as the key.', 'webgeeksmedia-ai-semantic-internal-links' ),
				'<a href="https://docs.pinecone.io/guides/get-started/quickstart" target="_blank" rel="noopener noreferrer">',
				'</a>'
			)
		) . '</p>';
	}

	/**
	 * Render the choice of the service that picks the phrases.
	 *
	 * @return void
	 */
	public function field_extraction_primary() {
		$settings = ILSEJ_Core::get_settings();
		$notes    = [
			'claude'       => __( 'Uses your Anthropic key.', 'webgeeksmedia-ai-semantic-internal-links' ),
			'openai'       => __( 'Uses your OpenAI key.', 'webgeeksmedia-ai-semantic-internal-links' ),
			'wp_ai_client' => __( 'Uses the service connected to WordPress.', 'webgeeksmedia-ai-semantic-internal-links' ),
		];

		echo '<div class="ak-choices" role="radiogroup" aria-label="' . esc_attr__( 'Picked by', 'webgeeksmedia-ai-semantic-internal-links' ) . '">';
		foreach ( array_keys( ILSEJ_Core::get_extraction_providers() ) as $provider ) {
			printf(
				'<label class="ak-choice"><input type="radio" name="%1$s[extraction_primary]" value="%2$s" %3$s /><span><b>%4$s</b><small>%5$s</small></span></label>',
				esc_attr( ILSEJ_Core::OPTION_KEY ),
				esc_attr( $provider ),
				checked( $settings['extraction_primary'], $provider, false ),
				esc_html( $this->get_provider_name( $provider ) ),
				esc_html( $notes[ $provider ] ?? '' )
			);
		}
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'Reads the article and picks the phrases for Bulk Auto Suggestion.', 'webgeeksmedia-ai-semantic-internal-links' ) . '</p>';
	}

	/**
	 * Short name of an extraction provider.
	 *
	 * @param string $provider Provider slug.
	 * @return string
	 */
	private function get_provider_name( string $provider ): string {
		$names = [
			'claude'       => 'Claude',
			'openai'       => 'OpenAI',
			'wp_ai_client' => 'WordPress AI Client',
		];
		return $names[ $provider ] ?? $provider;
	}

	/**
	 * Render a select field from an options list.
	 *
	 * @param array<string, mixed> $args Field arguments: 'id', 'options' and optional 'description'.
	 * @return void
	 */
	public function field_select( $args ) {
		$settings = ILSEJ_Core::get_settings();
		$id       = (string) $args['id'];
		$current  = isset( $settings[ $id ] ) ? (string) $settings[ $id ] : '';

		printf(
			'<select id="ilsej-%1$s" name="%2$s[%1$s]">',
			esc_attr( $id ),
			esc_attr( ILSEJ_Core::OPTION_KEY )
		);
		foreach ( (array) $args['options'] as $value => $label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( (string) $value ),
				selected( $current, (string) $value, false ),
				esc_html( (string) $label )
			);
		}
		echo '</select>';

		if ( isset( $args['description'] ) ) {
			echo '<p class="description">' . esc_html( (string) $args['description'] ) . '</p>';
		}
	}

	/**
	 * Print a switch.
	 *
	 * @param string $id    Settings key.
	 * @param bool   $is_on Whether it is on.
	 * @param string $label Text beside it.
	 * @return void
	 */
	private function render_switch( string $id, bool $is_on, string $label ): void {
		printf(
			'<label><input type="checkbox" class="ak-switch" id="ilsej-%1$s" name="%2$s[%1$s]" value="1" %3$s /> %4$s</label>',
			esc_attr( $id ),
			esc_attr( ILSEJ_Core::OPTION_KEY ),
			checked( $is_on, true, false ),
			esc_html( $label )
		);
	}

	/**
	 * Render the post types checkbox field.
	 *
	 * @return void
	 */
	public function field_post_types() {
		$settings       = ILSEJ_Core::get_settings();
		$selected_types = is_array( $settings['post_types'] ?? null ) ? $settings['post_types'] : [ 'post', 'page' ];

		$post_types = array_filter(
			get_post_types( [ 'public' => true ], 'objects' ),
			static function ( $post_type ) {
				return 'attachment' !== $post_type->name;
			}
		);
		if ( empty( $post_types ) ) {
			echo '<p>' . esc_html__( 'No public post types found.', 'webgeeksmedia-ai-semantic-internal-links' ) . '</p>';
			return;
		}

		echo '<div class="ilsej-types" role="group" aria-label="' . esc_attr__( 'What is indexed', 'webgeeksmedia-ai-semantic-internal-links' ) . '">';
		foreach ( $post_types as $post_type ) {
			printf(
				'<label><input type="checkbox" name="%1$s[post_types][]" value="%2$s" %3$s /> %4$s</label>',
				esc_attr( ILSEJ_Core::OPTION_KEY ),
				esc_attr( $post_type->name ),
				checked( in_array( $post_type->name, $selected_types, true ), true, false ),
				esc_html( $post_type->label )
			);
		}
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'Only posts of these types, and the extra pages below, can be suggested as links.', 'webgeeksmedia-ai-semantic-internal-links' ) . '</p>';
	}

	/**
	 * Render the extra indexed page IDs field.
	 *
	 * Selective page indexing: a few key pages belong in the semantic index,
	 * but indexing the whole `page` type would drag every policy and team
	 * page into Pinecone.
	 *
	 * @return void
	 */
	public function field_indexed_page_ids() {
		$settings = ILSEJ_Core::get_settings();
		$ids      = is_array( $settings['indexed_page_ids'] ?? null ) ? $settings['indexed_page_ids'] : [];
		printf(
			'<input type="text" id="ilsej-indexed_page_ids" class="ilsej-wide" name="%1$s[indexed_page_ids]" value="%2$s" placeholder="12, 48, 301" />',
			esc_attr( ILSEJ_Core::OPTION_KEY ),
			esc_attr( implode( ', ', array_map( 'strval', $ids ) ) )
		);
		echo '<p class="description">' . esc_html__( 'Page IDs to index on top of the types above, such as your main guides when Pages is off. Put a comma between the IDs, or leave it empty for no extra pages.', 'webgeeksmedia-ai-semantic-internal-links' ) . '</p>';
	}

	/**
	 * Render the batch size number field.
	 *
	 * @return void
	 */
	public function field_batch_size() {
		$settings = ILSEJ_Core::get_settings();
		printf(
			'<input type="number" id="ilsej-batch_size" class="ilsej-short" name="%1$s[batch_size]" value="%2$s" min="10" max="100" />',
			esc_attr( ILSEJ_Core::OPTION_KEY ),
			esc_attr( (string) (int) ( $settings['batch_size'] ?? 50 ) )
		);
		echo '<p class="description">' . esc_html__( 'From 10 to 100, normally 50. A higher number is faster and uses more memory. If indexing or suggestions time out, lower it or ask your host for a PHP time limit (max_execution_time) of 60 to 90 seconds.', 'webgeeksmedia-ai-semantic-internal-links' ) . '</p>';
	}

	/**
	 * Render the retry and rate limiting switches.
	 *
	 * @return void
	 */
	public function field_busy() {
		$settings = ILSEJ_Core::get_settings();
		$this->render_switch( 'enable_retry', ! empty( $settings['enable_retry'] ), __( 'Try a failed request up to 3 times', 'webgeeksmedia-ai-semantic-internal-links' ) );
		$this->render_switch( 'enable_rate_limiting', ! empty( $settings['enable_rate_limiting'] ), __( 'Slow down before the limit of a service is reached', 'webgeeksmedia-ai-semantic-internal-links' ) );
		echo '<p class="description">' . esc_html__( 'Both are recommended. Each new try waits longer than the one before.', 'webgeeksmedia-ai-semantic-internal-links' ) . '</p>';
	}

	/**
	 * Render the switches of the filters shown in the editor.
	 *
	 * @return void
	 */
	public function field_editor_filters() {
		$settings = ILSEJ_Core::get_settings();
		$this->render_switch( 'enable_category_filter', ! empty( $settings['enable_category_filter'] ), __( 'Category', 'webgeeksmedia-ai-semantic-internal-links' ) );
		$this->render_switch( 'enable_tag_filter', ! empty( $settings['enable_tag_filter'] ), __( 'Tag', 'webgeeksmedia-ai-semantic-internal-links' ) );
		echo '<p class="description">' . esc_html__( 'Shown in the editor sidebar and pop-ups, so the writer can narrow the suggestions. Index all posts again after you turn on the tag filter.', 'webgeeksmedia-ai-semantic-internal-links' ) . '</p>';
	}

	/**
	 * Render the minimum relevance score field.
	 *
	 * @return void
	 */
	public function field_min_relevance_score() {
		$settings = ILSEJ_Core::get_settings();
		printf(
			'<input type="number" id="ilsej-min_relevance_score" class="ilsej-short" name="%1$s[min_relevance_score]" value="%2$s" min="0" max="1" step="0.05" />',
			esc_attr( ILSEJ_Core::OPTION_KEY ),
			esc_attr( number_format( (float) ( $settings['min_relevance_score'] ?? 0.60 ), 2, '.', '' ) )
		);
		echo '<p class="description">' . esc_html__( 'The lowest similarity score a suggestion may have, from 0 to 1. Between 0.55 and 0.70 suits most sites: higher shows fewer, closer matches.', 'webgeeksmedia-ai-semantic-internal-links' ) . '</p>';
	}

	/**
	 * Render the excluded-categories checkbox list.
	 *
	 * @return void
	 */
	public function field_excluded_categories() {
		$this->render_term_checkbox_list(
			$this->get_indexed_term_taxonomies( true ),
			'excluded_categories',
			$this->get_selected_term_slugs( 'excluded_categories' ),
			__( 'Never suggest these categories', 'webgeeksmedia-ai-semantic-internal-links' ),
			__( 'Find a category', 'webgeeksmedia-ai-semantic-internal-links' ),
			__( 'Posts in these categories never appear as link suggestions. For example press releases or short news.', 'webgeeksmedia-ai-semantic-internal-links' )
		);
	}

	/**
	 * Render the excluded-tags checkbox list.
	 *
	 * @return void
	 */
	public function field_excluded_tags() {
		$this->render_term_checkbox_list(
			$this->get_indexed_term_taxonomies( false ),
			'excluded_tags',
			$this->get_selected_term_slugs( 'excluded_tags' ),
			__( 'Never suggest these tags', 'webgeeksmedia-ai-semantic-internal-links' ),
			__( 'Find a tag', 'webgeeksmedia-ai-semantic-internal-links' ),
			__( 'Posts with these tags never appear as link suggestions. For example news or sponsored posts.', 'webgeeksmedia-ai-semantic-internal-links' )
		);
	}

	/**
	 * Category-like or tag-like taxonomies of the post types set for indexing.
	 *
	 * "category" or "post_tag" always comes first; product or custom-type
	 * taxonomies (such as "product_cat") follow when those types are indexed.
	 *
	 * @param bool $hierarchical True for category-like taxonomies, false for tag-like ones.
	 * @return list<string>
	 */
	protected function get_indexed_term_taxonomies( bool $hierarchical ): array {
		require_once ILSEJ_DIR . 'includes/functions-internal-links.php';
		$settings   = ILSEJ_Core::get_settings();
		$post_types = isset( $settings['post_types'] ) && is_array( $settings['post_types'] ) ? $settings['post_types'] : [ 'post', 'page' ];
		return ilsej_term_taxonomies_for_post_types( $post_types, $hierarchical );
	}

	/**
	 * Read a settings field as a list of term slug strings (filtered).
	 *
	 * @param string $key Settings key.
	 * @return list<string>
	 */
	protected function get_selected_term_slugs( string $key ): array {
		$settings = ILSEJ_Core::get_settings();
		$raw      = $settings[ $key ] ?? [];
		if ( ! is_array( $raw ) ) {
			return [];
		}
		$out = [];
		foreach ( $raw as $value ) {
			if ( is_string( $value ) && '' !== $value ) {
				$out[] = $value;
			}
		}
		return $out;
	}

	/**
	 * Render a searchable checkbox list of taxonomy terms, the chosen ones first.
	 *
	 * Terms from several taxonomies are listed in order; a slug already
	 * listed is skipped, since the stored setting is a slug list.
	 *
	 * @param array<int, string> $taxonomies  Taxonomy names (for example category, then product_cat).
	 * @param string             $field_name  Settings field key.
	 * @param array<int, string> $selected    Currently selected slugs.
	 * @param string             $label       Name of the list for a screen reader.
	 * @param string             $find        Label of the search box above the list.
	 * @param string             $description Description shown below the list.
	 * @return void
	 */
	protected function render_term_checkbox_list( array $taxonomies, string $field_name, array $selected, string $label, string $find, string $description ) {
		$terms = [];
		$seen  = [];
		foreach ( $taxonomies as $taxonomy ) {
			$found = get_terms(
				[
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
				]
			);
			if ( is_wp_error( $found ) ) {
				continue;
			}
			foreach ( $found as $term ) {
				if ( isset( $seen[ $term->slug ] ) ) {
					continue;
				}
				$seen[ $term->slug ] = true;
				$terms[]             = $term;
			}
		}

		if ( empty( $terms ) ) {
			echo '<p class="description">' . esc_html__( 'No terms registered yet.', 'webgeeksmedia-ai-semantic-internal-links' ) . '</p>';
			return;
		}

		$input_name  = sprintf( '%s[%s][]', ILSEJ_Core::OPTION_KEY, $field_name );
		$selected_lc = array_map( 'strtolower', $selected );
		$chosen      = [];
		$others      = [];
		foreach ( $terms as $term ) {
			if ( in_array( strtolower( $term->slug ), $selected_lc, true ) ) {
				$chosen[] = $term;
			} else {
				$others[] = $term;
			}
		}
		$names = array_count_values( array_map( 'strtolower', array_column( $terms, 'name' ) ) );

		echo '<div class="ilsej-pick">';
		printf( '<input type="search" class="ak-needs-script" aria-label="%1$s" placeholder="%1$s" />', esc_attr( $find ) );
		printf( '<div class="ilsej-list" role="group" aria-label="%s" tabindex="0">', esc_attr( $label ) );
		foreach ( array_merge( $chosen, $others ) as $index => $term ) {
			// Two terms may have one name, for example under different parents. Only the slug tells them apart.
			$is_shared = $names[ strtolower( $term->name ) ] > 1;
			printf(
				'<label><input type="checkbox" name="%1$s" value="%2$s" %3$s /> <span>%4$s%5$s</span></label>',
				esc_attr( $input_name ),
				esc_attr( $term->slug ),
				checked( $index < count( $chosen ), true, false ),
				esc_html( $term->name ),
				$is_shared ? ' <span class="ak-muted">(' . esc_html( $term->slug ) . ')</span>' : ''
			);
		}
		echo '<p class="ak-muted" data-ilsej-empty hidden>' . esc_html__( 'No match', 'webgeeksmedia-ai-semantic-internal-links' ) . '</p>';
		echo '</div></div>';
		echo '<p class="description">' . esc_html( $description ) . '</p>';
	}

	/**
	 * Sanitize a list of term slugs against the live taxonomies.
	 *
	 * Slugs are checked against "category" (or "post_tag") plus the
	 * category-like (or tag-like) taxonomy of each indexed post type, such as
	 * "product_cat" when products are indexed.
	 *
	 * @param mixed        $raw          Raw input from the settings form.
	 * @param array<mixed> $post_types   Post types set for indexing.
	 * @param bool         $hierarchical True for category-like taxonomies, false for tag-like ones.
	 * @return list<string> Valid slug list (may be empty).
	 */
	protected function sanitize_term_slugs( $raw, array $post_types, bool $hierarchical ): array {
		if ( ! is_array( $raw ) || empty( $raw ) ) {
			return [];
		}
		$sanitized = [];
		foreach ( $raw as $slug ) {
			if ( ! is_string( $slug ) ) {
				continue;
			}
			$clean = sanitize_key( $slug );
			if ( '' !== $clean ) {
				$sanitized[] = $clean;
			}
		}
		if ( empty( $sanitized ) ) {
			return [];
		}
		$valid = [];
		foreach ( ilsej_term_taxonomies_for_post_types( $post_types, $hierarchical ) as $taxonomy ) {
			$terms = get_terms(
				[
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'fields'     => 'id=>slug',
				]
			);
			if ( is_wp_error( $terms ) ) {
				continue;
			}
			$valid = array_merge( $valid, array_values( $terms ) );
		}
		return array_values( array_intersect( $sanitized, $valid ) );
	}

	/**
	 * Render the delete data on uninstall switch.
	 *
	 * @return void
	 */
	public function field_delete_data_on_uninstall() {
		$settings = ILSEJ_Core::get_settings();
		$this->render_switch( 'delete_data_on_uninstall', ! empty( $settings['delete_data_on_uninstall'] ), __( 'Delete the settings when the plugin is deleted', 'webgeeksmedia-ai-semantic-internal-links' ) );
		echo '<p class="description">' . esc_html__( 'Removes the keys, all settings, temporary data and scheduled tasks. Leave it off if you may install the plugin again. Your Pinecone index is never touched.', 'webgeeksmedia-ai-semantic-internal-links' ) . '</p>';
		echo '<p id="ilsej-delete-warning" class="ilsej-error" hidden>' . esc_html__( 'Warning: this cannot be undone. Your keys and settings are deleted for good.', 'webgeeksmedia-ai-semantic-internal-links' ) . '</p>';
	}

	/**
	 * Render the plugin settings page.
	 *
	 * One form in parts, so one save keeps all of them.
	 *
	 * @return void
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'webgeeksmedia-ai-semantic-internal-links' ) );
		}
		$parts    = $this->get_settings_parts();
		$problems = [ 'phrases' => 0 ];
		// WordPress takes this out of the address before the script could read it.
		$just_saved = isset( $_GET['settings-updated'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only opens the part with the failed check.
		foreach ( array_keys( $this->get_key_errors() ) as $key ) {
			$part              = in_array( $key, [ 'openai_api_key', 'anthropic_api_key' ], true ) ? 'phrases' : 'connections';
			$problems[ $part ] = ( $problems[ $part ] ?? 0 ) + 1;
		}

		echo '<div class="wrap ak ilsej" data-ak-name="ilsej-settings"' . ( $just_saved ? ' data-ilsej-just-saved' : '' ) . '>';
		echo '<div class="ak-top"><h1>' . esc_html__( 'Internal Linking settings', 'webgeeksmedia-ai-semantic-internal-links' ) . '</h1></div><hr class="wp-header-end">';
		settings_errors( 'ilsej_settings_group' );
		echo '<form method="post" action="options.php">';
		settings_fields( 'ilsej_settings_group' );
		printf( '<input type="hidden" name="%s[keep_saved_keys]" value="1" />', esc_attr( ILSEJ_Core::OPTION_KEY ) );

		echo '<div class="ak-form"><div class="ak-sections ak-needs-script" role="group" aria-label="' . esc_attr__( 'Parts of the settings', 'webgeeksmedia-ai-semantic-internal-links' ) . '">';
		foreach ( $parts as $part => $title ) {
			printf( '<button type="button" class="ak-seg-item" data-ak-to-part="%1$s">%2$s', esc_attr( $part ), esc_html( $title ) );
			if ( ! empty( $problems[ $part ] ) ) {
				printf(
					' <span class="ak-n is-bad">%1$d<span class="screen-reader-text"> %2$s</span></span>',
					(int) $problems[ $part ],
					esc_html( _n( 'failed check', 'failed checks', (int) $problems[ $part ], 'webgeeksmedia-ai-semantic-internal-links' ) )
				);
			}
			echo '</button>';
		}
		echo '</div><div>';
		foreach ( $parts as $part => $title ) {
			printf( '<div class="ak-section" data-ak-part="%1$s"><h2>%2$s</h2><table class="form-table" role="presentation"><tbody>', esc_attr( $part ), esc_html( $title ) );
			do_settings_fields( 'ilsej-settings', 'ilsej_' . $part . '_section' );
			echo '</tbody></table></div>';
		}
		echo '<div class="ak-savebar"><button type="submit" class="button button-primary">' . esc_html__( 'Save settings', 'webgeeksmedia-ai-semantic-internal-links' ) . '</button>';
		echo '<span role="status"><span class="ak-muted" data-ak-saved>' . esc_html__( 'Saves all parts and checks new keys', 'webgeeksmedia-ai-semantic-internal-links' ) . '</span>';
		echo '<span data-ak-changed hidden>' . esc_html__( 'Changed, not saved yet', 'webgeeksmedia-ai-semantic-internal-links' ) . '</span></span></div>';
		echo '</div></div></form></div>';
	}

	/**
	 * Render the articles indexing page.
	 *
	 * What needs a person comes first, then the index in figures and the state
	 * of each connection. Indexing itself is driven by ilsej-admin.js.
	 *
	 * @return void
	 */
	public function render_indexing_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'webgeeksmedia-ai-semantic-internal-links' ) );
		}
		require_once ILSEJ_DIR . 'includes/ilsej-indexer.php';

		$settings  = ILSEJ_Core::get_settings();
		$no_google = empty( $settings['gcp_json_key'] );
		$no_pine   = empty( $settings['pinecone_api_key'] ) || empty( $settings['pinecone_host'] );
		$is_set_up = ! $no_google && ! $no_pine;
		$total     = ILSEJ_Indexer::get_total_post_count();
		$count     = $is_set_up ? ILSEJ_Indexer::get_index_stats() : false;
		$indexed   = false === $count ? 0 : min( $count, $total );
		$missing   = false === $count ? 0 : $total - $indexed;
		$needs     = $is_set_up ? $this->get_needs( $settings, false === $count ) : [];

		echo '<div class="wrap ak ilsej" data-ak-name="ilsej-indexing">';
		echo '<div class="ak-top"><h1>' . esc_html__( 'Articles Indexing', 'webgeeksmedia-ai-semantic-internal-links' ) . '</h1>';
		if ( $is_set_up ) {
			$state = $this->get_state( $needs, $missing );
			printf( '<span class="ak-state %1$s" id="ilsej-state">%2$s</span>', esc_attr( $state[0] ), esc_html( $state[1] ) );
			printf(
				'<div class="ak-actions" id="ilsej-again"%1$s><button type="button" class="button ilsej-start">%2$s</button></div>',
				$missing > 0 ? ' hidden' : '',
				esc_html__( 'Index all posts again', 'webgeeksmedia-ai-semantic-internal-links' )
			);
		} else {
			echo '<span class="ak-state is-off">' . esc_html__( 'Not set up', 'webgeeksmedia-ai-semantic-internal-links' ) . '</span>';
		}
		echo '</div><hr class="wp-header-end">';

		if ( $is_set_up ) {
			$this->render_needs( $needs, $missing, $total );
			$this->render_run_card();
			$this->render_index_figures( $settings, $indexed, $total, false !== $count );
		} else {
			$this->render_setup_steps( $settings, $no_google, $no_pine );
		}

		echo '<div class="ak-cols">';
		if ( $is_set_up ) {
			$this->render_connections( $settings, false !== $count );
		} else {
			echo '<div class="ak-box"><div class="ak-none"><h2>' . esc_html__( 'Nothing is indexed yet', 'webgeeksmedia-ai-semantic-internal-links' ) . '</h2><p>';
			echo esc_html(
				sprintf(
					/* translators: %s: number of posts */
					_n( 'Once Google Cloud and Pinecone are connected, you can index your %s post here. After that the editor can suggest links.', 'Once Google Cloud and Pinecone are connected, you can index your %s posts here. After that the editor can suggest links.', $total, 'webgeeksmedia-ai-semantic-internal-links' ),
					number_format_i18n( $total )
				)
			);
			echo '</p></div></div>';
		}
		echo '<div class="ak-box"><h2>' . esc_html__( 'Add links in the editor', 'webgeeksmedia-ai-semantic-internal-links' ) . '</h2><ol class="ilsej-steps">';
		echo '<li>' . esc_html__( 'Open a post and find Internal Links Suggestions.', 'webgeeksmedia-ai-semantic-internal-links' ) . '</li>';
		echo '<li>' . esc_html__( 'Choose Bulk Auto Suggestion.', 'webgeeksmedia-ai-semantic-internal-links' ) . '</li>';
		echo '<li>' . esc_html__( 'Read each suggestion, then apply the ones that help the reader.', 'webgeeksmedia-ai-semantic-internal-links' ) . '</li>';
		echo '</ol></div></div></div>';
	}

	/**
	 * Link to one part of the settings, or to a field in it.
	 *
	 * @param string $target Part of the form, or the id of a field.
	 * @return string URL.
	 */
	private function get_settings_url( string $target ): string {
		return admin_url( 'admin.php?page=ilsej-settings' ) . '#' . $target;
	}

	/**
	 * Print one line of what needs a person.
	 *
	 * @param string $mark       Class of the round mark, or an empty string.
	 * @param string $title      What is wrong or missing.
	 * @param string $text       What it means.
	 * @param string $target     Part of the settings that solves it, or the id of a field in it.
	 * @param string $button     Text of the button.
	 * @param bool   $is_primary Whether the button is the main one of the screen.
	 * @param string $id         Id of the line, for one that the script shows and hides.
	 * @param bool   $is_open    Whether the line shows.
	 * @return void
	 */
	private function render_need( string $mark, string $title, string $text, string $target, string $button, bool $is_primary = false, string $id = '', bool $is_open = true ): void {
		printf(
			'<li%7$s%8$s><span class="ak-mark %1$s" aria-hidden="true"></span><p><b>%2$s</b> %3$s</p><div class="ak-actions"><a class="button%4$s" href="%5$s">%6$s</a></div></li>',
			esc_attr( $mark ),
			esc_html( $title ),
			esc_html( $text ),
			$is_primary ? ' button-primary' : '',
			esc_url( $this->get_settings_url( $target ) ),
			esc_html( $button ),
			'' === $id ? '' : ' id="' . esc_attr( $id ) . '"',
			$is_open ? '' : ' hidden'
		);
	}

	/**
	 * What needs a person, apart from posts that are not in the index: failed
	 * checks, no answer from Pinecone, no service that can pick phrases.
	 *
	 * "stops" marks what makes indexing impossible. "is_open" is false for a line
	 * that only shows once Pinecone stops answering.
	 *
	 * @param array<string, mixed> $settings  Plugin settings.
	 * @param bool                 $no_answer Whether Pinecone did not answer.
	 * @return list<Need>
	 */
	private function get_needs( array $settings, bool $no_answer ): array {
		$errors    = array_intersect_key( $this->get_key_errors(), array_filter( $settings ) );
		$no_index  = __( 'Posts cannot be indexed and links cannot be suggested without it.', 'webgeeksmedia-ai-semantic-internal-links' );
		$no_claude = __( 'Claude cannot pick phrases until it works.', 'webgeeksmedia-ai-semantic-internal-links' );
		$no_openai = __( 'OpenAI cannot pick phrases until it works.', 'webgeeksmedia-ai-semantic-internal-links' );
		$labels    = [
			'gcp_json_key'      => [ __( 'The Google Cloud key failed its last check', 'webgeeksmedia-ai-semantic-internal-links' ), $no_index, true ],
			'pinecone_api_key'  => [ __( 'The Pinecone key failed its last check', 'webgeeksmedia-ai-semantic-internal-links' ), $no_index, true ],
			'pinecone_host'     => [ __( 'The Pinecone address failed its last check', 'webgeeksmedia-ai-semantic-internal-links' ), $no_index, true ],
			'anthropic_api_key' => [ __( 'The Anthropic key failed its last check', 'webgeeksmedia-ai-semantic-internal-links' ), $no_claude, false ],
			'openai_api_key'    => [ __( 'The OpenAI key failed its last check', 'webgeeksmedia-ai-semantic-internal-links' ), $no_openai, false ],
		];

		$needs = [];
		foreach ( array_intersect_key( $labels, $errors ) as $key => $label ) {
			$needs[] = [
				'mark'    => 'is-bad',
				'title'   => $label[0],
				'text'    => $label[1],
				'target'  => 'ilsej-' . $key,
				'button'  => __( 'Fix it', 'webgeeksmedia-ai-semantic-internal-links' ),
				'stops'   => $label[2],
				'id'      => '',
				'is_open' => true,
			];
		}
		// A failed check already says why Pinecone gives no answer.
		if ( ! isset( $errors['pinecone_api_key'] ) && ! isset( $errors['pinecone_host'] ) ) {
			$needs[] = [
				'mark'    => 'is-bad',
				'title'   => __( 'Pinecone does not answer', 'webgeeksmedia-ai-semantic-internal-links' ),
				'text'    => __( 'The number of indexed posts is not known, and links may be missing in the editor.', 'webgeeksmedia-ai-semantic-internal-links' ),
				'target'  => 'connections',
				'button'  => __( 'Check the connection', 'webgeeksmedia-ai-semantic-internal-links' ),
				'stops'   => true,
				'id'      => 'ilsej-need-answer',
				'is_open' => $no_answer,
			];
		}
		$states = array_map(
			function ( $provider ) use ( $settings ) {
				return $this->get_provider_state( $provider, $settings );
			},
			array_diff( [ (string) $settings['extraction_primary'], (string) $settings['extraction_fallback'] ], [ 'none' ] )
		);
		if ( [] === array_diff( $states, [ 'no-key' ] ) ) { // With a failed key the line above says it.
			$needs[] = [
				'mark'    => 'is-wait',
				'title'   => __( 'No service can pick phrases', 'webgeeksmedia-ai-semantic-internal-links' ),
				'text'    => __( 'Bulk Auto Suggestion does not work without one. You can still select the text yourself.', 'webgeeksmedia-ai-semantic-internal-links' ),
				'target'  => 'phrases',
				'button'  => __( 'Choose one', 'webgeeksmedia-ai-semantic-internal-links' ),
				'stops'   => false,
				'id'      => '',
				'is_open' => true,
			];
		}
		return $needs;
	}

	/**
	 * Whether a service that picks phrases can be used.
	 *
	 * @param string               $provider Provider slug.
	 * @param array<string, mixed> $settings Plugin settings.
	 * @return string 'saved', 'no-key', 'failed', or 'connected' for the service set up in WordPress.
	 */
	private function get_provider_state( string $provider, array $settings ): string {
		$keys = [
			'claude' => 'anthropic_api_key',
			'openai' => 'openai_api_key',
		];
		if ( ! isset( $keys[ $provider ] ) ) {
			return 'connected';
		}
		if ( empty( $settings[ $keys[ $provider ] ] ) ) {
			return 'no-key';
		}
		return isset( $this->get_key_errors()[ $keys[ $provider ] ] ) ? 'failed' : 'saved';
	}

	/**
	 * The state beside the page title: red when indexing cannot work, amber when
	 * something else is open, green when nothing is.
	 *
	 * @param array<int, Need> $needs   What needs a person.
	 * @param int              $missing Posts that are not in the index.
	 * @return array{0: string, 1: string} Class and text.
	 */
	private function get_state( array $needs, int $missing ): array {
		$needs = array_filter( $needs, static fn( $need ) => $need['is_open'] );
		$stops = array_filter( $needs, static fn( $need ) => $need['stops'] );
		if ( [] !== $stops ) {
			$is_answer = [ 'ilsej-need-answer' ] === array_column( $stops, 'id' );
			return [ 'is-bad', $is_answer ? __( 'No answer', 'webgeeksmedia-ai-semantic-internal-links' ) : __( 'Check failed', 'webgeeksmedia-ai-semantic-internal-links' ) ];
		}
		if ( $missing > 0 ) {
			/* translators: %d: number of posts */
			return [ 'is-wait', sprintf( _n( '%d post missing', '%d posts missing', $missing, 'webgeeksmedia-ai-semantic-internal-links' ), $missing ) ];
		}
		return [] !== $needs ? [ 'is-wait', __( 'Needs attention', 'webgeeksmedia-ai-semantic-internal-links' ) ] : [ 'is-live', __( 'Ready', 'webgeeksmedia-ai-semantic-internal-links' ) ];
	}

	/**
	 * Print what needs a person, posts that are not in the index last.
	 *
	 * @param array<int, Need> $needs   What needs a person.
	 * @param int              $missing Posts that are not in the index.
	 * @param int              $total   Published posts to index.
	 * @return void
	 */
	private function render_needs( array $needs, int $missing, int $total ): void {
		$count      = count( array_filter( array_column( $needs, 'is_open' ) ) ) + ( $missing > 0 ? 1 : 0 );
		$is_stopped = 'is-bad' === $this->get_state( $needs, $missing )[0];

		printf(
			'<section class="ak-need" id="ilsej-need"%1$s><h2>%2$s <span class="ak-n" id="ilsej-need-count">%3$d</span></h2><ul>',
			0 === $count ? ' hidden' : '',
			esc_html__( 'Needs you', 'webgeeksmedia-ai-semantic-internal-links' ),
			(int) $count
		);
		$has_primary = false;
		foreach ( $needs as $need ) {
			// One blue button: the first thing that keeps indexing from working.
			$is_primary  = $need['stops'] && ! $has_primary;
			$has_primary = $has_primary || $is_primary;
			$this->render_need( $need['mark'], $need['title'], $need['text'], $need['target'], $need['button'], $is_primary, $need['id'], $need['is_open'] );
		}
		printf(
			'<li id="ilsej-need-index"%1$s><span class="ak-mark is-wait" aria-hidden="true"></span><p><b id="ilsej-need-title">%2$s</b> <span id="ilsej-need-text">%3$s</span></p><div class="ak-actions"><button type="button" class="button%4$s ilsej-start">%5$s</button></div></li></ul></section>',
			$missing > 0 ? '' : ' hidden',
			esc_html( $this->get_missing_title( $missing ) ),
			esc_html( $this->get_missing_text( $missing, $total ) ),
			$is_stopped ? '' : ' button-primary',
			esc_html__( 'Index all posts', 'webgeeksmedia-ai-semantic-internal-links' )
		);
	}

	/**
	 * How many posts are not in the index, in words.
	 *
	 * @param int $missing Number of posts.
	 * @return string
	 */
	private function get_missing_title( int $missing ): string {
		/* translators: %d: number of posts */
		return sprintf( _n( '%d post is not in the index', '%d posts are not in the index', $missing, 'webgeeksmedia-ai-semantic-internal-links' ), $missing );
	}

	/**
	 * What missing posts mean, and what a run does about them.
	 *
	 * @param int $missing Posts that are not in the index.
	 * @param int $total   Published posts to index.
	 * @return string
	 */
	private function get_missing_text( int $missing, int $total ): string {
		$text = __( 'The editor cannot suggest links to what is missing.', 'webgeeksmedia-ai-semantic-internal-links' );
		if ( $missing >= $total ) {
			return $text;
		}
		// A run has no list of what is missing, and Google bills every post it is sent.
		/* translators: %s: number of posts */
		return $text . ' ' . sprintf( _n( 'Indexing sends %s published post again.', 'Indexing sends all %s published posts again.', $total, 'webgeeksmedia-ai-semantic-internal-links' ), number_format_i18n( $total ) );
	}

	/**
	 * Print the card that shows a run. The script opens it.
	 *
	 * @return void
	 */
	private function render_run_card(): void {
		echo '<section class="ak-box ilsej-run" id="ilsej-run" aria-label="' . esc_attr__( 'Indexing', 'webgeeksmedia-ai-semantic-internal-links' ) . '" hidden>';
		echo '<div class="ak-toolbar"><h2 id="ilsej-run-title" role="status">' . esc_html__( 'Indexing your posts', 'webgeeksmedia-ai-semantic-internal-links' ) . '</h2>';
		echo '<div class="ak-actions ak-push" id="ilsej-run-buttons"><button type="button" class="button" id="ilsej-pause-indexing">' . esc_html__( 'Pause', 'webgeeksmedia-ai-semantic-internal-links' ) . '</button>';
		echo '<button type="button" class="button" id="ilsej-stop-indexing">' . esc_html__( 'Stop', 'webgeeksmedia-ai-semantic-internal-links' ) . '</button></div>';
		echo '<div class="ak-actions ak-push" id="ilsej-run-ask" hidden><span class="ak-muted">' . esc_html__( 'Posts done so far stay in the index.', 'webgeeksmedia-ai-semantic-internal-links' ) . '</span>';
		echo '<button type="button" class="button" id="ilsej-stop-no">' . esc_html__( 'Keep going', 'webgeeksmedia-ai-semantic-internal-links' ) . '</button>';
		echo '<button type="button" class="button" id="ilsej-stop-yes">' . esc_html__( 'Stop indexing', 'webgeeksmedia-ai-semantic-internal-links' ) . '</button></div></div>';
		echo '<strong class="ak-figure" id="ilsej-progress-text">0</strong>';
		echo '<div class="ak-meter" id="ilsej-progress" role="progressbar" aria-label="' . esc_attr__( 'Posts indexed', 'webgeeksmedia-ai-semantic-internal-links' ) . '" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><i style="width:0"></i></div>';
		echo '<p class="ak-muted" id="ilsej-run-note">' . esc_html__( 'Keep this page open. Posts are indexed in small batches, and indexing stops when you leave.', 'webgeeksmedia-ai-semantic-internal-links' ) . '</p>';
		echo '<p class="ilsej-error" id="ilsej-run-error" role="alert" hidden></p></section>';
	}

	/**
	 * Print the index in figures.
	 *
	 * @param array<string, mixed> $settings Plugin settings.
	 * @param int                  $indexed  Posts in the index.
	 * @param int                  $total    Published posts to index.
	 * @param bool                 $is_known Whether Pinecone gave the count.
	 * @return void
	 */
	private function render_index_figures( array $settings, int $indexed, int $total, bool $is_known ): void {
		$primary    = (string) $settings['extraction_primary'];
		$fallback   = (string) $settings['extraction_fallback'];
		$name       = 'claude' === $primary ? ( ILSEJ_Core::CLAUDE_MODELS[ $settings['claude_model'] ] ?? 'Claude' ) : $this->get_provider_name( $primary );
		$categories = count( $this->get_selected_term_slugs( 'excluded_categories' ) );
		$tags       = count( $this->get_selected_term_slugs( 'excluded_tags' ) );
		$cells      = [
			[ __( 'Phrases picked by', 'webgeeksmedia-ai-semantic-internal-links' ), $name, $this->get_fallback_text( $fallback, $settings ) ],
			[ __( 'Lowest match shown', 'webgeeksmedia-ai-semantic-internal-links' ), number_format_i18n( (float) $settings['min_relevance_score'], 2 ), __( 'Weaker matches are hidden', 'webgeeksmedia-ai-semantic-internal-links' ) ],
			[
				__( 'Never suggested', 'webgeeksmedia-ai-semantic-internal-links' ),
				number_format_i18n( $categories + $tags ),
				sprintf(
					/* translators: 1: number of categories with its noun, 2: number of tags with its noun */
					__( '%1$s and %2$s', 'webgeeksmedia-ai-semantic-internal-links' ),
					/* translators: %d: number of categories */
					sprintf( _n( '%d category', '%d categories', $categories, 'webgeeksmedia-ai-semantic-internal-links' ), $categories ),
					/* translators: %d: number of tags */
					sprintf( _n( '%d tag', '%d tags', $tags, 'webgeeksmedia-ai-semantic-internal-links' ), $tags )
				),
			],
		];

		echo '<div class="ak-now" id="ilsej-now"><div class="ak-cell is-wide"><p class="ak-cap">' . esc_html__( 'In the index', 'webgeeksmedia-ai-semantic-internal-links' ) . '</p>';
		echo '<strong class="ak-figure" id="ilsej-status-text">';
		if ( $is_known ) {
			/* translators: 1: indexed post count, 2: total post count */
			echo esc_html( sprintf( __( '%1$d of %2$d posts', 'webgeeksmedia-ai-semantic-internal-links' ), $indexed, $total ) );
		} else {
			echo '<span class="ak-na">' . esc_html__( 'Not known', 'webgeeksmedia-ai-semantic-internal-links' ) . '</span>';
		}
		echo '</strong><p>' . esc_html__( 'New and changed posts are added on their own', 'webgeeksmedia-ai-semantic-internal-links' ) . '</p>';
		printf( '<div class="ak-meter" id="ilsej-status-bar" aria-hidden="true"><i style="width:%d%%"></i></div></div>', $total > 0 ? (int) floor( 100 * $indexed / $total ) : 0 );
		foreach ( $cells as $i => $cell ) {
			printf(
				'<div class="ak-cell%1$s"><p class="ak-cap">%2$s</p><strong class="ak-figure">%3$s</strong><p>%4$s</p></div>',
				0 === $i ? ' is-wide' : '',
				esc_html( $cell[0] ),
				esc_html( $cell[1] ),
				esc_html( $cell[2] )
			);
		}
		echo '</div>';
	}

	/**
	 * What happens when the service that picks the phrases fails.
	 *
	 * @param string               $fallback Provider slug, or 'none'.
	 * @param array<string, mixed> $settings Plugin settings.
	 * @return string
	 */
	private function get_fallback_text( string $fallback, array $settings ): string {
		if ( 'none' === $fallback ) {
			return __( 'Nothing steps in when it fails', 'webgeeksmedia-ai-semantic-internal-links' );
		}
		$texts = [
			/* translators: %s: name of an AI service */
			'no-key' => __( '%s cannot step in without a key', 'webgeeksmedia-ai-semantic-internal-links' ),
			/* translators: %s: name of an AI service */
			'failed' => __( '%s cannot step in, its key failed the check', 'webgeeksmedia-ai-semantic-internal-links' ),
		];
		/* translators: %s: name of an AI service */
		$works = __( '%s steps in when it fails', 'webgeeksmedia-ai-semantic-internal-links' );
		return sprintf( $texts[ $this->get_provider_state( $fallback, $settings ) ] ?? $works, $this->get_provider_name( $fallback ) );
	}

	/**
	 * Print what is still to be connected before anything can be indexed.
	 *
	 * @param array<string, mixed> $settings  Plugin settings.
	 * @param bool                 $no_google Whether the Google key is missing.
	 * @param bool                 $no_pine   Whether the Pinecone key or host is missing.
	 * @return void
	 */
	private function render_setup_steps( array $settings, bool $no_google, bool $no_pine ): void {
		echo '<section class="ak-need"><h2>' . esc_html__( 'Connect your services', 'webgeeksmedia-ai-semantic-internal-links' ) . '</h2><ul>';
		if ( $no_google ) {
			$this->render_need( '', 'Google Cloud', __( 'Turns each post into a vector with Vertex AI.', 'webgeeksmedia-ai-semantic-internal-links' ), 'connections', __( 'Add the Google key', 'webgeeksmedia-ai-semantic-internal-links' ), true );
		}
		if ( $no_pine ) {
			$this->render_need( '', 'Pinecone', __( 'Stores the vectors. You need a key and the address of your index.', 'webgeeksmedia-ai-semantic-internal-links' ), 'connections', __( 'Add Pinecone', 'webgeeksmedia-ai-semantic-internal-links' ), ! $no_google );
		}
		if ( 'wp_ai_client' !== $settings['extraction_primary'] && empty( $settings['anthropic_api_key'] ) && empty( $settings['openai_api_key'] ) ) {
			$this->render_need( '', __( 'A service that picks phrases', 'webgeeksmedia-ai-semantic-internal-links' ), __( 'For Bulk Auto Suggestion. Optional: without it you select the text yourself.', 'webgeeksmedia-ai-semantic-internal-links' ), 'phrases', __( 'Choose one', 'webgeeksmedia-ai-semantic-internal-links' ) );
		}
		echo '</ul></section>';
	}

	/**
	 * Print the state of each connection.
	 *
	 * @param array<string, mixed> $settings Plugin settings.
	 * @param bool                 $answers  Whether Pinecone answers.
	 * @return void
	 */
	private function render_connections( array $settings, bool $answers ): void {
		$errors = $this->get_key_errors();
		$pine   = isset( $errors['pinecone_api_key'] ) || isset( $errors['pinecone_host'] );
		$failed = [ 'is-bad', __( 'Check failed', 'webgeeksmedia-ai-semantic-internal-links' ) ];
		$saved  = [ '', __( 'Key saved', 'webgeeksmedia-ai-semantic-internal-links' ) ];
		$answer = $answers ? [ 'is-ok', __( 'Connected', 'webgeeksmedia-ai-semantic-internal-links' ) ] : [ 'is-bad', __( 'No answer', 'webgeeksmedia-ai-semantic-internal-links' ) ];
		$rows   = [
			[ 'Google Vertex AI', __( 'Turns each post into a vector', 'webgeeksmedia-ai-semantic-internal-links' ), isset( $errors['gcp_json_key'] ) ? $failed : $saved, 'connections' ],
			[ 'Pinecone', __( 'Stores the vectors and finds the closest posts', 'webgeeksmedia-ai-semantic-internal-links' ), $pine ? $failed : $answer, 'connections' ],
		];
		$states = [
			'saved'     => $saved,
			'no-key'    => [ 'is-wait', __( 'No key yet', 'webgeeksmedia-ai-semantic-internal-links' ) ],
			'failed'    => $failed,
			'connected' => [ '', __( 'Set up in WordPress', 'webgeeksmedia-ai-semantic-internal-links' ) ],
		];
		foreach ( [ $settings['extraction_primary'], $settings['extraction_fallback'] ] as $i => $provider ) {
			if ( 'none' === $provider ) {
				continue;
			}
			$rows[] = [
				$this->get_provider_name( (string) $provider ),
				0 === $i ? __( 'Picks the phrases to link', 'webgeeksmedia-ai-semantic-internal-links' ) : __( 'Steps in when the first one fails', 'webgeeksmedia-ai-semantic-internal-links' ),
				$states[ $this->get_provider_state( (string) $provider, $settings ) ],
				'phrases',
			];
		}

		echo '<div class="ak-box"><h2>' . esc_html__( 'Connections', 'webgeeksmedia-ai-semantic-internal-links' ) . '</h2><table class="ak-table ak-table-even ak-stack"><thead><tr>';
		foreach ( [ __( 'Service', 'webgeeksmedia-ai-semantic-internal-links' ), __( 'Used for', 'webgeeksmedia-ai-semantic-internal-links' ), __( 'State', 'webgeeksmedia-ai-semantic-internal-links' ) ] as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Change', 'webgeeksmedia-ai-semantic-internal-links' ) . '</span></th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			printf(
				'<tr><th scope="row">%1$s</th><td data-label="%2$s">%3$s</td><td data-label="%4$s"><span class="ak-pill %5$s">%6$s</span></td><td class="ak-num"><a href="%7$s">%8$s<span class="screen-reader-text">: %1$s</span></a></td></tr>',
				esc_html( $row[0] ),
				esc_attr__( 'Used for', 'webgeeksmedia-ai-semantic-internal-links' ),
				esc_html( $row[1] ),
				esc_attr__( 'State', 'webgeeksmedia-ai-semantic-internal-links' ),
				esc_attr( $row[2][0] ),
				esc_html( $row[2][1] ),
				esc_url( $this->get_settings_url( $row[3] ) ),
				esc_html__( 'Change', 'webgeeksmedia-ai-semantic-internal-links' )
			);
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Enqueue admin scripts and styles on plugin pages.
	 *
	 * @param string $hook The current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook ) {
		if ( false !== strpos( $hook, 'ilsej-indexing' ) || false !== strpos( $hook, 'ilsej-settings' ) ) {
			// The shared design first, then what only this plugin has.
			wp_enqueue_style( 'ilsej-kit', ILSEJ_URL . 'assets/kit/kit.css', [], (string) filemtime( ILSEJ_DIR . 'assets/kit/kit.css' ) );
			wp_enqueue_style( 'ilsej-admin-css', ILSEJ_URL . 'assets/css/ilsej-admin.css', [ 'ilsej-kit' ], (string) filemtime( ILSEJ_DIR . 'assets/css/ilsej-admin.css' ) );

			// The kit's script runs in the head, so the open part is known before the page is drawn.
			wp_enqueue_script( 'ilsej-kit', ILSEJ_URL . 'assets/kit/kit.js', [], (string) filemtime( ILSEJ_DIR . 'assets/kit/kit.js' ), false );
			wp_enqueue_script( 'ilsej-admin', ILSEJ_URL . 'assets/js/ilsej-admin.js', [ 'jquery', 'wp-i18n', 'ilsej-kit' ], (string) filemtime( ILSEJ_DIR . 'assets/js/ilsej-admin.js' ), true );
			wp_set_script_translations( 'ilsej-admin', 'webgeeksmedia-ai-semantic-internal-links' );
			wp_localize_script(
				'ilsej-admin',
				'ilsejAdmin',
				[
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'ilsej_indexing' ),
					'i18n'    => [
						'indexingError'       => __( 'Indexing stopped because of an error. The browser console has the details.', 'webgeeksmedia-ai-semantic-internal-links' ),
						'indexingComplete'    => __( 'Indexing is done', 'webgeeksmedia-ai-semantic-internal-links' ),
						'indexingRunning'     => __( 'Indexing your posts', 'webgeeksmedia-ai-semantic-internal-links' ),
						'indexingPaused'      => __( 'Indexing is paused', 'webgeeksmedia-ai-semantic-internal-links' ),
						'keepOpen'            => __( 'Keep this page open. Posts are indexed in small batches, and indexing stops when you leave.', 'webgeeksmedia-ai-semantic-internal-links' ),
						'countLag'            => __( 'Pinecone can take a minute to count the new posts.', 'webgeeksmedia-ai-semantic-internal-links' ),
						'networkError'        => __( 'The connection to your site was lost. Check it, then start again.', 'webgeeksmedia-ai-semantic-internal-links' ),
						/* translators: 1: indexed post count, 2: total post count */
						'postsIndexed'        => __( '%1$d of %2$d posts', 'webgeeksmedia-ai-semantic-internal-links' ),
						'indexingErrors'      => __( 'Indexing ended with errors', 'webgeeksmedia-ai-semantic-internal-links' ),
						'postsSkipped'        => __( 'Some posts were skipped. Fix the error, then index all posts again.', 'webgeeksmedia-ai-semantic-internal-links' ),
						'notKnown'            => __( 'Not known', 'webgeeksmedia-ai-semantic-internal-links' ),
						'showKey'             => __( 'Show what I typed', 'webgeeksmedia-ai-semantic-internal-links' ),
						'hideKey'             => __( 'Hide what I typed', 'webgeeksmedia-ai-semantic-internal-links' ),
						'pause'               => __( 'Pause', 'webgeeksmedia-ai-semantic-internal-links' ),
						'resume'              => __( 'Continue', 'webgeeksmedia-ai-semantic-internal-links' ),
						'statePaused'         => __( 'Paused', 'webgeeksmedia-ai-semantic-internal-links' ),
						'stateAttention'      => __( 'Needs attention', 'webgeeksmedia-ai-semantic-internal-links' ),
						'stateIndexing'       => __( 'Indexing', 'webgeeksmedia-ai-semantic-internal-links' ),
						'failedStartIndexing' => __( 'Indexing did not start. Try again.', 'webgeeksmedia-ai-semantic-internal-links' ),
						'failedStopIndexing'  => __( 'Indexing did not stop. Load the page again.', 'webgeeksmedia-ai-semantic-internal-links' ),
						'selectValidJson'     => __( 'Choose a .json file.', 'webgeeksmedia-ai-semantic-internal-links' ),
						'invalidJsonFile'     => __( 'This file is not valid JSON: ', 'webgeeksmedia-ai-semantic-internal-links' ),
						'errorReadingFile'    => __( 'The file could not be read. Try again.', 'webgeeksmedia-ai-semantic-internal-links' ),
					],
				]
			);
		}
	}

	/**
	 * AJAX HANDLERS FOR BATCH INDEXING
	 *
	 * These functions handle AJAX requests from the JavaScript frontend (ilsej-admin.js).
	 * They enable the batch indexing interface to work without page refreshes.
	 *
	 * HOW AJAX WORKS IN WordPress:
	 * 1. JavaScript sends POST request to admin-ajax.php
	 * 2. WordPress routes request to registered action hook (wp_ajax_*)
	 * 3. Function processes request and returns JSON response
	 * 4. JavaScript receives response and updates UI
	 *
	 * SECURITY:
	 * - check_ajax_referer(): Verifies nonce (prevents CSRF attacks)
	 * - current_user_can(): Checks user permissions (admin only)
	 * - All functions follow same security pattern
	 *
	 * BATCH INDEXING FLOW:
	 * 1. ajax_start_indexing() - Initializes queue of posts to index
	 * 2. ajax_process_batch() - Processes next batch (called repeatedly via JavaScript)
	 * 3. ajax_toggle_pause() - Pauses/resumes indexing
	 * 4. ajax_stop_indexing() - Stops and clears queue
	 */

	/**
	 * AJAX: START INDEXING PROCESS
	 *
	 * Called when user clicks "Start Indexing" button. Initializes the queue
	 * of all published posts that need to be indexed.
	 *
	 * WHAT IT DOES:
	 * - Gets all published posts of selected post types
	 * - Stores post IDs in WordPress transient (temporary database storage)
	 * - JavaScript then calls ajax_process_batch() repeatedly to process queue
	 *
	 * WHY TRANSIENTS:
	 * - Temporary storage that expires automatically
	 * - Survives page refreshes (unlike JavaScript variables)
	 * - Can be cleared if indexing is stopped
	 *
	 * @return void
	 */
	public function ajax_start_indexing() {
		// Verify nonce (security token) to prevent CSRF attacks.
		check_ajax_referer( 'ilsej_indexing', 'nonce' );

		// Check user has admin permissions.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied', 'webgeeksmedia-ai-semantic-internal-links' ) );
		}

		// Load indexer class and initialize queue.
		require_once ILSEJ_DIR . 'includes/ilsej-indexer.php';

		// Clear any previous recorded errors and failure counter.
		delete_transient( 'ilsej_last_error' );
		delete_transient( 'ilsej_batch_fail_count' );

		ILSEJ_Indexer::init_queue();

		// Send success response to JavaScript.
		wp_send_json_success();
	}

	/**
	 * AJAX: PROCESS NEXT BATCH OF POSTS
	 *
	 * This is called repeatedly by JavaScript to process the indexing queue
	 * in small batches. Processing in batches prevents server timeouts and
	 * allows progress tracking.
	 *
	 * HOW IT WORKS:
	 * 1. Retrieves next batch of post IDs from queue (stored in transient)
	 * 2. Processes each post: extracts content, generates embedding, upserts to Pinecone
	 * 3. Updates progress counter
	 * 4. Returns progress data to JavaScript (percentage, processed count, etc.)
	 *
	 * BATCH SIZE:
	 * - Defined in ILSEJ_Indexer::BATCH_SIZE (currently 2 posts per batch)
	 * - Small batches prevent PHP execution time limits
	 * - JavaScript automatically calls this again until queue is empty
	 *
	 * RESPONSE DATA:
	 * - finished: Boolean indicating if all posts are processed
	 * - progress: Percentage complete (0-100)
	 * - processed: Number of posts processed so far
	 * - total: Total number of posts to process
	 *
	 * @return void
	 */
	public function ajax_process_batch() {
		// Security checks.
		check_ajax_referer( 'ilsej_indexing', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied', 'webgeeksmedia-ai-semantic-internal-links' ) );
		}

		// Process next batch and get response data.
		require_once ILSEJ_DIR . 'includes/ilsej-indexer.php';
		$response = ILSEJ_Indexer::process_next_batch();

		// Check if an error was recorded during this batch. A batch of an ended run
		// leaves it alone, because the error belongs to the run that is active now.
		$last_error = empty( $response['stale'] ) ? get_transient( 'ilsej_last_error' ) : false;
		if ( $last_error ) {
			$response['error'] = $last_error;
			// We usually want to clear it so it doesn't persist forever if next batches succeed.
			delete_transient( 'ilsej_last_error' );
		}

		// Send response to JavaScript (includes progress, finished status, etc.).
		wp_send_json( $response );
	}

	/**
	 * AJAX handler to stop the indexing process.
	 *
	 * @return void
	 */
	public function ajax_stop_indexing() {
		check_ajax_referer( 'ilsej_indexing', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied', 'webgeeksmedia-ai-semantic-internal-links' ) );
		}
		require_once ILSEJ_DIR . 'includes/ilsej-indexer.php';
		ILSEJ_Indexer::stop();
		wp_send_json_success();
	}

	/**
	 * AJAX: Refresh index stats from Pinecone.
	 *
	 * Called after indexing completes to update the status display
	 * with the latest vector count from Pinecone.
	 *
	 * @return void
	 */
	public function ajax_index_stats() {
		check_ajax_referer( 'ilsej_indexing', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied', 'webgeeksmedia-ai-semantic-internal-links' ) );
		}

		require_once ILSEJ_DIR . 'includes/ilsej-indexer.php';

		// Clear cached stats so we get a fresh count from Pinecone.
		delete_transient( 'ilsej_index_vector_count' );

		$vector_count = ILSEJ_Indexer::get_index_stats();
		$total_posts  = ILSEJ_Indexer::get_total_post_count();
		$missing      = false === $vector_count ? 0 : max( 0, $total_posts - $vector_count );
		$needs        = $this->get_needs( ILSEJ_Core::get_settings(), false === $vector_count );

		wp_send_json_success(
			[
				// Null when Pinecone gave no count, so the page does not call the index empty.
				'indexed' => false !== $vector_count ? $vector_count : null,
				'total'   => $total_posts,
				'title'   => $this->get_missing_title( $missing ),
				'text'    => $this->get_missing_text( $missing, $total_posts ),
				'state'   => $this->get_state( $needs, $missing ),
			]
		);
	}
}
