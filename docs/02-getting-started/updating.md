# Updating the engine

Updating replaces the engine software with a newer version. **The websites you host keep running the whole time** and are not rebuilt or changed.

**Before you update, take a snapshot or a full backup of the VPS.** The update does not make one for you. The copy of the old release that it keeps for going back sits on the same disk, so it does not replace a snapshot.

Use the same command as [Install](install.md). If Engine is already on this VPS, that command updates it. If not, it installs.

Update when PanelAlpha releases a fix. If a deploy failed for a reason PanelAlpha has since fixed, updating is how that fix reaches your VPS.

The update restarts the engine, so a connected assistant disconnects for about a minute and then reconnects. While the code is being replaced, the API answers `503` with `code: engine_updating` and a `Retry-After` header; hosted sites keep running. Once the new version runs, the API is back, and the update goes on to bring the settings of every project up to date, one after another. You can work meanwhile. A deploy or backup of the very project it is at waits a moment for it. If one is refused with `409`, try it again.

An update installs only a newer release than the one running. This holds for an update started from the engine (the API, your assistant or `pae system:update`) and for the updater on the server.

- **The newest release is what you run**, the same version from the same commit: it says `Already up to date` and changes nothing.
- **A fix published under the same version number** is installed as an update within the release.
- **The newest release is older than yours:** it refuses and changes nothing. Forcing it is covered under [Troubleshooting](#troubleshooting).

## What an update does to your sites

**The websites keep running.** An update touches only what changed:

- Docker is restarted only when its firewall chains are missing, for example after something cleared the server's firewall rules.
- The webserver for your sites is reloaded onto a changed configuration, which keeps every site online. It is restarted, for a few seconds, only when it has to listen on different addresses, when the reload fails or when it is not running.
- The SFTP service is recreated only when the start-up script a release ships for it changed, so a fix to how uploads are written reaches a server on its own. An SFTP session that is open at that moment ends.
- The engine's own certificate is not requested again unless it is due for renewal.
- Container projects stop for a moment only when the update upgrades Sysbox, the runtime their containers run on. Those that were running start again on their own: [release notes of 2.4.0](https://github.com/panelalpha/panelalpha-engine/releases/tag/v2.4.0).
- While the engine's database is being migrated, its scheduler and background workers wait, so no job runs new code against the old database.
- The [app recipes](../07-supported-projects/app-recipes.md) are downloaded again. When that fails the update still finishes, the engine keeps the recipes it has and tries again the next day.
- The engine's own images are downloaded for the version being installed, and a newer build of them for the same version, such as one with operating system security fixes, is downloaded on the next update. An image is built on the server only when none is published for exactly that version's sources.

**Existing projects are brought up to date too.** When a release changes how projects are set up, the update applies it to the projects you already have: CPU limits on running containers, the web server settings of traditional PHP hosting projects, the permissions of `wp-config.php`, clean-up of old address maps, and a restart that no longer repeats the commands of a container project's first install. You do nothing. The engine's configuration mounts of traditional PHP hosting projects also become read-only, but each takes effect only when its container is next recreated. To apply it at once, which restarts those sites, run `pae projects:config-mounts:restrict --all --recreate`. If one of these steps fails for some project, the update still finishes and prints a warning that names the command to run again, for example `pae projects:wp-config:restrict --all`.

## If an update fails

An update that fails after it started replacing the engine's files puts the previous release back on its own, and the engine runs the version it ran before. Two limits:

- **Database changes are not undone.** Migrations the new release already ran stay.
- **Only the engine's own files come back.** Anything else the update changed on the server is not restored.

Once the new release is running and has migrated, a later failure leaves the new release in place instead of taking the code back from under its database.

Every update is recorded with the versions it moved between, how it ended and why. The engine information your assistant reads shows the last run. Its result is one of `installed`, `updated`, `up_to_date`, `refused`, `rolled_back` or `failed`.

## Read the release notes first

Each release's notes on [GitHub](https://github.com/panelalpha/panelalpha-engine/releases) say what changes for the server and for software that calls the engine's API. Read the notes of every release between the one you run and the new one, most of all when you skip several releases.

## From the server

Log in to your VPS as `root`.

### 1. Note your current version

```bash
pae system:version
```

Write it down. If anything goes wrong, this is the version you ask PanelAlpha to put you back on.

To see whether there is anything newer without changing anything:

```bash
pae system:update --check
```

It prints the running version, the newest release with the day it was published and where its changes are described, and whether an update is available. The newest release is what the PanelAlpha Hub publishes, read from `https://hub.panelalpha.com/api/v1/public/releases`. The answer is kept for an hour; `--refresh` asks again. The same answer is `GET /system/update` in the API and the `system_update_check` tool for your assistant. Without the engine running, `bash /opt/panelalpha/shared-hosting/updater.sh --check` gives it on the server; `bash /opt/panelalpha/shared-hosting/updater.sh --help` lists every option and starts nothing.

### 2. Run the update

```bash
curl --proto '=https' -fsSL https://get.panelalpha.com/engine | sh
```

It runs on its own for a few minutes, or about 10 when a release builds the engine's images again, and finishes with:

```text
PanelAlpha engine has been successfully updated!
```

While it runs, your AI assistant loses its connection for about a minute and reconnects on its own. The websites you host stay up throughout. Only when the update upgrades Sysbox do running container projects stop for a moment and start again.

`pae system:update` starts the same update from the engine instead. It shows both versions, asks before it starts (`--force` does not), and runs in the background. `pae system:update --status` says how it ended.

### 3. Check it worked

```bash
pae system:version
```

The number should be higher than the one you noted in step 1. Then open one of your websites in a browser to confirm nothing was disturbed.

## Troubleshooting

**"In-place upgrade from PanelAlpha Engine 1.0 to 2.0 is not supported."**
This VPS is still on Engine 1.0, which is moved rather than updated: see [Moving from Engine 1.0](moving-from-engine-1.md).

**Support asked me to install a specific version.**
Name it after `sh -s --`. Check your spelling before pressing Enter: a typo in the version flag quietly installs something other than the version you meant.

```bash
curl --proto '=https' -fsSL https://get.panelalpha.com/engine | sh -s -- --version 2.0.1
```

**"Update script is already running."**
An update started from the engine (the API or your assistant) is already in progress, and only one can run at a time. Wait for it to finish.

**The version number did not change.**
You already had the newest version (`Already up to date`), the newest release is older than yours (`Refusing to install`), or the update failed. The log is in `/opt/panelalpha/log/engine-updates/`. The engine information your assistant reads reports what the last update did, whether it was started from your assistant or on the VPS: the version it ran on and the version it was installing, and for a run that failed or never finished, the reason. For an update started from your assistant it also shows the last lines of the updater's output.

**Support asked me to install an older version, or the same one again.**
The updater refuses both unless you say so:

```bash
bash /opt/panelalpha/shared-hosting/updater.sh --version 2.0.1 --allow-downgrade
bash /opt/panelalpha/shared-hosting/updater.sh --reinstall
```

Setting `PANELALPHA_ALLOW_DOWNGRADE=1` or `PANELALPHA_REINSTALL=1` in the environment of that command has the same effect as the flags.

Going back to an older version does not undo the changes the newer one made to the engine's own database, so only do it when PanelAlpha asks you to.

**The update stopped with `Failed to fetch`, followed by an address.**
The updater downloads only over `https` and stops if it cannot, including after a redirect to a plain `http` address. The engine on this VPS was not replaced. Check that the VPS can reach `get.panelalpha.com` over HTTPS, then run the update again.

**The update stopped with `does not match its signature`, or with `Failed to fetch` an address ending in `.sig`.**
An update started from the engine (through the API or your assistant) checks the installer it downloads against the release-signing key this engine version carries, and runs nothing that does not match. The engine on this VPS was not replaced. Do not work around it: contact PanelAlpha at [manage.panelalpha.com/contact](https://manage.panelalpha.com/contact).

**The update stopped while downloading the new version.**
You will see `Could not clone`, followed by the address it tried. The engine on this VPS was not replaced. Run the update again. If it stops at the same point, contact PanelAlpha at [manage.panelalpha.com/contact](https://manage.panelalpha.com/contact).

**My AI assistant lost its connection.**
Expected while the engine restarts. Most reconnect on their own within a minute; if yours does not, restart it. Your token still works and does not need recreating.

**A website broke straight after the update.**
Updates do not touch running websites, so these are usually unrelated. Ask your assistant: *"This site stopped working. Read its deploy log and tell me what the site is serving."*

**The update failed, and says the previous release was restored.**
The update stopped after it had started replacing the engine's files, so it put the previous release's files back and restarted the engine on them. Your engine runs the version it ran before. Changes the new release made to the engine's own database stay. Run the update again; if it fails at the same point, contact PanelAlpha with the log from `/opt/panelalpha/log/engine-updates/`.

**An update was interrupted, for example the server rebooted in the middle.**
Run the update again. It first puts back the release the interrupted run was replacing, then updates.

**The update says it could not put the previous release back.**
The old files are kept in a folder the message names, and the next update puts them back first. Run the update again.

**An update printed a warning that names a `pae … --all` command.**
One step that brings existing projects up to date failed. The update itself finished. Run the command the warning names on the VPS.

**I need to go back to the previous version.**
There is no automatic way back from an update that succeeded, because the update also changed the engine's own database. Contact PanelAlpha with your old version number and your current one.

## More requests to try

**Mode** is the lowest permission mode that allows it: read, modify or full ([Decide what the assistant may do](../04-connecting-your-ai/your-assistant.md#decide-what-the-assistant-may-do)). Whether a newer release exists is `pae system:update --check`, step 1 above, or the `system_update_check` tool.

**Is there a newer release**

```text
Is a newer engine release available? Tell me the version running now and the newest one.
```

Mode: read. Tools: `system_update_check`. Check: the answer gives both versions and whether an update would install anything, and nothing changes.

**What the last update did**

```text
What did the last engine update do? Tell me the version it ran on, the version it installed and how it ended.
```

Mode: read. Tools: `system_info`. Check: the answer gives both versions and a result of updated, up_to_date, rolled_back, refused or failed and, for a failed run, the reason.

**Update and follow it**

```text
Update this engine to the newest release. Wait for it to finish, then tell me whether it worked and which version runs now.
```

Mode: modify. Tools: `system_update`, `system_info`. Check: the assistant waits for the reconnect after the restart, reads the update's result, and does not start a second update while one runs. On an engine already on the newest release the result is up_to_date and nothing changed.

