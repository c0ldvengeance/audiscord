# ABS Poster

ABS Poster is a multi-user PHP application that polls Audiobookshelf and posts book-started and book-finished messages to Personal and Community Discord webhooks. Optional ratings can be collected through Pushcut, ntfy, or the browser rating page before a rated finished message is released.

## Polling

The protected polling endpoint is:

```text
https://YOUR_ABS_POSTER_HOST/abs-poster.php?token=YOUR_REAL_POLLING_TOKEN
```

The private `polling_token` belongs only in untracked `config.local.php`. Direct CLI polling remains available with `php abs-poster.php`.

The legacy `audiscord.php` endpoint remains temporarily available so existing schedules continue working during migration. It validates the same token and invokes the ABS Poster polling endpoint internally without redirecting.

Authenticated administrators can also use **Run Manual Check** in `manage_users.php`. That action is POST- and CSRF-protected, keeps the polling token on the server, and uses the same polling service and lock.

See [deployment instructions](docs/DEPLOYMENT.md) for private configuration, validation, migration, and safe rollout steps.
