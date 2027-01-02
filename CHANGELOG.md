# Changelog

All notable changes to AI Semantic Internal Links are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.5.0] - 2027-01-02

### Added
- The browser asks before you leave the settings with changes that are not saved.
- A copy of a site no longer changes the Pinecone index of the live one. When the address of the site differs from the one that writes to the index, posts saved or deleted there stay out of it, and a notice says so. After a real move, one button in the notice lets the new address go on. This works for copies made after the live site has this version; give an older copy an index of its own.
- Articles Indexing lists posts that could not be updated in the index after several tries, with the last error.
- Link suggestions in the editor have a limit per user: 60 Bulk Auto Suggestions and 300 searches for a selected text an hour, one Bulk Auto Suggestion at a time, and a maximum text length. The filters `ilsej_editor_hourly_budget` and `ilsej_editor_max_length` change them.

### Changed
- A screen reader reads the help below a field together with the field.
- The hourly limit for searches by visitors also counts logged-in users who cannot write posts, such as subscribers and customers.
- Published posts with a password are no longer indexed or suggested. The next full run removes those that are in the index.
- Related posts wait for Pinecone for three seconds at most. After a failure, pages without a stored list do not ask again for five minutes.
- The category and tag filters in the editors list only terms that have published posts, and their lists load when the window opens.

### Fixed
- A suggestion no longer replaces a link that is already in the post. A phrase inside a link or a heading is passed over, and the next place where it is plain text is used.
- Yellow highlights of the Classic Editor are never saved into a post, however it is saved. Posts that already have them show without them, and lose them at the next save.
- An empty paragraph no longer ends a scan in the block editor with an error that loses the paid result.
- Apply finds phrases after a bracket or a quotation mark and with an "&" in them, and still works after the highlights were cleared. When a phrase is not plain text in a paragraph or list, the suggestion says so.
- A failed update or removal in the index is tried again when Google or Pinecone is busy, up to five times over about 15 hours. Before, the post stayed missing or wrong until someone saved it again.
- "Try a failed request up to 3 times" now also covers the errors 429, 500 and 503, and the removal of posts.
- An indexing run that loses the connection sends the same posts again and then pauses, so "Continue" goes on from there. A busy service pauses the run too; before, its posts were skipped.
- An indexing run whose list of posts is gone says that it ended early. Before, it said "Indexing is done".
- A post that is deleted without the trash leaves the index. So do the posts of a post type that is unticked and extra pages that are taken off the list, five minutes after saving. The posts of a type whose plugin is switched off stay.
- Suggestions and related posts leave out posts that are no longer published.
- The stored list of related posts is renewed after a post's new vector is in the index, not before.
- Categories and tags with names in Hindi, Arabic, Russian, Japanese and other non-Latin scripts can be excluded in the settings and used as filters in the editors.
- A filter with more than 1,000 ticked boxes no longer loses the filters that come after it.
- In the editors, every suggestion can be reached with the keyboard, a screen reader hears when a scan starts and ends, buttons name the phrase they belong to, and small gray text is darker.
- The Save bar stops saying "Changed, not saved yet" when a change is taken back.
- Deactivating the plugin clears its scheduled jobs, and deleting it cleans every site of a network that chose to delete its data.
- A theme or plugin that sends something other than text through the content filter no longer ends the page with an error.

## [1.4.0] - 2027-01-01

### Added
- "Check the saved keys" on the Settings page asks Google Cloud, Pinecone, Anthropic and OpenAI again whether they accept the saved keys, without saving the form or touching what is typed in it. It shows a result for each service, and the state beside the title, the "Needs you" list, the fields and Articles Indexing follow it. A service that is busy or cannot be reached shows "No answer", and its key keeps its last result.

### Fixed
- The check of the Google Cloud key always asks Google. Before, checking a failed key again could pass on an access token that was still stored from before the key was revoked.
- The state beside the title names the heaviest thing that is open: red for a key or address that failed its check, for Pinecone without an answer and for a run that ended with an error, amber for a setup that is not finished and for missing posts, and green "Ready" only when nothing is open. It also changes after a run. Before, it said "Ready" above a failed key.
- The Settings page shows the same state and the same "Needs you" list as Articles Indexing, with buttons that open the field to correct.
- Before the setup is done, Articles Indexing lists the two services it needs under "Needs you" and says where to start. The service that picks phrases is optional and stands apart.
- A link that leaves the page during a run asks first, in the page, and says what happens to the run. When the tab is closed or loaded again, the browser asks. Before, a click on "Change" ended the run without a word.
- A paused run says "Paused" beside the title, not "Indexing".
- Categories or tags that share a name show their slug in the lists of what is never suggested, so the right one can be chosen.
- "Fix it" opens the failed field itself and puts the keyboard there. When the Google Cloud or Pinecone check failed it is the main button, because indexing cannot work before that.
- The page no longer says that a service steps in when it has no working key. Without any key for picking phrases it says "Nobody yet" in the figures and asks for nothing, because that service is optional.
- The page says that indexing sends all published posts again beside every button that does so.
- A failed key of a service that picks phrases says what it means: who picks the phrases now, and who cannot step in. The figure "Phrases picked by" names the service that works.
- The choice of who picks the phrases says "Needs an Anthropic key." or "Needs an OpenAI key." when that key is not saved. Before, it said "Uses your Anthropic key." without one.
- A saved key that can no longer be read, for example after the site got new salts, stands under "Needs you" as what it is. Before, the page could say "Ready" or "is not connected".
- When the count of indexed posts does not load after a run, the page says "Not known". Before, it kept the count from before the run.
- The switch that deletes the settings with the plugin says in words whether it is on.
- On a phone all parts of the settings show without scrolling sideways, and the "Change" links are easier to press on every screen. Tick boxes in the category and tag lists have more room.
- A button or field that has the keyboard has one line around it. Before, two stood side by side.

