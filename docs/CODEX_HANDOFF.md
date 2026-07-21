# Codex Handoff

## 2026-07-21 — Effective testing mode for polling notifications

- **Summary:** Updated the polling engine so Book Started and unrated Book Finished notifications use the effective per-user testing override, falling back to the global testing setting.
- **Intended behaviour:** Testing mode suppresses Community delivery for Started, unrated Finished, and rated Finished messages while Personal/test Discord delivery continues normally.
- **Files changed:** `audiscord.php`. This handoff created `docs/CODEX_HANDOFF.md`.
- **Validation:** PHP lint and `git diff --check` passed; both polling call sites and the rated call site were inspected. The user previously live-tested the rated path successfully; the polling-path fix has not yet been live-tested.
- **Branch/commit:** `master`; polling fix committed as `4b4af69` (`Make polling notifications respect effective testing mode`). This handoff update is uncommitted.
- **Known issues:** Broader security hardening, state/holding-file namespacing, concurrency handling, diagnostic-output cleanup, and configuration cleanup remain intentionally deferred.
- **Recommended next step:** Live-test Book Started and unrated Book Finished with testing enabled, then address the deferred hardening work as a separate task.
