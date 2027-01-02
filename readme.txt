=== AI Semantic Internal Links by WebGeeksMedia ===
Contributors: namaserajesh, techtushar
Tags: internal linking, semantic search, related posts, vector search, ai
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Internal link suggestions in the editor based on meaning, using Vertex AI embeddings, Pinecone vector search and Claude or OpenAI.

== Description ==

**AI Semantic Internal Links** suggests internal links inside the WordPress editor based on what a passage means, beyond plain keyword overlap. Each post becomes a 768-dimensional vector embedding (Google Vertex AI `text-embedding-005`), the vectors live in your own Pinecone index, and similarity search finds the posts that best match each phrase.

The plugin also exposes a Related Posts function, `ilsej_get_related_posts()`, that a theme can call to show related posts chosen by meaning instead of shared tags.

= How it works =

1. **Indexing:** each post's title and a short extract of its text are turned into a vector by Google Vertex AI and stored in Pinecone with the post's title, URL, date, primary category, tags and post type.
2. **Suggestions:** in the editor, Bulk Auto Suggestion asks an extraction model (Claude, OpenAI or the WordPress AI Client) to pick linkable phrases from the post, then finds the closest indexed posts for each phrase. Anchor mode skips the extraction model and searches for the text you selected.
3. **Editor UI:** suggestions appear in a sidebar (Gutenberg) or a panel (Classic Editor). One click inserts the link.
4. **Background sync:** WP-Cron updates the index when a post is published, updated, unpublished or deleted.

= Features =

* **Suggestions by meaning:** finds topically related posts even when they share no keywords, tags or categories.
* **Both editors:** Classic Editor (TinyMCE) and the block editor (Gutenberg).
* **Anchor checks:** drops suggestions whose anchor names a brand, product or identifier the target post never mentions, and generic one-word anchors that do not match the target.
* **Related Posts function:** `ilsej_get_related_posts()` returns related posts through a Pinecone query by post ID, cached per post.
* **Index status:** the Articles Indexing page shows how many posts are in the index, what is missing and what needs your attention.
* **Filters:** limit suggestions by category, tag, post type or age; exclude whole categories or tags in Settings.
* **Relevance threshold:** a minimum similarity score hides weak matches.
* **Duplicate filter:** hides suggestions for URLs already linked in the post.
* **Primary and fallback extraction provider:** choose Claude, OpenAI or, on WordPress 7.0 or later, the WordPress AI Client as the primary, and another (or none) as the fallback.
* **Encrypted API keys:** stored with AES-256-CBC, keyed to your site's salts.
* **Rate limiting and retries:** a rate limiter for indexing requests and retries with exponential backoff.
* **Bulk indexing:** index an existing archive in batches with progress tracking.

= What you need =

