# Engine 1.0 → 2.x migration

Moves a host running PanelAlpha Engine **1.0.x** (the `shared-hosting` engine, `v1.0`
branch) to a **fresh Engine 2.x install** on the same host, and carries every account
across: core records, tenant databases and their users, site files, certificates,
crontabs and PHP settings. Engine 1.0 is set aside untouched, so going back is one
command.

This is not an in-place upgrade, and the 2.x installer refuses one on purpose
(`In-place upgrade from PanelAlpha Engine 1.0 to 2.0 is not supported`). 2.x keeps
core's own data in SQLite, renames every service, and serves sites through
nginx-proxy. The migration installs 2.x clean, with its defaults, and loads 1.0's data
into it.

Proven on `engine-v1.mg-test2.com` on 2026-12-02: 1.0.23.6 → 2.4.0, 6 accounts,
8 WordPress sites, 8 databases. Run forward, rolled back, then run forward again with
these scripts. Results are in [Measured](#measured).

## What carries over, and what does not

| Carried over | How |
|---|---|
| Accounts (`users`), domains and aliases, databases, database users, SSO users, FTP/SFTP accounts, IP tables | rows copied into 2.x's core with their ids, `import-core.php` |
| Tenant databases | `mariadb-dump` → 2.x `sites-db`; every table's row count and `CHECKSUM TABLE` is compared after loading, **before** any site starts |
| Database users and grants | `SHOW CREATE USER` / `SHOW GRANTS`, so passwords move as hashes and sites keep their `wp-config.php` credentials |
| Site files | not copied: `/home/<account>` stays where it is, and linux users keep their UIDs |
| Certificates | `users/<account>/ssl-certs`. Let's Encrypt lineages stay in `/etc/letsencrypt` |
| Crontabs, PHP `custom.ini` | per account, from `users/<account>/` |
| ModSecurity mode and custom rules | `settings.modsec` + `rulesets/custom/rules/custom.conf` |
| API tokens | kept (hashed), with new ids, owned by 2.x's root admin |

| Not carried over | Why |
|---|---|
| Webserver choice (OpenLiteSpeed / Apache / LiteSpeed / nginx) | 2.x supports `nginx-proxy` only. Each account runs 2.x's `engine-user-php-fpm-apache` image behind it |
| `server_metrics` history | host metrics, not account data. 2.x starts its own |
| `license_key`, `package_host`, `package_version` settings | 1.0's update channel. 2.x updates from GitHub |
| Host firewall rules | 2.x's installer moves the host from CSF to ufw + fail2ban, porting `csf.allow`/`csf.deny` rules it can |
| v1 API compatibility | 2.x serves most project routes under `/api/users` too, but `/api/csf/*` is gone (firewall is `/api/firewall/*`). Upgrade the panel with the engine |

## Before you start

- **Downtime.** Sites are down from the freeze in step 1 until step 3 has started the
  accounts. Measured: about 7.5 min with 2.x's images already on the host (export 197 s,
  install 77 s, import 169 s). A first install also pulls ~6 GB of images. Plan a window.
- **Disk.** Keep about 10 GB free. The 2.x images take ~6 GB, and 1.0's images stay
  for a rollback. The installer's own check asks for 20 GB, which a host keeping 1.0
  for rollback rarely has: pass `--no-disk-space-check`.
- **RAM.** 2.x ran fine on this 4 GB host with 6 accounts. Its default
  `MEM_LIMIT_CORE` is 6G, a limit and not a reservation.
- **Who calls the engine.** Anything that drives 1.0's API (a panel) gets errors
  during the window. Panel and engine are upgraded together.
- **Containers must reach the internet.** The installer runs `composer install` in a
  container, and on a CSF host a stale ruleset can leave containers without NAT. In
  that state sites on the host network still answer, so it goes unnoticed. Check before
  step 2: `docker run --rm alpine nslookup github.com`. If it times out, run
  `systemctl restart docker` (after any `csf -r`).
- Copy this directory to the host, for example to `/root/migration/`. Everything runs as root.

## Procedure

### 0. Snapshot what the host holds (read-only)

```bash
cd /root/migration
bash inventory.sh /root/migration/before
```

This records core records, tenant tables with checksums, database users and grants,
a sha256 of every file in every home, each account's crontab, PHP settings and linux
user, and every domain over HTTP and HTTPS (status, redirect, `<title>`, certificate).
It takes ~1-3 min. With `API_TOKEN=<token>` it also saves the API's answers.

