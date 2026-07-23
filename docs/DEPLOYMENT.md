# Safe deployment checklist

ABS Poster keeps deployment credentials and per-user data outside tracked files. Never paste real values into example files, commits, screenshots, logs, or support messages.

## 1. Create the private configuration

Copy `config.local.php.example` to the untracked `config.local.php`. Copy these non-secret values from the current live configuration:

- `web_base_url`: the public HTTPS URL of this ABS Poster installation, without a trailing slash.
- `abs_url`: the Audiobookshelf base URL.
- `global_is_testing`: the existing global Personal/test webhook selection.
- `community_global_test_mode`: the existing global Community suppression setting.

Supply these credentials with newly issued or independently generated values:

- `api_key`: a newly issued Audiobookshelf API token.
- `rating_signing_secret`: a new independent random secret of at least 32 bytes.
- `polling_token`: a new independent random secret of at least 32 characters for web-based polling. It must be stored only in `config.local.php`.
- `community_webhook`: the newly created Community Discord webhook URL. It may be blank only when Community delivery is deliberately suppressed for every user.

The seven application settings may instead be provided as `ABS_POSTER_WEB_BASE_URL`, `ABS_POSTER_ABS_URL`, `ABS_POSTER_API_KEY`, `ABS_POSTER_RATING_SECRET`, `ABS_POSTER_GLOBAL_TESTING`, `ABS_POSTER_COMMUNITY_WEBHOOK`, and `ABS_POSTER_COMMUNITY_TESTING`. Environment variables override `config.local.php`.

`polling_token` has no environment-variable override. Keep it only in private `config.local.php`.

## 2. Provision the account database

Provision an empty, dedicated MariaDB/MySQL database using `utf8mb4`. Do not reuse the Audiobookshelf database or credentials. The configured account must be limited to this database; it needs schema-creation privileges while migrations run and normal `SELECT`, `INSERT`, `UPDATE`, and `DELETE` privileges for application use. Remove schema-changing privileges between migrations if the hosting platform makes that practical.

Set these private `config.local.php` values:

- `database_host`: a hostname, IPv4 address, or bracketed IPv6 address. DSN delimiters and socket paths are deliberately rejected.
- `database_port`: an integer from 1 through 65535.
- `database_name`: the dedicated database name.
- `database_username`: the dedicated database account.
- `database_password`: the database password.

The corresponding environment variables are `ABS_POSTER_DB_HOST`, `ABS_POSTER_DB_PORT`, `ABS_POSTER_DB_NAME`, `ABS_POSTER_DB_USERNAME`, and `ABS_POSTER_DB_PASSWORD`. Environment variables take priority. Examples and placeholder values are rejected.

The account schema is a foundation for later authentication work. It does not yet replace the current management login or change polling, Audiobookshelf access, user configuration, or notification routing.

## 3. Migrate each user

Copy `users.local.json.example` to the untracked `users.local.json`. For every live Audiobookshelf user, copy:

- The exact Audiobookshelf username as the JSON object key.
- `nickname` (blank is allowed and falls back to the username).
- `is_testing_override` as `true`, `false`, or `null`.
- `image_style` as `thumbnail` or `image`.
- `notifications_enabled`, `push_app`, and `hide_fields`.
- The existing unique `state_file` path so current progress is preserved. Never assign the same state file to two users.

Replace credential-bearing values rather than copying exposed ones:

- `real_webhook`: the user's newly created Personal Discord webhook.
- `test_webhook`: the user's newly created Personal/test Discord webhook.
- `push_webhook_url`: a newly issued Pushcut or ntfy endpoint if the old URL contains a secret, token, or private topic name. It is required only when `notifications_enabled` is `true`.

Keep the existing state JSON files in place. Do not reset or rename them during this migration unless a separate, verified state migration is performed.

## 4. Configure management authentication

Choose a new unique management password. Do not reuse the former hardcoded password or any application credential. Generate its hash locally:

```sh
php -r "echo password_hash(readline('Management password: '), PASSWORD_DEFAULT), PHP_EOL;"
```

For Hetzner managed hosting, place the resulting hash in private `config.local.php` as `management_password_hash`. Set `management_username` in the same file; leaving it blank defaults to `admin`.

Alternatively, set `ABS_POSTER_ADMIN_PASSWORD_HASH` and optionally `ABS_POSTER_ADMIN_USERNAME` in the PHP/web-server process environment. Environment variables take priority over `config.local.php`. ABS Poster does not automatically load `.env` or `environment.example`.
## 5. Generate the rating secret

Generate 32 random bytes as 64 hexadecimal characters:

