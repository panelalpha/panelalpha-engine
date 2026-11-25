# DooTask (github.com/kuaifan/dootask)

Task and project manager with chat: Laravel on LaravelS (Swoole) in
`kuaifan/php:swoole`, behind nginx on `APP_PORT` 2222, with MariaDB, Redis and
DooTask's appstore.

## Deploying

Deploy as is, open `/login` and sign in as `admin@dootask.com` with the
password the engine generates (`DOOTASK_ADMIN_PASSWORD`): read it with
`GET /projects/{name}/app-credentials` (MCP `app_credentials_get`).

## What the recipe does

Upstream's compose file expects `./cmd install` to have run first. The engine
does not run it, so the recipe does its steps:

- `hooks/prepare.sh` writes `.env` from `.env.docker`, as `./cmd install` does.
  `.env.example` is the bare-metal template (`DB_HOST`/`REDIS_HOST`
  127.0.0.1, `DB_USERNAME=root`, `APP_DEBUG=true`, no `LARAVELS_LISTEN_PORT`
  or `APP_ID`): with it, php's health check curled port 80, MariaDB refused
  to create the user `root` and LaravelS started in development mode. The
  database passwords, `APP_ID` and `APP_KEY` are generated once into
  `~/.panelalpha/dootask/secrets.env`, outside `~/project`, which every
  redeploy empties.
- `overrides/docker-compose.override.yml` adds a one-shot `install` service in
  the php image, and php waits for it to finish. It runs
  `files/panelalpha/dootask-install.sh`: `composer install` (the checkout has
  no `vendor/`, so LaravelS could not start), tried up to 3 times because
  GitHub's zipball API now and then answers one of the ~150 packages with a
  500 or 504, with composer's cache on the named volume `composer_cache`;
  then `migrate --seed` (every seeder checks before it writes) and
  `files/panelalpha/dootask-login.php`.
- `dootask-login.php` gives the seeded admin the engine's login and the seeded
  test user (`test@dootask.com`) a random password, using `repassword.sh`'s
  hash, `md5(md5(password) . encrypt)`. It changes a user only while it still
  has its public seeded password, so a password changed in DooTask stays.
- MariaDB's data moves from `./docker/mysql/data` (inside `~/project`) to the
  named volume `mysql_data`.

## Known limits

The engine removes the appstore's host docker socket mount, so the appstore
runs but cannot install DooTask plugins. No SMTP is set up.
