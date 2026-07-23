# Codex Handoff

## 2026-07-23 - Account database foundation

- **Summary:** Added the dedicated MariaDB/MySQL account foundation: validated private database configuration, versioned schema migrations, account/password/role/status rules, a PDO repository, a database-backed single-Owner guard, and CLI-only migration and first-Owner bootstrap commands. Existing management authentication and application sessions remain unchanged.
- **Decisions:** Accounts use random 128-bit identifiers, case-normalized unique login names, optional unique Audiobookshelf links, `password_hash()` credentials, `pending`/`active`/`disabled` states, and `user`/`admin`/`super_admin`/`owner` roles. Only active actors can mutate accounts; role transitions cannot create or demote an Owner. Database host validation rejects DSN delimiters, example placeholders are invalid, environment settings override private local settings, PDO uses native prepared statements and non-persistent connections, and connection failures never expose driver messages. The migration and bootstrap tooling remains deployed but both `app/` and `scripts/` are denied over HTTP.
- **Files changed:** New `app/account_model.php`, `app/account_repository.php`, `app/account_schema.php`, `app/console.php`, `app/database.php`, `scripts/migrate_accounts.php`, `scripts/bootstrap_owner.php`, and `tests/account_foundation_test.php`; updated private configuration examples, `scripts/check_config.php`, `.htaccess`, deployment packaging, `README.md`, `docs/DEPLOYMENT.md`, and this handoff.
- **Validation:** All tracked PHP files pass lint. The service-free account foundation, polling authorization, and manual polling tests pass. Staged and committed `git diff --check`, placeholder/DSN/config-precedence/PDO assertions, committed archive inputs, deployment assertions, and HTTP deny-rule checks pass. The secret-safe configuration validator correctly reports only the five missing database settings plus the existing default-management-username warning; it displays no values. No database connection, migration, Owner creation, Audiobookshelf request, polling run, cover download, state mutation, notification, deployment, or live-service access occurred.
- **Branch/commit:** `account-database-foundation`; implementation commit `321e458` (`feat: add account database foundation`). This handoff is committed separately.
- **Known issues:** The private deployment configuration still needs all five account database settings. The dedicated database/user must be provisioned before running the migration; the first Owner must then be created explicitly from a trusted CLI. Authentication/session integration is intentionally outside this foundation.
- **Recommended next step:** Provision the isolated database and least-privilege user, add the five private settings, rerun `php scripts/check_config.php`, then explicitly run `php scripts/migrate_accounts.php` and `php scripts/bootstrap_owner.php` from the deployment host CLI.

## 2026-07-23 - Rename application to ABS Poster

- **Summary:** Renamed the product and shared polling service to ABS Poster, added the protected `abs-poster.php` endpoint, and converted `audiscord.php` into a temporary in-process compatibility wrapper so the existing scheduler keeps working until manual migration.
- **Decisions:** `run_abs_poster_poll()` is the single polling service. Both endpoints authorize before configuration bootstrap and preserve CLI bypass. The compatibility wrapper does not redirect, forward the token, duplicate polling logic, or make an HTTP self-call. The legacy `runtime/audiscord-poll` lock name is temporarily retained so old and new entrypoints serialize across rollout.
- **Files changed:** `.github/workflows/deploy-hetzner.yml`, new `README.md`, new `abs-poster.php`, compatibility `audiscord.php`, `manual_polling_helper.php`, `tests/manual_polling_test.php`, `docs/DEPLOYMENT.md`, and this handoff.
- **Validation:** Static checks passed for authorization-before-bootstrap on both endpoints, wrapper minimality/no redirect, shared service/manual integration, shared lock, deployment packaging, exact scheduled URL documentation, obsolete identifier removal, `git diff --check`, and secret/token exposure. The complete tracked search leaves only compatibility paths, the retained lock name/test, and historical handoff records. PHP was unavailable after one bounded lookup, so lint and executable polling tests/config validation could not run locally. No polling, Audiobookshelf access, private configuration access, cover download, runtime mutation, notification, deployment, merge, or scheduler change occurred.
- **Branch/commit:** `rename-abs-poster`; implementation commit `3e0e183` (`refactor: rename application to ABS Poster`).
- **Known issues:** Run PHP lint, `tests/polling_auth_test.php`, `tests/manual_polling_test.php`, and `scripts/check_config.php` before merging. After deployment, manually migrate Hetzner to the new URL and verify it before removing the compatibility endpoint or renaming the legacy lock in a later release. The malformed `refs/heads/desktop.ini` warning remains untouched.
- **Recommended next step:** Complete the unavailable PHP checks, merge through Fork, allow the master deployment to finish, verify the new protected endpoint safely, then update the Hetzner scheduled URL from `audiscord.php` to `abs-poster.php` without changing the token.