```sh
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Store it only as `rating_signing_secret` in `config.local.php` or as `ABS_POSTER_RATING_SECRET`. Do not reuse the Audiobookshelf token, a webhook token, or the management password. Replacing this secret invalidates every outstanding rating link, so deploy it before generating new pending ratings.

## 6. Protect scheduled web polling

Web requests to `abs-poster.php` require the private `polling_token` as a query parameter:

```text
https://YOUR_ABS_POSTER_HOST/abs-poster.php?token=YOUR_REAL_POLLING_TOKEN
```

Missing, incorrect, short, or unconfigured tokens receive HTTP 403 before Audiobookshelf, cover, state, or notification work begins. Direct CLI execution with `php abs-poster.php` remains available without a query token.

The legacy `audiscord.php` URL remains temporarily supported for migration. It validates the same token before internally loading `abs-poster.php`, does not redirect, and uses the same polling service and lock. Existing Hetzner schedules can continue calling the legacy URL until they are updated manually. After deploying this version, verify the new protected URL, update the scheduled URL to `abs-poster.php`, verify the next scheduled run, and only remove the compatibility endpoint in a later release.

Treat the complete scheduled URL as a secret. Restrict access to scheduler configuration and configure HTTP access logging not to retain query strings where the hosting platform permits it. Do not reuse any other application credential as the polling token.

For a safe upgrade, keep the current scheduled URL unchanged while deploying this compatibility release. Add no token to tracked files or browser-facing management controls.

After management authentication, **Run Manual Check** starts the same polling service directly on the server. The control uses POST, CSRF validation, a confirmation prompt, and a post/redirect/get response. It reads only the private server-side polling token; the token is never placed in page markup, JavaScript, form data, browser URLs, redirects, logs, or browser error details. Manual and scheduled checks share the same polling lock, so an overlapping request reports that a check is already running.

## 7. Rotate previously exposed credentials

The following values must be rotated because earlier commits contained them or files containing them:

- Audiobookshelf API token.
- Community Discord webhook.
- Every Personal and test Discord webhook previously stored in tracked user configuration.
- Any Pushcut or ntfy URL whose path/topic contains an authorization secret or unguessable capability.
- The old management password; configure a completely new password and hash.

The newly generated rating secret does not need rotation unless it was exposed. Repository history still contains earlier credentials until it is cleaned; rotation is required even if the current tracked files are sanitized.

## 8. Permissions and web access

The PHP process needs:

- Read access to `config.local.php`.
- Read/write access to `users.local.json` and permission to create `users.local.json.bak` and lock files in the project directory.
- Read/write/create access to `runtime/` and its `holding/`, `delivery/`, and `logs/` descendants.
- Read/write access to every configured state file and its parent directory.
- Read/write access to `images/` for cover caching.

On Unix-like hosts, use the web/PHP service group and restrictive permissions such as `0640` for `config.local.php`, `0660` for writable private JSON, and `0750` or `0770` for private writable directories, adjusted for the actual service account.

These paths must remain untracked and inaccessible over HTTP: `config.local.php`, `users.local.json`, their backups, state JSON, `runtime/`, rating holdings/tokens, delivery ledgers, locks, temporary files, and logs. Apache uses the repository `.htaccess`; Nginx, Caddy, containers, and other servers require equivalent deny rules. The `images/` directory is intentionally public because Discord fetches cover images.

The `app/` and `scripts/` directories are also denied over HTTP. The deployment retains the CLI scripts so migrations and first-Owner bootstrap can run on the host.

## 9. Validate and initialize accounts

In a source checkout, run the service-free account foundation test before packaging:

```sh
php tests/account_foundation_test.php
```

From the deployment directory, using the same environment and preferably the same service account as PHP:

```sh
php scripts/check_config.php
php -l config.php
php -l notify_helper.php
php -l abs-poster.php
php -l audiscord.php
php -l rating_receiver.php
php -l book_rater.php
php -l manage_users.php
git diff --check
git ls-files 'state/*.json' '*_state.json' '*.log' '*.bak'
for path in config.local.php users.local.json state/example.json runtime/example.json example.log example.lock; do git check-ignore -q --no-index "$path" || exit 1; done
git status --short --ignored
```
The configuration check must finish with `Configuration check passed` and must not display secret values. Confirm that `config.local.php`, `users.local.json`, state JSON, logs, backups, locks, and `runtime/` do not appear as tracked or untracked candidates in `git status`.

After configuration validation, run the database commands explicitly from a trusted CLI on the deployment host:

```sh
php scripts/migrate_accounts.php
php scripts/bootstrap_owner.php
```

The migration uses a database advisory lock and records applied versions, so rerunning it is safe. Owner bootstrap is intentionally one-time and refuses to create a second Owner. On Unix-like interactive terminals, the password is read without echo. On Windows or hosting consoles without hidden input, set `ABS_POSTER_OWNER_PASSWORD` only for the bootstrap process and clear it immediately afterward; the command warns about environment-variable visibility. Never put the Owner password in shell history, tracked files, or application configuration.

Before enabling Community delivery, verify with an HTTP client that direct requests for private JSON/config/log files are denied. Begin with both global testing flags enabled, perform controlled Personal-only tests, then explicitly approve Community testing.