## [1.3.0] - 2026-12-30

### Added
- The Settings page has a side list of five parts: Google and Pinecone, Phrase picking, Suggestions, Indexing, and Removing the plugin. One Save button saves all of them.
- The Articles Indexing page opens with what needs attention (a missing key, a key that failed its check, posts that are not in the index) and a button for each.
- The category and tag lists in the Suggestions part have a search field.
- Claude Opus 5.6 and Claude Sonnet 5.6 can be chosen as the Claude model. The default stays Claude Opus 5.5, because Claude Opus 5.6 needs an Anthropic account with 30-day data retention.

### Changed
- Both admin pages have a new design and plainer names, for example "Phrase picking" for entity extraction and "Lowest match shown" for the minimum relevance score. The menu, page addresses and stored settings stay the same.
- A failed key check stays visible next to its field until the key passes or is removed. Before, the message was gone after 60 seconds.
- Saving checks only keys that are new, failed their last check, or belong to a changed Pinecone address.
- Indexing errors and the question before stopping a run appear in the page, not in browser pop-ups.

### Security
- Saved API keys and the Google Cloud key are no longer printed in the settings page. A saved key shows as "Saved"; leave it alone to keep it, or replace or remove it. A new key stays hidden while you type, and a button shows it.
- Error text from the Google Cloud key check is now masked like that of the other services.
- Update the `composer/installers` package from 2.3.0 to 2.4.0 (GHSA-cq4x-wmwc-7frq). It is used only for Composer installs and is not part of the released zip.
- Require `composer/installers` 2.4 or later, so a project that installs the plugin with Composer can no longer get a version affected by that advisory. A project pinned to 1.x or 2.0 to 2.3 has to update it first.

### Fixed
- Stop now ends an indexing run at once; a batch already in progress no longer starts the next one. Pause followed by Resume can no longer start two runs side by side.
- The first save on a new site no longer checks the already encrypted keys a second time.
- A batch that is still working when a run is stopped no longer changes the queue or the count of the next run.
- A mistyped Pinecone address no longer deletes the saved one.
- An indexing run that had to skip posts now ends with "Indexing ended with errors" and the reason.
- When Pinecone gives no count after a run, the page says "Not known" in place of "0 posts".
- Unticking every post type is now saved, for a site that indexes only its extra pages. Before, Posts and Pages came back.
- The readme's External services section now covers the optional WordPress AI Client provider added in 1.2.0: who receives the post text, what is sent and when.
- The readme no longer says an Anthropic or OpenAI API key is required: on WordPress 7.0 or later the AI service connected to WordPress can extract phrases instead, and only Bulk Auto Suggestion uses an extraction provider.
- Entity extraction with Claude or OpenAI accepts an answer only when the provider reports it complete (`end_turn` or `stop`). Any other or missing stop reason now counts as a failure, so the fallback provider runs.
- The WordPress AI Client provider follows the same rule: an answer that was cut off at the token limit, declined or otherwise incomplete now counts as a failure, so the fallback provider runs.
- A Pinecone query that fails with an HTTP error, such as a rejected key (401), a rate limit (429) or a server error, now writes the status to the PHP error log. Before, it looked the same as "no results" with nothing logged. Bulk suggestions log one line per batch of queries, connection errors included.
- Connection errors from Pinecone queries are now redacted before they reach the PHP error log, as indexing errors already were, so an API key in the error text is masked.
- Saving the settings no longer shows an API key in an error message: connection errors from the Pinecone and OpenAI key checks, and Pinecone's own error text, are now masked like the Anthropic ones.
- The editors now show an error when a Pinecone query, an embedding or the phrase extraction fails and there is nothing to show. Before, a failure read as "No suggestions". The block editor's anchor search also says "No suggestions found." for an empty result, where it showed nothing.

## [1.2.1] - 2026-12-12

### Changed
- Tested up to WordPress 7.2.