## 2026-07-23 - Secure manual polling control

- **Summary:** Added an authenticated **Run Manual Check** POST control to `manage_users.php` that invokes the existing polling engine as an internal service, without shell execution, external HTTP self-calls, scheduler changes, or browser-visible polling credentials.
- **Decisions:** The action uses the existing management authentication, CSRF validation, confirmation prompt, CSRF rotation, post/redirect/get flow, generic status messages, private `polling_token` configuration check, and the existing non-blocking polling lock. The protected web endpoint and direct CLI behavior remain available; no polling token is passed to browser code.
- **Files changed:** `audiscord.php`, `polling_auth.php`, `manage_users.php`, new `manual_polling_helper.php`, new `tests/manual_polling_test.php`, `docs/DEPLOYMENT.md`, and this handoff.
- **Validation:** `git diff --check`, staged diff checks, static authentication/CSRF/order/lock/scope/no-shell/no-HTTP assertions, and a category-only credential-exposure scan passed. PHP was unavailable after one bounded lookup, so PHP lint, `tests/manual_polling_test.php`, `tests/polling_auth_test.php`, and `scripts/check_config.php` could not be executed locally. No application URL, private runtime data, external service, cover download, polling run, or notification was triggered.
- **Branch/commit:** `manual-check-button`; implementation commit `b624bbf` (`feat: add secure manual polling check`). Nothing was merged or deployed, and only the feature branch is intended for push.
- **Known issues:** Run the unavailable PHP checks in an environment with PHP before merging. The unrelated malformed `refs/heads/desktop.ini` warning remains untouched; the tracked root `desktop.ini` working-tree deletion was safely restored and excluded from commits.
- **Recommended next step:** Verify PHP lint, isolated manual/polling authorization tests, and configuration validation on a PHP-capable checkout, then review and merge `manual-check-button` into `master` through Fork.

## 2026-07-22 - Protect web polling endpoint

- **Summary:** Added web-only token authentication for `audiscord.php`; missing, incorrect, short, or unconfigured tokens now receive HTTP 403 before configuration bootstrap, Audiobookshelf access, cover downloads, state changes, or notification delivery. CLI polling remains unchanged.
- **Decisions:** `polling_token` exists only in private `config.local.php`, must be at least 32 characters, has no environment override, and is compared with `hash_equals()`. Examples, tests, logs, and documentation contain placeholders or dummy values only.
- **Files changed:** `audiscord.php`, `polling_auth.php`, `scripts/check_config.php`, `config.local.php.example`, `docs/DEPLOYMENT.md`, `tests/polling_auth_test.php`, and this handoff.
- **Validation:** Isolated no-network authorization tests passed for CLI bypass and web missing/short/non-string/incorrect/correct tokens. All 12 project PHP files pass lint; staged `git diff --check` and secret scans pass. The private configuration validator now fails only because `polling_token` has not yet been added, plus the existing optional `management_username` warning. No application URL or external service was contacted.
- **Branch/commit:** `protect-polling-endpoint`; implementation commit `bc1a26f` (`fix: protect polling endpoint`). Nothing was merged to `master` or deployed, and the scheduler was not changed.
- **Known issues:** A real polling token must be added privately and the Hetzner scheduled URL must be updated before merging; neither value should be committed or logged.
- **Recommended next step:** Add the real token to Hetzner `config.local.php`, update the scheduled URL with the same token while the old code still ignores the extra parameter, rerun configuration validation, then merge and allow the `master` deployment workflow to run.

## 2026-07-22 - Hetzner management authentication compatibility

- **Summary:** Added `management_username` and `management_password_hash` support in private `config.local.php`, while retaining `ABS_POSTER_ADMIN_USERNAME` and `ABS_POSTER_ADMIN_PASSWORD_HASH` as higher-priority environment overrides. Corrected compressed template formatting and the deployment guide's malformed closing code fence.
- **Decisions:** Management defaults to username `admin` only when neither source supplies a non-blank username. A missing hash still fails closed with HTTP 503. No configured username, password, or hash is logged or displayed.
- **Files changed:** `manage_users.php`, `scripts/check_config.php`, `config.local.php.example`, `docs/DEPLOYMENT.md`, and this handoff.
- **Validation:** All PHP files pass lint and `git diff --check`; deployment code fences are balanced. Dummy-only isolated tests passed for local-config login, environment override priority, failed-login rejection, validator acceptance of local management settings, and validator rejection of an invalid overriding environment hash. No notifications or network delivery occurred.
- **Current configuration result:** The secret-safe validator reports a missing management password hash and four invalid configured real-webhook entries; no values are printed. The management username is unset and currently defaults to `admin`.
- **Branch/commit:** `security-hardening` at `fb99981` (`Harden configuration and deployment security`); task changes are uncommitted and nothing was pushed.
- **Known issues:** Manual management credentials, webhook corrections/rotation, deployment permissions, HTTP deny verification, and prior credential-history cleanup remain required before a safe test deployment.
- **Recommended next step:** Add a newly generated management username/hash to private `config.local.php` on Hetzner, correct and rotate the reported webhooks, rerun `php scripts/check_config.php`, then perform the documented Personal-only test with Community suppressed.

