# Codex Handoff

## 2026-07-21 — Community-only Discord sender nickname

- **Summary:** Corrected webhook sender-name overrides so only Community messages use the ABS user nickname; Personal messages now retain the Personal webhook’s configured name.
- **Intended behaviour:** Community Started, unrated Finished, and rated Finished requests include the trimmed nickname, limited to 80 Unicode characters with username fallback. Personal requests omit the top-level `username` property entirely.
- **Files changed:** `notify_helper.php`; this handoff entry updates `docs/CODEX_HANDOFF.md`.
- **Validation:** PHP lint and `git diff --check` passed. An isolated localhost capture test verified Personal omission, Community nickname/fallback/length handling, four/five-argument compatibility, rated embed separation, and testing suppression. No live notifications were sent.
- **Branch/commit:** `master` at `6741b4f` before this correction; the PHP change remains uncommitted and this handoff is committed separately.
- **Known issues:** Live Discord verification remains pending. Previously deferred security, namespacing, concurrency, diagnostic-output, and configuration work remains outstanding.
- **Recommended next step:** Live-test one normal and one testing-mode notification to confirm the Personal webhook name remains unchanged and only Community shows the nickname.

## 2026-07-21 — Per-message Discord sender nickname

- **Summary:** Added a top-level Discord webhook `username` override using each ABS user’s configured nickname for Personal and Community Started, unrated Finished, and rated Finished messages.
- **Intended behaviour:** A non-blank nickname is trimmed and limited to 80 Unicode characters; missing or blank nicknames fall back to the ABS username. Webhooks are not renamed, embeds and delivery rules are unchanged, and testing still suppresses Community only.
- **Files changed:** `notify_helper.php`; this handoff entry updates `docs/CODEX_HANDOFF.md`.
- **Validation:** PHP lint and `git diff --check` passed. An isolated localhost capture test verified nickname use on both destinations, blank/missing fallback, the 80-character limit, four/five-argument call compatibility, unchanged embeds, and Community suppression. No live notifications were sent.
- **Branch/commit:** `master` at `6c3e957` before this task; the code change remains uncommitted and this handoff is committed separately.
- **Known issues:** Live Discord display-name verification remains pending. Previously deferred security, namespacing, concurrency, diagnostic-output, and configuration work remains outstanding.
- **Recommended next step:** Live-test one message in normal mode and one in testing mode to verify the displayed sender name and Community suppression in Discord.

## 2026-07-21 — Effective testing mode for polling notifications

- **Summary:** Updated the polling engine so Book Started and unrated Book Finished notifications use the effective per-user testing override, falling back to the global testing setting.
- **Intended behaviour:** Testing mode suppresses Community delivery for Started, unrated Finished, and rated Finished messages while Personal/test Discord delivery continues normally.
- **Files changed:** `audiscord.php`. This handoff created `docs/CODEX_HANDOFF.md`.
- **Validation:** PHP lint and `git diff --check` passed; both polling call sites and the rated call site were inspected. The user previously live-tested the rated path successfully; the polling-path fix has not yet been live-tested.
- **Branch/commit:** `master`; polling fix committed as `4b4af69` (`Make polling notifications respect effective testing mode`). This handoff update is uncommitted.
- **Known issues:** Broader security hardening, state/holding-file namespacing, concurrency handling, diagnostic-output cleanup, and configuration cleanup remain intentionally deferred.
- **Recommended next step:** Live-test Book Started and unrated Book Finished with testing enabled, then address the deferred hardening work as a separate task.
