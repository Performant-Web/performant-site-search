=== Performant Site Search ===
Contributors: performantweb
Tags: search, site search, better search, fuzzy search, relevance
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Better site search: results ranked by relevance and forgiving of typos, run entirely on your own site. No outside service, no account.

== Description ==

Performant Site Search makes your site's own search page better. Results are ranked by relevance, and a typo, two swapped letters or a partial word still finds the right post. It is a typo tolerant search and a search by relevance that needs no outside service, a relevanssi alternative for sites that want the whole job done on their own server.

**What it does**

* Ranks results by relevance, for block themes and classic themes.
* Finds posts when a word has a typo, two letters are swapped or only part of a word is typed.
* Keeps its index in your site's own database and keeps it current in the background. Saving a post only adds it to a queue.
* Lets WordPress's own search answer until the index is ready, so search never goes blank.
* Finds WooCommerce products by name, descriptions, categories and tags. Products hidden from search stay hidden.
* Works for up to 50,000 posts.

**What it does not change**

* Your theme draws the results page. Nothing of ours is loaded on any front-end page, and there is no block, shortcode or widget.

**What is in it**

* Choosing which content types are searched.
* Search counts (most searched, and searches that found nothing, for 90 days). Off by default.
* "Test a search", which shows the reason each result matched.
* WP-CLI: `wp performant-search search`, `wp performant-search update`.
* Copy diagnostics and Site Health info, which never hold a search text.
* Phrases in quotes, `+word`, `-word` and `OR`.
* Weights for fields and content types, and "Newer posts first".
* Searching approved comments, off by default.
* Text drawn by the shortcodes and blocks you list.
* Product SKU, attributes and variations of WooCommerce products.
* Synonyms, and search redirects to pages of your site.
* Leaving out posts that have a custom field you list.

No account, no card, no key; nothing is sent anywhere.

**Good to know**

* Chinese, Japanese and Thai are found by pairs of characters; other methods may find more.
* Drawing runs other plugins' code while the index is built; list only tags you trust.
* Run only one plugin that replaces the site's search. If another one (Relevanssi or Ivory Search, for example) is active, both act on the same query.
* A published post with no password is indexed even if a membership plugin restricts who may open it. See the FAQ.

== Installation ==

1. Install and activate the plugin.
2. The index builds in the background. Settings → Site Search shows its progress.
3. There is nothing to set up. WordPress's own search answers until the index is ready.

== Frequently Asked Questions ==

= Does it send anything off my site? =

No. The plugin makes no request to any outside service, loads nothing from another host in any browser, and has no setting that could change that.

= Will it work with my theme? =

Yes, with block themes and classic themes. It ships no template, so your theme's own search results template is used as it is.

= Can I run it with another search plugin? =

Run one plugin that replaces the site's search. A second one, such as Relevanssi or Ivory Search, would act on the same query.

= Does it work with WooCommerce? =

Yes. Products are found by name, descriptions, categories and tags, and products hidden from search stay hidden. A product's SKU, the SKUs of its variations, and its attribute values find the product; variations are never listed on their own; hidden products stay hidden.

= Is content hidden by a membership plugin searchable? =

A published post with no password is indexed, even if a membership plugin restricts who may open it, and its title can appear in results, as it can with WordPress's own search. The `perfsearch_index_post` filter leaves such posts out. Plugins that restrict content keep their rules in different places, so list the custom fields that mark a post as restricted under "Leave out posts that have these custom fields" on the Ranking tab.

= Which languages work? =

Chinese, Japanese and Thai are found by pairs of characters; other methods may find more. Korean is written with spaces and works as other languages do.

= Does it work with multilingual plugins? =

Two filters let a site say which language a post is in and which language a search is in: `perfsearch_post_language` and `perfsearch_query_language`. No multilingual plugin is supported out of the box yet. If you give many posts a language at once, for example with a multilingual plugin's bulk tool, click "Build index" afterwards so search uses the new languages.

= What do search counts keep? =

Only when you switch them on: the words visitors typed and how many times per day. No IP address, user, cookie, session or time of day is kept, so a row cannot be tied to a person. A text that looks like an email address or a phone number is not recorded. Rows are deleted after 90 days, and "Clear counts" deletes them at once.

= Why do I see "Background tasks may not be running on this site"? =

The header says: "The build has not moved for <minutes> minutes. Background tasks may not be running on this site, or the last batch stopped without finishing. WordPress's own search is in use." Or: "<n> changed posts have been waiting over an hour. Background tasks may not be running on this site." WP-Cron or Action Scheduler is not running, for example `DISABLE_WP_CRON` is set without a real cron job. "Update now" or `wp performant-search update` works the queue.

= What does "WordPress's own search is in use" mean? =

The index is not ready, so WordPress's own search answers instead of ours. The header gives the reason, for example: "The index is not built, so WordPress's own search is in use." or "One of the plugin's tables was missing, so WordPress's own search is in use. Build the index again to restore it." "Build index" restores it.

= Does it work on a multisite network? =
Yes. Each site has its own tables, settings and index. A new site is set up and indexed when it is created, and its data is removed when the site is deleted. A site that existed before network activation is set up the first time its Site Search screen is opened or a WP-CLI command of ours runs there.

= Is there a limit? =

Yes: 50,000 posts and 500,000 words in the dictionary. The filters `perfsearch_max_posts` and `perfsearch_max_terms` change them.

= How do I get help? =

Paste the "Copy diagnostics" block from Settings → Site Search into a support topic. It holds no search text.

= Developer hooks =

