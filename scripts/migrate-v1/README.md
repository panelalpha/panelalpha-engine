# Engine 1.0 → 2.x migration

Moves a host running PanelAlpha Engine **1.0.x** (the `shared-hosting` engine, `v1.0`
branch) to a **fresh install of this release** on the same host and carries every account
across: core records, tenant databases with their users and password hashes, site files,
certificates, crontabs, PHP settings, ModSecurity rules and the webserver. Engine 1.0 is set
aside untouched, so going back is one command, and the installer runs it on its own when
the move fails.

It is not an in-place update. 2.x keeps core's data in SQLite, renames every service and
runs accounts on its own stacks, so the move installs 2.x clean, with its defaults, and
loads 1.0's data into it.

Operators read [Moving from Engine 1.0](../../docs/02-getting-started/moving-from-engine-1.md).
This page is for whoever changes these scripts or has to run a step by hand.

## One command

```bash
curl --proto '=https' -fsSL https://get.panelalpha.com/engine | sh -s -- --migrate-v1
```

Without `--migrate-v1` a 1.0 host is refused as before, and the refusal names the flag. With
it, `scripts/installer.sh`:

| Step | Function | What it does |
|---|---|---|
| 1 | `migrate_v1_export` | clones the release, copies `scripts/migrate-v1` to `/opt/panelalpha/migration/bin`, and runs `inventory.sh` into `migration/before` |
| 2 | ″ | `export-v1.sh` into `migration/v1`: freeze, export, set 1.0 aside. `MIGRATION_ARMED=1` from here |
| 3 | the usual install | `ENGINE_OP=install`, so everything that follows is a fresh install |
| 4 | `migrate_v1_import` | `import-v2.sh`, then `inventory.sh` into `migration/after` and `compare.sh` into `migration/compare.txt` |
| — | `rollback_migration` | from the exit trap: any failure while armed runs `rollback-v1.sh` |

The disk check asks for 10 GB on a move (20 GB on a fresh install). Both inventories skip
per-file hashing, which on a big host takes longer than the move itself. The site files are
not touched by the move: `/home` stays where it is.

`--migrate-v1` with `--repo` is refused. Deploy once the move is done.

## The scripts

All run as root and work on their own, in this order.

