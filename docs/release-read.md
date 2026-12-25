# v0.1 release read

Read of commit `4553128` (plus the one fix below) against SPEC.md, and one use by hand on the dev stack (WordPress 7.2, PHP 8.3, MariaDB 10.11, block-less "Ipsum" theme, Action Scheduler as the job runner).

## Found

- **Fixed in this PR:** `Admin\Screen::process()` checked the literal `manage_options`, while the menu and every REST route use `Core\Rest::capability()` (the `perfsearch_capability` filter, SPEC §8 intro). On a site that filters the capability to a lower one, the screen opened and the REST routes worked, but every form post (Search in, counts offer, Keep settings) died with a 403. Test: `ScreenTest::test_the_form_honours_the_capability_filter` (failed first, passes now).
- **Not defects, seen while using it (left as they are):**
  - The Overview shows "WordPress's own search is used until it finishes." under Build index while the state is `ready`. It reads as if something were wrong; it is a standing hint.
  - Test a search prints "in 1 posts" (plural form not handled).
  - At 390 px the Test button wraps below the input.
  - The green status line is in the page twice: once visible, once in the polite live region (as designed for screen readers).

## "Must never" (SPEC §6)

| # | What proves it |
| --- | --- |
| 1 No outside request | `src/` has no `wp_remote_*`, curl or `file_get_contents` call (grep). `tests/e2e/org/no-outbound.spec.ts`; the outbound logger in `tests/e2e/fixtures/outbound-logger.php`. The one `wp_enqueue_script` is the admin script, from our own plugin URL (`Screen.php`). |
| 2 No scan of posts | `QueryHookTest`; `tests/e2e/results.spec.ts` (no `LIKE` on the posts table, query count). |
| 3 Theme page unchanged | `tests/e2e/org/frontend-zero.spec.ts`, `results.spec.ts`. By hand: `/?s=sourdough` drew the theme's own results. |
| 4 No text a visitor may not read | `ExtractorTest::test_only_a_published_open_post_is_searchable`, `test_a_product_hidden_from_search_is_not_searchable`. By hand: a draft titled "Secret sourdough starter" was not indexed (15 indexed, a search for "sourdough" listed only the published post). `visibility.spec` named in SPEC §12 does not exist; its cases are in the PHPUnit tests. |
| 5 No answer from a broken index | `QueryHookTest`, `SearcherTest` (`handle()` returns unless the state is `ready`). `failure.spec` named in SPEC §12 does not exist. |
| 6 Nobody recorded | `SearchLogTest`, `tests/e2e/counts.spec.ts`. By hand: with counts on, two searches by a signed-in administrator left the counts table empty (SPEC F5: administrators are not counted). A logged-out search was not tried (see below). |
| 7 No indexing on save, bounded work | `WatcherTest`, `QueueTest`, `IndexerTest` (caps). By hand: creating posts left them in the queue (queue 14) until Action Scheduler ran; then the state was `ready`. |
| 8 Only the site's own search | `QueryHookTest` (admin, REST and secondary queries). |

## Parity table, v0.1 rows

Proven by the PHPUnit classes named in SPEC §12 (`RankerTest`, `SearcherTest`, `TyposTest`, `DictionaryTest`, `ExtractorTest`, `IndexerTest`, `SearchLogTest`, `QueryHookTest`, `CliTest`) and the Playwright specs that exist (`results`, `screen`, `settings`, `counts`, `a11y`, the `org/` suite). All of them run in `bin/check --gate`; I did not run each one separately.