* `perfsearch_capability`: the capability needed for our screen and routes.
* `perfsearch_max_posts`, `perfsearch_max_terms`, `perfsearch_max_results`, `perfsearch_log_daily_cap`: the limits.
* `perfsearch_index_post( bool $index, WP_Post $post )`: leave a searchable post out of the index.
* `perfsearch_ancestor_types( string[] $types )` and `perfsearch_parent_types( string[] $types )`: the post types (default topic, reply) that are searchable only when every parent (default forum, topic) is published with no password.
* `perfsearch_post_fields( array $fields, WP_Post $post )`: change the text indexed for a post, for example to add a custom field.
* `perfsearch_handle_query( bool $handle, WP_Query $query )`: opt a query in or out.
* `perfsearch_results( int[] $ids, string $query )`: change the list of post IDs found.
* `perfsearch_post_language( string $language, WP_Post $post )`: the language code of a post, read when it is indexed.
* `perfsearch_query_language( string $language, WP_Query $query )`: the language code of a search.
* Action `perfsearch_queue_post( int $post_id )`: asks for a post to be indexed again, as a save does.
* Action `perfsearch_index_built( int $posts )`: runs when a build finishes.

== External services ==

None. This plugin makes no request to any outside service. WordPress's own cron or Action Scheduler may make its usual request to your own site to start a background job; it goes nowhere else and carries no data of ours.

== Privacy ==

The index holds words from published posts that any visitor can already read, in your site's own database. If you switch on search counts, the plugin stores what visitors typed (as words) and how many times per day. It stores no IP address, user, cookie, session or time of day, and nothing is sent anywhere. Rows are deleted after 90 days, and "Clear counts" deletes them at once.

== Changelog ==

= 0.1.0 =
* In development.
* The readme describes the second version's features.
* A change to a WooCommerce product's SKU or attributes, or to one of its variations, searches the product again (SPEC §8 F13).
* Topics and replies are searchable only when every parent forum or topic is published with no password (SPEC §8 F18).
* When bbPress is active, closed topics and their replies are searchable, and topics and replies are search types (SPEC §8 F18).
* An edited or deleted comment is searched as it now reads: its post is indexed again (SPEC §8 F10).
* The Ranking tab has "Search comments", "Draw these when indexing" and "Leave out posts that have these custom fields"; saving a change asks for a rebuild first (SPEC §8 F10, F11, F17).
* The Rules tab has "Synonyms" (one group a line) and "Redirects" (search words → address), saved by one form (SPEC §8 F14, F15).
* Phrases in quotes, +word, -word and OR now work in the search and in "Test a search".
* New setting "Phrase search in quotes" (Ranking tab, on by default). Turn it off to empty the phrase index and save space.
* The rules are stored and checked: synonym groups and search redirects can be saved through the REST route (SPEC §8 F14, F15). Synonyms and redirects apply to the site's search (F14, F15): a search whose words match a redirect goes to its address.
* A redirect whose stored address is no longer on this site (after a domain change) is not followed: the visitor gets the search results as usual (SPEC §8 F15).
* Updating from the first version adds the new index columns and tables, then rebuilds the index; until it ends WordPress's own search answers. Uninstall keeps the search counts and rules only when asked (SPEC §14).
* Multisite: a new site gets its own tables and index, a deleted site loses them, and a site that existed before network activation is set up on first use (SPEC §11).
* Activation creates the index tables and starts the first build, with no notice and no outside request; deactivating stops the background jobs and keeps everything; deleting the plugin removes its tables, settings and jobs, keeping settings and counts only when asked (SPEC §14).
* Two filters, `perfsearch_post_language` and `perfsearch_query_language`, say which language a post and a search are in; with a language, a search finds posts in that language and posts with none (SPEC §8 F16).
* Copy diagnostics at the foot of the screen and a Performant Site Search section in Site Health → Info: states and sizes, never a search text (SPEC §8 F6, CORE C8).
* Search counts: when switched on, each search of the site's search page adds to a per-day count of its words, with no IP, user, cookie or time of day; plus the privacy-policy text (SPEC §8 F5).
* Searches tab: the most searched texts and those that found nothing for the last 7, 30 or 90 days, and Clear counts (SPEC §8 F5).
* Settings → Site Search: the status header, the Overview, Searches and Settings tabs, the counts, the index sizes, and a check that creates a missing table on each visit (SPEC §8 F6).
* Settings: "Search in" (which content types are searched), the search counts switch and keeping data on delete are stored and saved through one path and `POST /settings`; changing "Search in" starts a build (SPEC §8 F6).
* Settings tab: "Search in", counting searches and keeping data, saved with an ordinary form post; changing "Search in" asks first and then rebuilds. The Overview offers to count searches (SPEC §8 F5, F6).
* Search: a word with a typo (one letter changed, added or missing, or two in a word of 9 letters or more) or two neighbouring letters swapped now finds the posts with the right word (SPEC §8 F4).
* Search: a query with a word no post contains now counts that word as missing, so it uses any-word matching when no post has every word (SPEC §8 F4).
* WooCommerce: the plugin declares it works with high-performance order storage and the cart and checkout blocks, and a product search keeps the shopper's sort and otherwise shows our order (SPEC §8 F3, §11).
* WP-CLI: `wp performant-search search <text>` finds the posts the site's search finds.
* WP-CLI: `wp performant-search update` works the queue of changed posts to the end.
* Settings → Site Search: `assets/admin.js` (under 5 KB, our screen only) makes the Build index, Update now and Cancel buttons work, refreshes the header every 5 seconds while an index job runs, and adds "Test a search" (SPEC §8 F6).
* REST: `performant-search/v1` routes for the settings screen: `GET /status`, `POST /build`, `POST /update`, `POST /jobs/cancel` and `GET /test` ("Test a search"), each needing `manage_options` (filter `perfsearch_capability`) and the REST nonce (SPEC §9, F1, F6).
