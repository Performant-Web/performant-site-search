=== Performant Site Search ===
Tags: search, site search, better search, fuzzy search, relevance
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Better site search: results ranked by relevance and forgiving of typos, run entirely on your own site. No outside service, no account.

== Description ==

Performant Site Search is in development and not yet released.

== Changelog ==

= 0.1.0 =
* In development.
* Copy diagnostics at the foot of the screen and a Performant Site Search section in Site Health → Info: states and sizes, never a search text (SPEC §8 F6, CORE C8).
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