## 2026-07-21 - Safe deployment preparation

- **Summary:** Added placeholder-only global, user, and environment templates; an exact credential migration/rotation/permissions checklist; and a CLI-only configuration validator that never prints configured values. Expanded Git ignores and Apache deny rules, and removed legacy state/log/backup files from Git tracking without deleting their local copies.
- **Decisions:** `config.local.php` or equivalent environment variables hold global settings; `users.local.json` holds per-user preferences and endpoints; management credentials remain process environment variables. Existing state-file paths must be preserved during migration. Real credentials were not read into templates, changed, deleted, rotated, committed, pushed, or used for notifications.
- **Files changed:** `.gitignore`, `.htaccess`, `config.local.php.example`, `users.local.json.example`, `environment.example`, `scripts/check_config.php`, `docs/DEPLOYMENT.md`, this handoff, plus staged index-only removals of legacy private state/log/backup files.
- **Validation:** All PHP files pass lint; user-template JSON parses; staged and unstaged `git diff --check` pass; isolated placeholder-failure and dummy-valid validator tests pass; tracked credential-pattern, Git-index, ignore-rule, web-rule, and local-file-preservation checks pass. No network delivery or live notification was attempted.
- **Current configuration result:** The secret-safe validator currently reports one missing management password hash and four invalid configured real-webhook entries; it prints no values. The optional management username is unset and therefore defaults to `admin`.
- **Branch/commit:** `security-hardening` at `c9bfa14` (`fix: secure ratings, delivery and management tools`); task changes are uncommitted, legacy private-file removals are staged, and nothing was pushed.
- **Known issues:** Previously committed Audiobookshelf/Discord credentials still require rotation and repository-history cleanup. Secret-bearing Pushcut/ntfy endpoints require rotation where applicable. Deployment-host permissions and actual HTTP deny behavior have not yet been verified. Changing the rating secret invalidates pending links.
- **Recommended next step:** Follow `docs/DEPLOYMENT.md`, rotate exposed credentials, set management authentication and the rating secret, correct the four user webhook entries, run `php scripts/check_config.php` as the PHP service account, verify HTTP denials, then begin a Personal-only controlled test with Community suppressed.

## 2026-07-21 - Priority security and reliability hardening

- **Summary:** Removed tracked runtime secrets/debug output, protected private web-root files, added signed single-use ratings with user-isolated holding records, made delivery failure-aware with retries/locking/deduplication, and secured user management.
- **Decisions:** Personal/Community Started, unrated Finished, and rated Finished formatting, hide-fields, testing suppression, and Community-only nickname overrides remain unchanged. Community rated messages still mutate only the held `Book Rating` value; `11/10` remains valid. Missing/expired rating holdings are reissued without changing the original finish timing or stored metadata.
- **Files changed:** `.gitignore`, `.htaccess`, `audiscord.php`, `book_rater.php`, `config.php`, `config.local.php.example`, `manage_users.php`, `notify_helper.php`, `rating_receiver.php`, `rating_helper.php`, `storage_helper.php`, sanitized `users.json`/backup, cleared legacy debug logs, and this handoff.
- **Validation:** All project PHP files pass lint and `git diff --check`. Localhost-only integration tests passed for Personal/Community routing, hide-fields, nickname fallback/limit, testing suppression, retries and partial-delivery deduplication, token isolation/expiry/single use, exact rated embed separation including `11/10`, original finish timing/nickname, rating-page isolation/escaping, and management authentication/CSRF/input/output/atomic-write behavior. A tracked-secret and web-root-rule scan passed. No live notifications were sent.
- **Branch/commit:** `master` at `290e81a` (`fix: use nickname only for Community messages`); all task changes, including this entry, are uncommitted. Nothing was pushed.
- **Known issues:** Previously committed credentials remain in Git history and must be rotated and history-cleaned. Set `ABS_POSTER_ADMIN_PASSWORD_HASH` (and optionally `ABS_POSTER_ADMIN_USERNAME`) before using management. Non-Apache deployments need equivalent deny rules. Runtime delivery-ledger/log retention and legacy tracked state data still need an explicit retention/migration policy.
- **Recommended next step:** Rotate all previously committed credentials, configure the management password hash, verify server deny rules, then perform controlled live tests for Started, unrated Finished, and rated Finished in normal and testing modes.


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