| Script | Does |
|---|---|
| `inventory.sh <dir> [--columns-from <dir>] [--no-files]` | read-only snapshot. It covers core records with secrets hashed, from MySQL on 1.0 and SQLite on 2.x; every tenant table's row count and checksum (`table-checksums.sh`: `CHECKSUM TABLE`, or the values as text for a table with a `FLOAT` column, since `mariadb-dump` writes a `FLOAT` with 6 significant digits and its stored bits change on import); database users, grants and password hashes; each account's crontab, PHP `custom.ini` and linux user; every domain over HTTP and HTTPS (status, redirect, `<title>`, certificate fingerprint); and, without `--no-files`, a sha256 of every file in every home. `API_TOKEN=` adds the API's answers |
| `export-v1.sh [<dir>]` | stops the API, scheduler, FTP/SFTP, the webserver and every account. It exports core's records as JSON, the tenant databases, their users and grants (`SHOW CREATE USER`, so passwords move as hashes), and the per-table checksums. A view that no longer works stops `mariadb-dump`, so it is left out and its definition kept in `broken-views.sql`. It records the webserver and a LiteSpeed serial, and saves account certificates, crontabs, PHP settings, custom ModSecurity rules and host config (`/etc/csf`, `/etc/letsencrypt`, cron, monit). Then it stops 1.0, copies its volumes to `v1backup_*` (checked file by file before an original is removed) and moves the tree to `shared-hosting-v1`. A redirect of port 25 to 172.17.0.1, added by hand on a host rolled back by an older release, is removed: it would keep mail from 2.x's Exim |
| `import-v2.sh [<dir>]` | loads the tenant databases and users, then **compares every table with the export and stops before any site starts on a difference**. Loads core's records with `import-core.php`, all or nothing. Restores certificates, crontabs, PHP settings and ModSecurity rules. Puts 1.0's webserver back at the edge (`webserver.sh --proxy-server <it>`, which rebuilds every account on that webserver's stack and starts the internal nginx-proxy behind it), checks that the edge and internal-proxy links name that flow, or runs `project:rebuild --all` when 1.0 ran nginx-proxy. An account that cannot be rebuilt is tried once more and then named, here and at the end of the installer (`rebuild.log`, `not-rebuilt.txt`), and the move goes on; it fails, and 1.0 comes back, when more accounts fail than are rebuilt. Then runs what the installer runs over existing accounts on an update |
| `import-core.php <dir>` | runs inside core and inserts the rows with their ids. Columns 2.x dropped are reported, columns it added keep their defaults. Tokens keep their ids, which are part of every token (`<id>|<secret>`), and move under `Admin::rootAccount()`. Only the `modsec` and `exim` settings are carried. A row of an account 1.0 deleted, or of an IP subnet that is gone, is left out and named in the output, and 2.x's migrations that change rows run again over the imported ones, since at install they had none. It refuses a core that already has projects |
| `compare.sh <before> <after>` | per area, `SAME` or the diff. Cron jobs are compared decoded (2.x wraps each in `cron-run` with base64), page titles trimmed (OpenLiteSpeed pads its redirect page) |
| `rollback-v1.sh [<dir>]` | puts 1.0 back from any point after the export began: never set aside, set aside with 2.x half installed, or with 2.x running. It keeps 2.x's tree as `shared-hosting-v2-<time>`, restores the volumes, disables 2.x's boot units and turns ufw and fail2ban off. It reinstalls CSF with 1.0's own `scripts/csf.sh` and restores `/etc/csf`. Then **`csf -ra` and only after it `systemctl restart docker`**: a CSF restart flushes Docker's NAT, and the other order leaves every container without outbound traffic while sites on the host network still answer. Sysbox stays installed, and its package moves Docker's bridge from 172.17.0.1 to 172.20.0.1, so 1.0's Exim is pointed at the bridge as it is now (`exim-bridge.sh`), in its config and in the templates 1.0 writes it from |

By hand, the installer's own sequence is:

```bash
cd /opt/panelalpha/migration/bin     # or this directory, copied to the host
bash inventory.sh /opt/panelalpha/migration/before --no-files
bash export-v1.sh
curl --proto '=https' -fsSL https://get.panelalpha.com/engine | sh -s -- --no-tui
bash import-v2.sh
bash inventory.sh /opt/panelalpha/migration/after --no-files --columns-from /opt/panelalpha/migration/before
bash compare.sh /opt/panelalpha/migration/before /opt/panelalpha/migration/after
```

## What carries over, and what does not

| Carried over | How |
|---|---|
| Accounts, domains and aliases, databases, database users, SSO users, FTP/SFTP accounts, IP tables | rows copied into 2.x's core with their ids |
| Tenant databases | `mariadb-dump` → `sites-db`, checked table by table before any site starts |
| Database users and grants | as hashes: sites keep their `wp-config.php` credentials |
| Site files | not copied: `/home/<account>` stays, and linux users keep their UIDs |
| Certificates | `users/<account>/ssl-certs`. Let's Encrypt lineages stay in `/etc/letsencrypt` |
| Crontabs, PHP `custom.ini` | per account |
| Mail settings, the SMTP relay included | `settings.exim`, written to Exim's config by `system:exim:rebuild`. The sending domain (`sender_domain`) is left out: 1.0 sent every site's mail under it, 2.x keeps it for the server's own mail and refuses it from the sites |
| Which addresses a site sends from | any, as on 1.0: `mail.any_sender` is on for every moved account |
| ModSecurity mode and custom rules | `settings.modsec` + `rulesets/custom/rules/custom.conf` |
| Webserver | Apache, Nginx, LiteSpeed (with its serial) or OpenLiteSpeed come back at the edge (`webserver.sh --proxy-server`): they hold 80/443 and serve the PHP sites, and nginx-proxy runs behind them on 127.0.0.1:8099 |
| API tokens | kept with their ids and hashes, so a panel's token keeps working: Sanctum finds a token by the id it starts with |

| Not carried over | Why |
|---|---|
| `server_metrics` history | host metrics, not account data |
| `license_key`, `package_host`, `package_version` settings | 1.0's update channel |
| CSF itself | 2.x's installer moves the host to ufw + fail2ban, porting the `csf.allow`/`csf.deny` rules it can |
| v1 API compatibility | 2.x serves most project routes under `/api/users` too, but `/api/csf/*` is gone. Panel and engine are upgraded together |

**Edge mode.** A host moved with its OpenLiteSpeed, Apache, Nginx or LiteSpeed keeps that
server on 80/443 (`docker-compose.yml-webserver` names it) and serves its PHP sites as before.
The internal nginx-proxy (`docker-compose.yml-proxy-internal` →
`docker-compose.yml-proxy-internal-nginx-proxy`) answers on 127.0.0.1:8099 for Docker projects
and the panel, which the edge server's generic vhost sends there. Both links are needed: a 1.x
front without the internal link stays non-edge. The installer's front migration on a later
update leaves an edge-mode host alone (`internal_proxy_server`).

## Expected differences

What `compare.sh` reports after a correct move, and nothing else:

| Area | Difference | Why |
|---|---|---|
| `admins` | `root`'s timestamps | 2.x creates its root admin |
| `personal_access_tokens` | `tokenable_id` (2.x's root admin), and `last_used_at` of a token used between the snapshot and the freeze | ids, hashes, names and abilities are unchanged |
| `settings` | only `modsec`/`exim` carried, `exim` without its `sender_domain`, plus 2.x's own | see above |
| `sftp_accounts`, `mysql_sso_users`, `ip_assigned` | rows whose account no longer exists are gone | 1.0 kept them when it deleted the account. The SFTP server's `logins.conf` is rebuilt without them too |
| `users` | `mail_any_sender` is on; a disk or inode limit of `0` is `-1` | on 1.0 a site sent mail from any address; 1.0 read `0` as no limit, on 2.x it is a cap of zero |
| `wp_options`, `wp_actionscheduler_*` | row counts and checksums | WordPress writes them on page loads and cron. The import's gate is the exact check: it ran before any site started |

Without `--no-files` also: `.lscache/` and `~/.panelalpha/cron/` files (page cache and 2.x's cron
log), `wp-config.php` 640/644 → 600 and `~/.panelalpha` 755 → 700 (2.x hardening).

After a rollback, 1.0 shows the same two hardening changes and the cron log. 1.0 runs
fine with both.

## Engine changes that came with it

- **Redirect URL and force-HTTPS on Apache, Nginx, LiteSpeed and OpenLiteSpeed** are rendered
  by every driver (`siteRedirectTemplateVars`, in 2.5.0). Engine 1.0.23.6 stored both on
  every webserver but rendered them only on nginx-proxy: on Apache, Nginx and OpenLiteSpeed
  it answered 200 where they were set. After the move those sites answer 301 as configured,
  so `compare.sh` lists them as different.
- **Edge mode** (`webserver.sh --proxy-server`, design C) replaced the earlier
  `--classic-only` switch, which left no nginx-proxy and refused a host with Docker
  projects. It seeds the LiteSpeed/OpenLiteSpeed default config into the empty config
  directory itself.

## Known defects worked around

- `project:rebuild` cannot recreate a PHP-hosting account whose
  `docker-compose.yml` is missing (the broker refuses the running-services query, exit
  77). `import-v2.sh` writes `services: {}`, which the rebuild overwrites.
- Comments claim the updater keeps an existing MySQL core with
  `legacy-mysql-core`; that backfill is gone. The move does not depend on it.
- 1.0's `scripts/get-database-core-root-password.sh` **restarts `database-core`** when
  `CORE_MYSQL_ROOT_PASSWORD` is not in its environment. It is not a read. These scripts read
  `.env` instead.

## Measured

`engine-v1.mg-test2.com`, 2026-12-02. Debian 13, 4 GB RAM, no swap, 38 GB disk.
1.0.23.6 (OpenLiteSpeed, 6 accounts, 8 WordPress sites, one of them a WooCommerce shop with
29 619 scheduled actions, 8 databases / 262 tables, 4.3 GB in the largest home) → 2.4.0 plus
these changes, run as `--migrate-v1` from the get.panelalpha.com wrapper.

| Phase | Time |
|---|---|
| snapshot, 1.0 still serving | 1m43s |
| **sites down**: freeze → export → install → import and table check → accounts rebuilt behind OpenLiteSpeed | **~7m25s** (14:49:51 → ~14:57:15) |
| after-snapshot and comparison, sites up | 1m20s |
| whole command | 631 s |

With 2.x's images already on the host. A first move also pulls about 6 GB of images, and
the installer's `apt-get upgrade` runs unless `--no-upgrade` is passed.

Result: `compare.sh` showed **34 areas the same and 4 different**, the four in the table
above. All 32 URL/scheme pairs gave the same status, redirect and title, HTTP→HTTPS 301s
included. All 16 host names presented the same certificate. Cron jobs, PHP settings and linux
users matched for all 6 accounts, and database users, grants and password hashes too. Sites
answer `server: LiteSpeed` with LSCache hits as on 1.0.

Failure path, also run: an import that failed after the export
(`No root admin in this core`, since fixed) triggered the automatic rollback. 1.0.23.6
was back and serving with no operator action. `rollback-v1.sh` by hand took 34 s, and
compared with the pre-move snapshot it restored users, domains, grants, password hashes,
every site response and every certificate identically, with containers reaching the
internet.