### 1. Freeze and export Engine 1.0

```bash
bash export-v1.sh /opt/panelalpha/migration/v1
```

1. Stops the API, scheduler, FTP/SFTP, the webserver and every account. Databases stay up.
2. Exports core's records as JSON and dumps the tenant databases, their users and
   grants. Records a row count and checksum of every tenant table.
3. Saves account certificates, crontabs and PHP settings, plus host config (`/etc/csf`,
   `/etc/letsencrypt`, cron, monit).
4. Stops Engine 1.0 and copies its three volumes to `v1backup_*`. Each copy is checked
   against its original by the content hash of every file before the original is removed.
5. Moves `/opt/panelalpha/shared-hosting` to `/opt/panelalpha/shared-hosting-v1`.

It refuses a host that is not on 1.x, or one with an earlier export not rolled back.

### 2. Install Engine 2.x

```bash
curl -fsSL https://get.panelalpha.com/engine | sh -s -- --no-tui --no-disk-space-check --no-upgrade
```

The plain public installer. With `/opt/panelalpha/shared-hosting` gone it sees a fresh
host. `--no-upgrade` leaves the host's packages as 1.0 ran on them, which keeps a
rollback clean. It ends with `PanelAlpha engine has been successfully installed!`.
Check with `pae system:version`.

### 3. Import into 2.x

```bash
bash import-v2.sh /opt/panelalpha/migration/v1
```

1. Loads the tenant databases and their users, then compares every table's row count
   and checksum with step 1's. **Any difference stops the import before a site starts.**
2. Loads core's records (`import-core.php`, one transaction: all or nothing).
3. Restores certificates, crontabs, PHP `custom.ini` and the custom ModSecurity rules.
4. `project:rebuild --all` writes each account's 2.x stack and vhosts and starts it. It
   then runs what the 2.x installer runs over existing accounts on an update (network
   move, PHP config, CPU limits, domain config, `wp-config` restriction, quotas,
   ModSecurity, exim).

### 4. Verify

```bash
bash inventory.sh /root/migration/after --columns-from /root/migration/before
bash compare.sh /root/migration/before /root/migration/after
```