### Fixed
- Anchor relevance checks read the slug from the target URL's path only, so a query string or fragment no longer stands in for the slug (plain permalinks such as `/?p=123`, or product URLs with attribute query arguments).
- Products and other custom post types now store their own category and tag terms (for example `product_cat` and `product_tag`) in the index metadata, so category and tag filters and excluded categories and tags work for them. The settings screen and editor filters list those terms when the post type is indexed. WooCommerce is not required; posts keep the same metadata as before.

## [1.2.0] - 2026-12-05

### Security
- Escape URLs, anchor text, and performance stats in editor JavaScript UI and validate URL schemes before inserting links.
- Add `rel="noopener noreferrer"` to external links in editor insertion and admin settings descriptions.
- Harden AES-256-CBC decryption with strict base64 decoding and IV length checks, and deduplicate admin notices.
- Normalize scheme-less Pinecone host URLs across all query, upsert, and delete requests, redact secrets from error logs/transients, add explicit capability checks to admin render callbacks, and preserve raw GCP JSON credentials on save.

### Changed
- Display name is now "AI Semantic Internal Links by WebGeeksMedia" (brand moved to the end). The slug, folder and text domain `webgeeksmedia-ai-semantic-internal-links` are unchanged, so updates and settings carry over.
- Centralize PHP error logging via `ILSEJ_Core::log()`: failures always reach the log, routine progress messages only with `WP_DEBUG`; remove commented-out debug code and stale `phpcs:ignore` suppressions, and update `phpcs.xml` to target PHP 8.2+ and WordPress 6.0+.
- Add docblocks to plugin constants and improve inline PHP comments for readability; correct the Retry Logic setting description from 5 attempts to 3 attempts.
- Fix all ESLint `no-unused-vars` warnings across editor JavaScript files.
- Wrap remaining PHP admin notices, settings field descriptions, indexing missing-credential labels, filter "All" labels, and API validation errors in WordPress i18n translation functions under the `webgeeksmedia-ai-semantic-internal-links` text domain.
- Localize all user-facing JavaScript strings across admin, Classic Editor, TinyMCE, and Gutenberg scripts via `wp.i18n` (`wp_set_script_translations`) and localized `i18n` dictionaries.
- Update Gutenberg editor integration for WordPress 7.1.5 compatibility: use `wp.editor.PluginDocumentSettingPanel` (with `wp.editPost` fallback), `variant`/`size` props on `Button`, `__next40pxDefaultSize`/`__nextHasNoMarginBottom` props on form controls, and drop unused `wp.element.render`.
- Guard transport exception objects returned by `WpOrg\Requests\Requests::request_multiple()` in parallel Pinecone queries.

### Added
- Support the WordPress 7.0+ AI Client (`wp_ai_client_prompt()`) as an optional entity-extraction provider alongside direct Claude and OpenAI integrations.

## [1.1.1] - 2026-11-28

### Changed
- The "Delete data on uninstall" warning toggle now lives in the enqueued
  admin script instead of an inline script tag.
- Admin notices about key decryption and OpenSSL show to administrators only.
- The readme states when vectors are deleted from Pinecone and lists the key
  checks made when credentials are saved.

### Fixed
- The key decryption notice linked to the wrong settings URL.

### Removed
- The one-time routine that edited the active plugins list to clear an old
  plugin folder name.

## [1.1.0] - 2026-11-27

### Changed
- Renamed to WebGeeksMedia – AI Semantic Internal Links for the WordPress.org
  directory. The plugin slug, folder, main file and text domain are now
  `webgeeksmedia-ai-semantic-internal-links`. Settings carry over because the
  option names are unchanged; a site running 1.0.0 should deactivate and
  delete the old folder after installing 1.1.0.

## [1.0.0] - 2026-11-27

### Added
- First public release.
- Semantic link suggestions in the block editor and the Classic Editor, from
  Google Vertex AI `text-embedding-005` embeddings stored in a Pinecone index.
- Claude or OpenAI phrase extraction, with a primary and an optional fallback
  provider, structured output for Claude, and one shared time budget for all
  attempts.
- Anchor checks: a named anchor must appear in the target's title or slug, a
  one-word lowercase anchor must appear in the target, and generic one-word
  anchors need supporting context. The filters `ilsej_generic_anchor_blocklist`,
  `ilsej_anchor_stop_words` and `ilsej_anchor_named_tokens` adjust them.
- `ilsej_get_related_posts()` for semantic related posts, with results cached
  per post.
- Bulk indexing with token-budgeted Vertex AI requests, background sync on
  publish, update and delete, and an optional list of extra page IDs.
- Category, tag, post type and age filters, plus site-wide excluded
  categories and tags.
- AES-256-CBC encryption for stored API keys, rate limiting with retries, and an
  hourly budget for logged-out embedding calls
  (`ilsej_public_search_hourly_budget`).
- An opt-in "Delete data on uninstall" setting.

### Credits
- Based on the original plugin by Vahan Petrosyan, published by Search Engine
  Journal under GPL-2.0-or-later.
