# Roadmap

**Now: v0.1, then v0.2.** v0.1 is the free scope in SPEC §7 and every **v0.1** row of the parity table in SPEC §4. v0.2 is the second version, written from the **later** items (SPEC §4 "Parity, v0.2", §7 "v0.2", §8 F8 to F18); its issues do not wait for the first release (Mike, 2026-12-25). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

## v0.1

**Build order:** Milestone 1, the index: `Lifecycle`, `Tables`, `State`, `Tokenizer`, `Extractor`, `Indexer` (writing trigram rows from the start), `Jobs\BuildJob`, `wp performant-search build` and `status`, the site-search lab (§12): F1. Milestone 2, answering: `Dictionary` (whole words and partial words), `Ranker`, `Searcher`, `QueryHook` (with its failure path), `wp performant-search search`: F3 and F4 without typos, on a block theme and a classic theme. Milestone 3, keeping current: `Watcher`, `Queue`, `Jobs\IndexJob`, `Jobs\CleanupJob`: F2. Milestone 4, typos: `Typos`, and the typo (trigram) look-up and the swapped-letters look-up in `Dictionary`: the rest of F4. Milestone 5: `Admin\Screen`, `Status`, `Rest`, "Test a search", `SearchLog`, Copy diagnostics, the multisite suite: F5, F6, the rest of F7. Open question 1 (§15) is answered in milestone 1; questions 2 and 3 before the WooCommerce criteria of F1 and F3 are built.

## v0.2

Starts after milestone 5's code exists to build on; its issues are not held for a release. SPEC §8 "v0.2 build order" is the list; in short:

- **Milestone 6, the base:** Schema 2 in `Tables` (the `docs` and `postings` columns, the `pairs` and `rules` tables, the upgrade), `Weights`, `Languages`, tokenizer 2 for text with no spaces: F9, F12, F16.
- **Milestone 7, operators:** `QueryParser`, `Pairs`, the `Searcher`, `Ranker` and `QueryHook` changes: F8. Open question 9 (the size of `pairs`) is answered here.
- **Milestone 8, more text and fewer posts:** `CommentText`, `Ancestors`, the Ranking tab: F10, F17, F18 (F18 after open question 8).
- **Milestone 9, drawn text and products:** `Renderer`, F11; F13 after open question 5.
- **Milestone 10, rules:** `Rules`, `Redirector`, `Admin\RulesTab`: F14, F15; the upgrade and multisite suites for Schema 2.

Open questions 6 and 7 (§15) decide what the readme may say about WPML, Polylang and membership plugins; 10, 11 and 12 are answered when someone asks for them.

**Next:** feedback from the first users, then the items SPEC §7 lists as left out of v0.2 once Mike decides them, then the Pro candidates (in the Pro repo, once v0.1 ships).
