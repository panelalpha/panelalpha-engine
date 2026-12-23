# Moving from Engine 1.0

A VPS still on PanelAlpha Engine **1.0** is not updated like a 2.x engine: the usual
update command refuses it. One command moves it to the current release instead, with
every account, domain, database, certificate and cron job carried over. Engine 1.0 is
kept on the VPS, so you can go back to it.

**Your websites are down during the move**: 5 to 10 minutes with a few accounts, and up to
several hours with a hundred. It also takes longer when the VPS has to download the new
release's images first. Pick a quiet time.

## Before you start

Log in to your VPS as `root` and check two things:

```bash
pae system:version 2>/dev/null || docker exec shared-hosting-core-1 php artisan system:version
```

It should print `1.0.` followed by more numbers. If it prints `2.` and more, you are already
on Engine 2: see [Updating](updating.md).

```bash
df -h /
```

You need **at least 10 GB free** on `/`. Engine 1.0 stays on the VPS until you remove it,
next to the new release.

If a PanelAlpha panel manages this engine, it loses its connection for the move. Update the
panel together with the engine.

## Move it

```bash
curl --proto '=https' -fsSL https://get.panelalpha.com/engine | sh -s -- --migrate-v1
```

It runs on its own. In order, it:

1. records what Engine 1.0 holds, so the result can be checked against it;
2. stops Engine 1.0 and saves its data;
3. installs the current release;
4. brings every account into it and starts the websites, behind the same webserver
   Engine 1.0 used;
5. compares the result with step 1.

It finishes with:

```text
>>> Compared with Engine 1.0: 34 areas the same, 4 different (/opt/panelalpha/migration/compare.txt; ...)
>>> Engine 1.0 is kept in /opt/panelalpha/shared-hosting-v1 and the volumes v1backup_*
>>> To go back to it: bash /opt/panelalpha/migration/bin/rollback-v1.sh
>>> PanelAlpha engine has been successfully installed!
```

A few areas always differ, and that is expected: the engine's own API tokens and settings,
and anything WordPress wrote while the sites were starting. Open a few of your websites in
a browser to see them working.

**If something goes wrong during the move**, the installer puts Engine 1.0 back on its own
and says so. Your sites come back as they were when the move began.

**If only a few accounts cannot be rebuilt**, the move carries on for the others and the
installer names those accounts at the end. Their websites may be down until you retry each
one with `pae project:rebuild --project=<name>`; `/opt/panelalpha/migration/v1/rebuild.log`
says why it failed.

## What changes

- **Firewall.** Engine 2 uses ufw and fail2ban instead of CSF. Rules from CSF's allow and
  deny lists are carried over where ufw can express them.
- **Webserver.** Your sites keep the webserver they had: Apache, Nginx, LiteSpeed or
  OpenLiteSpeed stays on ports 80 and 443 and serves them itself. Engine 2's own
  nginx-proxy runs behind it, on `127.0.0.1:8099`, for projects deployed from git and for
  the panel, so you can deploy those on this VPS too. An engine update keeps it this way.
  `bash /opt/panelalpha/shared-hosting/scripts/webserver.sh` shows the request flow.
- **Mail.** Your SMTP relay is carried over, and your websites may still send from any
  address, as on Engine 1.0. The server-wide sending domain is not: Engine 1.0 rewrote every
  sender to it, while on Engine 2 each website's mail keeps its own sender. If your relay
  accepts verified senders only, verify the domains your websites send from.
- **Server metrics history** starts again from the move.

## Going back to Engine 1.0

```bash
bash /opt/panelalpha/migration/bin/rollback-v1.sh
```

It stops Engine 2, brings Engine 1.0 back as it was when the move began, and turns CSF
back on. It takes under a minute. Anything that changed on the websites after the move,
such as new orders, comments or uploads to the database, is not carried back.

## When you are happy with Engine 2

Engine 1.0's copy takes space until you remove it:

```bash
docker volume rm v1backup_core-storage v1backup_database-core-data v1backup_database-users-data
rm -rf /opt/panelalpha/shared-hosting-v1
```

After that, going back is no longer possible.

## Troubleshooting

**"In-place upgrade from PanelAlpha Engine 1.0 to 2.0 is not supported."**
You ran the update command without `--migrate-v1`. Add it as shown above.

**"Not enough disk space."**
Free some space on `/`, or remove Docker images you no longer need with `docker image prune`.

**A website shows an error after the move.**
Check `/opt/panelalpha/migration/compare.txt`, which lists every site's answer before and
after. Then ask your assistant: *"This site stopped working after the move from Engine 1.0.
Read its deploy log and tell me what it is serving."*