`--columns-from` reads 2.x's tables with 1.0's columns, so columns 2.x added do not
count as differences. Read [Expected differences](#expected-differences) before judging
the output.

### Rollback

```bash
bash rollback-v1.sh /opt/panelalpha/migration/v1
```

1. Stops 2.x and its accounts, and keeps its tree as `/opt/panelalpha/shared-hosting-v2-<time>`.
2. Restores 1.0's volumes from `v1backup_*` and its tree.
3. Turns ufw and fail2ban off and reinstalls CSF with 1.0's own `scripts/csf.sh`, then
   restores `/etc/csf`. Then it restarts CSF and **after it** Docker: a CSF restart
   flushes Docker's NAT and forwarding chains, and only a Docker restart writes them
   back. The first version of this script did it the other way round. Sites still
   answered, but every container lost outbound traffic, which the next install tripped
   over (`composer` could not resolve `api.github.com`).
4. Disables 2.x's boot units and starts 1.0 and every account.

Measured: 49 s, with the first version of the script. The CSF-then-Docker order was
fixed afterwards and proven by hand (a Docker restart brought back NAT, and containers
resolved again), but the corrected script has not been through a full rollback yet.
Afterwards `bash inventory.sh ... && bash compare.sh before <dir>`
shows 1.0 as it was. See [Measured](#measured).

Rollback brings back 1.0 **as it was at the freeze**. Anything written while 2.x ran
(orders, comments, uploads) is not carried back. Two residues of 2.x stay in the homes,
and 1.0 runs fine with both: a `~/.panelalpha/cron/` log directory, and `wp-config.php`
at mode 600 instead of 640/644.

### Clean up (once 2.x is accepted)

```bash
docker volume rm v1backup_core-storage v1backup_database-core-data v1backup_database-users-data
rm -rf /opt/panelalpha/shared-hosting-v1
```

Then remove 1.0's images (`docker image ls | grep -E 'engine-.*:2026|app-(nginx|database):2026'`)
and keep `/opt/panelalpha/migration/v1` as long as you want the export.

## Expected differences

`compare.sh` reports these after a correct migration:

| Area | Difference | Why |
|---|---|---|
| `admins` | `root`'s timestamps | 2.x creates its root admin at install. Tokens are re-pointed to it |
| `personal_access_tokens` | new ids, plus 2.x's own `claude` token | 2.x creates a token at install. Token hashes, names and abilities are unchanged |
| `settings` | only `modsec`/`exim` carried, plus 2.x's own | see the table above |
| `wp_options`, `wp_actionscheduler_*` | row counts and checksums | WordPress writes these on page loads and cron. The import's checksum gate is the exact comparison: it ran before any site started |
| `.lscache/`, `.panelalpha/cron/` files | added or changed | page cache and 2.x's cron log |
| `wp-config.php` mode | 640/644 → 600 | `projects:wp-config:restrict`: 2.x hardening |
| `.panelalpha` mode | 755 → 700 | 2.x hardening |

`compare.sh` already allows for two format-only changes: 2.x stores each cron job
base64-encoded behind `/entrypoint-init.d/cron-run` with `MAILTO=""`, so jobs are
compared decoded. And the webserver's own redirect page pads its `<title>`
differently (OpenLiteSpeed adds spaces and a `\r`), so titles are trimmed.

## Engine defects found on the way

- **`project:rebuild` cannot recreate a PHP-hosting account whose `docker-compose.yml`
  is missing.** It first asks the root broker for the account's running services, the
  broker refuses a compose file that does not exist (`pa-root: refused: ... does not
  exist`, exit 77), and the rebuild stops before writing one. `import-v2.sh` writes a
  `services: {}` placeholder, which the rebuild overwrites. Filed as engine#2843.
- 1.0's `scripts/get-database-core-root-password.sh` **stops `database-core` and
  restarts it through a recovery container** when `CORE_MYSQL_PASSWORD` is not in the
  environment it is run from. It is not a read. Read `.env` instead.
- The 2.x installer comment about keeping an existing MySQL core
  (`legacy-mysql-core`, "the updater adds it for you") is stale: the backfill went with
  `fa9c03e29a`. An in-place 1.0 → 2.x update would therefore start on an empty SQLite
  core. This migration does not depend on it. Filed as engine#2844.

## Measured

`engine-v1.mg-test2.com`, 2026-12-02. Debian 13, 4 GB RAM, no swap, 38 GB disk.
1.0.23.6 → 2.4.0 (public `main`, `7b49812e89`). 6 accounts, 8 WordPress sites
(2 of them stagings, one WooCommerce shop with 29 619 scheduled actions),
8 databases / 262 tables, 7 database users, 4.3 GB in the largest home.

| Step | Run 1 | Rollback | Run 2 (final scripts) |
|---|---|---|---|
| inventory (read-only) | 2m39s | | 1m06s (2.x side) |
| export, freeze to v1 aside | ~2m (the volume check had to be fixed by hand) | | **197 s** |
| 2.x install | ~4 min, images pulled | | **77 s**, images cached |
| import | 28 s + manual rebuild 96 s (placeholder fix) | | **169 s** |
| rollback to 1.0 | | **49 s** | |
| sites down | | | **~7.5 min** |

Verification of run 2 (`compare.sh v1-restored after`): **40 sections identical, 8
different, every one listed in [Expected differences](#expected-differences)**. In detail:

- core: `users`, `domains`, `mysql_databases`, `mysql_users`, `mysql_sso_users`,
  FTP/SFTP and IP tables identical in every v1 column. The JSON `details` text matches
  byte for byte.
- tenant databases: the import's gate matched **262/262 tables** (row count and
  `CHECKSUM TABLE EXTENDED`) before any site started. Database users, grants and
  password hashes identical.
- site files: content identical for `blogenginev1` and `studioenginev1` in full. The
  other four differ only in `.lscache/` and `.panelalpha/cron/`.
- accounts: cron jobs, PHP `custom.ini`, linux user and UID identical for all 6.
- visitors: all 32 URL/scheme pairs give the same status, redirect and title. All 16
  host names present the same certificate (same SHA-256 fingerprint).
- ModSecurity: `SecRuleEngine On`, the same rulesets, `custom.conf` byte-identical. A
  test XSS request gets 403.

After the rollback, the same comparison against the pre-migration snapshot showed 1.0
back as it was. The differences were v1's live activity since the restart and the two
residues listed under [Rollback](#rollback).
