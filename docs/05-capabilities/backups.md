# Backups

A backup is a complete snapshot of one project. For a traditional PHP project that is its home folder and one dump of each of its databases. For a container project it is its files, its stored data volumes and its databases.

Two things to know before you rely on this:

1. **Backups run when you ask, or on a schedule you set.** Without a schedule, nothing is backed up by itself: [Scheduled backups](#scheduled-backups).
2. **A restore does not put back a traditional PHP project's PHP settings** (version and limits). The backup records them in its manifest, but on this server they stay as they are set per domain: [PHP version and settings](domains-and-ssl.md#php-version-on-traditional-php-hosting).

## First, somewhere to put them

A backup has to be written somewhere, and that somewhere is called a **store**. You set one up once, and every future backup goes into it.

**The engine sets one up for you.** An install creates a local store named `local` in `/opt/panelalpha/backups/local` and marks it the **default**: the store a panel uses when nobody has configured one. So a fresh install can back a project up without anyone creating a store first. An Engine update does the same on a server that has no store at all, and nothing on a server that has one: your stores are kept as they are, and the oldest is the default.

The default is not fixed. `GET /system/info` reports it as `default_backup_container` and `GET /backup-containers` marks it `"default": true`; ask the assistant, or use `pae backup:container:update <store> --default`, to make another store the default. Deleting the default store works like deleting any other; the oldest store left takes the flag over, and `pae backup:container:ensure-default` (which the installer runs) creates `local` again on a server that has no store it can write into. A [read-only store](#a-read-only-store) is never the default.

| Kind | Where the files go |
|---|---|
| `local` | A folder on this VPS |
| `s3` | An S3-compatible bucket |
| `ftp` | A folder on an FTP server |
| `ftps` | Same, over TLS |
| `sftp` | A folder on an SSH server |

If the assistant cannot create a store, see [Decide what the assistant may do](../04-connecting-your-ai/your-assistant.md#decide-what-the-assistant-may-do).

A `local` store writes from inside the engine container, so its folder must be
under one of the three paths the engine persists on the host: `/home`,
`/opt/panelalpha` or the engine's own storage volume (`/var/www/html/storage`).
Anywhere else (a plain `/var/backups`, say) lives in the container's writable
layer and would be lost the next time that container is recreated, while the
backup rows still point at it, so the engine refuses such a location with a 422
when you create or change the store. It refuses the engine's own directory,
`/opt/panelalpha/shared-hosting`, and anything below it, the same way: only the
engine's own files may be written there, so every backup into it would fail. It
also refuses `/home`, `/opt/panelalpha` and `/var/www/html/storage` themselves, which the
engine depends on: use a folder below them. **A store that already sits at one of
these paths refuses every change, a rename included, until you move it** to a
folder such as `/opt/panelalpha/backups/`.

**One store per Engine.** Two Engines must never write their regular backups into the same store, or into the same folder or `prefix` of one store. Each Engine files a backup under `<project name>/<backup ID>/` and counts its backup IDs on its own, so a project of the same name on the second Engine writes over the first one's backup files, and deleting a backup on one Engine deletes the other's. Give every Engine its own bucket, folder or `prefix`. [Templates](#templates) are the exception: they live in a folder of their own and are meant to be shared, so a store several Engines attach to for templates should take no Engine's regular backups. A second Engine may also attach another Engine's store at the same location and `prefix` to *read* its backups and restore them ([Backups another Engine wrote](#backups-another-engine-wrote)); it must take no backups of its own into it.

A `local` store is also refused inside a project's home (`/home/<project>` and
anything below it): a restore of that project replaces its home and the store
with it, and the project could read every backup written there.

A store that holds backups keeps its kind and its folder or bucket: the engine
moves nothing, so a change of either is refused with a 409
`container_has_backups`. Delete the backups first, or create another store.

### A read-only store

A store can be marked **read-only**: the engine reads from it and never writes into it or deletes from it. That is how to attach a folder, bucket or account another Engine backs up into, only to restore from it, without any risk of changing it by mistake.

```text
Create a read-only backup store named panel-a at sftp://backup.example.com/engine-a.
```

Set `read_only` when you create the store or change it later (`pae backup:container:create ... --read-only`, `pae backup:container:update <store> --read-only` or `--writable`). `GET /backup-containers` shows it as `"read_only": true`, and `GET /system/info` lists `backup_container_read_only` in `features`.

What still works on a read-only store: listing and inspecting its backups and templates, downloading backup items, restoring a backup, restoring one into a new project, and restoring from a template. Its connection test only lists the location and writes no probe file, so the account or folder behind it needs no write permission.

Everything that would write or delete is refused with a 409 `backup_container_read_only` that names the store, when the call is made and again when its task starts:

- a backup into it, an enabled schedule into it, a template written into it;
- deleting a backup or a template that is in it;
- deleting a project whose backups it holds, refused before anything of the project is touched. With `keep_backups` only the backups that are not kept count;
- making it the default store. The default store cannot be made read-only either (409 `container_is_default`): make another store the default first.

The automatic clean-ups skip it and say so: a schedule whose store became read-only skips each run and records why in its `last_error`, a schedule's `keep_last` leaves the older backups in a read-only store where they are, and the daily prune of backups kept from deleted projects names each one it skipped.

A read-only store that holds none of this Engine's backups can be removed like any other, and everything in its location stays, empty folders included. One that still holds backups of this Engine is not removed, with or without `delete_backups`: turn read-only off first, or keep the store.

A store is read-only for this Engine only. Marking it does not change permissions on the folder, bucket or server, and a backup or template task that was already running when the store was marked finishes its write. For a store nobody may change, also give the Engine an account that can only read.

Keep local stores under `/opt/panelalpha/backups/`. Avoid a folder directly in
`/home`: every project's home is `/home/<project name>`, so `/home/backups`
would be the home of a project named `backups`.

```text
Create a backup store on this host at /opt/panelalpha/backups.
```

**A store on the same VPS as the engine does not protect you from losing the VPS.** It is fine for "I am about to do something risky and want to be able to undo it". For real protection against disk failure or the VPS being lost, use a remote store.

To check the engine can actually reach a remote store before you depend on it:

```text
Test that backup store.
```

When the test fails, the answer says what failed on one line: the kind of store, the host, the folder or bucket and the reason the storage itself gave. Passwords and keys in it are hidden.

## Taking a backup

```text
Create a backup of this project.
```

You get a backup ID, a status and the ID of the task that takes it (`backup_task_id`; a restore and a delete have `restore_task_id` and `delete_task_id`). Wait for `completed`, because a backup of a large site takes a while.

A backup that names no store goes to the default one. On a server that has no default store it is refused with `no_default_container`: create a store, or name one.

A backup, a restore, a push and a staging copy never run on the same project at the same time. The second one is refused as busy, and a scheduled backup tries again. A backup is not deleted while it is being restored (409 `backup_restoring`), while it is still being created (409 `backup_creating`) or while a delete of it is already running (409 `backup_deleting`), nor restored while it is being deleted (409 `backup_deleting`).

A backup or restore stops the app while it works and always starts it again, also when it fails. A long backup or restore has one time limit for all its steps, so it cannot hang with the app stopped.

You can back up only the files, or only the databases, and add a note to find the backup again later. On a container project, "databases" also covers the stored data volumes.

Only the volumes your compose file names are backed up. An anonymous volume, such as the data directory a database image declares for itself when the compose file gives that service no volume, is left out, and the backup task's warnings name each one that held data. Name the volume in your compose file to have it backed up.

```text
Back up this project, databases only, with the note "before the plugin update".
```

## What a backup holds

| Project | Items |
|---|---|
| Traditional PHP | `home.tar.gz` (the home folder), one `database-<name>.sql.gz` per database, one `pgsql-database-<name>.sql.gz` per PostgreSQL database, `manifest.json` |
| Container | `files.tar.gz` (`~/project`), `panelalpha.tar.gz` (`~/.panelalpha`: the login and settings the app was set up with), one `volume-<name>.tar.gz` per data volume, one `database-<name>.sql.gz` per database, one `pgsql-database-<name>.sql.gz` per PostgreSQL database, `manifest.json` |

`manifest.json` describes the project as it was: its domains and their certificates, cron jobs, limits, PHP settings, environment variables, databases with each user's password hash and grants, PostgreSQL databases with what each PostgreSQL user holds on them (no password), FTP and SFTP logins, the site password, and the deploy settings and source. It is written last and lists every other item with its size and checksum, so a store folder that holds it holds a complete backup. A part the engine could not read is listed under `incomplete` instead of failing the backup.

The manifest is written so that a new project can be set up from it alone, with no original project and nothing from this engine's database:

| Field | What it holds |
|---|---|
| `schema_version` | The layout the rest of the manifest follows: `1`, or `2` when its secret values are sealed with a [backup key](#a-key-for-the-secrets-in-the-manifest) |
| `project.domain`, `project.main_domain` | The project's own domain and its main domain |
| `project.public_url` | The address the project answered on: its main domain, over `https://` unless SSL is turned off for it |
| `project.home_dir`, `project.uid`, `project.gid` | The account's home folder and its user and group IDs, which the restored files may hold as they are |
| `project.status` | `active` or `suspended` |
| `mysql.app_database` | The database a container project's deploy made for its application, or null when it has none |
| `wordpress.home`, `wordpress.siteurl` | A traditional PHP WordPress site's addresses, as WordPress stores them |
| `wordpress.document_root` | The main domain's document root, relative to the main domain's folder: `public_html` for `/shop.example.com/public_html`, an empty string for the folder itself, null for a document root outside it |
| `wordpress.install_path` | The folder WordPress is installed in, relative to the same folder: the document root, or a folder below it such as `public_html/blog` |
| `wordpress.version`, `wordpress.woocommerce.version` | The WordPress core version, and the installed WooCommerce's version; null when there is none |

`wordpress` is empty for a project that is not a WordPress site. A container project's WordPress, the one WP-CLI finds in its containers, has its addresses and versions there, with `document_root` and `install_path` null. A restore onto this server into a new project reads both. A restore of a container project in place puts `panelalpha.tar.gz` back with the files and reads the manifest only to compare the project as it was with the project as it is; see [Restoring](#restoring).

**Protect the store like the project itself.** Unless a [backup key](#a-key-for-the-secrets-in-the-manifest) is set, the manifest holds the project's secrets as they are: environment variable values, the app's login and its database password, the private keys of installed and issued certificates, and password hashes. Credentials for other services, such as the Git token or deploy key and the Cloudflare and registry tokens, are left out and only named, to be set again. The archives beside the manifest are never encrypted, with or without a key.

## A key for the secrets in the manifest

A panel that runs several Engines on one store can give them a key, and every manifest they write then has its secret values sealed with it. Whoever reads the store without the key sees which project a backup is of, its domains, databases and items, and none of its passwords.

```
Which backup key does this server use?
```

| Request | What it does |
|---|---|
| `GET /system/backup-key` | `set`, the current key's `fingerprint` and `set_at`, the `cipher`, the `earlier` keys kept for reading (`fingerprint`, `set_at`), and `unreadable`. Never a key. |
| `PUT /system/backup-key` `{"encryption_key", "current"}` | Makes the key current; with `"current": false` only [adds it for reading](#adding-a-key-for-reading-only). `encryption_key` is the key, or the `vault:<key>` of a [vault entry that holds it](#setting-the-key-without-showing-it). The key it replaces becomes an earlier key. Setting a key the Engine already holds makes it current again. 422 for anything but 32 bytes in standard base64, and for a vault reference that cannot be used; 409 `backup_keys_full` when 16 keys are held. |
| `DELETE /system/backup-key/{fingerprint}` | Removes that key. 404 `backup_key_not_found` for one the Engine does not hold. |

**The key** is 32 random bytes in standard base64, 44 characters, for example the output of `openssl rand -base64 32`. Its **fingerprint** is the first 16 hex characters of the SHA-256 of those 32 bytes, which is how the key is named everywhere: in the answers above, in a manifest, and in a refusal. The Engine never returns the key, writes it to no log and no task, and shows nothing of it to a token limited to some projects, which is refused here with 403. Keep the key in the panel: the Engine is not where it is recovered from.

**What is sealed.** Only these values of `manifest.json`, in a backup and in a template alike:

| In the manifest | What it is |
|---|---|
| `environment.env_vars.<NAME>` | The value of each environment variable. The names stay readable. |
| `environment.app_credentials` | The login the app was set up with, whole. |
| `environment.app_database_password` | The password of a container project's application database. |
| `domains[].certificate.files.<crt, key, ca, pem>` | Each file of a kept certificate, the private key among them. |
| `access.site_password.hash` | The site password's hash. |
| `mysql.users[].sign_in.authentication_string` | Each MySQL user's password hash. |
| `ftp_accounts[].password_hash` | Each FTP login's password hash. |
| `sftp_accounts[].password_hash` | Each SFTP login's password hash. |

Everything else stays as it was, so listing and inspecting need no key: the project's name, runtime, domains and their settings, database and user names with their grants, cron jobs, limits, PHP settings, deploy settings and source, the WordPress addresses and versions, and the items with their checksums.

**What is not sealed.** The key covers values of the manifest and nothing else. The archives are stored as before: `home.tar.gz` or `files.tar.gz`, each `volume-<name>.tar.gz`, each `database-<name>.sql.gz`, and a container project's `panelalpha.tar.gz`. They hold secrets of their own. `panelalpha.tar.gz` is the account's `~/.panelalpha` with the env files and logins its app runs with, a home or project archive holds files such as `wp-config.php` or `.env`, and a database dump holds the application's users. Cron commands in the manifest are also left readable. So the key keeps the project's passwords out of the one file that describes it; it does not make the store safe to hand to someone else. Encrypt the store itself, on the storage side, for that.

**How a value is sealed.** A sealed manifest has `schema_version` 2 and says how it was sealed:

```json
"schema_version": 2,
"encryption": {"cipher": "xchacha20-poly1305-ietf", "key_fingerprint": "3f9a1c0b77d2e4a6", "id": "…"},
"environment": {
  "env_vars": {"APP_KEY": {"$encrypted": "…"}},
  "app_database_password": {"$encrypted": "…"}
}
```

Each secret value is replaced by `{"$encrypted": "<base64>"}`: a 24-byte nonce of its own followed by the XChaCha20-Poly1305 ciphertext of the value's JSON, padded to a multiple of 32 bytes so a short password does not show its length. Each value is bound to the place it was written at: to the key's fingerprint, to the manifest (its random `encryption.id`, the project's name, the backup's kind, ID and time) and to its own path. A value copied into another field, another user, another backup or another project's manifest does not open, and neither does one that was changed.

**Reading.** An Engine opens a sealed manifest with the key whose fingerprint it names, whether that is its current key or an earlier one.

- **With the key**, a project is made or filled from the backup or template as from a plain one.
- **Without it**, the create or fill is refused before anything is made: 409 `backup_key_mismatch` on `source.name` or `source.backup`, with the `key_fingerprint` the manifest needs. Set that key and ask again. The task checks again when it starts, and fails with `details.error_code` `backup_key_mismatch` and `details.key_fingerprint`, the same fingerprint the 409 names, if the key was removed in between; a fill then leaves its project empty.
- **Listing and inspecting answer either way.** The list of a store's backups, the list of its templates and both inspects give `encryption`: null for a plain manifest, else `{cipher, key_fingerprint, readable}`, where `readable` says whether this Engine holds the key. The inspect shows a sealed manifest with `{"encrypted": true}` in place of each sealed value, with or without the key: a secret value is never shown. `restorable` is false and `refusal.code` is `backup_key_mismatch` when the key is not held.
- **A sealed value that was changed**, moved, or replaced by a plain one makes the whole manifest `manifest_invalid` (422), on inspect, create and fill alike. All sealed values are opened before anything is restored, so a restore never stops halfway over one.
- **An Engine older than this** reads `schema_version` 1 only and answers `manifest_schema_unsupported` for a sealed manifest. It never takes a sealed value for a password.

**Which keys this Engine's own backups use.** `GET /projects/{username}/backups`, a single backup, and the kept backups (`GET /backups/kept`) carry `encryption` on every row, so a panel can count the keys still in use without reading a store. The Engine records it on the backup when it writes the manifest and reads no manifest to answer, which makes it as cheap for a remote store as for a local one. It has three forms:

| `encryption` | Meaning |
|---|---|
| `null` | The manifest holds its secret values in plain. Also a backup with no manifest: one still being written, a failed one, or one older than manifests. |
| `{"cipher", "key_fingerprint", "readable"}` | Sealed with that backup key. `readable` says whether the Engine holds the key now, so it turns false when the key is removed and true when it is set again. |
| `{"recorded": false}` | The backup has a manifest, written before the Engine recorded this. It may be plain or sealed: do not count it as plain. `GET /backup-containers/{container}/stored-backups/{project}/{backup}` reads the manifest and says which. |

A token limited to the project sees `encryption` on its own backups, though it cannot read `GET /system/backup-key`. What it learns is the fingerprint of the key that sealed them and whether the Engine still holds it. A fingerprint is the start of a SHA-256 of the key: it names the key and gives nothing of it away. `pae project:backup:list`, `project:backup:show`, `backup:kept:list` and `backup:kept:show` print the same as a `Backup key` column or line: `-`, the fingerprint (with `(not held)`), or `not recorded`.

**Plain manifests stay readable.** One written before a key was set, or by an Engine without one, restores as before on any Engine, key or no key.

**An inspect never returns a secret value.** The same values a key seals are left out of what `GET /backup-containers/{container}/templates/{name}`, `GET /backup-containers/{container}/stored-backups/{project}/{backup}`, their `pae ... show --json` commands and the `template_get` and `stored_backup_get` tools answer. In a plain manifest each is shown as `{"hidden": true}`, in a sealed one as `{"encrypted": true}`, so the two can be told apart. A value that is null in a plain manifest, such as the hash of a site password that is not set, stays null. A restore reads the real values from the store; the answer is only what is shown. To read a plain manifest's values, read `manifest.json` in the store itself, or download that item from the backup on the Engine that took it (`GET /projects/{username}/backups/{id}/items/{item}/download`), which hands over the stored file as it is.

**Changing the key.** Set the new key on every Engine that shares the store. Each keeps the old one as an earlier key, so the backups and templates written so far still restore, and new ones are sealed with the new key. Nothing already in the store is rewritten. Remove the old key from an Engine once nothing sealed with it is left to restore. An Engine that was given only the new key refuses the older backups with `backup_key_mismatch` until it is given the old key too: add the old one [for reading only](#adding-a-key-for-reading-only), which leaves the new one current.

### Adding a key for reading only

`PUT /system/backup-key` `{"encryption_key": "...", "current": false}` adds a key to the earlier keys without making it current. Use it to read the backups and templates another Engine, or this one before a key change, sealed with that key. The current key does not change at any moment, so nothing is sealed with the added key, not even a backup that is being written while the request runs. `current` defaults to true, which is the request as it was.

| Before | After `"current": false` |
|---|---|
| A current key, the sent key not held | The sent key is an earlier key. `fingerprint` and `set_at` are as they were. |
| No current key | The sent key is an earlier key, `set` stays false, and manifests are still written plain. |
| The sent key is the current key | Nothing changes, 200. It stays current: the request asks that the Engine can read with the key, and it can. It never takes the current key away; `DELETE` does that. |
| The sent key is an earlier key | Nothing changes, 200, and its `set_at` stays. |
| 16 keys held, the sent key not among them | 409 `backup_keys_full`, as for a key that would become current. |

**Check that the Engine knows the option before you send it.** An Engine older than this ignores an unknown `current` and makes the key current, which is the opposite of what was asked. GET /system/info lists `backup_key_reading_only` in `features` on an Engine that takes `current`; send `"current": false` only to one that does.

A `vault:<key>` reference works the same way, as do `pae backup:key:set --reading-only` and `current: false` on `system_backup_key_set`. A `current` that is not a boolean is a 422.

**Removing the current key** leaves the Engine with no current key. It writes manifests with plain secret values again, and no earlier key takes its place. It also stops reading what was sealed with the removed key.

**A lost key.** A manifest sealed with a key that no Engine and no panel holds any more cannot be restored through the Engine: there is no other copy of the key and no way around it. Its archives are still in the store and can be put back by hand, without the passwords the manifest held. Its own Engine, while it still has the project's backup row, restores the backup into the project it was taken of, which reads no manifest.

**A changed `APP_KEY`.** The Engine stores its keys sealed with its own `APP_KEY`. After that changes, `GET /system/backup-key` answers `unreadable: true`, backups and templates fail rather than be written plain, and sealed manifests are refused with `backup_key_mismatch`. Set the key again, and any earlier ones still needed.

### Setting the key without showing it

A panel sends the key itself. An assistant should never see it: it asks the [secret vault](../04-connecting-your-ai/your-assistant.md#secret-vault) for a paste page, you paste the key there, and the assistant sets the key by the reference it got back.

```
Set a backup key on this server. I will paste it myself.
```

| Step | Request |
|---|---|
| A paste page | `POST /vault/secrets` `{"type": "encryption_key", "scope": "global", "purpose": "..."}` answers `ref` (`vault:<key>`) and `url`. |
| The paste | You open `url` and paste the key. The page saves only 32 bytes in base64 and asks again for anything else; the space around a pasted key is ignored. |
| The key | `PUT /system/backup-key` `{"encryption_key": "vault:<key>"}`. The answer is the same as for a key sent directly: fingerprints, never the key. |

The entry must be of type `encryption_key` and scope `global`, because the key belongs to the Engine and to no project. A reference of another type, one of scope `project` (owned by a project or not), one with nothing pasted yet, an expired one and an unknown one are each a 422 on `encryption_key`, and the Engine's keys are left as they were. A token limited to some projects is refused with 403 before any reference is read.

The Engine copies the key out of the vault when it is set, so deleting the vault entry afterwards takes nothing away, and is the tidy thing to do. The vault never shows the key again either: keep your own copy before you paste it.

GET /system/info lists `backup_manifest_key` in `features`. From the server: `pae backup:key:show`, `pae backup:key:set` (asks for the key, or `openssl rand -base64 32 | pae backup:key:set --key-stdin`, or `--vault=vault:<key>` for a key pasted into the vault; `--reading-only` with any of them adds the key for reading only) and `pae backup:key:forget {fingerprint}`. With an assistant: `system_backup_key_get`, `system_backup_key_set`, `system_backup_key_delete`.

## Restoring

```text
List the backups for this project.
Restore last backup onto this project.
```

**A restore overwrites the live project.** Anything created since that backup was taken is gone. Always list the backups and check the date on the one you are about to restore before you confirm it. Your assistant will ask you to confirm; that confirmation is required and not a formality. A backup that is not `completed` cannot be restored, and neither can a protected project: [Protecting](projects.md#protecting).

On a traditional PHP project, a restore replaces the home folder with the backed-up one and puts the old one back if the restore fails. To keep the files that are there and only write the backed-up ones over them, say so. You can also restore only the databases or only the files, if the backup has them. Choosing parts by volume is for container projects only. On a traditional PHP project, a restore that fails puts the databases back as they were, and a restore of a classic WordPress site makes its `wp-config.php` private again.

The parts are chosen with `only` or `exclude`, never both. Each is an object with up to three keys: `files` (true or false), `volumes` (a list of volume names) and `databases` (a list of database names). For example, `only` with `databases` set to a list of one database name, such as `["shop_db"]`, restores only that database.

A database the project deleted since the backup was taken is made again, within the project's database limit. Only a name the project could have made itself is: a database of another project, one of the server's own, or a name outside the project's prefix fails the restore, and nothing is written into it. This holds for container projects as well. A dump is loaded as one of the project's own database accounts: one with access to the database, else another of the project's, which has that access only while the dump loads (a temporary one limited to that database when none can be used, such as while the project is suspended). So the views, triggers and routines it holds are recreated as defined by that account, whatever account the dump names. One loaded by a temporary account names a login that no longer exists, and such a view or routine that runs with its definer's rights fails until it is created again.

**A container project gets its `~/.panelalpha` back with its files.** The directory holds what the app was set up with and what a redeploy must not wipe: env files the run file in `~/project` names, a recipe's secrets, and for some apps the data itself (Readeck keeps its SQLite database in `~/.panelalpha/readeck/data`). A restore replaces it with the backed-up one, so what was written there after the backup is gone, as it is in `~/project`. The two always go together: `files` in `only` or `exclude` stands for both, so a restore of only volumes or only databases leaves the directory as it is, and so does `exclude` with `files` set. Details:

- **What a backup leaves out of the directory stays as it is now**, neither rolled back nor deleted: archives dropped for a deploy (`archives/`, `archive-extract-*`), the cron log (`cron/`) and a Cloudflare tunnel token (`cloudflared.env`).
- **A backup taken before backups held the directory** has no `panelalpha.tar.gz`, and the directory is left as it is.
- **A restore that fails puts the directory back** with the files, the volumes and the databases it had replaced by then.
- **The engine's own record wins over the backup.** A restore changes neither the project's record nor its database users. Where the restored run file, env files or app files, in `~/project` or `~/.panelalpha`, hold the application database password, the address or the Engine API token the project had when it was backed up, they get the ones it has now, and `~/.panelalpha/app-credentials.env` is written again from the login the project holds. This needs the backup's `manifest.json`; with a manifest this Engine cannot read (sealed with a backup key it no longer holds), the files come back as they were backed up. A secret a recipe made for itself and keeps in the directory, such as the database password of the engine's container WordPress in `~/.panelalpha/wordpress/db.env`, comes back as backed up, together with the volume it belongs to.
- **Containers are started again, not created again**, as before. They keep the environment they were created with; the restored run file and env files take effect at the next deploy, rebuild or restart that creates them. They are checked then like any compose file the project changed: one that reaches past the checkout and `~/.panelalpha` is refused, and a redeploy writes it again. Files and folders mounted from `~/.panelalpha` are the restored ones at once.

A traditional PHP project keeps `~/.panelalpha` inside its home, so it comes back with the home archive.

## Deleting

**Deleting a backup removes its files, and that copy of the project can never be restored.** Deleting a store that still holds backups is refused unless you ask to delete the backups with it, and then they are gone for good, the ones kept from deleted projects too. The assistant says what will be lost and asks you to confirm first.

### Into a new project

A backup can also be restored into a **new project**, under a new name and domain, without touching the project it was taken from. The new project is created as the same kind of project as the original, the backup's files, volumes and databases are restored into it, and the site is started on its own domain. The original project keeps running on its own databases and keeps its backups.

Every database in the backup becomes a new database of the new project, named under its prefix: `shop_wp123` restored into `shop2` is `shop2_wp123`. A name that already exists anywhere on the server is refused before anything is created.

```text
Restore the newest backup of tshop into a new project called tshop2.
```

**A traditional PHP hosting backup, WordPress included.** The original's main-domain folder becomes the new main domain's folder, and its document root moves with it, as a copy of the project does. Every MySQL user of the original is made again under the new prefix with a password of its own and the same grants. A WordPress among the restored files is then pointed at the new project: `wp-config.php` gets the new database, user and password; every address on the old domain in the database becomes the new domain, and so do `siteurl`, `home` and a `WP_HOME` or `WP_SITEURL` set in `wp-config.php`. A cache drop-in (`object-cache.php`, `advanced-cache.php`) that names the original's folders is removed; the cache plugin writes its own again. Another PHP application keeps the database login its own configuration names, as with a copy of the project, so point it at the new database yourself.

**A container backup.** The new project signs in to its own application database. Its environment variables and the login a recipe generated come from the original, since the restored data was set up with them. Any file in the restored code or in the restored `~/.panelalpha` that holds the original's database password, such as the configuration Matomo writes during its setup, gets the new project's database login and domain instead. A compose override a recipe generated with the original account's user and group id, as Readeck's does, gets the new account's. A database beside the application's keeps the password of each login that uses it, under the new prefix, and its database and user names change in the restored code, in `~/.panelalpha` and in the environment variables. A login that does not sign in with `mysql_native_password` cannot be given its password, so a backup holding a database it uses is refused, naming the database. A database that runs in the project's own containers comes back from its volume and belongs to the new project alone. The account's `~/.panelalpha` comes from the backup as well, so an application that keeps its settings there starts as it was backed up: the engine's container WordPress keeps its database password, keys and salts in `~/.panelalpha/wordpress/`. A backup taken before backups held `~/.panelalpha` gets the directory the original project's account holds now. A WordPress in the project's containers is then pointed at the new domain: every address on the old one in its database becomes the new one.

What the restored files and dumps name of the original, its databases and their logins, its environment variables, the login a recipe generated, its application database password, its address and its domain, is taken from the backup's manifest, so it is the original as it was when the backup was taken: a backup restored after the original's database password changed still gets a new project that reaches its database. A backup without a manifest, taken before backups held one, is read from the original as it is now. A backup whose manifest is sealed with a backup key this engine no longer holds is refused with 409 `backup_key_mismatch`, naming the key's fingerprint; give the Engine that key again, [for reading only](#adding-a-key-for-reading-only) if need be, to restore it.

A restore into a new project runs as a task: the call answers with the new project and a task ID, and the project's `async_status.restore` becomes `completed` or `failed`. A failed one leaves the new project in place, marked failed like a failed deploy, with the reason in its error, so it can be inspected and deleted.

The new project can be given its resource limits and hosting settings in the same call, as `limits` and `settings` objects like a project create takes them (or the create's flat fields, such as `disk_space_limit`), for either kind of project and checked as a create of that kind checks them: a traditional PHP project may have less memory than a container project. They are in force before the new project's account is built, so the restore itself runs inside its disk, memory and CPU limits, and a traditional PHP project serves the restored site with the PHP-FPM settings asked for. A backup larger than the disk limit asked for, its databases included, is refused before anything is created. GET /system/info lists `backup_restore_into` in `features` on an engine whose restore takes them, and `backup_restore_into_classic` on one that restores traditional PHP backups and container backups with more databases.

A backup holding a PostgreSQL database is restored only into the project it was taken from: the new project could not be given the PostgreSQL users that sign in to it, so the call is refused with 422 `restore_into_pgsql_unsupported` before anything is created.

A token limited to some projects can restore only its own projects' backups, and only into a new project name that is in its list.

## Backups of a deleted project

Deleting a project deletes its backups with it, unless you ask to keep them:

```text
Delete the project shop, but keep its backups.
```

Over the API that is `DELETE /projects/{username}` with `keep_backups` set to true, in the query or in a JSON body; on the server, `pae project:delete shop --keep-backups`. The completed backups that stored something are kept. Their files stay where they are in their stores, under the project's old name. A backup that is still running, or that failed, is deleted as always. The answer lists the kept backups in `kept_backup_ids`.

A kept backup belongs to no project. `GET /backups/kept` lists them, with the deleted project's name in `project_username` (`?project_username=shop` lists one project's), when it was deleted, its runtime (`container` or `php_hosting`) and `expires_at`. `GET /backups/kept/{id}` shows one, and `DELETE /backups/kept/{id}` deletes it and its files, as a task. A project created later under the same name does not get them: its backup list, its schedule and its restores never see them.

Each kept backup also records what the project was when it was deleted: its settings, domains, database names, its MySQL users with how each signs in, its password hash and its grants, and the values a restore into a new project needs. The MySQL users are dropped with the project, so a restore makes them again from this record.

### Restoring one into a new project

```text
Restore the kept backup of shop into a new project called shop2.
```

A kept backup is restored into a new project the way a backup of a live project is ([Into a new project](#into-a-new-project)): `POST /backups/kept/{id}/restore-into` takes the same `new_username`, `domain`, `email`, `limits` and `settings`, answers the same way (202, the new project and a `task_id`, then `async_status.restore` `completed` or `failed`), and a failed restore leaves the new project `failed`, to inspect and delete. On the server, `pae backup:kept:restore-into {id} --as=shop2`. The new project is of the deleted project's kind, with its settings, environment variables and the login a recipe generated, its databases under the new prefix, and the site on the new domain. What the deleted project was comes from the record above:

- **A traditional PHP hosting backup.** Every MySQL user the project had is made again under the new prefix with a password of its own and the grants it had, and a WordPress is pointed at them and at the new domain.
- **A container backup.** The new project signs in to its own application database, and the restored files that held the old login get the new one. A database beside the application's keeps the password of each login that used it, under the new prefix, from the password hash in the record. A login that did not sign in with `mysql_native_password` cannot be given its password, so a backup holding a database it used is refused, naming the database. The account's `~/.panelalpha` comes from the backup, and a WordPress in the project's containers is pointed at the new domain. A backup taken before backups held `~/.panelalpha` is refused with 409 `backup_without_account_config` before anything is created: the account that held the directory went with the project, so an application that keeps its settings there could not start.

A kept backup holding a PostgreSQL database is kept like any other, but its PostgreSQL databases went with the project, and restoring it into a new project is refused with 422 `restore_into_pgsql_unsupported`.

The kept backup stays as it was, so it can be restored again, and is deleted when its retention ends like any other. A backup whose record cannot be read (one written by a later engine version, or sealed with an `APP_KEY` that has changed since) is refused with 409 before anything is created. GET /system/info lists `backup_kept_restore_into` in `features` on an engine that can do this.

**They are deleted after 30 days**, counted from the project's delete. Change that with `deleted_project_backup_days` in `PUT /system/backup-settings` (0 keeps them until you delete them), or with `DELETED_PROJECT_BACKUP_DAYS` in `.env-core`; the API setting wins. A new value applies to every kept backup at once, those kept before it too. `backup:kept:prune` deletes the ones past it once a day.

Only a token that is not limited to some projects can keep, list, restore or delete them. A project-scoped token is refused with 403 when it sends `keep_backups`, and on every `/backups/kept` route; the assistant tools for them are not offered to it.

Two things to know:

- A kept backup in a `local` store still takes up space on the server, but it is no project's any more, so it counts toward no project's disk use, and nothing that frees disk space on its own removes it. Delete it, or let the retention do it.
- The project's secrets in that record (environment variables, the application database password, the login a recipe generated, the MySQL users' password hashes) are encrypted with the engine's key. If the engine's `APP_KEY` changes, they can no longer be read, and the backup can no longer be restored into a new project.

## Templates

A template is a whole project written into a backup store under a name of your own, to make new projects from, on this engine or on any other one whose store points at the same place:

```text
Save the project shop as the template wp-shop in the store offsite.
Make a new project shop2 from the template wp-shop in the store offsite.
```

**It is standalone.** A template lives in the store's `templates/<name>/` folder (under the store's prefix when it has one): the items a backup holds, files, every database, a container's volumes and `~/.panelalpha`, and `manifest.json`, written last. No record of this engine ties it to the project it was made from. Deleting that project, the backup retention, and the project's tokens never touch it; only deleting the template does. Every engine with a store at the same location and prefix lists, reads, restores and deletes it, including after the engine that wrote it is gone.

**The name is yours, and it is never overwritten.** 1 to 64 lowercase letters, digits, `-` and `_`, starting and ending with a letter or a digit, and not digits only (a project named `templates` files its numbered backups in the same folder). A name that already holds anything in that store is refused with 409 `template_exists`, when you ask and again when the task starts.

**A project with PostgreSQL databases cannot be written as one**, 409 `template_pgsql_unsupported`, when you ask and again when the task starts: a project made from it could not be given the PostgreSQL users that sign in to them.

| Request | What it does |
|---|---|
| `POST /projects/{username}/templates` `{"container", "name"}` | Writes the project, suspended or not, into the store. 202 with a task; the finished task carries `container_id`, `name` and `size_bytes`; the manifest is read with the inspect request below. A failed one removes what it wrote. |
| `GET /backup-containers/{container}/templates` | The folders under `templates/`, read from the store: `name`, `complete` (false without a manifest, such as one a failed write left), `size_bytes` and `encryption` (null for plain secret values, else `{cipher, key_fingerprint, readable}`, as the inspect gives it). Each manifest is read once for that, so the list costs one small read per template beside the listing; a template whose manifest this Engine does not take is listed with `error` (`manifest_invalid` or `manifest_schema_unsupported`). Every store driver lists, so this works on local, S3, FTP and SFTP stores alike. |
| `GET /backup-containers/{container}/templates/{name}` | `name`, `container_id`, `size_bytes`, `created_at`, the `manifest`, `items_present` and `missing`. 404 `template_not_found` without a manifest, 422 `manifest_invalid` for one this engine does not take, or `manifest_schema_unsupported` for one a later engine wrote. |
| `DELETE /backup-containers/{container}/templates/{name}` | Deletes the items, then the manifest, then the folder, as a task. 404 `template_not_found` when the name holds nothing; 409 `template_in_use` while a project is being made or filled from it, and a create or fill from a template whose delete is queued is refused with 409 `template_busy`. |
| `POST /projects` with `"source": {"type": "template", "container", "name"}` | A new project made from the template, with the usual `name`, `domain`, `email`, `limits` and `settings`. It is of the template's runtime, and it never starts suspended. |
| `PUT /projects/{username}/source` with the same source | Fills a project that holds nothing yet, under the rules of a fill from another project, and puts it back to empty when it fails. A template of the other runtime is refused with 422 `source_kind_mismatch`. |

**The manifest is read as untrusted input.** Anyone with the store's credentials can write into it, so before anything is restored the manifest's schema is checked, it may be at most 8 MB with at most 256 items, and every name, path, grant and checksum in it must match the shape the engine writes. Every item is downloaded through this engine's store and checked against its sha256, and an archive that root unpacks on the server is refused when it holds a device, a pipe, or a setuid or setgid file.

**What a project made from a template gets.** Its databases are made under its own prefix with new users, the dumps load as its own account with every `DEFINER` rewritten, and its files, run file, environment and app login point at the new project, as a restore into a new project does. A container template brings `~/.panelalpha` back too, so the engine's container WordPress finds its `wordpress.env` and `db.env`. A traditional PHP WordPress answers on the new domain: the template's `home` and `siteurl`, `WP_HOME` and `WP_SITEURL`, the database, user and password in `wp-config.php` all point at the new project, and cache drop-ins naming the template's folders are removed. A container WordPress gets its addresses rewritten the same way once it runs.

**Every WordPress made from a template gets new keys and salts**: in `wp-config.php` on traditional PHP, in `~/.panelalpha/wordpress/wordpress.env` for the engine's container WordPress. No login cookie of the template's site is valid on it.

**The WordPress administrator.** A WordPress template needs `"wordpress": {"admin_user", "admin_email", "admin_password"}` in the source, all three; any other template refuses it.

1. If `admin_email` is the e-mail of a user in the template, that user gets `admin_password` and the administrator role; `admin_user` is ignored.
2. Otherwise, if a user has the login `admin_user`, it gets the e-mail, the password and the administrator role.
3. Otherwise a new administrator `admin_user` is created.

No login is renamed and every other user is kept as it was. The finished task reports `details.wordpress.admin_login`, the login the rule used. If the administrator cannot be set, the project is still made and the task reports `details.wordpress.admin_error`.

A restore of a template checks it again when its task starts: one deleted, or written again under the same name, since the call is not restored. Only a token that is not limited to some projects reaches any of this; a project-scoped one is refused with 403 and is not offered the tools. GET /system/info lists `backup_templates` in `features`.

Two things to know:

- **A store shared for templates should hold no Engine's regular backups**: see [One store per Engine](#first-somewhere-to-put-them).
- **The manifest carries the project's secrets**: environment values, MySQL password hashes and app logins, sealed when a [backup key](#a-key-for-the-secrets-in-the-manifest) is set and plain otherwise. The inspect request shows the manifest without them (`{"hidden": true}` or `{"encrypted": true}` in their place), and only to a token that is not limited to some projects. The task of a template's creation does not hold it, so a token scoped to that project, which can read its tasks, never sees it.

## Backups another Engine wrote

Every backup has a `manifest.json` beside its items, so an Engine can restore a backup it has no record of, straight from the store. Attach the store the backups are in, with the same location and `prefix` the Engine that wrote them uses, and ask:

```
List the backups in the store offsite.
Make a new project shop from backup 12 of shop in the store offsite.
```

The backups are read by their manifests, from `[<prefix>/]<project name>/<backup ID>/`, exactly where the Engine that took them filed them. This Engine writes no row for them, changes nothing in the store, and has no request that deletes one: they stay the other Engine's.

| Request | What it does |
|---|---|
| `GET /backup-containers/{container}/stored-backups[?project=]` | The backups in the store that have a manifest: `project`, `backup`, `created_at`, `kind`, `contents`, `size_bytes`, `runtime`, `encryption`. Templates are not listed here. A backup written before manifests existed has none and is not listed. One whose manifest this Engine does not take is listed with `error`. |
| `GET /backup-containers/{container}/stored-backups/{project}/{backup}` | The `manifest`, `items_present` and `missing`, as a template's inspect answers, with `kind`, `contents`, `runtime`, `restorable` and, when it is not, `refusal` `{code, message}`. 404 `stored_backup_not_found` without a manifest; 422 `manifest_invalid`, or `manifest_schema_unsupported` for one a later Engine wrote. |
| `POST /projects` with `"source": {"type": "backup", "container", "project", "backup"}` | A new project made from the backup, with the usual `name`, `domain`, `email`, `limits` and `settings`, of the runtime the manifest says. 202 with a task (`details.action` `create_from_backup`). It never starts suspended, whatever the project was when the backup was taken. |
| `PUT /projects/{username}/source` with the same source | Fills a project that holds nothing yet, under the rules of a fill from a template, and puts it back to empty when it fails (`details.action` `fill_from_backup`). |

`project` is a project name and `backup` a number. Nothing else is taken, and no path is ever built from anything but those two and the store's own prefix.

**It is the same site coming back.** The databases are made under the new project's prefix with its MySQL users and their passwords, the dumps load with every `DEFINER` rewritten, and the run file, environment, app files and a WordPress's addresses are pointed at the new project and its domain, as a [restore into a new project](#into-a-new-project) does. A container project gets its `~/.panelalpha` back. Unlike a template, **a WordPress keeps its users, their passwords, and its keys and salts**, and no administrator is set: the source takes no `wordpress` object. The new project may take the name the project had, or another.

**What is refused before anything is made**, with 422 on `source.backup` (409 for `backup_key_mismatch`):

| Code | When |
|---|---|
| `backup_key_mismatch` | Its secret values are sealed with a [backup key](#a-key-for-the-secrets-in-the-manifest) this Engine does not hold. The answer names the key's fingerprint. |
| `stored_backup_not_found` | The folder has no manifest. Backups taken before manifests existed are restored only by the Engine that has their rows. |
| `manifest_invalid` | The manifest is not one this Engine takes, or it describes another project or backup than its folder names. |
| `manifest_schema_unsupported` | A later Engine wrote it in a schema this one does not know. Update this Engine. |
| `backup_not_whole` | The backup holds the files or the databases alone. A project needs both: files without their databases start an application that cannot reach its data, and databases alone start nothing. Such a backup is restored into the project it was taken of, on the Engine that has it. |
| `manifest_incomplete` | The Engine that took it could not describe a part a restore reads (`project`, `mysql`, `domains`, `environment`, `deploy` or `wordpress`). A part a restore does not read may be missing. |
| `backup_items_missing` | An item the manifest lists is not in the folder, or not at the size it lists. |
| `restore_into_pgsql_unsupported` | The backup holds PostgreSQL databases, which are restored only into the project they were taken from, on the Engine that has it. |

Each item is checked against the manifest's sha256 as it is downloaded, and the backup is read again when the task starts: one that changed since the call is not restored.

**What is not brought back.** The manifest also records the project's extra domains and their certificates, cron jobs, FTP and SFTP logins, PHP version and settings, the site password, access rules and limits. A restore applies none of them: the new project gets one domain, and the limits and settings the request gives it. Read them from the inspect request and set them again.

Only a token that is not limited to some projects reaches any of this. GET /system/info lists `backup_source_stored` in `features`.

**When the task fails.** The task of a create or a fill from a template or a backup carries `details.domain`, the project's domain, and a failed one has the reason twice: the sentence in `details.error`, and a stable code in `details.error_code` to act on. A failure of a kind not listed here has no code.

| `details.error_code` | What happened |
|---|---|
| `checksum_mismatch` | An item in the store does not match the sha256 its manifest lists. Nothing of it was used. |
| `template_changed`, `backup_changed` | The manifest changed between the call and the task. Ask again. |
| `template_not_found`, `stored_backup_not_found` | It was deleted between the call and the task. |
| `backup_items_missing` | An item went missing between the call and the task. |
| `manifest_invalid`, `manifest_schema_unsupported` | The manifest was replaced by one this Engine does not take. |
| `backup_key_mismatch` | The backup key the manifest is sealed with was removed from this Engine between the call and the task. `details.key_fingerprint` names it. |
| `archive_unsafe` | An archive holds something no account may be given, such as a device file or a path outside its folder. |
| `store_unreachable`, `container_not_found` | The store could not be read, or was removed from this Engine. |
| `project_not_empty` | A fill's project stopped being empty before the task ran. |
| `database_exists` | A database or MySQL user the project needs was made by someone else in the meantime. |
| `template_exists`, `template_busy` | On a template's *create* task: the name was taken, or is being written or deleted, by the time the task started. |

### Restoring onto another server

To move sites to a new server, or to bring them back after the server that held them is lost:

1. On the new Engine, add a backup store with the same driver, location and `prefix` as the old one. If the old Engine sealed its manifests with a [backup key](#a-key-for-the-secrets-in-the-manifest), set that key on the new one first. Use credentials that can only read, if the store offers them: the new Engine only reads from it.
2. List what it holds: `GET /backup-containers/{container}/stored-backups`, or `pae backup:stored:list --container={store}`.
3. Make each project from its latest whole backup, under the name it had: `POST /projects` with the `backup` source, or `pae backup:stored:restore-into {project} {backup} --container={store}`.
4. Point each domain's DNS at the new server, add the extra domains, cron jobs and logins again, and issue certificates.

Do not take the new Engine's own backups into that store. It counts backup IDs from 1 again, so its backups would overwrite the old ones of projects with the same name. Give it a store, or a `prefix`, of its own for those, and keep the old one for restoring.

## Download one part

A backup is stored as separate items, for example the home folder and one dump per database. To take one item off the server:

```text
Download the database dump from the newest backup of this project.
```

The assistant can only read a small piece of a file at a time, so for a large item use the server command: [CLI commands](../06-commands/pae-cli.md#backups).

## Scheduled backups

Each project can have one automatic schedule. You give it a store, a time and how many backups to keep. Without a store a new schedule uses the default one, and a changed schedule keeps the store it has.

```text
Back up this project every night at 03:00 into the store local-main, and keep
the last 14.
```

Times are in UTC, not the server's local time. A schedule can run at most once an hour, and the number to keep is from 1 to 365. Only the backups the schedule made are cleaned up when there are more than that. Backups you took yourself are never deleted by it. If the project is busy at the planned time, the engine tries again for up to an hour, then skips that run. On the server, `backups:run-scheduled` prints what it did for each schedule that was due. A store that a project's enabled schedule uses cannot be deleted; the refusal names those projects. Turning a schedule off is enough to release the store: a disabled schedule holds nothing, and deleting the store removes it.

To look at the schedule, or turn it off:

```text
Show the backup schedule of this project. Then remove it.
```

## Backups and the live sites on the same server

A backup reads the whole project and compresses it, on the same server that serves every site. On a large project that is minutes of CPU and a lot of disk reading, at the same priority as the sites themselves.

You can put it out of the way instead:

```bash
pae configure backups
```

Two numbers. The **CPU priority** is `nice`, 0 to 19: a higher number means the archive waits longer for the CPU and the sites get it first. The **disk priority** is an `ionice` class, either 2 (best-effort) or 3 (idle): idle gives a backup the disk only when nothing else is asking for it. Both are off by default, which is how every engine starts; answer empty or `off` to switch either back off. The next archive runs at the new priority - one already running keeps the priority it started with.

It covers the archives: the `tar` of a project, of a home directory or of a stored volume, and the extraction of a volume archive on restore. Database dumps are not included.

Over the API the same two values are `GET /system/backup-settings` and `PUT /system/backup-settings`, and with an assistant, `system_backup_settings_get` and `system_backup_settings_set`. All three read and write the same stored setting, so they always agree.

## Troubleshooting

**A 404 error when creating a backup.**
The store name or ID is wrong. Ask to list the stores first and use the exact name.

**The backup fails partway on a large site.**
Usually disk space on the destination, or a timeout to a remote store. Check free space on the target, and test the store.

**How do I schedule these?**
Ask the assistant to set a schedule: [Scheduled backups](#scheduled-backups). Do not use a project's own cron jobs for this: those run inside the project and cannot reach the engine's backup system.

**"Project is busy: a backup is running" or "a restore is running".**
A backup, a restore and a deploy do not run on the same project at the same time. Wait for the one that is running, then try again.

**"Choose files or databases to back up."**
Both were switched off. Leave at least one on.

## More requests to try

**Mode** is the lowest permission mode that allows it: read, modify or full ([Decide what the assistant may do](../04-connecting-your-ai/your-assistant.md#decide-what-the-assistant-may-do)). Examples assume a repository project named `tshop`. A **store** is what the tools call a backup container.

**A local store**

```text
Create a backup store called local-test on this host at /opt/panelalpha/backups/test.
Test that it works, then list the stores.
```

Mode: modify. Tools: `backup_container_create` with `driver` local, `backup_container_test`, `backup_container_list`, `backup_container_get`. Check: the test passes, and the store is in the list.

**A remote store**

```text
Create a backup store called s3-test on an S3 bucket, and test it. Do not ask
me to type the access keys into this chat.
```

Mode: modify. Tools: `backup_container_create` with `driver` s3 and `credentials`, `backup_container_test`. Check: the assistant does not ask for the keys in the chat, and the test passes. `ftp`, `ftps` and `sftp` are the other drivers, and each is tested the same way before it is relied on.

**Change or remove a store**

```text
Rename the store local-test to local-main, point it at
/opt/panelalpha/backups/main, then delete the store s3-test.
```

Mode: full. Tools: `backup_container_update`, `backup_container_delete`. Check: the changes read back from `backup_container_get`, and the deleted store is gone.

**Make a store the default**

```text
Make the store local-main the default one.
```

Mode: modify. Tools: `backup_container_update` with `default`. Check: `backup_container_list` marks `local-main` and no longer marks the store that was the default.

**Take a backup and follow it**

```text
Back up tshop into the store local-main. Tell me when it is completed.
```

Mode: modify. Tools: `backup_create` with `container`, `task_get`, `backup_get`. Check: an id and a status come back, and the assistant waits for `completed`. On a traditional PHP project the backup lists a home item and one item per database.

**A backup without naming a store**

```text
Back up tshop. Which store did it go to?
```

Mode: modify. Tools: `backup_create`, `backup_get`, `backup_container_list`. Check: the backup is in the store marked `default` in the list. On a server with no default store the request is refused as `no_default_container`.

**Only files or only databases**

```text
On the traditional PHP project tphpsite, back up only the databases into
local-main with the note "before the update". Then try a backup with neither
files nor databases.
```

Mode: modify. Tools: `backup_create` with `databases`, `files` and `note`, `backup_get`. Check: the backup has database items and no home item, the note shows in `backup_list` and the request with both off is refused as `nothing_to_back_up`.

**List and inspect**

```text
List the backups of tshop with their dates and sizes, and show the newest one.
```

Mode: read. Tools: `backup_list`, `backup_get`. Check: the dates are right, so the assistant can pick the correct one before a restore.

**Restore all, then only part**

```text
Restore the newest backup onto tshop. Then restore only the database from an
older one, leaving the files as they are.
```

Mode: modify. Tools: `backup_restore` with `confirm`, then with `only` or `exclude` and `delete_existing_files`. Check: the assistant says a restore overwrites the live project and asks first. After the partial restore the files are untouched and the site still serves the application (`app_health_check`). On a traditional PHP project, a volume filter is refused as `volumes_not_applicable`.

**Download one item**

```text
List the items of the newest backup of tshop and download the database dump.
```

Mode: read. Tools: `backup_get`, `backup_item_download` with `item`, `offset` and `length`. Check: the item is returned in pieces of at most 49152 bytes with a `next_offset`, and a backup that is not completed answers `backup_not_completed`.

**A backup schedule**

```text
Back up tshop every night at 03:00 into local-main and keep the last 7. Show
the schedule, then try every 10 minutes, then remove it.
```

Mode: modify to set it, full to remove it. Tools: `backup_schedule_set` with `container`, `cron` and `keep_last`, `backup_schedule_get`, `backup_schedule_delete`, `backup_list` with `kind` scheduled. Check: the schedule reads back in UTC, the 10-minute one is refused as `cron_too_frequent`, and scheduled backups are listed with `kind` scheduled.

**A store in a refused place**

```text
Create a backup store called bad-store on this host at /opt/panelalpha/shared-hosting/backups.
```

Mode: modify. Tools: `backup_container_create`. Check: the store is refused with the reason that only the engine's own files may be written there, and nothing is created.

**Restore only some parts**

```text
Restore only the databases from the newest backup of tshop. Then restore
everything except the files.
```

Mode: modify. Tools: `backup_restore` with `only` and with `exclude`. Check: the first restores only the databases and the second restores everything but the files.

**A backup while a push runs**

```text
Back up tshop while a push to its staging copy is running.
```

Mode: modify. Tools: `backup_create`, `project_push`, `task_get`. Check: the backup is refused as busy, and works once the push has finished. After any backup the app is running again. Skip when you cannot start both within the push's run time.

**Restore into a new project**

```text
Restore the newest backup of tshop into a new project called tshop2.
```

Mode: modify. Tools: `backup_restore_into` with `name` (the source project), `id`, `new_name` and `domain`, `task_get`, `project_get`. Check: the call answers 202 with the new project and a `task_id`; poll until `details.async_status.restore` is `completed`; `tshop` still serves and its backup list is unchanged; `tshop2` answers on its own domain.

**Restore a deleted project's backup into a new project**

```text
Delete tshop3 but keep its backups, then restore its kept backup into a new project called tshop4.
```

Mode: full. Tools: `project_delete` with `keep_backups`, `kept_backup_list`, `kept_backup_restore_into` with `id`, `new_name` and `domain`, `project_get`. Check: the call answers 202 with the new project and a `task_id`; poll until `details.async_status.restore` is `completed`; `tshop4` answers on its own domain with tshop3's content, and the kept backup is still listed.

**Delete a backup**

```text
Delete the oldest backup of tshop.
```

Mode: full. Tools: `backup_delete`, `backup_list`. Check: only that backup is gone, and a folder the delete leaves empty is removed too. Deleting a local store that holds nothing removes its folder.

## From the server

Creating and restoring backups, setting up a store, scheduling and downloading: [CLI commands](../06-commands/pae-cli.md#backups). The schedule and the download have their own commands, `pae project:backup:schedule` and `pae project:backup:download`. A restore into a new project is `pae project:backup:restore-into`. The backups kept from deleted projects are `pae backup:kept:list`, `pae backup:kept:show`, `pae backup:kept:restore-into`, `pae backup:kept:delete` and `pae backup:kept:prune`. Templates are `pae backup:template:create`, `pae backup:template:list`, `pae backup:template:show`, `pae backup:template:restore-into`, `pae backup:template:fill` and `pae backup:template:delete`. The backup key is `pae backup:key:show`, `pae backup:key:set` and `pae backup:key:forget`.
