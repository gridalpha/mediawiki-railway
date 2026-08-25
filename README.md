# MediaWiki on Railway

A thin layer over the official [`mediawiki`](https://hub.docker.com/_/mediawiki)
image that makes it deployable on Railway with no manual setup step.

The upstream image is complete. What it cannot do is configure itself: MediaWiki is
configured by `LocalSettings.php`, a PHP file that the web installer normally writes
by hand, and a Railway container is rebuilt from the image on every deploy. So the
configuration file ships **in the image** and reads every value from the environment
at request time.

## What this adds

| | |
|---|---|
| `LocalSettings.php` | Environment-driven configuration — database, cache, permissions, uploads, mail, extensions |
| `railway-entrypoint.sh` | Apache on `$PORT`, MPM and PHP limits, first-boot install, schema updates, job-runner loop |
| `bin/provision-db.php` | Creates the wiki database and its **own scoped MySQL role** at boot, idempotently |
| `healthz.php` | Anonymous `/healthz` that answers only after the database and schema are reachable |
| `bin/jobs-healthz.php` | Heartbeat endpoint so a stalled job runner shows up as unhealthy |
| phpredis | Shared object cache and session store, so the two tiers agree and logins survive a deploy |
| poppler-utils, ghostscript | PDF thumbnails via the bundled `PdfHandler` extension |

## Roles

One image, two services, selected by `MW_ROLE`:

- **`web`** — Apache. Provisions the database, installs the wiki on a first boot,
  applies pending schema updates, then serves. Owns the uploads volume at
  `/var/www/html/images`.
- **`jobs`** — runs `runJobs.php` in a loop. `$wgJobRunRate` is `0`, so no job ever
  runs inside a web request.

## Environment

| Variable | Required | Default | Notes |
|---|---|---|---|
| `MW_ROLE` | | `web` | `web` or `jobs` |
| `MW_SECRET_KEY` | ✔ | | Must stay stable — session and password-reset tokens derive from it |
| `MW_DB_PASSWORD` | ✔ | | Password for the scoped role this repo creates; ≥ 12 characters |
| `MYSQL_URL` | ✔ (web) | | Admin connection URL, used once per boot to create the database and role |
| `MW_ADMIN_USER` | ✔ (web) | | First administrator; created on the first boot only |
| `MW_ADMIN_PASSWORD` | ✔ (web) | | Same |
| `MW_DB_HOST` / `MW_DB_PORT` / `MW_DB_NAME` / `MW_DB_USER` | | `mysql.railway.internal` / `3306` / `mediawiki` / `mediawiki` | |
| `MW_REDIS_HOST` / `MW_REDIS_PORT` / `MW_REDIS_PASSWORD` | | | Unset falls back to APCu plus database-backed sessions |
| `MW_SITENAME` | | `MediaWiki` | |
| `MW_LANGUAGE` / `MW_TIMEZONE` | | `en` / `UTC` | |
| `MW_SERVER` | | `https://$RAILWAY_PUBLIC_DOMAIN` | Set for a custom domain |
| `MW_ANON_EDIT` | | `false` | Let anonymous visitors edit |
| `MW_PUBLIC_REGISTRATION` | | `false` | Let visitors create their own accounts |
| `MW_PRIVATE_WIKI` | | `false` | Require login to read anything |
| `MW_ENABLE_UPLOADS` | | `true` | |
| `MW_MAX_UPLOAD_SIZE` | | `104857600` | Bytes; raise `PHP_UPLOAD_MAX_FILESIZE` with it |
| `MW_SMTP_HOST` / `MW_SMTP_PORT` / `MW_SMTP_AUTH` / `MW_SMTP_USER` / `MW_SMTP_PASSWORD` | | | Unset disables SMTP delivery |
| `MW_EXTENSIONS` | | see `LocalSettings.php` | Comma-separated bundled extensions; unknown names are skipped |
| `MW_DEFAULT_SKIN` | | `vector-2022` | |
| `MW_USE_INSTANT_COMMONS` | | `false` | Use files from Wikimedia Commons |
| `MW_DEBUG` | | `false` | Exception detail and a debug log on stderr |
| `PHP_MEMORY_LIMIT` / `PHP_UPLOAD_MAX_FILESIZE` / `PHP_POST_MAX_SIZE` | | `384M` / `100M` / `110M` | |
| `APACHE_MAX_REQUEST_WORKERS` | | `12` | Sized for Railway's quota, not the host |

## Notes

- The uploads volume belongs to the web service. Railway volumes are strictly one
  service each, so the job runner has no access to files — leave `$wgEnableAsyncUploads`
  and copy-uploads off, which is MediaWiki's default.
- `update.php` runs on every web boot, so the floating `mediawiki:latest` tag can move
  to a new release without leaving the schema behind.
- The first administrator is created only while the user table is empty. Change the
  password from `Special:ChangePassword` afterwards; editing `MW_ADMIN_PASSWORD` later
  has no effect.

## Licence

The container layer here is MIT. MediaWiki itself is GPL-2.0-or-later.