* A [Pinecone](https://www.pinecone.io/) account and index (768 dimensions, cosine metric).
* A [Google Cloud](https://cloud.google.com/vertex-ai) service account with Vertex AI enabled, for embeddings.
* For phrase extraction, one of these: an [Anthropic](https://platform.claude.com/) API key, an [OpenAI](https://platform.openai.com/) API key or, on WordPress 7.0 or later, an AI service connected under **Settings > Connectors**. Only Bulk Auto Suggestion uses it.

Each service bills you directly under your own account. The plugin adds no fees of its own.

= Credits =

AI Semantic Internal Links is based on the original AI-powered internal linking plugin by Vahan Petrosyan, published by Search Engine Journal under the GPL-2.0-or-later license ([archived article](https://web.archive.org/web/20251230141809/https://www.searchenginejournal.com/free-ai-wordpress-plugin-to-automate-internal-linking-for-seos/562162/)). Thank you to Vahan for the original design and code.

== External services ==

This plugin connects to the four third-party services below: Google Vertex AI, Pinecone, Anthropic and OpenAI. It connects to each of them directly only after you enter that service's credentials in **Internal Linking > Settings**. On WordPress 7.0 or later you can also choose to send post text through the AI service connected to WordPress itself, which may be one of these companies and uses the credentials set up in WordPress (see "WordPress AI Client" below). Each request goes from your server to the service, never from the visitor's browser. The key checks described below run when you save a key and again for every saved key when you press **Check the saved keys** in the settings.

= Google Vertex AI (Google Cloud) =

Used to turn text into vector embeddings.

* **What is sent:** when a post is indexed, its title and a short extract (the SEO meta description if Yoast SEO is active, the excerpt, the first paragraph, each H2 heading with the paragraph after it, and the last sentence); short phrases with their surrounding sentence when an editor asks for suggestions; the selected text in anchor mode; and any search text your theme passes to `ilsej_get_embeddings()`. To authenticate, the plugin signs a token request with your service account key and sends it to Google's OAuth endpoint; it also does this once when you save the key, to check it.
* **When:** on bulk indexing, when a post is published or updated (through WP-Cron), when an editor asks for suggestions, and when your theme calls the embedding or search functions.
* **Endpoints:** `https://oauth2.googleapis.com/token` and `https://<region>-aiplatform.googleapis.com/`.
* Google Cloud terms: https://cloud.google.com/terms
* Google Cloud Privacy Notice: https://cloud.google.com/terms/cloud-privacy-notice

= Pinecone =

Used to store the vectors and search them.

* **What is sent:** each indexed post's vector, its post ID, and metadata (title, URL, publish date and year, primary category, tags, post type); search vectors and filters when suggestions or related posts are requested; delete requests when a post is unpublished, deleted, gets a password or leaves an indexed post type, and when you untick a post type or remove an extra page. When you save your API key, the plugin checks it against Pinecone's index list, and the Articles Indexing page reads your index's vector count from its `describe_index_stats` endpoint.
* **When:** on indexing, on post updates and deletions, when an editor asks for suggestions, and when your theme calls `ilsej_get_related_posts()` (results are cached).
* **Endpoints:** your index host (`https://<your-index>.svc.<region>.pinecone.io`) and `https://api.pinecone.io/`.
* Pinecone terms of service: https://www.pinecone.io/legal/
* Pinecone privacy policy: https://www.pinecone.io/privacy/

= Anthropic (Claude) =

Used to extract linkable phrases from a post when Claude is the primary or fallback extraction provider.

* **What is sent:** the post's text with formatting reduced to basic structural tags (headings, paragraphs, lists, tables, quotes, links and emphasis; scripts, styles, images and attributes are removed), plus the extraction instructions. When you save your API key, the plugin checks it against Anthropic's model list.
* **When:** only when an editor clicks Bulk Auto Suggestion in the editor and Claude is the primary provider, or Claude is the fallback and the primary failed.
* **Endpoints:** `https://api.anthropic.com/v1/messages` and `https://api.anthropic.com/v1/models`.
* Anthropic commercial terms: https://www.anthropic.com/legal/commercial-terms
* Anthropic privacy policy: https://www.anthropic.com/legal/privacy

= OpenAI =

Used to extract linkable phrases from a post when OpenAI is the primary or fallback extraction provider.

* **What is sent:** the same reduced post text and extraction instructions as above. When you save your API key, the plugin checks it against OpenAI's model list.
* **When:** only when an editor clicks Bulk Auto Suggestion and OpenAI is the primary provider, or OpenAI is the fallback and the primary failed.
* **Endpoints:** `https://api.openai.com/v1/chat/completions` and `https://api.openai.com/v1/models`.
* OpenAI terms of use: https://openai.com/policies/terms-of-use/
* OpenAI privacy policy: https://openai.com/policies/privacy-policy/

= WordPress AI Client (optional, WordPress 7.0 or later) =

Used to extract linkable phrases from a post when you choose the WordPress AI Client as the primary or fallback extraction provider. It is off by default.

* **Who receives the data:** the AI service connected to your site under **Settings > Connectors** in WordPress. WordPress, not this plugin, picks the service and model and sends the request with the credentials set up for that service in WordPress. If more than one service is connected, any of them may be used.
* **What is sent:** the same reduced post text and extraction instructions as above, to the one service WordPress picks. Before that, WordPress may ask each connected service for its list of models; that request carries the service's API key and no post text.
* **When:** only when an editor clicks Bulk Auto Suggestion and the WordPress AI Client is the primary provider, or it is the fallback and the primary failed.
* **Endpoints:** those of the connected service. The Connectors screen lists Anthropic, Google and OpenAI by default, each through its own provider plugin, and other plugins can add more.
* Terms and privacy: those of the connected service. Anthropic and OpenAI are linked above. For Google, see the Gemini API terms (https://ai.google.dev/gemini-api/terms) and the Google privacy policy (https://policies.google.com/privacy). For any other connector, check its provider's terms.

= About the fallback provider =

When a fallback provider is set and the primary fails (no key, an error, a timeout, a refusal or an unusable answer), the same post text is sent to the fallback provider as well. Set **If it fails, use** to **Nothing** if a post should only ever reach one extraction provider.

== Installation ==

Before you start, you need:

* A Pinecone account (pinecone.io) for storing the vectors.
* A Google Cloud project with billing turned on, for Vertex AI embeddings.
* For picking anchor phrases, one of these: an Anthropic API key, an OpenAI API key or, on WordPress 7.0 or later, an AI service connected to WordPress.

Setup takes about 15 minutes. Follow the steps in order.

= Step 1: Install and activate the plugin =

1. In WordPress, go to **Plugins > Add New Plugin** and search for "AI Semantic Internal Links".
2. Click **Install Now**, then **Activate**.

You can also upload the zip through **Plugins > Add New Plugin > Upload Plugin**.

= Step 2: Create a Pinecone index =

1. Sign in at app.pinecone.io and create a new index.
2. Set **Dimensions** to `768` and **Metric** to `cosine`. Other values do not match the embeddings this plugin creates, so indexing will fail.
3. Open the new index and copy its **Host** URL, shown at the top of the index page. It starts with `https://` and ends with `pinecone.io`.
4. Go to **API Keys**, create a key and copy it.

= Step 3: Create a Google Cloud service account key =

1. Open console.cloud.google.com and select or create a project. Billing must be turned on for that project.
2. Go to **APIs & Services > Library**, search for **Vertex AI API** and click **Enable**.
3. Go to **IAM & Admin > Service Accounts** and click **Create service account**. Give it the **Vertex AI User** role.
4. Open the new service account, go to **Keys > Add key > Create new key**, choose **JSON** and click **Create**. A `.json` file downloads. Keep it private: anyone with this file can use your Google Cloud project.

= Step 4: Set up phrase extraction =

Bulk Auto Suggestion needs one AI service to pick phrases. Indexing and anchor mode work without it. Choose one:

* **An API key:** create an Anthropic key at console.anthropic.com or an OpenAI key at platform.openai.com/api-keys. One is enough. If you add both, the second one is used when the first fails.
* **No key in this plugin (WordPress 7.0 or later):** connect an AI service under **Settings > Connectors** in WordPress.

= Step 5: Enter your keys in WordPress =

Go to **Internal Linking > Settings** and fill in:

1. In **Google and Pinecone**, fill in the **Google Cloud key**: click **Choose the JSON file** and pick the file from Step 3, or paste its contents.
2. In the same part, fill in the **Pinecone key** and the **Pinecone address** (the Host URL from Step 2).
3. In **Phrase picking**, enter the **Anthropic key** or the **OpenAI key** from Step 4, or both. Leave them empty if you use the AI service connected to WordPress. Then choose the service under **Picked by** (**WordPress AI Client** for the connected service) and, if you set up a second one, under **If it fails, use**.
4. In **Indexing**, choose **What is indexed**: the content types the plugin may suggest as link targets (for example Posts).
5. Click **Save settings**. The plugin tests each new key when you save and shows an error next to any key that does not work. A saved key is not shown again; the page only says that it is saved.

= Step 6: Index your existing content =

1. Go to **Internal Linking > Articles Indexing** and click **Index all posts**.
2. Keep the page open until the progress bar reaches 100%. Indexing runs in small batches from this page, so closing it ends the run. Click **Index all posts** later to run it again from the start.

After this first run, posts are indexed automatically when you publish or update them.

= Step 7: Get link suggestions while you write =

* **Block editor:** open a post. In the right sidebar, on the **Post** tab, open **Internal Links Suggestions** and click **Run Bulk Auto Suggestion**. Matching phrases are highlighted in your text. Click **Apply** to insert a link, or **Copy URL** to add it yourself.
* **Classic Editor:** select a phrase and use the **Suggest Links** button in the toolbar.

== Frequently Asked Questions ==

= What credentials do I need? =

* A Pinecone API key and index host URL (vector storage).
* A Google Cloud service account JSON key with Vertex AI access (embeddings).
* For phrase extraction: an Anthropic API key, an OpenAI API key or, on WordPress 7.0 or later, an AI service connected under **Settings > Connectors**. Only Bulk Auto Suggestion needs this.

= What does it cost? =

The plugin is free. Each service bills you under your own account according to its pricing. Embeddings are created once per post and again when the post changes. The extraction provider is called only when an editor clicks Bulk Auto Suggestion. One user can send 60 Bulk Auto Suggestions and 300 searches for a selected text an hour (filter `ilsej_editor_hourly_budget`). Check each provider's current pricing and free allowances before indexing a large archive.

= What data leaves my site? =

See the External services section above. In short: post titles, short text extracts and metadata go to Google Vertex AI and Pinecone; the reduced post text goes to the extraction provider you choose, and also to the fallback provider when the primary fails. API keys are stored encrypted in your database. Review each provider's data policies before indexing sensitive content.

= How is this different from tag-based related posts? =

Tag-based related posts need shared tags or categories. This plugin compares meaning, so a post about "sourdough starter" can match one about "fermenting bread dough" with no tags in common.

= Does it slow down my site? =

Indexing runs in WP-Cron and in the admin. Suggestions run only in the editor. Visitors are affected only if your theme calls `ilsej_get_related_posts()` or `ilsej_get_embeddings()` on the front end; related posts are cached per post, and a page waits for Pinecone for three seconds at most. Calls to `ilsej_get_embeddings()` by visitors and by users who cannot write posts share an hourly budget (600 by default, filter `ilsej_public_search_hourly_budget`) so a flood of searches cannot run up your bill.

= Does it work with the block editor? =

Yes. It works in the block editor (Gutenberg) and in the Classic Editor (TinyMCE).

= What happens when I publish a post? =

A WP-Cron event creates the post's embedding and stores it in Pinecone shortly after publishing. The new post then appears in suggestions and related posts.

= Can I index custom post types or single pages? =

Yes. Choose the post types to index in Settings (posts and pages by default). To index a few key pages without indexing every page, list their IDs under **Extra pages**.

= What happens on a staging copy of my site? =

A copy has the same settings, so it uses the same Pinecone index. The plugin notes which site address writes to the index. On another address it still suggests links, but it does not change the index, and a notice in the admin says so. Give the copy an index of its own in Settings, or leave it like that. A copy made before the live site had version 1.5.0 does not know that it is one: give it an index of its own, or copy the site again. If your site moved to the new address, press the button in the notice and index all posts again.

On a WordPress network, give each site its own Pinecone index: posts are stored under their post ID, which repeats from site to site.

= Can I tune which anchors are accepted? =

Yes. The filters `ilsej_generic_anchor_blocklist`, `ilsej_anchor_stop_words` and `ilsej_anchor_named_tokens` adjust the anchor checks.

= Will my data be deleted if I uninstall the plugin? =

Only if you turn on "Delete the settings when the plugin is deleted" in Settings (off by default); that removes the plugin's settings, transients and cron jobs. While the plugin is active, it deletes a post's vector from Pinecone when the post is unpublished, deleted, gets a password or leaves the post types and pages you chose to index. Uninstalling never deletes your Pinecone index or the vectors still in it; remove those from the Pinecone console.

== Screenshots ==

1. Bulk Auto Suggestion in the block editor: matching phrases are highlighted in the post, and each suggestion shows its context, the target post and Apply or Copy URL.
2. Settings: connect Google Cloud and Pinecone, choose who picks the phrases, and set what is suggested and indexed.

== Changelog ==

= 1.5.0 =

* The browser asks before you leave the settings with changes that are not saved.
* A copy of a site no longer changes the Pinecone index of the live one. When the address of the site differs from the one that writes to the index, posts saved or deleted there stay out of it, and a notice says so. After a real move, one button in the notice lets the new address go on. This works for copies made after the live site has this version; give an older copy an index of its own.
* Articles Indexing lists posts that could not be updated in the index after several tries, with the last error.
* Link suggestions in the editor have a limit per user: 60 Bulk Auto Suggestions and 300 searches for a selected text an hour, one Bulk Auto Suggestion at a time, and a maximum text length. The filters `ilsej_editor_hourly_budget` and `ilsej_editor_max_length` change them.
* A screen reader reads the help below a field together with the field.
* The hourly limit for searches by visitors also counts logged-in users who cannot write posts, such as subscribers and customers.
* Published posts with a password are no longer indexed or suggested. The next full run removes those that are in the index.
* Related posts wait for Pinecone for three seconds at most. After a failure, pages without a stored list do not ask again for five minutes.
* The category and tag filters in the editors list only terms that have published posts, and their lists load when the window opens.
* A suggestion no longer replaces a link that is already in the post. A phrase inside a link or a heading is passed over, and the next place where it is plain text is used.
* Yellow highlights of the Classic Editor are never saved into a post, however it is saved. Posts that already have them show without them, and lose them at the next save.
* An empty paragraph no longer ends a scan in the block editor with an error that loses the paid result.
* Apply finds phrases after a bracket or a quotation mark and with an "&" in them, and still works after the highlights were cleared. When a phrase is not plain text in a paragraph or list, the suggestion says so.
* A failed update or removal in the index is tried again when Google or Pinecone is busy, up to five times over about 15 hours. Before, the post stayed missing or wrong until someone saved it again.
* "Try a failed request up to 3 times" now also covers the errors 429, 500 and 503, and the removal of posts.
* An indexing run that loses the connection sends the same posts again and then pauses, so "Continue" goes on from there. A busy service pauses the run too; before, its posts were skipped.
* An indexing run whose list of posts is gone says that it ended early. Before, it said "Indexing is done".
* A post that is deleted without the trash leaves the index. So do the posts of a post type that is unticked and extra pages that are taken off the list, five minutes after saving. The posts of a type whose plugin is switched off stay.
* Suggestions and related posts leave out posts that are no longer published.
* The stored list of related posts is renewed after a post's new vector is in the index, not before.
* Categories and tags with names in Hindi, Arabic, Russian, Japanese and other non-Latin scripts can be excluded in the settings and used as filters in the editors.
* A filter with more than 1,000 ticked boxes no longer loses the filters that come after it.
* In the editors, every suggestion can be reached with the keyboard, a screen reader hears when a scan starts and ends, buttons name the phrase they belong to, and small gray text is darker.
* The Save bar stops saying "Changed, not saved yet" when a change is taken back.
* Deactivating the plugin clears its scheduled jobs, and deleting it cleans every site of a network that chose to delete its data.
* A theme or plugin that sends something other than text through the content filter no longer ends the page with an error.

= 1.4.0 =

* "Check the saved keys" on the Settings page asks Google Cloud, Pinecone, Anthropic and OpenAI again whether they accept the saved keys, without saving the form or touching what is typed in it. It shows a result for each service, and the state beside the title, the "Needs you" list, the fields and Articles Indexing follow it. A service that is busy or cannot be reached shows "No answer", and its key keeps its last result.
* The check of the Google Cloud key always asks Google. Before, checking a failed key again could pass on an access token that was still stored from before the key was revoked.
* The state beside the title names the heaviest thing that is open: red for a key or address that failed its check, for Pinecone without an answer and for a run that ended with an error, amber for a setup that is not finished and for missing posts, and green "Ready" only when nothing is open. It also changes after a run. Before, it said "Ready" above a failed key.
* The Settings page shows the same state and the same "Needs you" list as Articles Indexing, with buttons that open the field to correct.
* Before the setup is done, Articles Indexing lists the two services it needs under "Needs you" and says where to start. The service that picks phrases is optional and stands apart.
* A link that leaves the page during a run asks first, in the page, and says what happens to the run. When the tab is closed or loaded again, the browser asks. Before, a click on "Change" ended the run without a word.
* A paused run says "Paused" beside the title, not "Indexing".
* Categories or tags that share a name show their slug in the lists of what is never suggested, so the right one can be chosen.
* "Fix it" opens the failed field itself and puts the keyboard there. When the Google Cloud or Pinecone check failed it is the main button, because indexing cannot work before that.
* The page no longer says that a service steps in when it has no working key. Without any key for picking phrases it says "Nobody yet" in the figures and asks for nothing, because that service is optional.
* The page says that indexing sends all published posts again beside every button that does so.
* A failed key of a service that picks phrases says what it means: who picks the phrases now, and who cannot step in. The figure "Phrases picked by" names the service that works.
* The choice of who picks the phrases says "Needs an Anthropic key." or "Needs an OpenAI key." when that key is not saved. Before, it said "Uses your Anthropic key." without one.
* A saved key that can no longer be read, for example after the site got new salts, stands under "Needs you" as what it is. Before, the page could say "Ready" or "is not connected".
* When the count of indexed posts does not load after a run, the page says "Not known". Before, it kept the count from before the run.
* The switch that deletes the settings with the plugin says in words whether it is on.
* On a phone all parts of the settings show without scrolling sideways, and the "Change" links are easier to press on every screen. Tick boxes in the category and tag lists have more room.
* A button or field that has the keyboard has one line around it. Before, two stood side by side.

= 1.3.0 =

* The Settings page has a side list of five parts: Google and Pinecone, Phrase picking, Suggestions, Indexing, and Removing the plugin. One Save button saves all of them.
* The Articles Indexing page opens with what needs attention (a missing key, a key that failed its check, posts that are not in the index) and a button for each.
* The category and tag lists in the Suggestions part have a search field.
* Claude Opus 5.6 and Claude Sonnet 5.6 can be chosen as the Claude model. The default stays Claude Opus 5.5, because Claude Opus 5.6 needs an Anthropic account with 30-day data retention.
* Both admin pages have a new design and plainer names, for example "Phrase picking" for entity extraction and "Lowest match shown" for the minimum relevance score. The menu, page addresses and stored settings stay the same.
* A failed key check stays visible next to its field until the key passes or is removed. Before, the message was gone after 60 seconds.
* Saving checks only keys that are new, failed their last check, or belong to a changed Pinecone address.
* Indexing errors and the question before stopping a run appear in the page, not in browser pop-ups.
* Saved API keys and the Google Cloud key are no longer printed in the settings page. A saved key shows as "Saved"; leave it alone to keep it, or replace or remove it. A new key stays hidden while you type, and a button shows it.
* Error text from the Google Cloud key check is now masked like that of the other services.
* Update the `composer/installers` package from 2.3.0 to 2.4.0 (GHSA-cq4x-wmwc-7frq). It is used only for Composer installs and is not part of the released zip.
* Require `composer/installers` 2.4 or later, so a project that installs the plugin with Composer can no longer get a version affected by that advisory. A project pinned to 1.x or 2.0 to 2.3 has to update it first.
* Stop now ends an indexing run at once; a batch already in progress no longer starts the next one. Pause followed by Resume can no longer start two runs side by side.
* The first save on a new site no longer checks the already encrypted keys a second time.
* A batch that is still working when a run is stopped no longer changes the queue or the count of the next run.
* A mistyped Pinecone address no longer deletes the saved one.
* An indexing run that had to skip posts now ends with "Indexing ended with errors" and the reason.
* When Pinecone gives no count after a run, the page says "Not known" in place of "0 posts".
* Unticking every post type is now saved, for a site that indexes only its extra pages. Before, Posts and Pages came back.
* The readme's External services section now covers the optional WordPress AI Client provider added in 1.2.0: who receives the post text, what is sent and when.
* The readme no longer says an Anthropic or OpenAI API key is required: on WordPress 7.0 or later the AI service connected to WordPress can extract phrases instead, and only Bulk Auto Suggestion uses an extraction provider.
* Entity extraction with Claude or OpenAI accepts an answer only when the provider reports it complete (`end_turn` or `stop`). Any other or missing stop reason now counts as a failure, so the fallback provider runs.
* The WordPress AI Client provider follows the same rule: an answer that was cut off at the token limit, declined or otherwise incomplete now counts as a failure, so the fallback provider runs.
* A Pinecone query that fails with an HTTP error, such as a rejected key (401), a rate limit (429) or a server error, now writes the status to the PHP error log. Before, it looked the same as "no results" with nothing logged. Bulk suggestions log one line per batch of queries, connection errors included.
* Connection errors from Pinecone queries are now redacted before they reach the PHP error log, as indexing errors already were, so an API key in the error text is masked.
* Saving the settings no longer shows an API key in an error message: connection errors from the Pinecone and OpenAI key checks, and Pinecone's own error text, are now masked like the Anthropic ones.
* The editors now show an error when a Pinecone query, an embedding or the phrase extraction fails and there is nothing to show. Before, a failure read as "No suggestions". The block editor's anchor search also says "No suggestions found." for an empty result, where it showed nothing.

= 1.2.1 =

* Tested up to WordPress 7.2.
* Anchor relevance checks read the slug from the target URL's path only, so a query string or fragment no longer stands in for the slug (plain permalinks such as `/?p=123`, or product URLs with attribute query arguments).
* Products and other custom post types now store their own category and tag terms (for example `product_cat` and `product_tag`) in the index metadata, so category and tag filters and excluded categories and tags work for them. The settings screen and editor filters list those terms when the post type is indexed. WooCommerce is not required; posts keep the same metadata as before.

= 1.2.0 =

* Escape URLs, anchor text, and performance stats in editor JavaScript UI and validate URL schemes before inserting links.
* Add `rel="noopener noreferrer"` to external links in editor insertion and admin settings descriptions.
* Harden AES-256-CBC decryption with strict base64 decoding and IV length checks, and deduplicate admin notices.
* Normalize scheme-less Pinecone host URLs across all query, upsert, and delete requests, redact secrets from error logs/transients, add explicit capability checks to admin render callbacks, and preserve raw GCP JSON credentials on save.
* Display name is now "AI Semantic Internal Links by WebGeeksMedia" (brand moved to the end). The slug, folder and text domain `webgeeksmedia-ai-semantic-internal-links` are unchanged, so updates and settings carry over.
* Centralize PHP error logging via `ILSEJ_Core::log()`: failures always reach the log, routine progress messages only with `WP_DEBUG`; remove commented-out debug code and stale `phpcs:ignore` suppressions, and update `phpcs.xml` to target PHP 8.2+ and WordPress 6.0+.
* Add docblocks to plugin constants and improve inline PHP comments for readability; correct the Retry Logic setting description from 5 attempts to 3 attempts.
* Fix all ESLint `no-unused-vars` warnings across editor JavaScript files.
* Wrap remaining PHP admin notices, settings field descriptions, indexing missing-credential labels, filter "All" labels, and API validation errors in WordPress i18n translation functions under the `webgeeksmedia-ai-semantic-internal-links` text domain.
* Localize all user-facing JavaScript strings across admin, Classic Editor, TinyMCE, and Gutenberg scripts via `wp.i18n` (`wp_set_script_translations`) and localized `i18n` dictionaries.
* Update Gutenberg editor integration for WordPress 7.1.5 compatibility: use `wp.editor.PluginDocumentSettingPanel` (with `wp.editPost` fallback), `variant`/`size` props on `Button`, `__next40pxDefaultSize`/`__nextHasNoMarginBottom` props on form controls, and drop unused `wp.element.render`.
* Guard transport exception objects returned by `WpOrg\Requests\Requests::request_multiple()` in parallel Pinecone queries.
* Support the WordPress 7.0+ AI Client (`wp_ai_client_prompt()`) as an optional entity-extraction provider alongside direct Claude and OpenAI integrations.

= 1.1.1 =

* The "Delete data on uninstall" warning toggle now lives in the enqueued
  admin script instead of an inline script tag.
* Admin notices about key decryption and OpenSSL show to administrators only.
* The readme states when vectors are deleted from Pinecone and lists the key
  checks made when credentials are saved.
* The key decryption notice linked to the wrong settings URL.
* The one-time routine that edited the active plugins list to clear an old
  plugin folder name.

= 1.1.0 =

* Renamed to WebGeeksMedia – AI Semantic Internal Links for the WordPress.org
  directory. The plugin slug, folder, main file and text domain are now
  `webgeeksmedia-ai-semantic-internal-links`. Settings carry over because the
  option names are unchanged; a site running 1.0.0 should deactivate and
  delete the old folder after installing 1.1.0.

= 1.0.0 =

* First public release.
* Semantic link suggestions in the block editor and the Classic Editor, from
  Google Vertex AI `text-embedding-005` embeddings stored in a Pinecone index.
* Claude or OpenAI phrase extraction, with a primary and an optional fallback
  provider, structured output for Claude, and one shared time budget for all
  attempts.
* Anchor checks: a named anchor must appear in the target's title or slug, a
  one-word lowercase anchor must appear in the target, and generic one-word
  anchors need supporting context. The filters `ilsej_generic_anchor_blocklist`,
  `ilsej_anchor_stop_words` and `ilsej_anchor_named_tokens` adjust them.
* `ilsej_get_related_posts()` for semantic related posts, with results cached
  per post.
* Bulk indexing with token-budgeted Vertex AI requests, background sync on
  publish, update and delete, and an optional list of extra page IDs.
* Category, tag, post type and age filters, plus site-wide excluded
  categories and tags.
* AES-256-CBC encryption for stored API keys, rate limiting with retries, and an
  hourly budget for logged-out embedding calls
  (`ilsej_public_search_hourly_budget`).
* An opt-in "Delete data on uninstall" setting.
* Based on the original plugin by Vahan Petrosyan, published by Search Engine
  Journal under GPL-2.0-or-later.

