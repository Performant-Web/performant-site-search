# SPEC: Performant Site Search

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-site-search` (free on WordPress.org when checked 2026-12-06; recheck before submission) |
| Status | draft |
| Category | search-growth |
| Last updated | 2026-12-25 |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-site-search.md` (figures of 2026-12-06), rechecked in §4 and §16 |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |
| Prefix | `perfsearch_` (options, hooks, tables); REST `performant-search/v1`; namespace `Performant\SiteSearch`; CLI `wp performant-search` |

## 1. One-liner

Better site search: results ranked by relevance and forgiving of typos, run entirely on your own site. No outside service, no account.

(134 characters.)

## 2. The problem and who has it

WordPress's own search looks for the typed letters anywhere in a post and, unless a theme asks otherwise, leans on the date. A visitor who types "sourdouhg" gets nothing, and one who types "bread" gets every post that mentions it, in an order that has little to do with what the post is about. The plugins that fix this either hand the site's content to a search company, or keep an index on the site that can be slow to build, large, and paid for the parts people expect.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Site owner with a blog, a knowledge base or a small shop | Visitors find the right page from the site's own search box | The best page is first; a small typo still finds it; nothing to set up |
| Agency or developer | Add good search to a client site without an account, a monthly bill or a slow page | No outside service; the theme's search page keeps working; nothing loads on other pages |
| Privacy-minded owner | Know what visitors look for, without keeping a record of who looked | Counts only, switched on by the owner, cleared with one button |

## 3. Evidence: the pains we fix

From 81 one- and two-star reviews of the category's top plugins, keyword-tagged, 10% from the last 24 months (factory research, 2026-12-06), and the plugin pages read on the dates in §16. The linked reviews are the research file's; they were not opened again on 2026-12-19.

