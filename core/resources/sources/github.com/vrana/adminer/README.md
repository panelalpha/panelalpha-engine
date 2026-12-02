# Adminer (github.com/vrana/adminer)

A database client in one PHP file: a login form, then the tables of whatever
database that login can reach. Deployed with the shared PHP base image (Apache,
pdo_mysql/mysqli) and, at build time, the repository's own `compile.php`, which
inlines every driver, language and asset into a single `adminer.php`. That part
is the shipped `adminer` platform manifest, and this recipe extends it.

## The login a visitor gets

`database: mysql`, so every project gets the account's own MySQL database
(`<prefix>app`), its user, and a generated password, handed to the app as
`DB_HOST` / `DB_PORT` / `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` with the
host pinned in `extra_hosts`.

Adminer has no account of its own — the login *is* the MySQL user — so the
engine cannot generate it and the app hands it over:

- `files/panelalpha/adminer-login.sh` (start stage, before Apache) writes
  `DB_USERNAME` / `DB_PASSWORD` into `~/.panelalpha/adminer/login.env`;
- `credentials.written_by_app` has the engine take them from there after the
  first start, so `GET /projects/{name}/app-credentials` (MCP
  `app_credentials_get`) and `~/.panelalpha/app-credentials.env` name the login
  that works.

The visitor types that username and password at `/` and lands on the project's
database.

## What the plugin does (files/panelalpha/index.php)

`index.php` is Adminer's documented `adminer_object()` plugin, loaded before the
compiled `adminer.php`:

- the login form's **Server** and **Database** fields are filled from `DB_HOST`
  and `DB_DATABASE` and are read-only, so the only thing to type is the login;
- `credentials()` pins the connection to `DB_HOST`, ignoring the posted server.
  A free Server field would let any visitor point Adminer at any host the
  account can route to and read the error back — a scanner on a public preview.

`adminer.php` is denied over HTTP (`files/.htaccess`): served directly it is the
same client without the pin.

A release tag makes `compile.php` name its output `adminer-<version>.php`
instead of `adminer.php`; the build step handles both.

## Verifying by hand

```bash
. /home/<project>/.panelalpha/app-credentials.env
docker exec <project> docker logs project-app-1        # the start-stage line
```

The database is empty on a fresh project: Adminer opens on its "Create table"
form, and the user has `ALL PRIVILEGES` on that one database, so a visitor can
create, fill and query tables there. Nothing to install, and nothing of
Adminer's own to store — a redeploy keeps the database, not a session.