| Row | Proof |
| --- | --- |
| Relevance order; partial words; all words then any word; typos | `RankerTest`, `SearcherTest`, `TyposTest`. By hand: "sourdogh" in Test a search listed "Sourdough bread for beginners" as "sourdough, one typo". |
| Tags, categories, other taxonomies; custom post types; custom fields by filter | `ExtractorTest` (`test_terms_leave_out_defaults…`, `test_indexed_taxonomies_lists_public_ones_only`, `test_the_fields_filter_is_normalized`) |
| Gutenberg text | `ExtractorTest::test_content_loses_shortcodes_and_tags_and_is_cut` |
| Counts, off until switched on | `SearchLogTest`, `counts.spec`; by hand: the offer on the Overview, then "counts on" in `status` |
| `?s=bread&tag=baking` still works | `QueryHookTest` (the query keeps its other variables) |
| Multisite, own index per site | the multisite PHPUnit run in `--gate`; **not used by hand** |
| Filters, throttling, index filter | `IndexerTest`, `ExtractorTest::test_the_filter_refuses_but_never_admits` |
| WP-CLI | `CliTest`; by hand: `wp performant-search status`, and `build` while one was running ("A build is already running") |
| Test a search, header, Copy diagnostics | `screen.spec`, `StatusTest`, `a11y.spec`; by hand below |

## Security look

- REST: seven routes (`/status`, `/build`, `/update`, `/jobs/cancel`, `/settings`, `/log/clear`, `/test`) all registered through `Core\Rest::route()`, which sets `permission_callback` to `Core\Rest::permit()` (capability filter; 401 logged out, 403 otherwise). No route is registered any other way.
- Form: one `admin_post` handler, `perfsearch_settings`; capability (fixed above), `check_admin_referer`.
- SQL: every `$wpdb` call in `src/` with a value in it goes through `prepare()`; the unprepared ones hold only table names from `Tables::name()` or integer lists passed through `intval` (`CleanupJob`).
- Output: 63 `esc_*`/`wp_kses` calls in `src/`; Test a search printed a title as text.
- Multisite: read only for the uninstall walk (`Lifecycle::uninstall`); not run here.

## Used by hand

Browser: Chrome on the dev site, signed in as admin. Posts: 12 generated, "Sourdough bread for beginners" (published) and "Secret sourdough starter" (draft).

| Flow | 1280 px | 390 px |
| --- | --- | --- |
| Activate; first build | Index `ready`, 15 posts, 126 words after the queue ran | not repeated (no layout) |
| Overview (status line, counts, index size table, counts offer, Test a search, build buttons, diagnostics) | Full-page screenshot taken, nothing cut off | Screenshot taken: no horizontal scroll (page width 390), the index size table fits, the Test button wraps under its input |
| Test a search ("sourdogh") | Explained the typo match, with a score table | Not repeated by hand |
| Counts offer, "Count searches" | Saved; the Overview no longer asks | not repeated |
| Front-end search `/?s=sourdough` | One result: the published post; draft absent | not taken |
| Searches tab | "No searches counted yet" after two admin searches | Screenshot taken, no horizontal scroll |
| Settings tab | Search in (Pages, Posts), counts box, Keep settings, Save | Screenshot taken, no horizontal scroll |
| Deactivate, activate, deactivate | Each succeeded | |
| `wp plugin uninstall --skip-delete` | No `perfsearch` table and no `perfsearch*` option left (the Keep box was off) | |

Nothing moved while loading. The console showed only the admin-bar avatar `ERR_NAME_NOT_RESOLVED`.

## Not checked

- Every file in `src/` was **not** read line by line: I read `QueryHook`, `Core/Rest`, `Admin/Screen::process` and ran greps over all of `src/` for routes, handlers, SQL, HTTP calls and escaping. `Indexer`, `Ranker`, `Dictionary`, `Lock`, `State`, the jobs and `Cli` were not read in full.
- A logged-out search with counts on, and the counts table filling (the sandbox's shell cannot reach the site, and the browser was signed in).
- Tables on the Searches tab with data in them at 390 px (no counted searches existed).
- The Keep settings uninstall path, WooCommerce, multisite, the classic-theme results page, and the large fixture by hand.
- The "Used by hand" 390 px front-end results page.