| # | Pain | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | Search that is slow or heavy on the server: "Slow search, consuming too much resources" (35% of low-star reviews are crash or performance reports) | [review](https://wordpress.org/support/topic/slow-search-consuming-too-much-resources/) | An index in the site's own database; a handled search costs at most 6 queries of ours and no scan of the posts table (Must never 2, §10) |
| P2 | The useful part is paid: "Free version is useless", and the content types searched can't be chosen without paying (21% of low-star reviews are about billing or licensing) | [review](https://wordpress.org/support/topic/free-version-is-useless-dont-waste-your-time/), [review](https://wordpress.org/support/topic/cant-disable-search-media/) | The owner ticks which content types are searched (F6); typo tolerance, the search counts and WP-CLI are all in the free plugin |
| P3 | Typo tolerance is paid or partial. FiboSearch lists "Fuzzy search" under Pro; Relevanssi's free "fuzzy matching" is partial words, with improved spelling correction in Premium; Ivory Search's fuzzy matching is the start or end of a word | plugin pages (§16) | Typos, partial words and swapped letters are matched by a stated, fixed method (F4) |
| P4 | The index is large. Relevanssi's page says it "may require large amounts (hundreds of megabytes)" of database space | [Relevanssi](https://wordpress.org/plugins/relevanssi/) | Compact rows, stated caps, and the index's real size shown on our screen (§9, F6); the measured size is recorded nightly (§10) |
| P5 | No answer when search goes wrong (25% of low-star reviews are about support) | [review](https://wordpress.org/support/topic/no-support-649/), [review](https://wordpress.org/support/topic/no-support-455/) | A status header that says whether our search or WordPress's is answering and why; "Test a search" shows why each result matched (F6); Copy diagnostics |
| P6 | A search log that records people. In a 2018 support thread, Relevanssi's author wrote that its log holds IP addresses (an option) and the user ID of logged-in users | [thread](https://wordpress.org/support/topic/relevanssi-and-gdpr/) | Counts per day and nothing else, off until the owner switches it on (Must never 6, F5) |
| P7 | A search plugin that breaks the theme's results page | factory research ("Never break the theme's search template") | WordPress still runs its own query and the theme still draws the page; we add no template, markup, script or style (Must never 3, F3) |

## 4. Competitors and our angle

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [Relevanssi](https://wordpress.org/plugins/relevanssi/) | 100,000+ | 2026-11-24 (API, 12-06); "4 weeks ago" on the page | 4.8/5 (407: 371 five-star, 12, 4, 4, 16 one-star; 5% are 1–2★) | The closest product: its own index, relevance order, partial-word matching, excerpts with highlights, a query log, custom post types and taxonomies, all free | Requires WordPress 4.9 and PHP 7.1. The page warns the index may need hundreds of megabytes. Improved spelling correction, WP-CLI, weights per post type and PDF content are Premium |
| [FiboSearch](https://wordpress.org/plugins/ajax-search-for-woocommerce/) | 100,000+ | "4 days ago" on a page copy of 2026-12-19; 2026-10-08 in the API on 12-06 | 4.9/5 (1,815: 1,760, 33, 8, 5, 9; 1% are 1–2★) | Live product search for WooCommerce: title, description and SKU, with image and price in the suggestions | Products only in the free version: posts and pages, the inverted index, fuzzy search, attributes, tags and synonyms are Pro |
| [Ivory Search](https://wordpress.org/plugins/add-search-to-menu/) | 90,000+ | 2026-10-21 (API, 12-06); "2 months ago" on the page | 4.9/5 (1,564: 1,483, 48, 8, 5, 20; 2% are 1–2★) | Many search forms, each with its own rules; an index-based engine, AJAX search, synonyms, stop words and search analytics in the free version | Requires WordPress 3.9 and PHP 5.2.4. SKU and variation search, ordering by relevance and stemming are Premium. The page does not say what its analytics record |
| [Ajax Search Lite](https://wordpress.org/plugins/ajax-search-lite/) | 70,000+ (12-06) | 2026-11-30 (12-06) | 4.8/5 (267; 4% are 1–2★) | Live search and filters | Not re-read on 2026-12-19 |
| [Advanced Woo Search](https://wordpress.org/plugins/advanced-woo-search/) | 60,000+ (12-06) | 2026-12-01 (12-06) | 4.8/5 (248; 4% are 1–2★) | Product search for WooCommerce | Not re-read on 2026-12-19 |

**Our angle in one sentence:** the search WordPress should have had, for the site's own search page: relevance order and real typo tolerance from an index that stays on the site, with nothing to configure and nothing loaded on any other page.

This is a well-liked category (few low-star reviews). We do not try to match the leaders on live product search in v0.1; we do the results page well, for every theme, with no service.

**Parity with the closest competitor's free version** (Relevanssi, page read 2026-12-19; the description only, the plugin was not installed).

| Their free version | Ours | Where |
| --- | --- | --- |
| Results sorted by relevance, not by date | v0.1 | F4 |
| Fuzzy matching: partial words when whole words don't match | v0.1, and more: partial words always count (below whole words), and typos are matched too | F4 |
| OR query, or require all words (AND) | v0.1: all words; when no post has them all, any word. No setting | F4 |
| Phrases in quotes | later; in v0.1 the quotes are ignored and the words are searched | F4 |
| Custom excerpts showing the hit, with the words highlighted | later | §7 |
| Highlight the words in the document after the click | not doing | §7 |
| Search comments, tags, categories and custom fields | v0.1: tag, category and other public taxonomy names; custom fields through a developer filter; comments later | F1 |
| Multisite friendly | v0.1, each site with its own index | §11 |
| bbPress support | later; not tested in v0.1 | §11 |
| Gutenberg friendly | v0.1: the text stored in a post's blocks is indexed; blocks whose text is produced when the page is shown are later | F1 |
| Adjust the weighting of titles, tags and comments | later; v0.1 has fixed weights | F4 |
| Log queries; show the most popular and the recent ones with no hits | v0.1, as counts per day, off until the owner switches it on | F5 |
| Restrict searches to categories and tags by a hidden variable or a setting | v0.1 through WordPress's own query variables (`?s=bread&tag=baking`), which keep working; no setting | F3 |
| Index custom post types and custom taxonomies | v0.1 | F1, F6 |
| Index the contents of shortcodes | later; v0.1 removes shortcodes from the text | F1 |
| "Did you mean?" suggestions from successful searches | later; v0.1 already returns the results for the corrected word | F4 |
| WPML and Polylang support | later; not tested in v0.1 | §11 |
| Membership plugin support (s2member, Members, Groups and others) | later; the readme says that content a membership plugin hides is indexed like any published post | §11, §13 |
| Filters for developers | v0.1 | §9 |
| Throttling for large databases | v0.1: at most 500 results a search, very common words skipped, caps on the index | F4, §9 |
| A filter to leave post content or titles out of the index | v0.1 | §9 |
| *Premium:* improved spelling correction | v0.1: typos are matched against the site's own words | F4 |
| *Premium:* WP-CLI commands | v0.1 | F7 |
| *Premium:* user-chosen AND or OR, `+` and `-` operators | later; a search with a `-word` is left to WordPress, which supports it | F3 |
| *Premium:* weights per post type and taxonomy, extra weight for new posts | later | §7 |
| *Premium:* search and index taxonomy term pages | later | §7 |
| *Premium:* redirects for searches | later | §7 |
| *Premium:* attachment content (PDF, Office), user profiles, arbitrary database columns, searching across the sites of a multisite, related posts, settings export and import | not doing | §7 |

**Parity, v0.2.** Every row above marked *later* is taken up here or is left out with a reason (§7, "v0.2"). Facts about the other plugin are only those in the table above. The rows above are not changed; this table says what v0.2 does with each.

| Row above | Ours in v0.2 | Where |
| --- | --- | --- |
| Phrases in quotes | **v0.2:** `"red fox"` finds posts that hold the words next to each other (checked by word pairs, an approximation F8 states) | F8 |
| *Premium:* user-chosen AND or OR, `+` and `-` operators | **v0.2:** `+word` (required), `-word` (left out), uppercase `OR` (any word); the free plugin, no setting | F8 |
| Adjust the weighting of titles, tags and comments | **v0.2:** a weight for each of title, excerpt, tags and categories, content and comments; changes apply at once, no rebuild | F9 |
| *Premium:* weights per post type and taxonomy, extra weight for new posts | **v0.2:** per post type, and newer-first (off, mild, strong). Per taxonomy: open question 12 | F9 |
| Search comments, tags, categories and custom fields (the comments part) | **v0.2:** approved comment text, off until the owner ticks it; never the commenter's name, email or address | F10 |
| Index the contents of shortcodes; Gutenberg friendly (blocks produced when the page is shown) | **v0.2:** only the shortcodes and blocks the owner lists, drawn as a logged-out visitor sees them, with no HTTP request | F11 |
| Languages written without spaces (§7) | **v0.2:** Chinese, Japanese and Thai text is split into two-character pieces | F12 |
| Product search by SKU, attributes and variations (§7) | **v0.2**, built after open question 5 is answered; product details in suggestions stay out (live search) | F13 |
| Synonyms (§7) | **v0.2:** groups the owner writes | F14 |
| *Premium:* redirects for searches | **v0.2:** the owner's own list, to pages of this site only | F15 |
| WPML and Polylang support | **v0.2:** two filters that give a post's language and a search's language; Polylang's own functions answer them by default when it is active; no claim for either plugin until open question 6 is answered for it (Polylang: decided, F16; WPML: open) | F16 |
| Membership plugin support (s2member, Members, Groups and others) | **v0.2:** the owner lists custom fields that mark a post as restricted; those posts leave the index. No claim for any plugin until open question 7 is answered | F17 |
| bbPress support | **v0.2:** topics and replies are searchable only when every parent is public; built after open question 8 is answered | F18 |
| Custom excerpts with highlights; "Did you mean?"; a typo notice | not in v0.2: each puts our markup on the theme's page (Must never 3). Decision for Mike | §7 |
| *Premium:* search and index taxonomy term pages | not in v0.2: the results are posts; a list of terms in the page is our markup (Must never 3). Decision for Mike | §7 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | Site Search |
| Tags (up to 5) | search, site search, better search, fuzzy search, relevance |
| Other phrases for the readme | wordpress search not working; improve wordpress search results; typo tolerant search; search by relevance; relevanssi alternative; search without a service |

How these were chosen: the category's plugins are named "search", "better search" and "ajax search"; "site search" says what it is and was free as a slug (factory research). The seed phrases are the research file's. A competitor's name appears only in readme text, never in a tag (factory `NAMING.md` rule 4). Volumes were not measured (factory `research/METHOD.md`, known limits).

## 6. Must never

On top of STANDARDS §1. Checked against §4: rule 3 means v0.1 prints no highlighted excerpts on the results page, which the closest competitor's free version does; that is listed as later in §7. No other rule takes away something the category's free versions do.

1. **Send anything off the site.** The plugin makes no HTTP request of any kind, from the server or from a browser, on activation, on a search, while indexing, or ever. There is no outside service to switch on. (The only request the tests allow is the loopback that WordPress's own cron or Action Scheduler may make to the site itself to run a background job, §13.)
2. **Scan the posts table for a handled search.** In a handled search (F3), WordPress's query contains no `LIKE` on post title, excerpt or content, and ours touch only our own tables.
3. **Change the page the theme draws.** No template, markup, script or style of ours on any front-end page, the results page included. We change which posts are found and their order, nothing else.
4. **Reveal text a visitor may not read.** Only searchable posts (defined in §8) are in the index: no draft, pending, scheduled, private, trashed or password-protected post, no post type left out of search, no product hidden from search. A post that becomes a draft, private, trashed or password-protected is held back by WordPress's own query even before the index catches up (F3). A published product switched to "hidden from search" can still be listed until the queue has been worked (F2): its page stays public, so no text is revealed that a visitor could not already read.
5. **Answer from an incomplete or broken index.** Our search answers only while the index state is `ready`. Until then WordPress's own search answers, and the screen says so. When a query of ours fails, that visitor gets WordPress's own search, never an empty page caused by our failure (F3).
6. **Record who searched.** The search counts hold the words and a count per day: no IP address, user, cookie, session or time of day. Nothing is recorded until the owner switches it on (F5).
7. **Index in the request that saves a post, or do unbounded work** (STANDARDS N8). Saving, trashing or deleting only adds rows to the queue; all indexing runs in background batches. Every table has a cap (§9).
8. **Touch searches that aren't the site's own search page.** Admin list searches, REST API searches, and other plugins' or blocks' own queries are left alone unless a developer opts one in with a filter (F3).

## 7. Scope

| Capability | In v0.1 |
| --- | --- |
| An index of the site's posts, pages and other content types in its own database, built and kept current in the background | yes, up to 50,000 posts |
| The site's search results ranked by relevance, for block themes and classic themes | yes |
| Typo tolerance, partial words and swapped letters | yes |
| WooCommerce products found as content: name, descriptions, categories and tags; products hidden from search stay hidden | yes |
| Choosing which content types are searched | yes |
| Search counts: most searched, and searches that found nothing, for 90 days | yes, when the owner switches it on |
| "Test a search" with the reason each result matched; status header; WP-CLI; Copy diagnostics; Site Health info | yes |

The plugin does the whole job of the site's search page for one site, and all of it is free: no account, no card, no key.

**Not doing (v1), and why:**
- **Live results while typing (a search-as-you-type box).** It needs a public endpoint with its own limits, and a script and markup on every page with a search box. v0.1 gets the results page right first. Later.
- **Product search by SKU, attributes and variations, and product details in suggestions.** Products are found by their text in v0.1. Product-specific search has its own rules (stock, variations, catalog ordering) and comes later.
- **Excerpts with the matched words highlighted, "Did you mean?", a notice that a typo was corrected.** Each changes what the theme prints on the results page (Must never 3 in v0.1). Later, as blocks the owner places.
- **Phrase search in quotes, `+` and `-` operators, synonyms, stemming, adjustable weights, weights per post type, newer-first boosts, search redirects, term pages in results.** Parity rows marked later; added from support requests.
- **Comments, shortcode output, the output of blocks rendered at view time, and custom fields from a settings screen.** v0.1 indexes stored text; a filter lets a developer add any other text to a post (§9).
- **Private and password-protected posts for logged-in users who may read them.** WordPress's own search finds them for those users; ours leaves them out in v0.1, so the index never holds text that most visitors may not read.
- **Languages written without spaces between words (Chinese, Japanese, Thai and others).** v0.1 splits text on spaces and punctuation, so these are found poorly; the readme says so. Later.
- **Searches in the admin, the REST API and other queries.** Later; a filter opts a query in (F3).
- **Highlighting on the page after the click, PDF and Office file contents, user profiles, searching across the sites of a multisite, related posts, settings export and import.** Outside the job of a site's search page, or (the last) not needed for three settings.
- **Anything that calls an outside service or uses AI.** Never (Must never 1; STANDARDS N5).

**v0.2.** Written on 2026-12-25 from every line above that says *later*, as the second version; it does not wait for the first release. Nothing above is changed: v0.2 adds to it, and where a v0.2 rule replaces a v0.1 one, §8 lists the replacement.

| Capability | In v0.2 | Flow |
| --- | --- | --- |
| Phrases in quotes, `+word`, `-word` and `OR` | yes | F8 |
| Weights for the fields and the post types, and a newer-first boost | yes | F9 |
| Searching approved comments | yes, off until ticked | F10 |
| Text from shortcodes and dynamic blocks the owner lists | yes | F11 |
| Chinese, Japanese and Thai text | yes | F12 |
| Product SKU, attributes and variations | yes, after open question 5 | F13 |
| Synonyms | yes | F14 |
| Search redirects to pages of this site | yes | F15 |
| A post's language and a search's language, by filter | yes | F16 |
| Leaving out posts that carry a listed custom field | yes | F17 |
| bbPress topics and replies, public only | yes, after open question 8 | F18 |

**Later items left out of v0.2, with the reason.** Each is a decision for Mike (listed in the pull request); none is built until he decides.
- **Live results while typing; product details in suggestions.** A public endpoint and a script and markup on every page with a search box. Conflicts with Must never 3.
- **Excerpts with the words highlighted, "Did you mean?", a typo notice.** Our markup on the theme's page: Must never 3 would have to change, for owner-placed blocks.
- **Search and index taxonomy term pages.** The page lists posts; terms would be our markup (Must never 3).
- **Searches in the admin, the REST API and other queries by a setting.** Must never 8 allows a developer's filter only; the filter already exists (F3).
- **Stemming.** The rules depend on the language (open question 10).
- **Pro candidates and "not doing" rows** (file contents, user profiles, other sites of a network, related posts, settings export) stay where they are.

## 8. User flows and acceptance criteria

Each flow says where its code lives (namespace `Performant\SiteSearch`, under `src/`), what starts it, its empty and error states, and what it leaves out. Capability for our screen, every route and every action: `manage_options` (filter `perfsearch_capability`). v0.1 is done when every box is ticked.

**Build order.** Milestone 1, the index: `Lifecycle`, `Tables`, `State`, `Tokenizer`, `Extractor`, `Indexer` (writing trigram rows from the start), `Jobs\BuildJob`, `wp performant-search build` and `status`, the site-search lab (§12): F1. Milestone 2, answering: `Dictionary` (whole words and partial words), `Ranker`, `Searcher`, `QueryHook` (with its failure path), `wp performant-search search`: F3 and F4 without typos, on a block theme and a classic theme. Milestone 3, keeping current: `Watcher`, `Queue`, `Jobs\IndexJob`, `Jobs\CleanupJob`: F2. Milestone 4, typos: `Typos`, and the typo (trigram) look-up and the swapped-letters look-up in `Dictionary`: the rest of F4. Milestone 5: `Admin\Screen`, `Status`, `Rest`, "Test a search", `SearchLog`, Copy diagnostics, the multisite suite: F5, F6, the rest of F7. Open question 1 (§15) is answered in milestone 1; questions 2 and 3 before the WooCommerce criteria of F1 and F3 are built.

**Words used below.**
- An *indexed post type* is one ticked under "Search in" (F6). Until the owner saves that setting, it is every viewable post type (`is_post_type_viewable()`) whose `exclude_from_search` is false, except `attachment`.
- A *covered post type* is an indexed post type that was also in the stored `types` of the last build (F1). Only covered types are answered from the index (F3).
- A *searchable post* is a post of an indexed post type with status `publish` and no password, which the filter `perfsearch_index_post` has not refused, and which, if it is a WooCommerce `product`, does not carry the `product_visibility` term `exclude-from-search`.
- *The index* is the four tables `terms`, `trigrams`, `postings` and `docs` (§9). *The queue* is the table of changed posts waiting to be indexed.
- A *word* is one item of the list the tokenizer returns (F1). *The dictionary* is the `terms` table: every word found in a searchable post, with the number of posts that contain it (`doc_count`).
- *The index state* is the stored value `index` in the option `perfsearch_state`:

| Stored | Label on our screen | Applies | Who answers a search |
| --- | --- | --- | --- |
| `building` | Building | from activation, or from "Build index", until the build finishes | WordPress |
| `stopped` | Not built | see `stopped_by` below | WordPress |
| `ready` | On | a build finished | this plugin |

When the state is `stopped`, the state's `stopped_by` says why (it is empty in the other two states):

| `stopped_by` | Set when |
| --- | --- |
| `cancel` | "Cancel" on our screen stopped a build (F1) |
| `build_failed` | a build stopped after 3 failed batches in a row (F1) |
| `table_missing` | a query of ours failed and `Tables::missing()` found one of the six tables gone, from a search, a job or the CLI; or our screen had to create a table that was missing while the state was `ready` (F3, F6) |
| `search_failed` | 5 handled searches in a row failed (F3) |

*Writing the state.* Searches, jobs, the CLI and our screen all write `perfsearch_state`, so `State` never saves an array it read earlier. Every write re-reads the option from the database, changes only the writer's own keys, and saves with `UPDATE … WHERE option_value = <what it just read>`; when another writer got in first (no row changed), it re-reads and tries again, up to 3 times, then records a failure. It then refreshes WordPress's options cache for the option. Who may change what:
- *Asking for a build* (F1): sets `building` and the build keys listed there. *Cancel*: `building` → `stopped`/`cancel`.
- *A build* (its own `build_id` only): the walk and catch-up keys, the counters, `failed_batches`, `last_error`; `building` → `ready`, or → `stopped` with `build_failed` or `table_missing`.
- *`IndexJob` and `CleanupJob`*: the counters, `last_indexed_at`, `failed_batches`, `last_error`, `log_missing`; `ready` → `stopped`/`table_missing` only.
- *A search* (F3): `search_failures`, `search_logged_at`, `last_error`, `log_missing`; `ready` → `stopped` with `search_failed` or `table_missing`, and only if it still reads `ready`.
- *Our screen*: `ready` → `stopped`/`table_missing` when it had to create an index table or the queue (F6); clears `log_missing` when it creates the counts table.
No writer changes `index` from any other value than the one named, so a job's batch-end write can never turn `stopped` back into `ready`, and a search can never turn `building` into anything.

- A *handled search* is a search our code answers (F3). Every other search is WordPress's own, unchanged.
- A *failed search* is a handled search in which a query of ours returned a database error. That visitor gets WordPress's own search (F3).

**F1 Building the index.** Code: `Tables` (create, empty, sizes), `Tokenizer`, `Extractor`, `Indexer`, `Jobs\BuildJob`, `State`. Started by activation, by "Build index" on our screen, by saving a changed "Search in" setting, by `wp performant-search build`, and by the daily clean-up when the indexed post types have changed (F2).

*The tokenizer* (`Tokenizer::words( string $text ): array`, a pure function) does these steps in order, the same for post text and for what a visitor types:
1. decode HTML entities (`html_entity_decode`, `ENT_QUOTES | ENT_HTML5`, UTF-8);
2. lower-case (`mb_strtolower`, UTF-8);
3. remove accents with WordPress's `remove_accents( $text, 'en_US' )`, always with that locale, so the index and the query never disagree;
4. delete apostrophes (U+0027, U+2019, U+02BC);
5. split on every run of characters that are not Unicode letters or digits (`/[^\p{L}\p{N}]+/u`);
6. drop words of one character, and cut words longer than 40 characters to their first 40.

*What is read from a post* (`Extractor`), as four fields:

| Field | Text | Weight |
| --- | --- | --- |
| `title` | `post_title` | 5 |
| `excerpt` | `post_excerpt` as stored (for a product, its short description) | 2 |
| `terms` | the names of the post's terms in the taxonomies of its post type whose `public` is true (`get_object_taxonomies( $type, 'objects' )`), except `post_format` and WooCommerce's attribute taxonomies (names starting `pa_`; attributes are later, §7); the first 50 terms ordered by name, then term ID. The site's default category (the term in option `default_category`, "Uncategorized" on a new site) and WooCommerce's default product category (option `default_product_cat`) are always left out, whatever they are named: every post with no other category carries them, so their name would match almost every post. The two term IDs in force are stored in the state as `skip_terms` | 2 |
| `content` | `post_content` with shortcodes removed (`strip_shortcodes`) and tags removed (`wp_strip_all_tags`), the first 100,000 characters | 1 |

The filter `perfsearch_post_fields` may change the four strings before they are tokenized. Per post, the first 3,000 different words are kept, in the order title, excerpt, terms, content; further new words are ignored. For each kept word the indexer stores how often it appears in each field (`tf_title`, `tf_excerpt`, `tf_terms` up to 255; `tf_content` up to 65,535). The post's *length* is 5 × (words in the title) + 2 × (words in the excerpt) + 2 × (words in the terms) + (words in the content), counting every appearance of a kept word.

*Indexing one post* (`Indexer::index( WP_Post $post )`), inside one database transaction, in this order: read the term ids the post has in `postings`; delete those rows; lower their `doc_count` by one; add the post's new words to `terms` (and, for each new word of 4 characters or more, its trigrams to `trigrams`, F4); insert the post's rows in `postings`; raise their `doc_count` by one; write the post's row in `docs` (with its post type). `Indexer::remove( int $post_id )` does the first three steps and deletes the `docs` row. Inserts go in statements of at most 500 rows. At the end of every batch, failed or not, the job recomputes the counters `docs` (`COUNT(*)`) and `total_len` (`SUM(len)`) from the `docs` table in one statement and writes them, with `terms` (the dictionary's row count), to `perfsearch_state`; so a batch that stopped half-way never leaves them stale.

*Asking for a build.* "Build index", saving a changed "Search in", `POST /build`, `wp performant-search build`, activation, the clean-up's type check (F2) and the queue's cap (F2) all ask for a build the same way: one write of `perfsearch_state` sets the state to `building` with a new random `build_id` and `build_requested_at`, clears `stopped_by`, `last_error`, `failed_batches`, `search_failures`, `build_cursor`, `build_done` and `walk_ended_at`; then CORE C5 is asked to run `BuildJob` (the CLI instead runs the same batches itself, F7). From that write on, every search is WordPress's own. A build already running sees the new `build_id` before its next batch and stops (below), so the newest request always wins.

*The build* (`BuildJob`, on CORE C5; one batch is 100 posts or 20 seconds). Each run first takes our job lock (below); if another holder has it, the run asks C5 to run it again in 30 seconds and ends. Before every batch it re-reads the state: if `index` is no longer `building`, or `build_id` is not the one it started with, it frees the lock and ends (a cancel, or a newer request). Its first batch for a `build_id` creates any of the six tables that is missing (`Tables::ensure()`), empties the four index tables and the queue, and stores `skip_terms` (above), `types` (the indexed post types, sorted) and `build_total` (the number of posts of those types with status `publish` and no password). *The walk:* each batch takes the next 100 such posts by ID, highest first, below the stored `build_cursor` (no limit in the first batch); indexes those that are searchable; and only when the batch succeeds stores the lowest ID it took as the new cursor and adds the number examined to `build_done`. Before each batch it checks the queue's cap (F2): if the queue holds more than 20,000 rows, it asks for a new build. When a batch finds no post, the walk is over and `walk_ended_at` is set. *The catch-up:* the build then works the queue rows queued at or before `walk_ended_at`, oldest first, in `IndexJob`'s batches (100 rows or 20 seconds, F2), still `building`, until none is left; rows queued later stay for `IndexJob`. (Term rows add their posts with the time they are added, so a renamed term with many posts stays bounded too.) Then it sets the state to `ready` and `built_at` to the time (only if `build_id` is still its own), records one entry in the event log (posts indexed, seconds), frees the lock, and starts `IndexJob` if the queue is not empty. While the state is `building`, a search is WordPress's own.

*Caps.* The index holds at most 50,000 posts (filter `perfsearch_max_posts`). A build stops walking when it gets there, so the 50,000 with the highest IDs are in. After that, a post that is not yet in the index is added only if its ID is higher than the lowest ID in `docs`, and that lowest post is removed to make room. The dictionary holds at most 500,000 words (filter `perfsearch_max_terms`): past that, new words are not added (the post is indexed without them) and `terms_full` is set in the state until the next build. The status header reports both (F6).

*Errors.* A database error stops the batch; nothing of that batch moves the cursor or `build_done`, so the same posts are tried again in the next batch. The error is recorded with `Events::failure` and stored as `last_error` (redacted, §13). If `Tables::missing()` then finds an index table or the queue gone, the build stops at once (`stopped`, `stopped_by` `table_missing`). Otherwise, after 3 failed batches in a row the build stops (`stopped`, `stopped_by` `build_failed`). "Cancel" on our screen, or `POST /jobs/cancel`, sets `stopped` with `stopped_by` `cancel`; the build, in the background or in the CLI, sees it before its next batch and stops. "Build index" always starts again from empty.

*Our job lock.* One job of ours runs at a time: `BuildJob`, `IndexJob`, `CleanupJob`, `wp performant-search build` and `wp performant-search update`. CORE C5's lock is per job, so the plugin keeps its own lock, in the option `perfsearch_lock` (autoload off): the holder's name, a random token, and a heartbeat time.
- *Taking it:* a plain `INSERT` of the option row, which fails on its unique key when the row exists, so two takers can't both win (not `add_option()`: it runs `INSERT … ON DUPLICATE KEY UPDATE`, so it upserts and can overwrite a rival's row). If it exists and its heartbeat is more than 5 minutes old (15 times the longest batch), the lock has *expired*: a taker replaces it with one `UPDATE … WHERE option_value = <the expired value>`, so only one taker wins.
- *Holding it:* the holder writes a new heartbeat at the start of every batch, with an `UPDATE` that matches its own token. If that matches no row, it has lost the lock to a taker and ends at once, without writing anything else.
- *Freeing it:* the holder deletes the option (matching its token) when it ends, also after an error (`finally`), and the CLI also on PHP shutdown. A holder that dies without freeing it (a fatal error, a time-out, Ctrl-C in the CLI) leaves a lock that expires 5 minutes after its last heartbeat.
- *No lost wake-up:* every holder, after freeing the lock, starts `IndexJob` if the state is `ready` and the queue is not empty. `Watcher` asks C5 to run `IndexJob` after every save whatever the lock says; a run that finds the lock held simply ends, and the holder's check picks up the rows.
- *A build asked for while another job holds the lock:* `IndexJob` and `CleanupJob` re-read the state before every batch and end when it is `building` (the build empties the queue, so nothing is lost); the waiting `BuildJob` then takes the lock. `wp performant-search build` waits up to 60 seconds for the lock, then exits 1 with "Another job of ours is still running".
- *A build asked for while a build runs:* saving a changed "Search in" asks for a new build (the running one stops before its next batch). `POST /build` refuses with 409 `perfsearch_busy` and `wp performant-search build` exits 1 with "A build is already running", unless the build has stalled (below). The clean-up's type check is skipped.
- *A stalled build:* the state is `building` and either the lock's heartbeat, or `build_requested_at` when no lock is held, is more than 10 minutes old. The header shows the amber "stalled" line (F6) with "Build index", which asks for a new build; `POST /build` and `wp performant-search build` are then allowed too. A build whose process died can also continue by itself: when C5 runs `BuildJob` again and the lock has expired, it takes the lock and carries on from `build_cursor`.

- [ ] Given the lab fixture (§12: 12 searchable posts and 5 that are not), when the plugin is activated and the job has run to the end, then the state is `ready`, `docs` has exactly 12 rows, and none of the 5 others has a row in `docs` or `postings`.
- [ ] Given the text `Café-Crème's E-mail us at 9 AM`, when it is tokenized, then the words are `cafe`, `cremes`, `mail`, `us`, `at`, `am`, in that order.
- [ ] Given lab post 1, when it is indexed, then the word `sourdough` has `tf_title` 1 and `tf_content` 1, the word `baking` has `tf_terms` 1 and nothing else, and the post's length is 36 (4 title words × 5, 14 content words, 1 term word × 2).
- [ ] Given a post whose content holds 3,500 different words, when it is indexed, then it has exactly 3,000 rows in `postings`.
- [ ] Given `perfsearch_max_posts` filtered to 10 on the lab fixture, when the build finishes, then `docs` holds the 10 searchable posts with the highest IDs, and the status header shows the "index is full" line.
- [ ] Given a build in progress, when a visitor searches, then the request runs no query on our index tables and WordPress's own search answers.
- [ ] Given "Cancel" during a build, then the job stops within one batch, the state is `stopped` with `stopped_by` `cancel`, and the header offers "Build index".
- [ ] Given three batches in a row that fail with a database error (the lab makes every insert into `postings` fail, with all six tables present), then the state is `stopped` with `stopped_by` `build_failed`, the header shows the error, and the event log has 3 failures.
- [ ] Given the lab drops the `postings` table during a build, then the build stops after that first failed batch, the state is `stopped` with `stopped_by` `table_missing`, and pressing "Build index" creates the table again and the build ends `ready`.
- [ ] Given the lab fixture (every post carries the default category "Uncategorized"), when the build finishes, then the word `uncategorized` is not in the dictionary and a search for "uncategorized" finds nothing; given post 2 is also put in a second category "Breakfast", then "breakfast" finds post 2. Given the default category is renamed "Misc" and the queue has been worked, then "misc" finds nothing.
- [ ] Given an `IndexJob` running, when "Build index" is pressed, then `IndexJob` stops after its current batch, the build starts, and the two never run batches at the same time.
- [ ] Given two processes that try to take the free lock at the same moment, then exactly one gets it; given a lock whose heartbeat is 6 minutes old, then a taker gets it, and the old holder, at its next heartbeat, finds its token gone and ends without writing.
- [ ] Given a build whose process is killed after 3 batches (the lab ends the request with a fatal error), then after 5 minutes the lock has expired, the next `BuildJob` run takes it and carries on from `build_cursor`, and the build ends `ready` with `docs` holding the same 12 rows as an uninterrupted build.
- [ ] Given the state `building`, no lock and no scheduled job, and `build_requested_at` 11 minutes ago, then the header shows the amber "stalled" line with "Build index", and `POST /build` is accepted (200, not 409).
- [ ] Given a batch that fails once and then succeeds, then `build_cursor` and `build_done` move only after the successful one, and no post is skipped.
- [ ] Given 40 posts saved while the walk runs and 10 more saved during the catch-up, when the build ends, then the 40 are indexed, the state is `ready`, and the 10 are left in the queue for `IndexJob`, which starts at once.
- [ ] Given a WooCommerce product whose catalog visibility is "Shop only" or "Hidden", when the build finishes, then it has no row in `docs`; a product set to "Shop and search results" has one, with its name, short description, description, categories and tags indexed.
- [ ] Empty state (a site with no searchable post): the build finishes at once, the state is `ready`, and the header says "Search is on. 0 posts indexed. Last updated <time>." (<time> as defined in F6's header table).

**F2 Keeping the index current.** Code: `Watcher` (hooks), `Queue`, `Jobs\IndexJob`, `Jobs\CleanupJob`. Started by WordPress's own events; nothing here runs on a page view.

`Watcher` listens to `wp_after_insert_post`, `transition_post_status`, `post_updated`, `deleted_post`, `set_object_terms`, `deleted_term_relationships` (each names a post), and `edited_term` (a term). For a post of an indexed post type, whatever its status, it remembers the post's ID in memory; on `post_updated` it also remembers a post whose type before the update was an indexed post type, so a post moved to a type that is not indexed is removed from the index. For an edited term of a taxonomy the `terms` field reads, it remembers the term. For a WooCommerce product or variation (F13), its save, create, delete and trash actions, and a change to its `_sku` or `_product_attributes` meta, remember the product; a variation remembers its parent, since it is never searched itself. At `shutdown` it writes what it remembered to the queue, in `INSERT IGNORE` statements of at most 500 rows (a post or term already waiting is not added twice), and asks CORE C5 to run `IndexJob` (C5 keeps one scheduled run per job; a run that finds our lock held ends at once, and the holder starts `IndexJob` when it frees the lock, F1). If the insert fails, the failure is recorded as in F3's failure path (at most one event an hour) and `Tables::missing()` runs; a missing queue table sets `stopped` with `stopped_by` `table_missing`. That is all a save does: no indexing happens in the request.

`IndexJob` (one batch is 100 queue rows, oldest first, or 20 seconds): for a post row, it loads the post and indexes it if it is searchable, removes it from the index if it is not, then deletes the row. For a term row, it adds the next 500 posts that have that term (by ID, above the row's `cursor_id`) to the queue and moves the cursor; when fewer than 500 come back, it deletes the term row. Each run takes our job lock first (F1) and ends if it can't. The job ends when the queue is empty; nothing is scheduled while the queue is empty. Before every batch it re-reads the state: if it is `stopped` it empties the queue and ends; if it is `building` it ends (the build empties the queue). *The queue's cap:* before every batch, if the queue holds more than 20,000 rows, it starts a build instead (F1); a build checks the same cap before each of its batches. One job of ours runs at a time (F1). A failed batch leaves its rows in the queue and is recorded with `Events::failure`; if `Tables::missing()` finds an index table or the queue gone, the state becomes `stopped` with `stopped_by` `table_missing` at once; otherwise, after 3 failed batches in a row the job stops until "Update now" or the next save, and the header shows the error.

`CleanupJob` (daily, on CORE C5, a job of ours like the others: it takes our job lock, and if the lock is held it tries again in 30 minutes, the same day): deletes search-count rows dated before today − 89 days (UTC), so today and the 89 days before it are kept, 1,000 rows a batch; deletes dictionary words whose `doc_count` is 0, with their trigrams, 500 words a batch, and lowers the state's `terms` counter by the number deleted; and, only while the state is `ready`, asks for a build when the indexed post types differ from the stored `types`, or the default-category term IDs differ from the stored `skip_terms` (F1); after a cancel or a stop it never rebuilds by itself. Before every batch it re-reads the state and ends if it is `building`. A failed batch is recorded with `Events::failure` and the job ends; it runs again the next day (a missing table follows the rule in F3). When it frees the lock and the queue is not empty, it starts `IndexJob`.

*Sites without tables.* Where the autoloaded option `perfsearch_db_version` is not set (a site of a network that existed before network activation and has not been set up yet, §11), `Watcher`, `QueryHook` and the jobs do nothing.

- [ ] Given the state is `ready`, when lab post 6's title is changed from "Winter soup" to "Winter stew" and the queue has been worked, then a search for "stew" finds post 6, and a search for "soup" finds post 5 only.
- [ ] Given the same edit, then the save request ran exactly one statement on our tables (the `INSERT IGNORE` into the queue, at shutdown) and none on the four index tables.
- [ ] Given one request that saves 600 posts, then exactly 2 queue statements run (500 rows and 100 rows).
- [ ] Given lab post 1 is moved to the trash, then a search for "sourdough" finds page 3 only, both before the queue is worked (WordPress's own query holds post 1 back) and after it (post 1 has no row in `docs`).
- [ ] Given page 3 gets a password, then a search for "sourdough" by a logged-out visitor and by an administrator finds post 1 only, before and after the queue is worked.
- [ ] Given the tag "Baking" is renamed "Patisserie" and the queue has been worked, then "patisserie" finds posts 1 and 2 and "baking" finds nothing.
- [ ] Given a post is deleted permanently, when the queue has been worked, then it has no row in `docs` or `postings`, and the `doc_count` of each of its words is one lower.
- [ ] Given the queue is empty, then no event of ours is scheduled except the daily clean-up.
- [ ] Given a search-count row dated 90 days ago and one dated 89 days ago (UTC), when the clean-up runs, then only the first is deleted.
- [ ] Given lab post 11 (`lab_recipe`) is moved to the post type `lab_note` (not indexed) and the queue has been worked, then it has no row in `docs`, and "flatbread" finds nothing.
- [ ] Given 20,001 rows in the queue, when `IndexJob` is about to run a batch, then it starts a build instead and the queue is empty when the build starts.
- [ ] Given a dictionary word with `doc_count` 0, when the clean-up runs, then the word and its trigrams are gone and the state's `terms` counter is one lower; and while the clean-up holds the lock, `IndexJob` does not run a batch.
- [ ] Given the state `stopped` with `stopped_by` `cancel` and the indexed post types changed since the last build, when the clean-up runs, then no build is asked for and the state stays `stopped`.
- [ ] Given `IndexJob` holding the lock and finding the queue empty, when a post is saved at that moment (its `IndexJob` run finds the lock held and ends), then after the holder frees the lock the post is indexed, with no further save.
- [ ] Given a network site whose `perfsearch_db_version` is not set, when a post is saved and a visitor searches there, then no statement runs on our tables and WordPress's own search answers.

**F3 Taking over the site's search.** Code: `QueryHook`. Started by WordPress preparing any query (`pre_get_posts`, priority 100).

`QueryHook` looks only at queries whose `s` is not empty; every other query is left alone at no cost. For such a query it decides, in this order, and at the first "no" does nothing, so WordPress answers as it always has:
1. *Is it the site's search?* True when it is the main query of a front-end request (`is_main_query()`, not `is_admin()`) and `is_search()` is true. This needs no database read.
2. *The filter.* `perfsearch_handle_query( bool $handle, WP_Query $query )` receives the answer to 1 and returns the decision. A developer may return false to stand down, or true for any other query with `s` (a secondary query, an admin or REST query). It runs before any database read.
3. *Can we answer it?* Neither `exact` nor `sentence` is set, and no word of `s` starts with a hyphen (WordPress's own "exclude this word" form); the tokenizer finds at least one word in `s`; and the query asks for no post type, for `any`, or only for *covered post types*: types that are indexed now and were also in the stored `types` of the last build (a type that became indexed since then, such as WooCommerce's `product` after WooCommerce is activated, has no posts in the index until the next build, so a search asking for it is left to WordPress). These hold for every query, opted in or not: the filter cannot waive them.
4. *Is the index ready?* The index state is `ready`. This is the one database read, and it happens only for a query that passed 1 to 3.

A query that passes all four is a *handled search*. Only a handled search for which step 1 was true (the site's own search page) is recorded in the search counts (F5).

For a handled search, `QueryHook` asks `Searcher` for the ranked post IDs (F4), passing the post types the query asks for (all covered post types for none or `any`; until the next build, a newly indexed type is not in a general search's results), and changes the query like this, leaving every other query variable as it was:
- `post__in` becomes the ranked IDs (at most 500). If the query already had a `post__in`, only the IDs in both are kept, in our order. IDs listed in `post__not_in` are removed and `post__not_in` is emptied (WordPress cannot combine the two). When no ID is left, `post__in` is `[0]`, so nothing is found.
- `orderby` becomes `post__in` when it was empty or `relevance`; any other `orderby` (a shop's "sort by price") is kept.
- `has_password` becomes false when it was not set; `post_status` becomes `publish` when it was not set (the index holds only published posts, so a post just made private is not listed even for a user who may read it, before or after the queue is worked); `ignore_sticky_posts` becomes true.
- the search SQL WordPress would add is removed (the `posts_search` filter returns an empty string for this query), so no `LIKE` runs. `s` itself stays, so `is_search()`, `get_search_query()` and the theme's "Search results for" heading work as before.

WordPress then runs its own query. So the post type, category, tag, date and author variables in the address, the status and permission rules, other plugins' query filters, the theme's posts per page and pagination all keep working, and a post that is no longer published is held back even if the index has not caught up. The theme draws the page: a block theme's Query Loop that takes its query from the template, and a classic theme's `search.php` loop, both show the main query. When nothing is found, the theme's own "nothing found" text shows.

*What WordPress's other conditions do to our list.* The post type is applied inside our search (the `docs` table stores each post's type), so the 500 are always of the types asked for. Every other condition (a category, a tag, an author, a date, another plugin's filter, a post WordPress holds back because the index has not caught up yet) is applied by WordPress after our list is made. So a search narrowed that way lists only the matches among our first 500, and the choice between *all words* and *any word* (F4 step 5) is made before those conditions: a narrowed search can show "nothing found" when the posts that had all the words are filtered out. This is accepted in v0.1.

*When our search fails* (a *failed search*). `Searcher` runs every query of ours with `$wpdb` errors suppressed (`$wpdb->suppress_errors()`, restored afterwards), so no database error is ever printed on the page, and checks each result. If any query of ours returns a database error, `Searcher` stops and returns a failure instead of a list. `QueryHook` then leaves the query exactly as it was (no `post__in`, no `orderby`, and the `posts_search` filter is not added), so WordPress's own search answers that visitor; a visitor is never shown "nothing found" because of our failure. Then, in this order:
1. The failure is recorded with `Events::failure( 'search', <database error>, [ 'fix' => <fix> ] )` (CORE C6; STANDARDS N10), at most one entry an hour while failures continue (the state's `search_logged_at` holds when the last one was written, and the state has already been read); the entry holds the database error, redacted (§13), and never the visitor's text. Every failure stores the redacted error as `last_error`; steps 1 to 3 write the state once.
2. `Tables::missing()` checks that the six tables exist (one query, run only after a failure). If an index table (`terms`, `trigrams`, `postings`, `docs`) or the queue is gone, the state becomes `stopped` with `stopped_by` `table_missing` at once: the index can no longer be trusted or kept current.
3. Otherwise the state's `search_failures` is raised by one. When it reaches 5, the state becomes `stopped` with `stopped_by` `search_failed`, and every later search is WordPress's own until "Build index" is pressed (the status header is red, F6).
4. A handled search that succeeds while `search_failures` is above 0 sets it back to 0. When it is already 0 (the normal case) nothing is written, so a successful search costs no extra statement.

Requests that fail at the same moment may each raise the count, so it is a count of failures recorded, not a strict sequence. A failed search is not recorded in the search counts. If only the counts statement fails (F5), the visitor keeps our results; the failure is recorded as in step 1, `Tables::missing()` runs, and `search_failures` is not raised. If the counts table `log` is the one missing, search goes on, `log_missing` is set in the state, counting pauses (no counts statement runs while it is set), and the header shows its amber line (F6); the next visit to our screen creates the table again and clears `log_missing`. A missing index table or queue found this way stops search as in step 2.

Out of scope, unless a developer opts the query in at step 2: admin searches, REST searches, Query Loop blocks with their own search word, other plugins' AJAX searches. Always out of scope: the search form itself.

- [ ] Given the lab fixture on a block theme and on a classic theme (§11), when a visitor searches for "sourdough", then the results page lists post 1 then page 3, drawn by the theme's own template, and the page contains no markup, script or style of ours.
- [ ] Given that search, then the request's SQL contains no `LIKE` on `post_title`, `post_excerpt` or `post_content`, and at most 6 queries ran on our tables.
- [ ] Given `?s=bakery&post_type=page`, then pages 3 and 7 are listed, in that order, and post 12 is not.
- [ ] Given `?s=bread&tag=baking`, then posts 1 and 2 are listed and post 5 is not.
- [ ] Given `?s=-bread soup`, then the search is not handled, and WordPress's own search lists post 6 only.
- [ ] Given `?s=!!!` (no word), then the search is not handled.
- [ ] Given a search for "starter" (a word found only in the draft, post 13), by a visitor and by an administrator, then the theme's "nothing found" text shows.
- [ ] Given the large fixture, a theme set to 10 posts per page, and a search that matches more than 500 posts, then pages 1 to 50 each show 10 results, there is no page 51, and no post appears twice.
- [ ] Given a filter that returns false from `perfsearch_handle_query`, then WordPress's own search answers and no query runs on our tables.
- [ ] Given counts on and the lab drops the `log` table, when a visitor searches "sourdough", then the page lists post 1 then page 3 from our search, the state stays `ready` with `log_missing` set, and no further counts statement runs; the next visit to our screen creates `log`, shows its amber line once, and the state is still `ready`.
- [ ] Given the state `ready` with stored `types` of `post`, `page` and `lab_recipe`, when a new viewable post type `lab_tip` is registered (so it is indexed under the default setting) and a post of it holding "sourdough" is published, then `?s=sourdough&post_type=lab_tip` is not handled and WordPress's own search lists that post; `?s=sourdough` is handled and lists post 1 then page 3; after a build, both are handled.
- [ ] Given a secondary `WP_Query` with `s` set to "sourdouhg" and a filter that returns true for it, then it lists post 1 then page 3, and no search-count row is added; given the same query with `s` set to "-bread soup", then it is not handled although the filter returns true.
- [ ] Given the state `ready` and the lab drops the `postings` table, when a logged-out visitor searches "sourdough", then the page lists post 1 and page 3 from WordPress's own search (its SQL has the `LIKE`), no database error text is on the page, the state is `stopped` with `stopped_by` `table_missing`, the event log has exactly 1 `search` failure, and the status header shows the red `table_missing` line.
- [ ] Given the state `ready`, all six tables present, and the lab makes the ranking statement fail, when a logged-out visitor searches "sourdough" 5 times, then each of the 5 pages lists post 1 and page 3 from WordPress's own search; after the 4th the state is still `ready` with `search_failures` 4; after the 5th it is `stopped` with `stopped_by` `search_failed`; and the event log has exactly 1 `search` failure for that hour.
- [ ] Given `search_failures` is 3 and the lab no longer makes a statement fail, when a visitor searches "sourdough", then our search answers (post 1 then page 3) and `search_failures` is 0; a further successful search writes nothing to `perfsearch_state`.
- [ ] Given counts on and the lab makes only the counts statement fail, when a visitor searches "sourdough", then the page shows our results, `search_failures` stays 0, and the event log has 1 `search` failure.
- [ ] Given `perfsearch_max_results` filtered to 1 on the lab fixture, when `?s=flour&post_type=lab_recipe` is searched, then post 11 is listed (the post type is applied before the cap, so post 1, which also has "flour", cannot take the one place).
- [ ] Given WooCommerce and `?s=knife&post_type=product&orderby=price`, then only products that match "knife" are listed and they are in price order.
- [ ] Given an admin search on the Posts screen, and a REST request to `/wp/v2/posts?search=sourdough`, then neither is handled.

**F4 Matching and ranking.** Code: `Searcher` (the steps), `Dictionary` (look-ups in `terms` and `trigrams`), `Typos` (pure functions), `Ranker` (the ranking statement). Started by `QueryHook`, by "Test a search" and by `wp performant-search search`; all three get the same answer. No AI and no outside service: every step is fixed arithmetic on the site's own words.

*Step 1, the query's words.* Tokenize the typed text (F1) and keep the first 8 different words.

*Step 2, common words.* A word is *common* when it is in the dictionary with a `doc_count` above half the number of indexed posts. If at least one of the query's words is not common, the common ones are dropped: they neither narrow nor score. If all are common, all are kept. (The standard ranking formula gives such words no weight or a negative one, §16.)

*Step 3, the dictionary words each query word matches.* Only dictionary words with a `doc_count` above 0 count. A dictionary word matched in more than one way counts once, the highest weight winning.

| Kind | Applies to a query word | Matches | Weight |
| --- | --- | --- | --- |
| whole word | always | the dictionary word equal to it | 1 |
| partial word | of 3 characters or more | dictionary words that start with it and are longer: the 10 with the highest `doc_count`, ties in alphabetical order | 0.6 |
| swapped letters | of 5 characters or more, with no digit | dictionary words equal to the query word with two neighbouring letters swapped, the first letter never moved | 0.4 |
| one typo | of 5 characters or more, with no digit | dictionary words one letter away (one letter changed, added or missing) with the same first letter | 0.4 |
| two typos | of 9 characters or more, with no digit | dictionary words two letters away with the same first letter | 0.2 |

For the two typo kinds together, at most 5 dictionary words are kept per query word: fewest typos first, then highest `doc_count`, then alphabetical order.

*How typos are found* (the method is the textbook one: candidates from a trigram index, then checked by edit distance, §16). A word's *trigrams* are every run of 3 characters in the word with `$` put before and after it: `bread` gives `$br`, `bre`, `rea`, `ead`, `ad$`. For a query word of L characters that allows d typos (1 or 2), with D different trigrams, `Dictionary` reads from `trigrams` the dictionary words of length L − d to L + d that share at least D − 3d of those trigrams (never fewer than 1), takes the 200 that share the most (ties: higher `doc_count`, then alphabetical), and `Typos::distance()` keeps those within d. The distance is the Levenshtein distance counted in characters, not bytes: the smallest number of single-character changes, additions and removals. One such edit changes at most 3 of a word's trigrams, which is where D − 3d comes from. A query word of 9 characters or more runs one trigram look-up, with d = 2 (length L − 2 to L + 2, at least D − 6 shared trigrams), and `Typos::distance()` then sorts each candidate into one typo or two; a word of 5 to 8 characters runs it with d = 1. So `Dictionary` reads `trigrams` at most once per query word. Swapped letters are found without the trigram table: `Typos::swaps()` lists the L − 2 variants of the query word and `Dictionary` looks them up as whole words.

*Step 4, ranking* (`Ranker`, one SQL statement over `postings` and `docs`, counting only posts whose `docs.post_type` is one of the post types `Searcher` was given: those of the query for `QueryHook`, all covered post types (F3) for "Test a search" and the CLI). With N the number of indexed posts, `avg` the mean post length (`total_len` ÷ N), and for a dictionary word t found in n posts:

- `idf(t) = ln( 1 + (N − n + 0.5) ÷ (n + 0.5) )`
- for a post d holding t: `f = 5 × tf_title + 2 × tf_excerpt + 2 × tf_terms + tf_content`
- `part(t, d) = idf(t) × f × 2.2 ÷ ( f + 1.2 × (0.25 + 0.75 × len(d) ÷ avg) )`

This is BM25 with k1 = 1.2 and b = 0.75 (§16). For each query word, a post's value is the highest `weight × part` among the dictionary words that query word matched; the post's *score* is the sum over the query words. `matched` is how many query words the post matched in any way; `whole` is how many it matched as whole words.

*Step 5, which posts and in what order.* "The query words" from here on are those kept after step 2. If at least one post has `matched` equal to the number of query words, the results are those posts only (*all words*). Otherwise the results are every post with `matched` of 1 or more (*any word*). The order is: `matched`, highest first; then `whole`, highest first; then score, highest first; then post ID, highest first. The first 500 are returned (filter `perfsearch_max_results`). When the index holds no post, or no query word matched a dictionary word, the result is empty and the ranking statement is not run.

The filter `perfsearch_results( int[] $ids, string $query )` may remove or reorder the IDs; IDs it adds are dropped.

*When a query fails.* If any statement of steps 2 to 5 returns a database error, `Searcher` returns a failure carrying the error, never an empty list. `QueryHook` handles it as in F3; "Test a search" shows "The search failed: <database error>." and the CLI exits 1 with the same text. Only `QueryHook` raises `search_failures`.

- [ ] Given the lab fixture, when "sourdough" is searched, then the results are post 1 then page 3 (post 1 has the word in its title).
- [ ] Given "sourdouhg" (two letters swapped), "sordough" (a letter missing) and "sourdoug" (a partial word), then each returns post 1 then page 3.
- [ ] Given "bred" (4 characters: no typo matching, and no dictionary word starts with it), then nothing is found.
- [ ] Given "brea", then posts 1, 2 and 5 are found (partial word of "bread") and post 11 ("Flatbread") is not.
- [ ] Given "bananna bread", then post 2 is the only result (all words: "bananna" is one typo from "banana").
- [ ] Given "tomato", then post 5 is first (whole word, in its title) and post 4 second (partial word, "tomatoes").
- [ ] Given "sourdough tomatoes" (no post has both), then the results are posts 1, 3 and 4 and no other.
- [ ] Given "the sourdough", then the results are the same two as for "sourdough" ("the" is in all 12 posts and is dropped); given "the" alone, then all 12 posts are found.
- [ ] Given "cafe", "café" and "CAFÉ", then each finds post 8.
- [ ] Given "baking" (a tag name), then posts 1 and 2 are found; given "flatbread", then post 11 (a custom post type) is found.
- [ ] Given "winter", then post 6 (title) is before post 10 (content).
- [ ] Given `Typos::distance( 'sordough', 'sourdough' )`, then it is 1; given `( 'bananna', 'bananas' )`, then 2; given `( 'café', 'cafe' )` before accents are removed, then 1 (characters, not bytes).
- [ ] Given `Typos::swaps( 'bread' )`, then it is `berad`, `braed`, `breda` (3 variants, the first letter never moved).
- [ ] Given a query of 10 different words, then only the first 8 are used.

**F5 Search counts.** Code: `SearchLog`, the Searches tab of `Admin\Screen`. Off by default. The switch, "Count what visitors search for", is offered on the Overview tab with one sentence saying what is kept, and lives on the Settings tab after that.

When it is on, a handled search of the site's search page (F3 step 1) that did not fail is recorded if all of these hold: it is the first page of results, not a feed; the person searching cannot manage the plugin (`perfsearch_capability`); the typed text has no `@` and fewer than 7 digits in all; and the *recorded text* is at most 100 characters long (counted in characters, not bytes). The recorded text is the query's words after the tokenizer (step 1 of F4, common words included), joined by single spaces; it is what is measured because removing accents can make text longer ("æ" becomes "ae"). It is written in one statement: the row for today's date (UTC) and that text gets `searches` + 1, and `zero` + 1 when F4 returned no post. A day holds at most 500 different texts (filter `perfsearch_log_daily_cap`): once there, a text not yet recorded that day is not added, and those already there keep counting. The daily clean-up keeps today and the 89 days before it (UTC) and deletes older rows (F2). So the table holds at most 45,000 rows after a clean-up (90 days × 500), and at most 45,500 in the hours between midnight UTC and that day's clean-up.

The Searches tab shows, for the last 7, 30 (default) or 90 days (today and the 6, 29 or 89 days before it, by UTC date): "Most searched" (the 50 texts with the highest total, with the count) and "Found nothing" (the 50 texts with the highest `zero` total, with that count). "Clear counts" empties the table after a confirmation. Switching the counts off stops recording and keeps the rows.

| State | Shown on the Searches tab |
| --- | --- |
| Counts off, table empty | "Search counts are off. Switch them on to see what visitors look for and what they don't find. Only the words and a count per day are kept: nothing about who searched." with the switch |
| Counts off, rows exist | the lists, and "Search counts are off. Nothing new is being counted." |
| Counts on, no rows yet | "No searches counted yet." |
| The index state is not `ready` | above the lists: "Searches are only counted while this plugin's search is on." |

- [ ] Given the default settings, when 3 visitors search, then the counts table is empty.
- [ ] Given counts on, when "Sourdough bread" is searched twice and "sourdough  BREAD" once by logged-out visitors, then one row exists for today with the text `sourdough bread`, `searches` 3 and `zero` 0.
- [ ] Given counts on, when "bred" is searched, then its row has `searches` 1 and `zero` 1, and it appears under "Found nothing".
- [ ] Given counts on, when "jane@example.com", "call 416 555 0199" and a text whose recorded text is 101 characters are searched, then no row is added; given a typed text of 98 characters, at most 8 different lower-case words of 2 to 40 letters separated by single spaces and holding three "æ" (so its recorded text is 101 characters), then no row is added either.
- [ ] Given counts on, when an administrator searches, or a visitor opens page 2 of a search, then no count changes.
- [ ] Given 500 different texts recorded today, when a new text is searched, then no row is added; when one of the 500 is searched, then its count rises by 1.
- [ ] Given any recorded row, then the table has no column holding an IP address, a user, a cookie or a time of day.
- [ ] Given "Clear counts" is confirmed, then the table is empty and the tab shows "No searches counted yet."

**F6 Screen and status.** Code: `Admin\Screen` (CORE C3), `Status`, `Rest`. Settings → Site Search, one screen, rendered by the server. CORE C3 gives the shell and the header but no action buttons or progress polling, so the plugin ships one small script of its own, `assets/admin.js`, loaded only on our screen. It uses WordPress's own `wp-api-fetch` and no other library, calls the REST routes (§9) for the buttons and "Test a search", refreshes the header from `GET /status` every 5 seconds while a build or `IndexJob` runs (and not otherwise), and writes progress to an `aria-live="polite"` region. Without JavaScript the screen still shows the header and the counts, and the Settings tab saves through an ordinary form post.

- **Status header** (`Status`), above the tabs: the first matching line, top to bottom.

| Colour | Condition | Text | Cleared when |
| --- | --- | --- | --- |
| red | one of our tables is missing and could not be created | "The plugin's tables could not be created: <database error>. WordPress's own search is in use." | creation succeeds (tried on each visit to our screen; if an index table or the queue had to be created while the state was `ready`, the state becomes `stopped` with `stopped_by` `table_missing`, because the index is no longer whole; creating `log` changes nothing else) |
| red | state `stopped`, `stopped_by` `table_missing` | "One of the plugin's tables was missing, so WordPress's own search is in use. Build the index again to restore it." with "Build index" | a build starts |
| red | state `stopped`, `stopped_by` `search_failed` | "Searches stopped after 5 database errors in a row: <last_error>. WordPress's own search is in use." with "Build index" | a build starts |
| red | state `stopped`, `stopped_by` `build_failed` | "The index could not be built: <last_error>. WordPress's own search is in use." with "Build index" | a build starts |
| amber | state `stopped`, `stopped_by` `cancel` | "The index is not built, so WordPress's own search is in use." with "Build index" | a build starts |
| amber | state `building`, and the build has stalled (F1: the lock's heartbeat, or `build_requested_at` when no lock is held, more than 10 minutes old) | "The build has not moved for <minutes> minutes. Background tasks may not be running on this site, or the last batch stopped without finishing. WordPress's own search is in use." with "Build index" and "Cancel" | the build moves again, ends, or is cancelled |
| amber | state `building` | "Building the index: <build_done> of <build_total> posts. WordPress's own search is in use until it finishes." with "Cancel" | the build ends |
| amber | state `ready`, and the last 3 update batches failed | "Changed posts are not reaching the index: <error>." with "Update now" | a batch succeeds |
| amber | state `ready`, and the oldest queue row is more than 60 minutes old | "<n> changed posts have been waiting over an hour. Background tasks may not be running on this site." with "Update now" | the oldest row is newer |
| amber | state `ready`, and `docs` is at the cap | "The index holds the 50,000 newest posts. Older posts can't be found by search." with the fix (the `perfsearch_max_posts` filter) | `docs` is under the cap |
| amber | state `ready`, and `search_failures` is above 0 | "<n> searches failed and were answered by WordPress's own search: <last_error>." | a handled search succeeds |
| amber | `log_missing` is set | "The search counts table was missing, so counting paused. It has been created again; earlier counts are lost. Search was not affected." | shown once: the visit to our screen that creates the table again clears `log_missing` after drawing this line (the event log keeps the failure) |
| amber | `terms_full` is set | "The dictionary is full at 500,000 words, so new words are not being added." with the fix (the `perfsearch_max_terms` filter, then "Build index") | a build finishes under the cap |
| amber | state `ready`, and the indexed post types differ from the stored `types` | "The content types to search have changed. The index is rebuilt overnight; press Build index to do it now." | a build starts |
| green | state `ready` | "Search is on. <n> posts indexed. Last updated <time>." <time> is the later of `built_at` and `last_indexed_at`, shown in the site's time zone and date and time formats (`wp_date()`) | — |

`last_indexed_at` is set when an `IndexJob` batch succeeds. The header is drawn by the server when the screen loads and refreshed from `GET /status` (below).

- **Overview tab:** the counts (posts indexed, words in the dictionary, posts waiting in the queue); the size of the index (rows and megabytes of each of the four index tables, from the database's own table statistics); "Build index" (with the note "WordPress's own search is used until it finishes"), "Update now" (works the queue), "Cancel" during a build; the offer to switch on search counts (F5) until it is accepted or dismissed; and **Test a search**.
- **Test a search:** a field and a button. It shows, for the typed text: the words used and the common words dropped; for each word, the dictionary words it matched and how (whole word, partial word, swapped letters, one typo, two typos) with their `doc_count`; whether the results are *all words* or *any word*; the total; and the first 20 results with title, post type, score (3 decimals), `matched` and `whole`. It is never counted in F5. When the state is not `ready`: "The index isn't ready, so there is nothing to test yet." When the text has no word: "Type at least one word of two letters or more."
- **Searches tab:** F5.
- **Settings tab** (the only settings; design-guidance 13): "Search in", one tick box per post type that is viewable and not excluded from search, `attachment` left out, all ticked by default; "Count what visitors search for" (off); "Keep settings and search counts when the plugin is deleted" (off). Saving a changed "Search in" starts a build, after a confirmation that says so (during a build, it restarts the build, F1). What is stored: null when every eligible type is ticked; otherwise the ticked slugs. Saving is refused, with the field marked, when no type is ticked ("Choose at least one content type to search."; 400 `perfsearch_no_types`), when more than 30 are ticked but not all ("Choose up to 30 content types, or all of them."; 400 `perfsearch_too_many_types`), or when a slug is not an eligible type (400 `perfsearch_bad_type`).
- **Foot of the screen, every tab:** Copy diagnostics (CORE C8), also in Site Health → Info: the index state, the counters, the size of each table, the queue length and its oldest row's age, the settings, the caps in force, the last error. Never a search text or a word from the dictionary.

- [ ] Given each line of the status-header table, then the header shows that colour and text, and the higher line wins when two apply.
- [ ] Given "Test a search" with "sourdouhg" on the lab fixture, then it shows the word `sourdouhg` matched `sourdough` as "swapped letters" with `doc_count` 2, the mode "all words", a total of 2, and post 1 then page 3.
- [ ] Given "Search in" is saved with "Pages" unticked and the build has finished, then "sourdough" finds post 1 only, and `docs` has 10 rows.
- [ ] Given "Search in" saved with no type ticked, then it is refused with "Choose at least one content type to search.", the stored setting is unchanged, and no build starts.
- [ ] Given the state `ready` and `search_failures` 2, then the header is amber with "2 searches failed and were answered by WordPress's own search: <error>."
- [ ] Given a subscriber or a logged-out request, then the screen and every REST route answer 403 or 401.
- [ ] Given a fresh activation, then no notice appears on any admin screen, the admin menu has exactly one new entry (Settings → Site Search), and no outbound request was made (the declared cron loopback of §13 excepted).
- [ ] Given keyboard-only use and a screen reader (axe-core: no serious or critical violations) on each tab, then every control is reachable and labelled, and the build's progress is announced.

**F7 WP-CLI.** Code: `Cli`. A person at the shell counts as the owner. Commands that index take the same lock as the jobs.

- `wp performant-search status [--format=table|json]`: fields `state`, `posts`, `words`, `queue`, `oldest_queued`, `built_at`, `last_error`, `counts` (on or off), `size_mb`.
- `wp performant-search build`: asks for a build (F1), takes our job lock and runs the build's batches to the end in the CLI process, with a progress bar, heartbeating the lock each batch. While a build runs it exits 1, unless that build has stalled (F1). While `IndexJob` or `CleanupJob` holds the lock, that job ends before its next batch; if the lock is not free after 60 seconds, the command hands the build to CORE C5 and exits 1 with "Another job of ours is still running; the build will continue in the background". Before each batch it re-reads the state: after "Cancel" on our screen it stops and exits 1 with "The build was cancelled"; after a newer build request it stops and exits 1 with "A newer build replaced this one". If the process is killed, the lock expires after 5 minutes and the header shows the stalled line after 10 (F1).
- `wp performant-search update`: takes our job lock and works the queue to the end. While another holder has the lock it exits 1 with "Another job of ours is running"; while the state is `building` or `stopped` it exits 1 with "The index isn't ready".
- `wp performant-search search <text> [--limit=<n>] [--format=table|json|csv|ids]` (`--limit` 1 to 500, default 20): columns `rank`, `id`, `type`, `score`, `matched`, `whole`, `title`. Never counted in F5.
- Exit codes: 0 when the command finished (`search` with no result included); 1 when it stopped on an error (a database error, a missing table, a build already running, the lock not free after 60 seconds for `build`, a build cancelled or replaced while `build` ran, any job of ours running for `update`, `search` while the state is not `ready`, a failed search); 2 for a value we check and refuse (`--limit` out of range, an unknown `--format`, a text with no word); WP-CLI's own argument errors exit 1 before our code runs.

- [ ] Given the lab fixture, when `wp performant-search build` then `wp performant-search search sourdough --format=ids` run, then the output is the IDs of post 1 and page 3, in that order, and both exit 0.
- [ ] Given `wp performant-search search sourdough --limit=0`, then it exits 2; given the state `building`, then `search` exits 1 with "The index isn't ready".
- [ ] Given a build running in the background, when `wp performant-search build` is run, then it exits 1 with "A build is already running".
- [ ] Given `wp performant-search build` running, when "Cancel" is pressed on our screen, then the command stops before its next batch, exits 1 with "The build was cancelled", the lock is free, and the state is `stopped` with `stopped_by` `cancel`.

### v0.2 (F8 to F18)

v0.2 is done when every **v0.2** box below is ticked, and every v0.1 box above still passes with the default settings (except the ones listed as replaced). The capability, the words used and the state rules of this section's start apply unchanged.

**What v0.2 replaces.** Only these v0.1 rules change; each is marked where it is replaced.
- F3 step 3, "no word of `s` starts with a hyphen", and the v0.1 box for `?s=-bread soup`: replaced by F8. The parity text "in v0.1 the quotes are ignored" ends with F8.
- F1's tokenizer steps 5 and 6 and its `tokenizer` version: replaced by F12 (the word list of text with no such script is the same).
- F1's four fields become five (comments, F10); the `terms` field no longer skips `pa_` taxonomies for products (F13); the *searchable post* definition gains two conditions (F17, F18).
- F4's weights 5, 2, 2, 1 and F4 step 3's table become settings and one more row (F9, F14); their default values are the v0.1 numbers.
- The six tables become eight (*Schema 2*, below).

**Schema 2.** `docs` gains `posted` (DATE, UTC, from `post_date_gmt`) and `lang` (VARCHAR(20), default empty); `postings` gains `tf_comments` (TINYINT UNSIGNED, default 0); two tables are added, `pairs` and `rules` (§9, v0.2). The state's `tokenizer` becomes 2. The upgrade creates the changes and asks for a build (§14); until it ends, WordPress's own search answers (F1). `Tables::missing()` checks all eight: `pairs` is an index table (a missing one stops search as in F3 step 2); `rules` is handled like `log`: search goes on, the synonyms and redirects are ignored, `rules_missing` is set in the state, the header shows its amber line, and the next visit to our screen creates the table again (the rules in it are lost) and clears it.

**v0.2 build order** (after the v0.1 milestones; v0.2 issues do not wait for a release). Milestone 6: Schema 2 in `Tables`, `Weights`, `Languages`, tokenizer 2 (F12, F9, F16). Milestone 7: `QueryParser`, `Pairs` (F8). Milestone 8: `CommentText`, `Ancestors`, F10, F17, F18. Milestone 9: `Renderer`, F11, F13. Milestone 10: `Rules`, `Redirector`, `Admin\RulesTab` (F14, F15), the upgrade and multisite suites. F13, F16's plugin glue and F18 start only after open questions 5, 6 and 8.

**F8 Phrases and operators (v0.2).** Code: `QueryParser` (pure), `Pairs`, and changes in `Searcher`, `Ranker`, `Indexer` and `QueryHook` (F3 step 3). Started by a handled search; nothing runs elsewhere.

`QueryParser::parse( string $s )` returns the first 8 different words (F4 step 1) and, besides, `required`, `excluded`, `phrases` and `any`:
- *A phrase* is the text between a pair of double quotes, straight or curly. An unmatched quote is ignored. A phrase of one word is that word, plain. At most 3 phrases count; the rest are plain words.
- *`+word`* requires the word; *`-word`* leaves out posts that hold it. The sign counts only at the start of an item, directly before a letter or a digit. At most 4 words can be left out; the rest are ignored.
- *`OR`*, in capitals and alone between two other items, makes the search *any word* (F4 step 5's second branch, with no all-words test); `OR` is not a word.

Effects. A required word and every word of a phrase must match as a whole word (no partial word and no typo), and is never dropped as common (F4 step 2). A phrase also needs each pair of neighbouring words in `pairs` for the post. A word left out removes every post that holds it as a whole word; a left-out word that is not in the dictionary changes nothing. A text with no word that is not left out ("-bread" alone) is not handled: WordPress's own search answers, as in v0.1. A search with `exact` or `sentence` is not handled, as before. All of this runs inside the ranking statement, so the number of queries does not change.

*Phrase search setting.* The Ranking tab has "Phrase search in quotes", ticked by default, stored in `perfsearch_settings` as `phrases` (bool, default true). Unticked: the Indexer writes no `pairs` rows; saving empties `pairs` at once (no build); a quoted phrase is searched as its plain words, as in v0.1; `+word`, `-word` and `OR` still work; "Test a search" says "Phrase search is off". Ticking it again asks for a build after the same confirmation as "Search comments" (F10), because `pairs` must be filled; until it ends, WordPress's own search answers (F1). The `pairs` table stays in Schema 2 either way.

*Pairs.* The indexer stores, per post, the pairs of neighbouring words *inside one field* (title, excerpt, terms, content, comments), both words among the 3,000 kept ones, the first 3,000 different pairs, as `CRC32( "<word> <word>" )` (unsigned) in `pairs` (`pair`, `post_id`), in the same transaction as the postings; removing a post removes its pairs. A phrase of k words needs its k − 1 pairs. Stated approximations: a phrase of three words or more passes when its pairs all occur in the field, even apart; two different pairs may share a CRC32 value (a false match, about one in 4 billion pairs); a phrase never matches across two fields. "Test a search" says "phrases are checked by word pairs".

States. Empty: a phrase that no post holds finds nothing (the theme's "nothing found" text). Error: a missing `pairs` table is a failed search (F3 failure path). Permission: none new. The search counts record the words after the tokenizer, so `"red fox"` and `red fox` are one row, and signs and quotes are never recorded (F5).

"Test a search" (F6) also lists the required words, the words left out and the phrases.

- [ ] **v0.2** Given the v0.2 lab (§12; V1 "Red fox", V2 "Fox red"), when `"red fox"` is searched, then V1 is listed and V2 is not; when `"fox red"` is searched, then V2 is listed and V1 is not; and curly quotes give the same lists.
- [ ] **v0.2** Given `red fox scarf`, then V2 only (all words); given `red fox OR scarf`, then V2 then V1 (*any word*, `matched` 3 then 2).
- [ ] **v0.2** Given `+red hound`, then V1 and V2 are listed and V3 (hound, no "red") is not; given `-scarf fox`, then V1 only; given `red -fox`, then nothing is found.
- [ ] **v0.2** Given `-fox` alone, or `-"red fox"` (no positive word), then the search is not handled and WordPress's own search answers.
- [ ] **v0.2** Replaces the v0.1 box for `?s=-bread soup`: given the v0.1 lab, `?s=-bread soup` is handled and lists post 6 only (post 5 holds "bread").
- [ ] **v0.2** Given `"red"` (one word in quotes) and `red`, then the lists are equal; given counts on and `"red fox"` then `red fox`, then one row `red fox` has `searches` 2.
- [ ] **v0.2** Given V1 is deleted permanently and the queue is worked, then it has no row in `pairs`; given a post whose content holds 3,500 different pairs, then it has exactly 3,000 rows in `pairs`.
- [ ] **v0.2** Given "Phrase search in quotes" is unticked, then indexing V1 writes 0 rows to `pairs`, turning it off on a built index leaves `pairs` empty and `docs` and `postings` unchanged, `"fox red"` lists V1 and V2 like `fox red`, and `+red hound` and `-scarf fox` list what they list with it ticked; ticking it again asks for confirmation, then starts a build.
- [ ] **v0.2** Given a handled search with a phrase, then no more than 6 queries ran on our tables (§10) and the SQL has no `LIKE` on the posts table.

**F9 Weights (v0.2).** Code: `Weights` (read, validate, the recency factor), `Admin\RankingTab`, `Ranker`. A settings screen; ranking reads the settings already loaded.

The Ranking tab (Settings → Site Search → Ranking) offers: a *field weight*, a whole number from 0 to 20, for title (default 5), excerpt (2), tags and categories (2), content (1) and comments (1); a *post type weight* for each indexed type, from 0.1 to 10 in steps of 0.1 (default 1; only values other than 1 are stored); and "Newer posts first": Off (default), Mild or Strong. "Reset to defaults" restores all of it. F4 step 4's `f` becomes `w_title × tf_title + w_excerpt × tf_excerpt + w_terms × tf_terms + w_content × tf_content + w_comments × tf_comments`, and a post counts for a word only when `f` is above 0 (a field with weight 0 is not searched). A post's score is its F4 score times its type's weight times `1 + m × 2^(−age_days ÷ 365)`, with `m` 0 (Off), 0.25 (Mild) or 0.5 (Strong) and `age_days` from `docs.posted` to today (UTC). The order stays *matched*, then *whole*, then score (F4 step 5), so a weight only reorders posts that matched alike. The post's *length* in F1 does not change with the weights. Saving changes no index, starts no build, and applies from the next search.

Stored in `perfsearch_settings` (keys `weights`, `type_weights`, `recency`). States. Empty: all defaults, the tab says "These are the default weights." Error: a refused value marks its field: 400 `perfsearch_bad_weight`; all five field weights at 0: "Give at least one field a weight above 0." (400 `perfsearch_no_weight`); a type that is not indexed: 400 `perfsearch_bad_type`. Permission: `manage_options`.

- [ ] **v0.2** Given the default weights and V4 (the word "leeks" twice in its content) and V5 (title "Leeks"), when "leeks" is searched, then V5 is first; given the title weight 1 and the content weight 5, then V4 is first; given the title weight 0 and V5 has no other mention, then V5 is not listed.
- [ ] **v0.2** Given V11 (a post dated 3 years ago), V12 (a post dated today) and V13 (a page dated today), all with the text "Pepper notes" and the default weights, when "pepper" is searched, then V13, V12, V11 (equal scores, the higher ID first); given a weight of 2 for posts, then V12, V11, V13; given "Newer posts first: Strong" and the default type weights, then V13, V12, V11 and V12's score in "Test a search" is higher than V11's.
- [ ] **v0.2** Given every field weight at 0, then saving is refused with "Give at least one field a weight above 0.", the stored weights are unchanged and no build starts; given a type weight of 11, then 400 `perfsearch_bad_weight`.
- [ ] **v0.2** Given a weight is saved, then no build starts, `docs` and `postings` are unchanged, and the next search uses it.
- [ ] **v0.2** Given the default weights, then every v0.1 F4 box passes unchanged.

**F10 Comments (v0.2).** Code: `CommentText` (the text of a post's comments), `Extractor`, `Watcher`, `Indexer`. Off by default.

The Ranking tab has "Search comments" (off). Saving a change asks for a build after a confirmation that says so (F1). When on, the *comments* field of a searchable post is the text of its approved comments of type `comment` (not pingbacks, trackbacks or other types), oldest first, the first 100, with `wp_strip_all_tags`, the first 20,000 characters in all. The field holds nothing else: never a name, an email address, an address or a link of a commenter. Words go to `tf_comments` and count in the post's length one each. `Watcher` also listens to `wp_insert_comment`, `edit_comment`, `transition_comment_status` and `deleted_comment`, remembers the comment's post, and writes it to the queue at `shutdown` like any post (F2); nothing is indexed in the request. Comments of a post that is not searchable are never read.

States. Empty: a post with no approved comment has an empty field. Error and permission: as F2. The Overview's counts do not change.

- [ ] **v0.2** Given the setting off (the default), when V7's approved comment "Delicious with saffron" is there, then "delicious" finds nothing; given it is switched on and the build has ended, then "delicious" finds V7.
- [ ] **v0.2** Given it is on, then a pending comment, a spam comment, a trashed comment and a pingback on V7 are not found, and the commenter's name and email address are not found.
- [ ] **v0.2** Given a pending comment is approved and the queue has been worked, then it is found; given it is then trashed and the queue has been worked, then it is not.
- [ ] **v0.2** Given 101 approved comments, then only the first 100 are indexed.
- [ ] **v0.2** Given the request that saves a comment, then it ran exactly one statement on our tables (the queue insert, at shutdown) and none on the index tables.

**F11 Shortcodes and dynamic blocks the owner lists (v0.2).** Code: `Renderer`, `Extractor`. The Ranking tab has "Draw these when indexing": shortcode tags and dynamic block names, one per line, at most 20. Saving a change asks for a build, after a confirmation.

v0.1 removes every shortcode and indexes only stored block text (F1). From v0.2, for a *listed* shortcode tag or block name only, the `content` field holds what it draws. Rules: it runs only in the background job or the CLI, never in the request that saves a post (Must never 7); it runs with the current user set to none, so the text is what a logged-out visitor sees; every outside HTTP request made while it runs is refused (`pre_http_request` returns an error), so Must never 1 holds for third-party code too; at most 20 draws per post, each output cut to 50,000 characters, no more draws once the batch's 20 seconds are used (the post is indexed without the rest); a draw that throws an error is skipped, the post is indexed without it, and the failure is recorded with `Events::failure( 'render', … )` (the build does not fail). Unlisted shortcodes are still removed. A name that is not a registered shortcode or block is ignored. The page says: "Drawing runs other plugins' code while the index is built; list only tags you trust."

States. Empty: no list, v0.1 behaviour. Error: as stated, a skipped draw. Permission: `manage_options`.

- [ ] **v0.2** Given the lab shortcode `[perf_lab_note]` (draws "Saffron note") in V8 and no list, then "saffron" finds nothing; given `perf_lab_note` is listed and the build has ended, then "saffron" finds V8.
- [ ] **v0.2** Given `[perf_lab_members]` (draws "Garnet" only for a logged-in user) listed and the build run by an administrator in the CLI, then "garnet" finds nothing.
- [ ] **v0.2** Given `[perf_lab_http]` (makes an HTTP request) listed, when the build runs, then the outbound-request logger sees no request, and V8 is indexed.
- [ ] **v0.2** Given `[perf_lab_boom]` (throws) listed, then V8 is indexed without it, the event log has 1 `render` failure and the build ends `ready`.
- [ ] **v0.2** Given 25 uses of a listed shortcode in one post, then 20 are drawn; given the saving request of that post, then nothing is drawn in it.

**F12 Languages written without spaces (v0.2).** Code: `Tokenizer` (version 2). v0.1's steps 1 to 4 are unchanged. Step 5 is replaced: after splitting on every run of characters that are not letters or digits, each word is split again where the script changes between *Han*, *Hiragana*, *Katakana*, *Thai* and anything else; a run of two or more characters of those four scripts becomes its overlapping pairs of characters (日本語 gives 日本, 本語); a run of one such character stays as it is. Step 6 is replaced: one-character words are dropped, except one made of those four scripts. Text in no such script gives the same words as in v0.1. Words of these scripts get no typo matching and no partial words (they are shorter than 3 characters, F4), so they match as whole words, and a query of two or more characters needs all its pairs (*all words*). The index must be rebuilt (`tokenizer` 2). Hangul is written with spaces and is not changed.

States: none of its own. The readme says: Chinese, Japanese and Thai are found by pairs of characters; other methods may find more (open question 11).

- [ ] **v0.2** Given `日本語のパン`, then the words are `日本`, `本語`, `の`, `パン`; given `Café-日本`, then `cafe`, `日本`; given the v0.1 tokenizer box's text, then the same six words.
- [ ] **v0.2** Given V9 (title "日本語のパン"), when `日本語` is searched, then V9 is listed; when `パン` is searched, then V9 is listed; when `語日` is searched, then V9 is not.
- [ ] **v0.2** Given an index built before v0.2 (`tokenizer` 1), when the plugin is updated, then a build starts and the state's `tokenizer` is 2 when it ends.

**F13 Product SKU, attributes and variations (v0.2).** Code: `Extractor`, `Watcher`. Built after open question 5 (how WooCommerce exposes them). Only for WooCommerce `product` posts, and only when WooCommerce is active.
- The product's SKU, and the SKU of each variation (the first 50), are added to the `title` field text, so a shopper who types a SKU gets the product as a title match. Variations are never results themselves (F1, §11).
- The `terms` field no longer skips attribute taxonomies (`pa_`): their term names are added, in the same 50-term cap. Values of attributes that are not terms are added to the same field.
- A change to a variation, or to the SKU or an attribute, queues the parent product (F2).
- A product that is not searchable (hidden from search, F1) is left out with all of this: no SKU of it is in the index.

- [ ] **v0.2** Given a product "Bread knife" with SKU `BK-100`, then `bk-100` and `BK 100` each find it, first (both are the words `bk` and `100`, matched in the title field).
- [ ] **v0.2** Given a variable product whose variation has SKU `BK-200`, then `bk-200` finds the parent, once, and no variation is listed.
- [ ] **v0.2** Given the product has the attribute term "Stainless" (taxonomy `pa_material`), then `stainless` finds it.
- [ ] **v0.2** Given a product hidden from search with SKU `HID-1`, then `hid-1` finds nothing.
- [ ] **v0.2** Given the variation's SKU is changed and the queue has been worked, then the new SKU finds the parent and the old one does not.

**F14 Synonyms (v0.2).** Code: `Rules`, `Admin\RulesTab`, `Searcher`, `Dictionary`. The Rules tab has "Synonyms": one group a line, words separated by commas (`car, automobile, vehicle`), at most 100 groups of 2 to 10 words; every entry is one word (after the tokenizer); a word may be in several groups. Saving is by form post and REST (`POST /rules`). A group works both ways and does not chain: with `car, automobile` and `automobile, vehicle`, "car" finds "automobile" but not "vehicle".

In F4 step 3's table there is one more kind, *synonym*: for a query word in a group, every other word of its groups that is in the dictionary with `doc_count` above 0 matches with weight 0.8, and the query word counts as matched. One statement reads the group rows (`rules`, kind 2) for the query's words, only when the setting says synonym groups exist. Counts record the typed words, never the synonyms. "Test a search" shows the kind "synonym of <word>".

States. Empty: "No synonyms yet." Error: an entry of more than one word is refused with the line marked (400 `perfsearch_bad_synonym`: "A synonym is one word."); a group of fewer than 2 words, more than 10, or more than 100 groups: same code. `rules` missing: ignored (above). Permission: `manage_options`.

- [ ] **v0.2** Given the group `car, automobile` and V14 (title "Automobile care"), when "car" is searched, then V14 is listed, and "Test a search" shows `automobile` matched as "synonym of car" with `doc_count`; given no group, then nothing is found.
- [ ] **v0.2** Given `car, automobile` and `automobile, vehicle`, then "car" does not find a post that has only "vehicle".
- [ ] **v0.2** Given the line `motor car, automobile`, then saving is refused with "A synonym is one word." and the stored groups are unchanged.
- [ ] **v0.2** Given counts on, when "car" is searched, then the recorded text is `car`.
- [ ] **v0.2** Given no group exists, then a handled search runs no statement on `rules`.

**F15 Search redirects (v0.2).** Code: `Rules`, `Redirector`, `Admin\RulesTab`. The Rules tab has "Redirects": a line is `search words → address`, at most 50. The key is the words after the tokenizer joined by single spaces (at most 100 characters, at least one word); the address is a path or an address on this site (the host of `home_url()`), and not a search address (no `s` in its query). Applies at `template_redirect` (priority 1) to the site's own search page only (F3 step 1's test: the main query of a front-end request, `is_search()`), on the first page, not a feed; the typed words after the tokenizer equal a key, and then the visitor gets a 302 to the address (`wp_safe_redirect`). Nothing is drawn. It needs no index: redirects work while the index state is not `ready`. A redirected search is not counted (F5). One read of `rules` (kind 1) happens only when the setting says redirects exist.

States. Empty: "No redirects yet." Error: an address on another host: 400 `perfsearch_bad_redirect` ("Use a page on this site."); a key twice, or an address with `s=`: same code. `rules` missing: ignored. Permission: `manage_options`; the redirect itself applies to everyone, an administrator included (the tab says "Use Test a search to see the results of a word that has a redirect.").

- [ ] **v0.2** Given the rule `opening hours → /contact/`, when a logged-out visitor searches "Opening  HOURS", then the answer is a 302 to `home_url( '/contact/' )`, and a search for "opening" is not redirected.
- [ ] **v0.2** Given that rule, then page 2 of that search, an admin list search, a REST search and a secondary query are not redirected.
- [ ] **v0.2** Given the rule `x → https://example.org/`, then saving is refused with "Use a page on this site." and no rule is stored; given `x → /?s=y`, then the same.
- [ ] **v0.2** Given counts on and a redirected search, then no count row is added.
- [ ] **v0.2** Given the state `building` and that rule, then the redirect happens; given no rule, then a search page runs no statement on `rules`.

**F16 A post's language and a search's language (v0.2).** Code: `Languages`, `Indexer`, `Ranker`. Two filters, both returning a short code (lower case, letters, digits, `-` and `_`, up to 20 characters, anything else becomes empty): `perfsearch_post_language( string $language, WP_Post $post )`, read when a post is indexed and stored in `docs.lang`; and `perfsearch_query_language( string $language, WP_Query $query )`, read for a handled search. With no code for the query (the default), every post is eligible, as in v0.1. With a code, only posts whose `docs.lang` equals it or is empty are eligible; the ranking statement does this. The action `perfsearch_queue_post( int $post_id )` asks for a post to be re-indexed, for a plugin that changes a post's language without saving the post. No setting and no screen. Polylang glue (decided, issue #259): `Languages` adds two defaults at priority 5, on the two filters: `pll_get_post_language( $post_id, 'slug' )` for the post, and `pll_current_language( 'slug' )` for the search. Each does nothing when its Polylang function is missing, and a site's callback at a later priority still wins. A bulk language assignment (`set_language_in_mass()`, which fires no hook) is not caught, so the readme says to run "Build index" after one. No WPML glue until open question 6 is answered for WPML.

States: no code, nothing changes. Error: as F3. Permission: none.

- [ ] **v0.2** Given no callback on either filter, then every v0.1 box passes.
- [ ] **v0.2** Given `perfsearch_post_language` returns `fr` for V6 and `en` for V3, and the query's language is `fr`, then "hours" lists V6 and "hound" lists nothing, while V4 (no code) is listed for "leeks".
- [ ] **v0.2** Given V6's code changes to `en` and `do_action( 'perfsearch_queue_post', V6 )` runs and the queue has been worked, then a `fr` search for "hours" finds nothing.
- [ ] **v0.2** Given a code of 25 characters, then the stored `lang` is empty.

**F17 Leaving out posts with a listed custom field (v0.2).** Code: `Extractor`. The Ranking tab has "Leave out posts that have these custom fields": field names, one per line, at most 20, each of letters, digits, `_` and `-`, up to 60 characters (400 `perfsearch_bad_meta_key` otherwise). A *searchable post* (§8) from v0.2 also has, for none of the listed names, a stored value other than an empty string. Saving a change asks for a build after a confirmation (F1). The page and its url stay as they are; only search leaves it out. The readme says plugins that restrict content keep their rules in different places; the list is how the owner says which (open question 7).

- [ ] **v0.2** Given V10 with the custom field `lab_members_only` set to `1` and no list, then "quince" finds V10; given the name is listed and the build has ended, then "quince" finds nothing and V10 has no row in `docs`.
- [ ] **v0.2** Given the field holds an empty string, then V10 is indexed.
- [ ] **v0.2** Given the name `bad name!`, then saving is refused with the field marked.
- [ ] **v0.2** Given a post gets the field after the build and the queue has been worked, then it is removed from the index.

**F18 bbPress topics and replies (v0.2).** Code: `Ancestors`, `Watcher`, `Queue` (kind 3), `IndexJob`. Built after open question 8 (the type names, and how a private or hidden forum is stored). The filter `perfsearch_ancestor_types( string[] $types )` lists the *checked types*, whose default is answered by that question; a second filter, `perfsearch_parent_types`, lists the types whose status can hide others (a forum, a topic). A post of a checked type is a *searchable post* only if it is, and each parent up its `post_parent` chain (at most 5 levels) is, published with no password. *Published* for a post of a checked or parent type means a status in `perfsearch_public_statuses( string[] $statuses )` (default `publish`, plus `closed` only when bbPress is active; a closed topic is public and readable, and so are its replies); every other post keeps `publish` only. **Eligibility (decided, issue #234):** when bbPress is active, `topic` and `reply` are eligible post types although bbPress registers them with `exclude_from_search` true (so they appear in "Search in" and, like every eligible type, are searched by default); `forum` is not. The parent rule above keeps private and hidden forums out. When a post of a parent type changes status, the Watcher queues a kind 3 row (a post whose descendants must be checked); `IndexJob` adds the next 500 children (by ID above the row's `cursor_id`) as kind 1 rows, and kind 3 rows for the children of a parent type, then deletes the row when fewer than 500 come back. The same one statement at `shutdown` carries it, so a save still costs 1 statement. Replies are shown by the theme as it draws any post; we change nothing on the page.

- [ ] **v0.2** Given the lab types `lab_forum`, `lab_topic` and `lab_reply` set through the two filters, a private forum holding a published topic and a published reply, then neither has a row in `docs`; when the forum is published and the queue has been worked, then both do; when it is made private again and the queue has been worked, then neither does.
- [ ] **v0.2** Given a published forum and topic, when the topic gets a password, then its reply is removed from the index.
- [ ] **v0.2** Given a forum with 600 topics made private, then the queue works it in passes of 500 and 100 and then the kind 3 row is gone.
- [ ] **v0.2** Given no filter changes the lists, then posts of other types are checked as in v0.1.

## 9. Design

- **Components** (19, one job each; CORE excluded): `Tokenizer` (text to words), `Extractor` (a post to its four field texts; the searchable-post rule), `Indexer` (index or remove one post), `Tables` (table names, creation, emptying, sizes, the missing-table check), `State` (read and write `perfsearch_state`), `Watcher` (the hooks that note changed posts and terms, and the shutdown write), `Queue` (the queue table), `Jobs` (the job definitions on CORE C5: `BuildJob`, `IndexJob`, `CleanupJob`; and our job lock, `Jobs\Lock`), `Dictionary` (look-ups in `terms` and `trigrams`), `Typos` (distance, swaps and trigrams, as pure functions), `Ranker` (the ranking statement and the order), `Searcher` (steps 1 to 5 of F4; one result object, or a failure, for the hook, the test and the CLI), `QueryHook` (the handled-search rule, the query changes and the failure path), `SearchLog` (record, read, clear), `Admin\Screen` (the three tabs, the form post, and `assets/admin.js`; the Overview's drawing is in `Admin\Screen` too, the Settings tab's in `Admin\SettingsTab` and the Searches tab's in `Admin\SearchesTab`), `Rest` (the routes), `Status` (header, Site Health, diagnostics content), `Cli`, `Lifecycle` (activation, migrations, uninstall, privacy text).
- **CORE:** C1, C2, C3, C4, C5, C6, C8, C12, C13. C7 (safe HTTP) is not used: the plugin makes no HTTP request. CORE is built in this repo under `src/Core/` (namespace `Performant\SiteSearch\Core`) until the shared core is extracted (CORE.md, Packaging). There is no third-party library. The only script of ours is `assets/admin.js`, on our screen only (F6), at most 5 KB gzipped, using WordPress's own `wp-api-fetch`.
- **Why WordPress still runs the query.** We give WordPress the list of matching IDs and let it do the rest. That keeps every rule WordPress and other plugins apply to a query, and it means the theme needs no change.
- **Data.**

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Settings: `post_types` (null for "every eligible type", or up to 30 slugs, F6), `log` (on or off), `log_offer_dismissed` | option `perfsearch_settings` (autoload on; one array). A deliberate exception to STANDARDS §4.3 and CORE C2's default: it is read on every search request and every post save, which is what keeps a search to the one database read of F3 and a save to the one statement of §10; it stays small (§10's autoload budget) | null, off, false | yes unless "Keep" |
| Schema version | option `perfsearch_db_version` (autoload on; CORE C12) | set on activation | yes |
| Run state: `index`, `stopped_by` (§8), `docs`, `total_len`, `terms`, `terms_full`, `types`, `skip_terms` (the default-category term IDs left out, F1), `tokenizer` (the version of the F1 rules the index was built with), `build_id`, `build_requested_at`, `build_cursor`, `build_total`, `build_done`, `walk_ended_at`, `built_at`, `last_indexed_at`, `last_error` (text and time), `failed_batches` (jobs), `search_failures`, `search_logged_at` and `log_missing` (F3). Written only as §8 "Writing the state" says | option `perfsearch_state` (autoload off) | empty | yes |
| Keep on uninstall | option `perfsearch_keep_data` (autoload off) | off | yes |
| Our job lock: holder, token, heartbeat (F1) | option `perfsearch_lock` (autoload off), present only while a job of ours holds it | absent | yes; deactivation deletes it too |
| The dictionary | table `{prefix}perfsearch_terms`, cap 500,000 rows | empty | yes, always |
| Trigrams | table `{prefix}perfsearch_trigrams`: one row per trigram of each dictionary word of 4 characters or more, so at most 40 per word | empty | yes, always |
| Postings | table `{prefix}perfsearch_postings`: at most 3,000 rows per indexed post | empty | yes, always |
| Indexed posts | table `{prefix}perfsearch_docs`, cap 50,000 rows | empty | yes, always |
| The queue | table `{prefix}perfsearch_queue`: one row per waiting post or term; above 20,000 rows it is replaced by a build | empty | yes, always |
| Search counts | table `{prefix}perfsearch_log`: today and the 89 days before it, 500 texts a day, so at most 45,000 rows after the daily clean-up and 45,500 before it (F5) | empty | yes unless "Keep" |
| Job progress | CORE C5: option `perfsearch_jobs` and `perfsearch_joblock_<name>` while a run holds it (autoload off) | none | yes |
| Event log | CORE C6, 30 days, cap 1,000 | empty | yes unless "Keep" |

Tables (all InnoDB by the database's default; text columns `utf8mb4`):
- `terms`: `term_id` INT UNSIGNED auto-increment, primary key; `term` VARCHAR(40) with the binary collation `utf8mb4_bin`, unique; `len` TINYINT UNSIGNED (characters); `doc_count` INT UNSIGNED. The unique index serves whole-word and partial-word look-ups.
- `trigrams`: `gram` CHAR(3) `utf8mb4_bin`; `term_id` INT UNSIGNED; primary key (`gram`, `term_id`).
- `postings`: `term_id` INT UNSIGNED; `post_id` BIGINT UNSIGNED; `tf_title`, `tf_excerpt`, `tf_terms` TINYINT UNSIGNED; `tf_content` SMALLINT UNSIGNED; primary key (`term_id`, `post_id`) for ranking; index (`post_id`) for re-indexing and removal.
- `docs`: `post_id` BIGINT UNSIGNED, primary key (also gives the lowest and highest ID for the cap); `post_type` VARCHAR(20) (WordPress's own limit for a post type's name), so the ranking statement keeps only the types asked for (F3, F4); `len` INT UNSIGNED; `indexed` DATETIME (UTC).
- `queue`: `kind` TINYINT UNSIGNED (1 a post, 2 a term, where `object_id` is the term-taxonomy ID); `object_id` BIGINT UNSIGNED; `cursor_id` BIGINT UNSIGNED, default 0; `queued` DATETIME (UTC); primary key (`kind`, `object_id`); index (`queued`) for "oldest first" and the header's age check.
- `log`: `day` DATE (UTC); `query_hash` CHAR(32) (MD5 of `query`); `query` VARCHAR(100); `searches`, `zero` INT UNSIGNED; primary key (`day`, `query_hash`), which serves the day-range reads and the 90-day delete.

The queries a handled search runs on our tables, in order, at most one of each: read `perfsearch_state`; whole words and swapped-letter variants in `terms`; partial words in `terms`; typo candidates in `trigrams` joined to `terms`; the ranking statement; the count in `log` (only when counts are on). A *failed* search (F3) adds at most three more: the `Tables::missing()` check, one write of `perfsearch_state`, and the event-log entry (at most one an hour); a successful search after failures adds the one write that resets `search_failures`.

- **REST**, under `performant-search/v1`. Every route needs `manage_options` and the REST nonce; there is no public route. Errors use CORE C4's shape.

| Method and path | Who | Does | Refuses with |
| --- | --- | --- | --- |
| `GET /status` | admin | the state, counters, build progress and the status header | — |
| `POST /build` | admin | asks for a build (F1); a running `IndexJob` or `CleanupJob` ends before its next batch, and the build's first batch empties the index | 409 `perfsearch_busy` when a build is running and has not stalled (F1) |
| `POST /update` | admin | starts `IndexJob` | 409 `perfsearch_busy` when a build is running; 200 when the queue is empty or `IndexJob` is already running |
| `POST /jobs/cancel` | admin | sets `stopped`/`cancel`; the build, in the background or the CLI, stops before its next batch (F1) | 200 even when none runs |
| `GET /test?q=` | admin | F6's "Test a search" | 400 `perfsearch_no_words`; 409 `perfsearch_not_ready`; 500 `perfsearch_search_failed` with the database error (F4) |
| `POST /settings` | admin | the Settings tab and the counts offer; a changed "Search in" starts (or restarts) a build | 400 with the field: `perfsearch_no_types`, `perfsearch_too_many_types`, `perfsearch_bad_type` (F6) |
| `POST /log/clear` | admin | empties the counts table | — |

- **Hooks for developers** (public API, STANDARDS N7). Filters: `perfsearch_capability`; `perfsearch_max_posts`, `perfsearch_max_terms`, `perfsearch_max_results`, `perfsearch_log_daily_cap`; `perfsearch_index_post( bool $index, WP_Post $post )` (may refuse a searchable post, never admit one that is not); `perfsearch_post_fields( array $fields, WP_Post $post )` (the four strings; this is how a custom field's text, or nothing at all for a field, gets into the index); `perfsearch_ancestor_types( string[] $types )`, `perfsearch_parent_types( string[] $types )` and `perfsearch_public_statuses( string[] $statuses )` (F18); `perfsearch_handle_query( bool $handle, WP_Query $query )`; `perfsearch_results( int[] $ids, string $query )`. Action: `perfsearch_index_built( int $posts )`.
- **Admin UI.** One submenu, Settings → Site Search (STANDARDS N2). No dashboard widget, no admin-bar item, no notice outside our screen, no column on the Posts screen.
- **Component → flows map.**

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Tokenizer.php`, `src/Extractor.php`, `src/Indexer.php` | F1, F2, F4 | administrator, editor (saving a post) |
| `src/Tables.php`, `src/State.php` | F1, F6, §14 | administrator |
| `src/Watcher.php`, `src/Queue.php` | F2 | editor, author (saving, trashing, deleting posts and terms) |
| `src/Jobs/*` | F1, F2 | administrator |
| `src/Dictionary.php`, `src/Typos.php`, `src/Ranker.php`, `src/Searcher.php` | F4, F3, F6 (Test a search), F7 | logged-out visitor, administrator |
| `src/QueryHook.php` | F3, F5 | logged-out visitor, subscriber, administrator |
| `src/SearchLog.php` | F5 | logged-out visitor, administrator |
| `src/Admin/Screen.php`, `assets/admin.js`, `src/Status.php` | F6, F5, F1, F3 (the failure lines) | administrator, subscriber (refused) |
| `src/Rest.php` | F1, F2, F5, F6 | administrator, subscriber and logged-out (refused) |
| `src/Cli.php` | F7 | shell user |
| `src/Lifecycle.php` | §14 | administrator, network administrator |

**v0.2 design.** Nothing above is changed; this adds to it.
- **Components, 11 more (30 in all; CORE excluded):** `QueryParser` (typed text to words, required, excluded, phrases and OR; pure), `Pairs` (the pair hashes of a post's words, writing and removing `pairs` rows, checking a phrase), `Weights` (read and validate the weights, the recency factor), `CommentText` (the text of a post's approved comments), `Renderer` (draws the listed shortcodes and blocks safely), `Rules` (the `rules` table: synonym groups and redirects, validation), `Redirector` (the `template_redirect` hook), `Languages` (the two language filters, Polylang's defaults for them, and the stored code), `Ancestors` (the parent-chain rule, F18), `Admin\RankingTab` (F9, F10, F11, F17) and `Admin\RulesTab` (F14, F15). The tabs are drawn by the server and saved by ordinary form posts; `assets/admin.js` does not change and no new script is added.
- **CORE:** the same list as v0.1. No library, no HTTP.
- **Settings added to `perfsearch_settings`:** `weights` (five numbers), `type_weights` (only values other than 1), `recency` (`off`, `mild`, `strong`), `comments` (bool), `render` (up to 20 names), `skip_meta` (up to 20 names), `synonyms` and `redirects` (bool flags, true when a rule of that kind exists). The state gains `rules_missing`. Uninstall: `perfsearch_settings` and the state are removed as before; the two new tables are removed always.
- **Tables added** (InnoDB, `utf8mb4`): `pairs`: `pair` INT UNSIGNED (the CRC32), `post_id` BIGINT UNSIGNED; primary key (`pair`, `post_id`); index (`post_id`) for removal; at most 3,000 rows a post; removed on uninstall always. `rules`: `kind` TINYINT UNSIGNED (1 a redirect, 2 a synonym, 3 a synonym group as the owner wrote it, for the Rules tab only; search never reads it); `rule_key` VARCHAR(100) `utf8mb4_bin` (the typed words of a redirect, or the word of a synonym); `rule_value` VARCHAR(2048) (the address, or the other words of the groups separated by spaces); primary key (`kind`, `rule_key`); at most 50 redirects and 1,000 synonym rows; removed on uninstall unless "Keep" (it is the owner's own writing, like the settings). Columns added: `docs.posted`, `docs.lang`, `postings.tf_comments`; queue `kind` 3 (a post whose descendants are to be checked).
- **REST, added.** `POST /ranking` (admin): F9, F10, F11 and F17's settings; refuses with 400 `perfsearch_bad_weight`, `perfsearch_no_weight`, `perfsearch_bad_type`, `perfsearch_bad_meta_key`, `perfsearch_too_many_names` (more than 20 names); a change to `comments`, `render` or `skip_meta` starts (or restarts) a build. `POST /rules` (admin): F14 and F15; refuses with 400 `perfsearch_bad_synonym`, `perfsearch_bad_redirect`. `GET /test` also returns the required and left-out words, the phrases and the kind "synonym". No public route.
- **Hooks added.** Filters: `perfsearch_post_language`, `perfsearch_query_language` (F16), `perfsearch_ancestor_types`, `perfsearch_parent_types`, `perfsearch_public_statuses` (F18). Action: `perfsearch_queue_post( int $post_id )` (F16).
- **Status header, added** (amber, above the green line): `rules_missing` is set: "The synonyms and redirects table was missing, so they paused. It has been created again; the earlier ones are lost. Search was not affected." (shown once, as the counts line is).
- **Admin UI.** Still one submenu; two tabs added, Ranking and Rules.

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/QueryParser.php`, `src/Pairs.php` | F8 | logged-out visitor, administrator |
| `src/Weights.php`, `src/Admin/RankingTab.php` | F9, F10, F11, F17 | administrator |
| `src/CommentText.php` | F10 | editor, commenter (saving a comment), administrator |
| `src/Renderer.php` | F11 | administrator |
| `src/Rules.php`, `src/Admin/RulesTab.php` | F14, F15 | administrator |
| `src/Redirector.php` | F15 | logged-out visitor |
| `src/Languages.php` | F16 | logged-out visitor, administrator |
| `src/Ancestors.php` | F18 | editor, administrator |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page that is not a search (active vs inactive) | +0 queries, and no script, style or markup of ours (PR gate); time judged nightly | QUALITY.md §5, and the org pain suite's front-end check |
| A handled search (the request where the product does its job) | at most 6 queries on our tables, 5 with counts off; WordPress's own query runs with `post__in` and no `LIKE`; no script, style or markup of ours (PR gate, small fixture). Nightly on the large fixture (10,000 posts, 2,000 products): our part, from the typed text to the list of IDs, under 100 ms at the median of 50 runs of five fixed searches (one word, three words, a typo, a partial word, a common word); the page's total time is recorded beside the same page with the plugin inactive, as a trend | a test on that request with the perf mu-plugin's per-caller query count; the nightly harness |
| A search while the state is not `ready` | 1 query of ours (the state read) | the same test |
| A failed search (F3) | at most 8 queries of ours: the up to 5 that ran before the failure, `Tables::missing()`, one state write and at most one event-log entry an hour (judged from the state's `search_logged_at`, already read); WordPress's own search then runs as without the plugin | `QueryHookTest` with the lab's failing statement |
| Saving a post | 1 statement of ours, the queue insert at shutdown; no indexing, no HTTP request; starting the job is CORE C5's own cost | a test on the save request |
| Indexing one post (a re-index of a post with 300 different words, none new to the dictionary) | at most 12 statements of ours, the transaction's two included | `IndexerTest` with the query count |
| `BuildJob`, `IndexJob` | 100 posts or 20 seconds a batch; `CleanupJob` 1,000 count rows or 500 words a batch | job runner test |
| The index's size | rows and megabytes of each table on the large fixture, recorded nightly and before a release; the caps of §9 hold | the nightly run reads the table statistics |
| Our screen | 12 queries of ours or fewer on any tab; `assets/admin.js` at most 5 KB gzipped; under 300 ms (nightly) | large fixture; the build's asset-size check |
| Autoloaded options | the two autoloaded values together under 1,500 bytes with 30 post types listed | autoload test (STANDARDS §4.3) |

**v0.2 budget** (adds to the table above; where it differs for the cases named, it replaces that line for them).

| Context | Budget | How measured |
| --- | --- | --- |
| A handled search | the same 6 queries on our tables (5 with counts off) with phrases, `+`, `-`, `OR`, weights and languages (all inside the ranking statement); 7 (6) when synonym groups exist (one read of `rules`); no script, style or markup of ours | the v0.1 test on that request |
| A search page where redirects exist | 1 query of ours (the `rules` read), then the redirect; with no redirect rule, 0 | `RedirectorTest` |
| Any other front-end page | +0 queries and no markup, as v0.1 (the `Redirector` hook returns at once when the page is not a search) | the front-end check |
| Saving a post or a comment | 1 statement of ours at shutdown, as v0.1 (a status change of a post of a parent type adds a kind 3 row to that same statement) | a test on the save request |
| Indexing one post (300 different words, none new) | at most 14 statements of ours (v0.1's 12 and the delete and the insert of `pairs`) | `IndexerTest` |
| Drawing listed shortcodes and blocks | background only; at most 20 draws and 50,000 characters each a post; none once the batch's 20 seconds are used | `RendererTest` |
| The index's size | `pairs` adds at most 3,000 rows a post (0 rows when phrase search is off); its rows and megabytes, and the whole index's, are measured on the §10 corpus in milestone 7 (open question 9) | the nightly run |
| Autoloaded options | the two autoloaded values together under 2,000 bytes with 30 post types listed and 30 type weights, each slug up to 12 characters (replaces the 1,500 of v0.1 for the v0.2 settings) | autoload test |
| Our screen | 12 queries of ours or fewer on any of the five tabs; `assets/admin.js` unchanged | as v0.1 |

**Measured index size (2026-12-24, WordPress 7.2, MariaDB 10.11.20).** Not the factory's large fixture, which is not in this repository or the factory checkout: 10,002 published posts (10,000 generated, plus the two default posts) with 200 words of synthetic body text each, drawn from an 8,000-word vocabulary with a Zipf-like skew (seeded, so repeatable). No products: WooCommerce is not installed on the dev stack. `wp performant-search build` finished in 49 seconds (the event log's build entry) and `status` reported `state` `ready`, `posts` 10002, `words` 18057, `queue` 0, `size_mb` 188.31. Rows are exact counts; megabytes are the database's table statistics (bytes ÷ 1,048,576):

| Table | Rows | MB |
| --- | --- | --- |
| `docs` | 10,002 | 0.45 |
| `terms` | 18,057 | 1.98 |
| `trigrams` | 80,842 | 4.52 |
| `postings` | 1,812,824 | 181.31 |
| `queue` | 0 | 0.03 |
| `log` | 0 | 0.02 |

The caps of §9 hold: 50,000 posts (10,002 indexed), 500,000 words (18,057), 3,000 different words a post (at most 200 here). Postings are about 181 a post at 200 words, so the size of `postings` grows roughly with the words in each post; a fixture of long posts is needed to test the 3,000-word cap and to size a large site. The release gate's run on the factory large fixture (QUALITY §4) replaces these figures when it is available.

**Measured index size, v0.2 (2026-12-27, WordPress 7.2, MariaDB 10.11.20).** The same corpus, now from a committed, seeded generator: `bin/dev wp eval-file tests/perf/corpus.php` makes 10,000 published posts of 200 words (seed 20261224; two runs give the same text) on a site that has only the default content, 10,002 posts in all. `wp performant-search build` finished in 45 seconds (the event log's build entry) and `status` reported `state` `ready`, `posts` 10002, `words` 18106, `queue` 0, `size_mb` 298.63. Rows are exact counts; megabytes are the database's table statistics (data plus index bytes ÷ 1,048,576):

| Table | Rows | MB |
| --- | --- | --- |
| `docs` | 10,002 | 0.47 |
| `terms` | 18,106 | 1.97 |
| `trigrams` | 99,781 | 5.52 |
| `postings` | 1,358,000 | 123.25 |
| `pairs` | 1,963,308 | 167.36 |
| `queue` | 0 | 0.03 |
| `log` | 0 | 0.02 |
| `rules` | 0 | 0.02 |

`pairs` is 136% of the size of `postings` (167.36 ÷ 123.25), over the 60% line of §15 item 9. The figures differ from v0.1's because the corpus text is not the same draw (the v0.1 generator was not committed).

## 11. Compatibility

- Versions: the `PRODUCTION_PROFILE.md` floors and matrix.
- **Themes:** the results page is tested on the newest default block theme of the matrix's WordPress, Twenty Twenty-Five on WordPress 7.2 (its search template shows the main query through a Query Loop block) and on Twenty Twenty-One, a classic theme (`search.php`). We ship no template, so a theme's or a builder's own search-results template is used as it is.
- Runs alongside the factory conflict set. With Elementor active, the theme's results page still lists our results. With LiteSpeed Cache's page cache on, a cached results page is as fresh as the cache allows; we do nothing to it. A second plugin that also replaces the site's search (Relevanssi, Ivory Search) would act on the same query: the readme says to run one of them.
- **WooCommerce:** products are indexed as content (name, short description, description, product categories and tags; not attributes, whose `pa_` taxonomies the `terms` field skips, F1), simple and variable alike; variations are not separate results. Products hidden from search are left out (F1). A product search (`post_type=product`) is a handled search and keeps WooCommerce's own ordering choices and its classic or block results template (F3). SKU and attribute search are later. The plugin reads no orders and adds nothing to the cart or checkout, so HPOS and the cart and checkout blocks are unaffected; CORE C1 declares compatibility with both when WooCommerce is active. Settings stay under `manage_options`: they are site settings, not store data.
- Multisite: supported, each site with its own tables, settings and index. A new site gets its tables and a build on `wp_initialize_site`, and loses them on `wp_uninitialize_site`. For a site that existed before network activation, `Lifecycle` creates the tables and starts the build the first time our screen is opened or a WP-CLI command of ours runs there; until then `perfsearch_db_version` is not set there, so `Watcher`, `QueryHook` and the jobs do nothing on that site (F2) and WordPress's own search answers.
- Multilingual plugins, membership plugins and bbPress: not tested in v0.1 (§4). Text in languages written without spaces is found poorly (§7).
- Editors: nothing in the block or classic editor. No block, shortcode or widget in v0.1; WordPress's own Search block and search form are used as they are.

**v0.2.** WooCommerce: SKU, attributes and variations are read as F13 says, after open question 5; products hidden from search stay out. bbPress, WPML, Polylang and membership plugins: v0.2 ships the mechanisms (F16, F17, F18) and tests them with the lab's own types and fields; the readme names a plugin as supported only after the open question for it (6, 7, 8) is answered and a test with that plugin passes. Multisite: the two new tables and the new columns are made per site like the others (§14).

## 12. Tests that prove it

**The site-search lab.** No network is needed, and the outbound-request logger asserts that none is used. A dev-only mu-plugin registers two post types (`lab_recipe`, viewable and searchable; `lab_note`, viewable with `exclude_from_search` true), and, to force database errors, can drop one of our tables or make every statement of ours that matches a given pattern fail (for example the ranking statement, inserts into `postings`, or the counts statement) until it is told to stop; it can also end a job's request with a fatal error after a given number of batches, and move the time our code reads forward (for the lock's 5 minutes and the stall's 10). The product fixture `tests/fixtures/search` first deletes every post, page and attachment the site already has (a fresh WordPress's "Hello world!" and "Sample Page" included), then creates the posts below in this order, so their IDs rise with the row number, and the criteria name them by that number ("post 1", "page 3"); each post has only the default category; every content ends with the sentence "More on the blog." WooCommerce cases run on a separate test site, never mixed with the search fixture's counts: the factory small fixture's products plus one "Bread knife" product and one hidden product. The large runs use the factory large fixture.

| # | Type | Title | Content (before the closing sentence) | Tag |
| --- | --- | --- | --- | --- |
| 1 | post | Sourdough bread for beginners | A slow recipe for sourdough bread with flour, water and salt. | Baking |
| 2 | post | Banana bread | A quick recipe with ripe bananas. | Baking |
| 3 | page | About the bakery | We bake sourdough every morning. | |
| 4 | post | Gardening in spring | Plant tomatoes after the last frost. | |
| 5 | post | Tomato soup | A recipe for soup, with bread on the side. | |
| 6 | post | Winter soup | Carrots, leeks and potatoes. | |
| 7 | page | Contact | Call the bakery or write to us. | |
| 8 | post | Café opening hours | The café opens at eight. | |
| 9 | post | Compost for beginners | Leaves, peelings and patience. | |
| 10 | post | Autumn planting | Garlic and onions go in before winter. | |
| 11 | `lab_recipe` | Flatbread | Flour, water, salt and a hot pan. | |
| 12 | post | Newsletter | Every month, news from the bakery and the garden. | |
| 13 | post, draft | Secret sourdough starter | Feed the starter daily. | |
| 14 | post, with a password | Sourdough for members | Members only. | |
| 15 | post, private | Sourdough staff rota | Who bakes when. | |
| 16 | `lab_note` | Sourdough notes | Notes. | |
| 17 | post, in the trash | Old sourdough post | Gone. | |

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| P1, Must never 2 | PHPUnit `QueryHookTest`; Playwright `results.spec`; large fixture nightly | no `LIKE` on the posts table and at most 6 queries of ours in a handled search; the §10 times |
| P2 | Playwright `settings.spec`, `fresh-install.spec`; the org pain suite | "Search in" works with no licence code in the build; nothing asks for an account, a key or a card |
| P3, F4 | PHPUnit `TyposTest`, `DictionaryTest`, `RankerTest`, `SearcherTest` | every F4 criterion; the distance, swaps and trigram functions on fixed inputs |
| P4, Must never 7 | PHPUnit `IndexerTest`; large fixture nightly | the caps hold (3,000 words a post, the post and word caps by filter); sizes are recorded |
| P5, F6 | Playwright `screen.spec`, `a11y.spec`; PHPUnit `StatusTest` | every line of the status-header table; "Test a search" explains a typo match; axe-core clean |
| P6, Must never 6, F5 | PHPUnit `SearchLogTest`; Playwright `counts.spec` | every F5 criterion; the table's columns are exactly those of §9 |
| P7, Must never 3, F3 | Playwright `results.spec` on the block theme and the classic theme | the theme's template draws the results; no markup, script or style of ours in the page |
| Must never 1 | the org pain suite's `no-outbound.spec`; the outbound logger in every suite | no outbound request on activation, build, search, save, any tab or any CLI command, the declared cron loopback of §13 excepted |
| Must never 4 | PHPUnit `ExtractorTest`; Playwright `visibility.spec` | posts 13 to 17 and a hidden product are never in the index or in results, for a visitor and for an administrator; the F2 trash and password criteria |
| F1 lock and stall | PHPUnit `LockTest`, `BuildJobTest`, `CliTest` | the F1 lock, stall and catch-up criteria and the F7 cancel criterion: one winner for a free lock, takeover of an expired one, a killed build resumed, the stalled line, no lost wake-up |
| State writes | PHPUnit `StateTest` | two writers changing different keys at once both land; a batch-end write after a search set `stopped` leaves it `stopped`; a search failure during `building` leaves it `building` |
| Must never 5, F3 failure path | PHPUnit `QueryHookTest`, `SearcherTest`; Playwright `failure.spec` | while `building` or `stopped`, no query of ours on the index tables and WordPress answers; every F3 failure criterion: a dropped table and a failing statement each give WordPress's own results, never an empty page or a printed database error; the state, `stopped_by`, `search_failures`, the event log and the header are as stated |
| Must never 8 | PHPUnit `QueryHookTest` | admin, REST and secondary queries are not handled; the opt-in filter handles one |
| F1 | PHPUnit `TokenizerTest`, `ExtractorTest`, `IndexerTest`, `BuildJobTest` | every F1 criterion |
| F2 | PHPUnit `WatcherTest`, `QueueTest`, `IndexJobTest`, `CleanupJobTest` | every F2 criterion; the job on Action Scheduler and on plain WP-Cron |
| F7 | PHPUnit `CliTest` | the commands' output and exit codes |
| §11 | Playwright `woocommerce.spec`; the multisite suite | the WooCommerce criteria of F1 and F3; a new site, an older site, and uninstall on a network |
| §14 | upgrade and uninstall suites (CORE C12, C14) | the leftover scan is empty after uninstall: no table, option or scheduled job |

Edge cases to test, each with its expected result: a search of one character ("a": not handled); a search of only punctuation (not handled); a word of 60 characters (cut to 40 in the index and in the query, so it still matches); a query word with a digit and a typo ("iphone15x": no typo matching, whole and partial words only); a post with an empty title and empty content (indexed with length 0 and no postings, never a result); two posts with identical text (both listed, the higher ID first); a post saved twice in one request (one queue row); a term with 1,200 posts renamed (three passes of 500, 500 and 200 posts, then the term row is gone); a search while `IndexJob` is running (answered from the index as it is); the build cancelled and started again (starts from empty, ends `ready`); a site with 0 searchable posts (state `ready`, every search finds nothing); Cyrillic text ("Привет мир" gives the words `привет`, `мир`, and "привт" finds the post by one typo); a `post__in` set by another plugin (only IDs in both lists are returned).

**v0.2 tests.** *The v0.2 lab* adds to the mu-plugin: the shortcodes `perf_lab_note` (draws "Saffron note"), `perf_lab_members` (draws "Garnet" only for a logged-in user), `perf_lab_http` (makes an HTTP request) and `perf_lab_boom` (throws); the post types `lab_forum` (hierarchical), `lab_topic` and `lab_reply`; and a way to date a post. Its fixture, `tests/fixtures/search-v2`, is loaded on its own on a freshly emptied site, never together with the fixture above, so the v0.1 counts hold. Posts are numbered V1 and up; each has only the default category.

| # | Type | Title | Content (before the closing sentence "More on the blog.") | Other |
| --- | --- | --- | --- | --- |
| V1 | post | Red fox | A red fox crossed the road. | |
| V2 | post | Fox red | A fox with a red scarf. | |
| V3 | post | Hound | The old hound sleeps by the fire. | |
| V4 | post | Garden notes | Plant leeks in spring. Leeks like rich soil. | |
| V5 | post | Leeks | A short note. | |
| V6 | page | Opening hours | We open at nine. | |
| V7 | post | Quail eggs | Boil for four minutes. | approved comment "Delicious with saffron" by "Zed" (zed@example.com); a pending, a spam and a trashed comment; a pingback |
| V8 | post | Shortcode post | `[perf_lab_note] [perf_lab_members]x[/perf_lab_members] [perf_lab_http] [perf_lab_boom]` | |
| V9 | post | 日本語のパン | 毎朝パンを焼きます。 | |
| V10 | post | Pantry | Quince jam. | custom field `lab_members_only` = `1` |
| V11 | post | Pepper notes | Pepper, salt and oil. | dated 3 years before the run |
| V12 | post | Pepper notes | Pepper, salt and oil. | dated today |
| V13 | page | Pepper notes | Pepper, salt and oil. | dated today |
| V14 | post | Automobile care | Wash the automobile. | |

(The F10 and F11 boxes use V7 and V8 on runs that switch the setting on; F9 uses V11 to V13; F14 uses V14.)

| Flow | Test (type, file) | Passes when |
| --- | --- | --- |
| F8 | PHPUnit `QueryParserTest`, `PairsTest`, `SearcherTest`, `QueryHookTest`; Playwright `operators.spec` | every F8 box; the parser on fixed inputs, including unmatched quotes, curly quotes, `+` and `-` inside a word, `OR` in lower case (a word) |
| F9 | PHPUnit `WeightsTest`, `RankerTest`; Playwright `ranking-settings.spec` | every F9 box; the recency factor on fixed ages; refused values |
| F10 | PHPUnit `CommentTextTest`, `WatcherTest`, `IndexerTest` | every F10 box; no author name or email in `postings` or `terms` |
| F11 | PHPUnit `RendererTest`; the org suite's `no-outbound.spec` | every F11 box; no outbound request during a render |
| F12 | PHPUnit `TokenizerTest`, `SearcherTest` | every F12 box; the v0.1 tokenizer box unchanged |
| F13 | Playwright `woocommerce.spec` (the WooCommerce site) | every F13 box |
| F14, F15 | PHPUnit `RulesTest`, `RedirectorTest`, `SearcherTest`; Playwright `rules.spec` | every F14 and F15 box; refused rules; the redirect is a 302 for the site's own search page only |
| F16, F17, F18 | PHPUnit `LanguagesTest`, `ExtractorTest`, `AncestorsTest`, `IndexJobTest` | every box of the three |
| Schema 2 | upgrade suite (CORE C12); multisite suite | a database made by the v0.1 build is upgraded, the build runs, and every v0.1 box passes; the new tables are made and dropped per site; a dropped `pairs` stops search and a dropped `rules` only pauses its rules |
| §10 v0.2 | the front-end check; `IndexerTest`; the nightly run | the v0.2 budget rows |
| Must never 4 and 8, v0.2 | PHPUnit `ExtractorTest`, `QueryHookTest`; Playwright `visibility.spec` | comments that are not approved, listed custom fields, private forums and drawn text for a logged-in user are never in the index or results; a redirect never applies to an admin, REST or secondary search |

Edge cases to test, v0.2: a phrase with a word that is not in the dictionary (nothing found); a phrase of 10 words (the first 8 words are used); a quote inside a word (`don"t`: ignored); `OR` as the first item (a word, not the operator); a post with a comment and no other text (indexed through the comments field only when the setting is on); a redirect rule whose key is a common word; a synonym group with a word that is not in the dictionary (ignored); a post with a language code and a search with none (eligible); a forum whose status changes twice before the queue is worked (one kind 3 row).

## 13. Privacy, security and outside connections

- **Outside connections: none.** The plugin makes no HTTP request, loads nothing from another host in any browser, and has no setting that could change that. The readme's "External services" section says "None". Nothing is ever sent to us. No account, no card, no email address asked for.
- **The one request the tests allow.** CORE C5 runs our jobs on Action Scheduler or WordPress's own cron, which may make WordPress's usual loopback request to the site itself (`wp-cron.php`, or Action Scheduler's own async request) to start a job. That request is WordPress's, goes nowhere but the same site, carries no data of ours, and is declared as an allowed loopback in `no-outbound.spec` (QUALITY §3); any other request fails the test.
- **What is stored:** the index holds words from published posts that any visitor can already read, on the site's own database. The search counts, when the owner has switched them on, hold what visitors typed (as words) and how often per day: no IP address, user, cookie, session or time of day, so a row cannot be tied to a person and no exporter or eraser is registered. A typed text that looks like an email address or a phone number is not recorded (F5). Rows are deleted after 90 days, and "Clear counts" deletes them at once. `Lifecycle` registers privacy-policy text (CORE C13) that says this, for owners who switch the counts on.
- **What a failure records.** A failed search or batch (F1 to F3) is recorded in the event log (CORE C6) and as `last_error` with the database's error text only: never the visitor's search text, a user or an address. Database errors can quote the values that failed ("Duplicate entry '…'", "near '…'"), and those values can be a visitor's words, so before the text is stored anywhere every part between single, double or back quotes is replaced by `'…'`, and the text is cut to 300 characters. A quoted table name is lost too, so `Tables::missing()` names a missing table separately, in the event's `object`; the error's own wording ("doesn't exist", "Duplicate entry") stays, so the owner can still see what kind of failure it was. The event log follows C6's 30 days and 1,000 rows, and Copy diagnostics shows the last error (F6).
- **Content that other plugins hide.** A post that is published and has no password is indexed, even if a membership plugin restricts who may open it. Its title can then appear in results, as it can with WordPress's own search. The readme says so, and the filter `perfsearch_index_post` leaves such posts out.
- **Security beyond STANDARDS §3:** there is no public route and no front-end input of ours; the typed search text reaches our SQL only as tokenized words through `$wpdb->prepare()`. The typed text is cut to its first 8 words of at most 40 characters before any look-up, so a long or hostile query costs no more than a normal one. "Test a search" and the CLI escape every title they print.

**v0.2.** Still no outside connection and no new personal data. Comment text is public text the site already shows; the commenter's name, email address and address are never read (F10). Pair hashes and `lang` are derived from published text. Redirect and synonym rules are the owner's own writing and hold no visitor data; a redirect goes only to this site (F15). Third-party code that draws a listed shortcode runs with no user and with every HTTP request refused (F11), so Must never 1 holds for it too. The privacy-policy text of C13 does not change. Security beyond v0.1: every new setting is saved only by `manage_options` with the REST nonce, escaped on output; redirect addresses go through `wp_safe_redirect`; the typed text is still cut to 8 words before any look-up, and the new operators add at most 4 left-out words and 3 phrases.

## 14. Install, upgrade, deactivate, uninstall

- **Activate:** creates and verifies the six tables, sets `perfsearch_db_version`, and asks for a build (F1), whose first batch empties the four index tables and the queue (after a deactivation they may be out of date). Makes no request and shows no notice. If a table cannot be created the state is `stopped` with `stopped_by` `table_missing`, and the header's first red line says why.
- **Upgrade:** versioned, idempotent migrations keyed on `perfsearch_db_version` (CORE C12); v0.1 is the first version. A release that changes the tokenizer or the stored fields raises the `tokenizer` number, and the migration starts a build.
- **Deactivate:** stops the jobs and deletes `perfsearch_lock`. Keeps every other table and option. WordPress's own search answers again at once.
- **Uninstall:** drops the six tables and deletes every option and scheduled job. With "Keep settings and search counts" ticked, the settings option, the counts table and the event log stay; the index is always removed, because it is rebuilt from the posts on the next activation.
- **Multisite:** as §11; uninstall walks the sites 100 at a time.

**v0.2.** *Upgrade (Schema 2):* migration 2 (CORE C12, idempotent) adds the three columns and the two tables, sets `tokenizer` to 2 and asks for a build (F1); until it ends WordPress's own search answers. *Activate:* creates eight tables. *Deactivate:* as v0.1. *Uninstall:* drops the eight tables (`rules` stays with "Keep", as `log`) and deletes the new settings with the others; `uninstall.php` gets the two names. *Multisite:* the migration and the new tables run per site, as in §11.

## 15. Open questions

1. **The index's real size. Answered.** Rows and megabytes of each table are recorded in §10 (2026-12-24, on a synthetic 10,000-post corpus of 200-word posts; the factory's large fixture was not available to the developer). The caps of §9 hold on that corpus; the release gate's large-fixture run is still the figure of record.
2. **WooCommerce's stored value for "hidden from search". Answered.** In WooCommerce 11.4.1 (the latest stable tag, read on GitHub on 2026-12-24; the dev stack could not install WooCommerce, so the dev stack's copy was not read), `WC_Product_Data_Store_CPT::update_visibility()` (`plugins/woocommerce/includes/data-stores/class-wc-product-data-store-cpt.php`, called from `create()` and `update()`) writes the terms: catalog visibility "Hidden" stores the `product_visibility` terms `exclude-from-search` and `exclude-from-catalog`, "Shop only" (`catalog`) stores `exclude-from-search`, and "Search results only" stores `exclude-from-catalog`. The §8 rule stands; WooCommerce's source, not the third-party page of §16, is the authority.
3. **WooCommerce's `orderby` on a product search. Answered.** In `WC_Query` (`includes/class-wc-query.php`) `pre_get_posts()` is hooked on `pre_get_posts` at the default priority 10, so it runs before our 100. For a search (`?s=…&post_type=product`) it only adds a `NOT IN` `tax_query` on the `exclude-from-search` term and leaves `orderby` alone, and `product_query()` (which calls `get_catalog_ordering_args()`) runs for the shop page, product archives and taxonomies, where a search with no `orderby` gets `relevance` (`has_positive_search_terms()`), which §8 F3 already turns into `post__in`. A shopper's choice such as `price` is kept: WooCommerce orders by it in `posts_clauses`. The priority of 100 and the F3 rule stand. (Read on WooCommerce's trunk, 2026-12-20; the dev image's copy could not be installed in that session.)
4. **The default block theme used in tests. Answered.** Twenty Twenty-Five (`twentytwentyfive`, version 1.6), the newest default block theme in the dev image's "most-common" WordPress, read with `wp theme list` on WordPress 7.2 (2026-12-20). §11 names it.

**For v0.2** (open until answered; each is answered before the flow it names is built):

5. **How WooCommerce exposes a product's SKU, its variations' SKUs and its attributes (taxonomy and custom). Answered.** Read from WooCommerce 11.4.1 (the latest stable release, published 2026-12-17, tag object `1a45846`; read on GitHub 2026-12-27). Files: `plugins/woocommerce/includes/data-stores/class-wc-product-data-store-cpt.php` (`WC_Product_Data_Store_CPT`, "product data store" below), `class-wc-product-variation-data-store-cpt.php` (`WC_Product_Variation_Data_Store_CPT`), `class-wc-product-variable-data-store-cpt.php`, `includes/class-wc-product-attribute.php`, and the classes they call: `includes/abstracts/abstract-wc-product.php`, `includes/abstracts/abstract-wc-data.php`, `includes/class-wc-product-variation.php`, `includes/data-stores/class-wc-data-store-wp.php`, `includes/wc-attribute-functions.php`, `php-stubs/wc-constants.php`. Save paths and the variation attribute value (read 2026-12-27): `plugins/woocommerce/includes/admin/meta-boxes/class-wc-meta-box-product-data.php`, `admin/meta-boxes/views/html-variation-admin.php`, `includes/class-wc-ajax.php`, `includes/rest-api/Controllers/Version3/` (`class-wc-rest-crud-controller.php`, `class-wc-rest-controller.php`, `class-wc-rest-products-controller.php`, `class-wc-rest-product-variations-controller.php`) and `includes/rest-api/Controllers/Version2/` (`class-wc-rest-products-v2-controller.php`, `class-wc-rest-product-variations-v2-controller.php`). The answers were checked against these files, not against the dev stack.
   (1) **SKU.** A product's SKU is the post meta `_sku` on the product's own post. The product data store maps it to the `sku` prop in `read_product_data()` (line 470) and writes it in `update_post_meta()` (line 769) through `update_or_delete_post_meta()` (line 747). The same value is copied to `wc_product_meta_lookup.sku` by `update_lookup_table()` (`class-wc-data-store-wp.php`, line 660), called from `handle_updated_props()` (line 1005) only when a CRUD save changes `sku`; a direct meta write leaves that column stale. `WC_Product::get_sku()` (`abstract-wc-product.php`, line 298) returns the prop; in the `view` context `get_prop()` (`abstract-wc-data.php`, line 962) runs a filter (`woocommerce_product_get_sku`). So reading `_sku` directly equals `get_sku('edit')` and equals `get_sku('view')` unless a site filter changes it. **A variation is the exception:** `WC_Product_Variation::get_sku()` (`class-wc-product-variation.php`, line 221) returns the parent's SKU when the variation's own is empty. The variation's SKU must be read from its own `_sku` meta, where empty means none.
   (2) **Variations.** A variation is a post of type `product_variation` with `post_parent` set to the variable product's ID (`create()`, `class-wc-product-variation-data-store-cpt.php`, line 117, `wp_insert_post()` at line 163). Its status is the product status, `publish` by default; `private`, `draft` and `trash` also occur. Its SKU is in its own `_sku` meta. Its attributes are post meta `attribute_<key>` on the variation (`update_attributes()`, line 622), holding the variation's value for that attribute as WooCommerce passes it in. Its `post_excerpt` is the attribute summary, not the SKU (`update()`, line 192). A taxonomy attribute's value on a variation is the term slug. The admin form offers the terms as options whose value is `$option->slug` (`html-variation-admin.php`, line 43); `prepare_set_attributes()` (`class-wc-meta-box-product-data.php`, line 298) passes a taxonomy value through `sanitize_title()` (line 314) and stores it under the attribute key (line 319). The REST variations controller looks the term up by name and stores `$term->slug` (`class-wc-rest-product-variations-controller.php`, line 435), or `sanitize_title()` of the value when no term matches (line 437). The variation store writes each value as post meta `attribute_<key>`, where the key is the attribute's `sanitize_title()` name (so `attribute_pa_<slug>` for a taxonomy attribute), in `update_attributes()` (`class-wc-product-variation-data-store-cpt.php`, line 632), which runs only when the attributes changed or on create (line 625).
   (3) **Attributes.** The parent product's `_product_attributes` meta is an array keyed by attribute key, each entry holding `name`, `value`, `position`, `is_visible`, `is_variation` and `is_taxonomy` (written by the product data store's `update_attributes()`, line 1143, read back by `read_attributes()`, line 630). **Taxonomy attributes** (`is_taxonomy` = 1, `name` = `pa_<slug>`) store their terms as term relationships on the product, set with `wp_set_object_terms()`; `value` is empty. On read the terms come from `wc_get_object_terms()`, and the attribute is skipped if `taxonomy_exists()` is false. **Custom (non-term) attributes** store their values in `value`, joined with `' | '` by `wc_implode_text_attributes()` (`wc-attribute-functions.php`, line 46), with the separator `WC_DELIMITER` = `'|'` (`php-stubs/wc-constants.php`, line 21). Read back with `wc_get_text_attributes()` (line 21): `html_entity_decode`, split on `|`, trimmed, empty values dropped. A literal `|` in a custom value is therefore split on read.
   (4) **Hooks.** A **variation** save always ends with `do_action( 'woocommerce_update_product_variation', $id, $product )` (variation `update()`, line 287), and creation fires `woocommerce_new_product_variation` (line 182). A **product** save always ends with `woocommerce_update_product` (`update()`, line 417), and creation fires `woocommerce_new_product` (line 282). Both are unconditional, so the Watcher can queue the parent from them with no other statement. `woocommerce_product_object_updated_props` (`handle_updated_props()`, line 1014) gives the changed props, including `sku` and `attributes`; variations inherit it, since the variation store extends the product store and does not override that method. `woocommerce_product_attributes_updated` (line 1194) fires for a product's attribute save. A variation's deletion, trash and pre-delete hooks are `woocommerce_delete_product_variation`, `woocommerce_trash_product_variation` and `woocommerce_before_delete_product_variation` (`class-wc-product-variable-data-store-cpt.php`, lines 1134 to 1155). WordPress core: `wp_insert_post()` fires `save_post_{type}` and `save_post` after every write it makes, with no check that a column changed (`wp-includes/post.php` at WordPress 7.2, lines 5516 and 5527). The condition is WooCommerce's: `wp_update_post()` runs only when a listed column prop changed (product `update()`, line 347, calls it at line 384; variation `update()`, line 229, at line 257). Neither list (name, status, parent, menu order, dates, slug, password, description, excerpt, and for a variation `attributes`) has SKU. So **a SKU-only change through the CRUD path (`->save()`, from REST, AJAX and the bulk toggle) fires neither**: the else branch (product line 389, variation line 262) writes `post_modified` with `$wpdb` and fires no hook. **The admin product form is the exception:** `edit_post()` (`wp-admin/includes/post.php` at WordPress 7.2, line 463) calls `wp_update_post()` on every submit, so `save_post_product` and `save_post` fire there even for a SKU-only edit. The WooCommerce save inside that request runs during `save_post`, so it takes the `$wpdb` branch (the `doing_action( 'save_post' )` test just above line 381), and an admin variation edit fires no `save_post_product_variation`; `updated_post_meta`, `added_post_meta` and `deleted_post_meta` fire for `_sku`, `_product_attributes` and `attribute_*`; and `set_object_terms` fires when `wp_set_object_terms()` writes a taxonomy attribute. The save paths that reach these hooks are cited in (6).
   (5) **Hidden from search.** A variation carries no `exclude-from-search` term of its own: its `product_visibility` terms hold only `outofstock` (variation `update_visibility()`, line 601). Its `catalog_visibility` is derived from the **parent's** `product_visibility` terms (variation data store, lines 490 to 500: both `exclude-from-search` and `exclude-from-catalog` give hidden, only `exclude-from-search` gives catalog-only, only `exclude-from-catalog` gives search-only), stored at line 535. A variation is therefore hidden from search exactly when its parent has `exclude-from-search`. The Extractor must check the parent's terms, not the variation's.
   (6) **Save paths, admin and REST.** Each path below ends in `->save()` on a product or variation object, which is where (4) starts. **Answered: every path below reaches the data-store `update()` that (4) lists.** `WC_Product::save()` (`abstract-wc-product.php`, line 1681) overrides `WC_Data::save()` (`abstract-wc-data.php`, line 294) and calls `$this->data_store->update( $this )` at line 1700 when the object has an ID (`create()` otherwise). The only exit before it is the no-data-store return (line 1685); this answer did not check whether any path below can reach that return. `WC_Product_Variation` has no `save()` of its own (`class-wc-product-variation.php`), so a variation's `save()` is the same method. `update()` then fires (4)'s hooks on every call: `woocommerce_update_product` (product data store, line 417) and `woocommerce_update_product_variation` (variation data store, line 287). Lines re-read on 2026-12-27: admin 333, 452, 509 and 639; REST 161 and 170; the rest as read earlier.
   - Admin product form: `WC_Meta_Box_Product_Data::save()` (`class-wc-meta-box-product-data.php`, line 333) ends in `$product->save()` at line 452.
   - Admin variations: `WC_Meta_Box_Product_Data::save_variations()` (line 502) saves the parent at line 509 and each variation at line 639. Each variation's `attributes` come from `prepare_set_attributes()` (line 602).
   - AJAX: `WC_AJAX::save_variations()` (`class-wc-ajax.php`, line 3292) calls `WC_Meta_Box_Product_Data::save_variations()`. `WC_AJAX::save_attributes()` (line 924) ends in `$product->save()` at line 1010. The bulk status toggle (`variation_bulk_action_toggle_enabled()`) calls `$variation->save()` at line 3350.
   - REST, products and variations: `WC_REST_CRUD_Controller::save_object()` (`rest-api/Controllers/Version3/class-wc-rest-crud-controller.php`, line 161) ends in `$object->save()` at line 170, and `create_item()` (line 199) and `update_item()` (line 245) call it. The Version 3 products and variations controllers extend the Version 2 classes, which extend the CRUD controller; neither Version 3 nor Version 2 overrides `save_object()`. Batch requests go through `WC_REST_Controller::batch_items()` (`rest-api/Controllers/Version3/class-wc-rest-controller.php`, lines 261 and 296), which calls `create_item()` and `update_item()`.
   **Findings for F13 (no rule changed):** none contradicts F13. Three points for F13's implementation: (a) the first 50 variation SKUs must come from each variation's own `_sku` (see (1)), or the parent's SKU is counted once per variation; (b) a SKU-only edit through the CRUD path fires no `save_post`, but the admin product form does fire it (see (4)), so the Watcher must queue from `woocommerce_update_product` and `woocommerce_update_product_variation`, not from `save_post`; (c) the parent's hidden flag comes from its own terms (see (5)).
6. **How WPML and Polylang store a post's language and give the current language, and which hooks fire when a post's language changes.** Blocks the plugin glue of F16; the filters ship without it. **Answered in part: Polylang is answered below; WPML is still open.**
   **Polylang 3.9.3** (the latest stable release, the wordpress.org zip `downloads.wordpress.org/plugin/polylang.3.9.3.zip`, read 2026-12-27; requires WordPress 6.8). Files are under `src/`.
   (1) **Storage.** A post's language is one term of the `language` taxonomy, registered in `register_language_taxonomy()` (`src/translated-post.php`, line 79; `public` false, `_pll` true). `PLL_Translatable_Object::set_language()` (`src/translatable-object.php`, line 288) writes it with `wp_set_object_terms( $id, $lang, 'language' )` (line 305) and returns early when the language is unchanged (line 301). `get_language()` (line 322) reads it with `get_object_term()`. A translation group is a separate `post_translations` term, not the language; `PLL_Translated_Object::set_language()` (`src/translated-object.php`, line 92) removes the object from its old group.
   (2) **Getters.** `pll_get_post_language( $post_id, $field = 'slug' )` (`src/api.php`, line 537) returns the field, or the `PLL_Language` object with `\OBJECT`, or false. `pll_current_language( $field = 'slug' )` (`src/api.php`, line 142) returns `PLL()->curlang`, or false when it is not set. `PLL_Choose_Lang::set_language()` (`src/frontend/choose-lang.php`, line 90) sets the current language; it reads the `?lang=` request parameter (line 73) among other sources not read in this answer.
   (3) **Hooks.** A language change through `pll_set_post_language()` (`src/api.php`, line 454) or the post editor calls `wp_set_object_terms()`, so WordPress fires `set_object_terms` (`$object_id, $terms, $tt_ids, $taxonomy`). Polylang listens to it in `PLL_CRUD_Posts` (`src/crud-posts.php`, line 65), and our Watcher listens to it (`src/Watcher.php`, line 62). The `pll_save_post` action (`src/crud-posts.php`, line 151) fires only inside Polylang's `save_post` handler (line 64), so a language change with no save fires no `pll_save_post`. **Exception:** `PLL_Translatable_Object::set_language_in_mass()` (`src/translatable-object.php`, line 660) inserts `term_relationships` rows with a direct `INSERT`, so it fires no `set_object_terms`. Its callers are the bulk assignment in the settings screen (`src/settings/settings.php`, line 222) and the setup wizard (`src/modules/wizard/wizard.php`, line 720).
   (4) **A search's language.** `PLL_Query::set_language()` (`src/query.php`, line 108) adds a `tax_query` on the `language` taxonomy by term_taxonomy_id (line 119). The current language reaches a query through `PLL_Choose_Lang_Url::request()` (`src/frontend/choose-lang-url.php`, line 102, filter `request`), which sets the `lang` query var to the current language's slug when the query has none (lines 119 and 120), and through `parse_main_query()` (`src/frontend/choose-lang.php`, line 331, action `parse_query`).
   **Finding for F16 (no rule changed):** a change made by `set_language_in_mass()` reaches neither the Watcher nor `pll_save_post`. F16's `perfsearch_queue_post` already covers a language change without a save, so the glue must call it after a bulk change. The language code F16 reads is Polylang's slug (`pll_get_post_language()`); Polylang's own slug rules were not checked against F16's code format.
   **WPML: open.** Its code is not on wordpress.org. Its documentation could not be read in this session: the sandbox refused `wpml.org` (CONNECT 403, four hook pages, 2026-12-27), and the WebFetch tool was not permitted. Nothing about WPML is answered from memory. Still open: the four points, from wpml.org's developer documentation for `wpml_post_language_details`, `wpml_current_language`, `wpml_element_language_details` and `wpml_set_element_language_details`.
7. **What s2member, Members and Groups store on a restricted post** (a custom field, a term, a status). Decides what the readme can say beside F17. **Answered.** Read from the latest stable wordpress.org release zip of each plugin, downloaded 2026-12-27: s2member `261223` (readme stable tag `261223`, requires WordPress 4.2), Members `3.3.7` (requires WordPress 6.0, PHP 8.0), Groups `4.10.1` (requires WordPress 6.7, PHP 7.4). None of the three marks a restricted post with a term or a post status. Each uses post meta, and each has rules that apply beyond a single post.
   - **s2member.** (1) A post is marked by post meta `s2member_ccaps_req`, a list of required custom capabilities. It is written by `update_post_meta()` in `c_ws_plugin__s2member_meta_box_saves::save_meta_boxes()` (`src/includes/classes/meta-box-saves.inc.php`, line 134) and deleted when the list is empty (line 137). The check is `c_ws_plugin__s2member_posts::check_post_level_access()` (`src/includes/classes/posts.inc.php`, line 112): a non-empty array requires those capabilities. (2) Most restriction is a rule elsewhere, not a per-post mark: options `ws_plugin__s2member_level{n}_posts` (post IDs and `all-<post type>` tokens), `level{n}_catgs` (categories, with descendants) and `level{n}_ptags` (tags), read in `posts.inc.php` lines 67 to 100 and written by `meta-box-saves.inc.php` lines 75 and 101. (3) Custom field for F17: `s2member_ccaps_req`.
   - **Members.** (1) A post is marked by post meta `_members_access_role`, one row per role. It is added by `members_add_post_role()` (`inc/functions-content-permissions.php`, line 281) and replaced by `members_set_post_roles()` (line 335). Blank values are not stored (line 123). The legacy key `_role` is still read (`members_get_post_roles_for_rest()`, line 148; `members_post_has_role_meta()`, line 1272). The message in `_members_access_error` (line 987) does not restrict. (2) A rule elsewhere: a child post inherits the restriction of its ancestors. `members_post_or_ancestor_has_role_meta()` (line 1225) walks `post_parent`, and `members_lock_restricted_post()` (line 511) uses it. No term or post status restricts. (3) Custom field for F17: `_members_access_role`.
   - **Groups.** (1) A post is marked by post meta `groups-read` (the prefix `groups-` and the key `read`, `lib/access/class-groups-post-access.php`, lines 34 and 39), one row per group ID, added by `add_post_meta()` (lines 736 and 805) and read by `get_read_group_ids()` (line 878). (2) A rule elsewhere: the post's type must be handled (`handles_post_type()`, line 1066; the list is set by `set_handles_post_types()`, line 1102). A post of an unhandled type is readable whatever its rows say. Group membership counts parent groups (`get_group_ids_deep()`, in `user_can_read_post()`, line 900 onwards). (3) Custom field for F17: `groups-read`.
   - **Finding for F17 (no rule changed):** the list can name the three keys above, but it cannot express three cases, and the readme must not say that it covers them. (a) A Members child of a restricted post has no mark of its own, so it stays in the index (a leak under §6.4 unless F17 walks ancestors). (b) s2member's option rules (by post ID, category or tag) mark posts with no meta. (c) Groups' `groups-read` on a post of an unhandled type does not restrict, so listing it would hide a post Groups shows (over-hiding, not leaking).
8. **bbPress: the post type names, how a private or hidden forum is stored, whether topics and replies inherit it, and whether they are left out of search by `exclude_from_search`. Answered.** Read from bbPress 2.6.25 (the wordpress.org release zip, last updated 2026-12-19; read 2026-12-27; a GitHub release lookup found none). (1) The types are `forum`, `topic` and `reply`, filtered by `bbp_forum_post_type`, `bbp_topic_post_type` and `bbp_reply_post_type` in `setup_variables()` (`bbpress.php`). `forum` is hierarchical; `topic` and `reply` are not (`register_post_types()`, `bbpress.php`). (2) A forum's visibility is its own `post_status`: `publish` (public), `private` (WordPress's core status) or `hidden` (registered by bbPress in `register_post_statuses()`, `bbpress.php`, with `private` set to true). `bbp_privatize_forum()`, `bbp_hide_forum()` and `bbp_publicize_forum()` (`includes/forums/functions.php`) write that status and mirror the forum's ID into the options `_bbp_private_forums` and `_bbp_hidden_forums` (`bbp_update_forum_visibility_options()`, same file). `bbp_get_forum_visibility()` returns `get_post_status()` (`includes/forums/template.php`). (3) Only the forum's status changes. Those three functions update only the forum's row, and the transition hook `bbp_update_forum_visibility_on_transition_post_status()` only syncs the options. A topic is created `publish` whatever its forum (`bbp_insert_topic()`, `includes/topics/functions.php`); a reply takes its topic's status only when it is created (`bbp_insert_reply()`, `includes/replies/functions.php`). So a topic or reply under a private forum still reads `publish`, and the parent chain must hide it. (4) All three types set `exclude_from_search => true`, as do the statuses `spam`, `orphan` and `hidden`; `closed` does not (`bbpress.php`). (5) The chain is `post_parent`: reply to topic (the topic's ID), topic to forum (the forum's ID) (the defaults in `bbp_insert_reply()` and `bbp_insert_topic()`, and the form handlers), and forum to parent forum (`bbp_new_forum_handler()`, `includes/forums/functions.php`). (6) The defaults that follow: `perfsearch_ancestor_types` = `topic`, `reply` (the checked types; F18 does not search forums), and `perfsearch_parent_types` = `forum`, `topic` (the types with children).
   **Finding for F18 (no rule changed):** bbPress's public topic statuses are `publish` and `closed` (`bbp_get_public_topic_statuses()`, `includes/topics/functions.php`), but its public reply statuses are `publish` only (`bbp_get_public_reply_statuses()`, `includes/replies/functions.php`). F18 says "published", so under F18 a closed topic is not searchable. This is for Mike to decide through the planner.
   **Decided (issue #234, Lead 2026-12-29, per Mike 2026-12-28):** (a) `closed` counts as published for a topic and the replies under it, through the filter `perfsearch_public_statuses` (default `publish`, plus `closed` when bbPress is active). (b) When bbPress is active, `topic` and `reply` are eligible post types despite `exclude_from_search`, so F18's parent rule applies to real bbPress sites and keeps private and hidden forums out. Code for both is its own issue.
9. **The size of `pairs`, and the build time, on the §10 corpus** (10,002 posts of 200 words), measured in milestone 7. If `pairs` is more than 60% of the size of `postings`, ask Mike whether phrases should be an option. **Answered.** On 2026-12-27, `pairs` was 167.36 MB and `postings` 123.25 MB: 136%, over the 60% line: decision for Mike. Build time 45 seconds; the figures are in §10 ("Measured index size, v0.2"). Decided (a), 2026-12-29: phrase search is an option on the Ranking tab, ticked by default (F8).
10. **Stemming: which languages, and by what method** (rules written by us for each language, since no library may be added). Not in v0.2 until answered.
11. **Do the PCRE script names `Han`, `Hiragana`, `Katakana` and `Thai` work in every PHP version of the matrix, and do character pairs find well in real Chinese, Japanese and Thai text?** Check with samples from a speaker of each language. Korean (written with spaces) is not covered.
12. **Weights per taxonomy.** v0.2 has one weight for all tags and categories. Whether a weight for each taxonomy is worth a screen of its own.

## 16. Sources

- Relevanssi: https://wordpress.org/plugins/relevanssi/ (version 4.28.10, installs, ratings by star, requirements, free and Premium features, the database-space warning; read 2026-12-19). Last-updated 2026-11-24 from factory `research/performant-site-search.md` (API, 2026-12-06).
- FiboSearch: https://wordpress.org/plugins/ajax-search-for-woocommerce/ (version 1.35.0, installs, ratings by star, requirements WordPress 6.5 and PHP 7.4, free and Pro features; page copy of 2026-12-19). Last-updated 2026-10-08 in the factory research (API, 2026-12-06); the page copy says "4 days ago".
- Ivory Search: https://wordpress.org/plugins/add-search-to-menu/ (version 5.5.20, installs, ratings by star, requirements, free and Premium features; read 2026-12-19). Last-updated 2026-10-21 from the factory research.
- Ajax Search Lite and Advanced Woo Search: figures from the factory research (2026-12-06); their pages were not read again.
- Low-star review themes and the linked reviews: factory `research/performant-site-search.md` (81 reviews, 2026-12-06).
- Relevanssi's log contents: https://wordpress.org/support/topic/relevanssi-and-gdpr/ (a thread of May 2018; page copy of 2026-10-28). Whether it still holds today was not checked.
- BM25, its parameters ("k1 between 1.2 and 2, b = 0.75" without tuning) and the note that the usual idf turns negative for words in more than half the documents: Manning, Raghavan and Schütze, *Introduction to Information Retrieval*, "Okapi BM25: a non-binary model", https://nlp.stanford.edu/IR-book/html/htmledition/okapi-bm25-a-non-binary-model-1.html (page copy of 2026-10-20). Our `idf` is that book's equation 85 with 1 added inside the logarithm, so it is never negative.
- Finding spelling candidates with a k-gram index and then checking them by edit distance: the same book, "k-gram indexes for spelling correction", https://nlp.stanford.edu/IR-book/html/htmledition/k-gram-indexes-for-spelling-correction-1.html, and "Edit distance", https://nlp.stanford.edu/IR-book/html/htmledition/edit-distance-1.html (read 2026-12-19; stored copies, dates not given).
- Swapped neighbouring letters as one of the four common single spelling errors: https://en.wikipedia.org/wiki/Damerau%E2%80%93Levenshtein_distance (page copy of 2026-11-02).
- Word lengths for one and two typos (5 and 9 characters), and treating the first letter more strictly, follow a widely used open-source search engine's documented defaults: https://www.meilisearch.com/docs/capabilities/full_text_search/relevancy/typo_tolerance_settings (read 2026-12-19). Nothing of that product is used.
- WordPress's own search (a `LIKE` with a wildcard on both sides over title, excerpt and content; the password condition for logged-out visitors): https://developer.wordpress.org/reference/classes/wp_query/parse_search/ (page copy of 2026-12-15).
- `WP_Query`: `orderby` `post__in`, `has_password`, the `-word` form of `s`, and that `post__in` and `post__not_in` cannot be combined: https://developer.wordpress.org/reference/classes/wp_query/ (page copy of 2026-12-17; the first 100,000 characters of the page).
- The `posts_search` filter: https://developer.wordpress.org/reference/hooks/posts_search/ (page copy of 2026-12-15).
- `is_post_type_viewable()`: https://developer.wordpress.org/reference/functions/is_post_type_viewable/ (read 2026-12-19). `exclude_from_search`: https://developer.wordpress.org/reference/functions/register_post_type/ (page copy of 2026-12-19).
- The Query Loop block's "Default" query type, which relies on the template's query: https://wordpress.org/documentation/article/query-loop-block/ (page copy of 2026-12-16).
- WooCommerce catalog visibility and its `product_visibility` terms: https://facetwp.com/help-center/using-facetwp-with/woocommerce/using-facetwp-with-stock-status-and-catalog-visibility-settings/ (a third party's help page; read 2026-12-19). See §15.2.
