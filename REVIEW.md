# Review instructions

## What Important means here

Mark a finding Important when the change can:

- suggest, insert or save a link to the wrong target, or alter post content beyond the link the editor applied
- put an API key, access token or private key in a log, transient, notice, exception or AJAX response
- print a value from Pinecone, a model or a post into editor or admin markup without escaping
- let a user without the right capability read settings or trigger an admin action
- let a failed API call pass as "no results", or cache that empty result as if it were real
- spend on a paid API outside the existing limits: `ILSEJ_EXTRACTION_BUDGET_SECONDS`, the retry cap, the hourly budget for everyone who cannot write posts in `ilsej_get_embeddings()`, or the limits per user in `ILSEJ_Editor::refuse_paid_request()`
- break an upgrade: a renamed `ilsej_` option, transient, hook or filter, or stored keys that no longer decrypt
- cause a fatal error on WordPress 6.0 or PHP 8.2
- break a WordPress.org rule, or publish a readme claim that is untrue for the released version, including an undisclosed external service

Everything else is Nit at most: style, naming, refactoring, file size, docblocks, and speed without a measured cost. A break of a CONTRIBUTING.md convention is a Nit unless it meets a line above.

## Cap the nits

Report at most five Nits per review. If there are more, keep the five a user would notice and give the count of the rest.

## Evidence

- Cite `file:line` for every claim about what the code does, and name the caller that reaches it.
- For a claim about WordPress core or a provider API, quote the source or the API documentation, or label the claim unverified.
- Unit tests mock WordPress with Brain Monkey. A passing test does not prove that a core function exists or behaves as assumed.

## Do not report

- Anything CI enforces: PHP syntax, PHPCS (coding standards, docblocks, text domain, `ilsej_` prefix, PHP compatibility), PHPStan level 8, ESLint, Plugin Check, dependency audits, secret scanning.
- `composer.lock`, `package-lock.json`, and the Changelog section of `readme.txt`, which `sync-changelog.sh` generates from `CHANGELOG.md`.
- Direct Anthropic and OpenAI calls, or Plugin Check's `AIProvider.DirectIntegration` warnings: the plugin supports WordPress versions that have no AI Client.
- `sanitize_settings()` skipping `wp_unslash()` (core has already unslashed the input) or skipping text sanitizers on `gcp_json_key` (they can alter the JSON, and the field escapes it on output).
- The read and write of the hourly budgets not being atomic: a small overrun is accepted.

## Always check

Apply these to lines the pull request adds or changes.

- **Stop reasons:** a model call accepts only the stop reasons it knows as complete (`end_turn` for Claude, `stop` for OpenAI). Any other or missing value returns a failed `ilsej_extraction_result()`, so the fallback provider runs. Flag code that lists the bad reasons and lets the rest through.
- **Time budget:** a new extraction provider applies the `$timeout` it receives to the actual HTTP request, including when a client library sends it.
- **Failures stay visible:** a new failure path calls `ILSEJ_Core::log()` with `true` as the second argument. Without it, the line is lost on every site with `WP_DEBUG` off.
- **Failures are not cached as answers:** a function that returns `[]` for both "nothing found" and "call failed" is never cached for days. `ilsej_get_related_posts()` stores nothing for a failed query and pauses for five minutes instead.
- **Redaction:** error text from an HTTP response, a `WP_Error` or an exception passes through `ilsej_redact_sensitive_message()` or `ilsej_redact_provider_message()` before it reaches a log, a transient, an exception message or the screen.
- **Batch alignment:** batch embedding and query results keep one entry per input, in input order, with `null` or `[]` for a failed item. Flag `array_column()`, `array_filter()` or a loop over the returned items when a later loop reads the result by input index.
- **Pinecone URLs:** every Pinecone endpoint is built with `ilsej_normalize_pinecone_host()`, because the setting accepts a host without `https://`.
- **Editor scripts:** API values go through `escapeHtml()` or `escapeAttr()` before string-built markup, and links through `sanitizeUrl()`, with nothing inserted when it returns `#`. `sanitizeUrl()` has identical copies in `ilsej-editor.js`, `ilsej-gutenberg.js` and `ilsej-tinymce.js`: flag a change to one copy only.
- **Translations:** a new `tr( key, fallback )` call has its key in the PHP map (`get_editor_i18n_strings()`, or the `ilsejAdmin` map in `ilsej-admin.php`). A missing key shows English with no error.
- **Post types and URLs:** category and tag code uses `ilsej_category_taxonomy_for_post_type()` and `ilsej_tag_taxonomy_for_post_type()`, so products and custom types work. Code that reads a slug from a URL handles `/?p=123` and query arguments.
- **Admin output:** each new `admin_notices` callback and page render callback checks `current_user_can( 'manage_options' )` itself.
- **WordPress 6.0 floor:** a PHP function or JavaScript package newer than WordPress 6.0 has a `function_exists()` check or a fallback. PHPStan cannot catch this, because it reads stubs of a much newer WordPress, and no CI job runs WordPress 6.0.
- **WordPress.org rules:** no inline `<script>` printed from PHP, and no write to an option the plugin does not own, such as `active_plugins`.
- **Text matches code:** a number, limit, link or deletion claim in a setting description, notice or `readme.txt` matches the code. Cite the line that holds the real value.
- **External services:** a change to what is sent to Vertex AI, Pinecone, Anthropic, OpenAI or a WordPress AI Client connector, or to when data is sent or deleted, updates the External services section of `readme.txt`.
- **Readme timing:** merging a `readme.txt` edit to `main` publishes it on WordPress.org at once. Outside a release commit, flag text that describes behavior missing from the current stable tag.
