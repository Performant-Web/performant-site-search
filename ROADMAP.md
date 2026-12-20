# Roadmap

**Now: v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1, the index: `Lifecycle`, `Tables`, `State`, `Tokenizer`, `Extractor`, `Indexer` (writing trigram rows from the start), `Jobs\BuildJob`, `wp performant-search build` and `status`, the site-search lab (§12): F1. Milestone 2, answering: `Dictionary` (whole words and partial words), `Ranker`, `Searcher`, `QueryHook` (with its failure path), `wp performant-search search`: F3 and F4 without typos, on a block theme and a classic theme. Milestone 3, keeping current: `Watcher`, `Queue`, `Jobs\IndexJob`, `Jobs\CleanupJob`: F2. Milestone 4, typos: `Typos`, and the typo (trigram) look-up and the swapped-letters look-up in `Dictionary`: the rest of F4. Milestone 5: `Admin\Screen`, `Status`, `Rest`, "Test a search", `SearchLog`, Copy diagnostics, the multisite suite: F5, F6, the rest of F7. Open question 1 (§15) is answered in milestone 1; questions 2 and 3 before the WooCommerce criteria of F1 and F3 are built.

**Next:** feedback from the first users, then the **later** rows of the parity table, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).
