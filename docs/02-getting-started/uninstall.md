# Removing the engine

This removes the engine from your VPS. **It also permanently deletes every project on it**: all files, databases and websites.

There is no undo. Back up anything you want to keep first: [Backups](../05-capabilities/backups.md).

## Remove everything

```bash
bash /opt/panelalpha/shared-hosting/uninstall.sh
```

It asks you to confirm before doing anything. Add `--yes` to skip the question. When it finishes, the engine and the `pae` command are gone.

Projects go first, through the engine itself, so each one loses its containers, volumes and files the way a deleted project does. Only then does anything that would stop the engine run, whatever else you asked for on the command line.

It also removes the two services the installer added for the project homes, `panelalpha-quota` (disk quota) and `panelalpha-home-mounts` (the `nosuid,nodev` mount of `/home`). They are gone from the next boot on. Until you restart the VPS, quota and the mount stay as they are, which is one more reason to restart before you reinstall. The installer does not edit `/etc/fstab`. A quota option that an older version added there stays.

What else it takes with it:

- the files the installer left in `/opt/panelalpha`: its own script, and, when no panel is installed on the VPS, the wrapper that downloaded it, the install id and the lock file, which the panel's installer reads too;
- the engine's logs and the directories it uses while unpacking archives and restoring backups (`/home/.panelalpha-*-stage`), and its build caches in `/var/cache`;
- the engine's own Docker volumes, its databases' included, whichever of its services were turned on and whichever version made them, so an install after it starts on empty databases. With `--keep-projects` the volumes that hold the projects' MySQL and PostgreSQL databases stay;
- the three Docker networks it made;
- the Docker Hub mirror entry it added to `/etc/docker/daemon.json`, and only that entry. A running Docker keeps using it until it restarts, which the restart below does for you. The `daemon.json.bak.*` copies the runtime's setup kept go too;
- the firewall rules the engine opened (the API on 2011, FTP and its passive ports, SFTP, 80 and 443, the Admin Area's port and every extra route's port) and the bans of its fail2ban jail, with the jail, its filters and its trusted address lists. The rule that lets SSH in stays, and so do the rules you added yourself, so the VPS stays reachable and `ufw` stays on.

Two more things are removed only when you ask, because both go beyond the engine:

```bash
bash /opt/panelalpha/shared-hosting/uninstall.sh --remove-sysbox --purge-images
```

The first flag removes the container runtime the engine starts projects with, and with it the containers that run on it, its service user and the `daemon.json` settings only it needs. Containers on any other runtime are left alone. `--purge-images` removes the Docker images of the engine: the ones its stack runs, everything under `ghcr.io/panelalpha/` and `panelalpha/` (which includes the base images it builds for projects), the copies tagged for its own registry `127.0.0.1:5000/`, and the images only the engine runs: `moby/buildkit`, `ghcr.io/regclient/regctl`, `certbot/certbot` and Railpack's `ghcr.io/railwayapp/railpack-*`. Without that flag they stay, and the uninstaller lists them so you can remove them yourself.

The flag keeps the public images that project builds pulled onto the VPS, such as `node`, `golang`, `maven`, `rust`, `oven/bun`, `composer` and `nginx`. Anything else on the VPS can use the same tags, so the uninstaller cannot tell the engine's copy from yours. `docker image ls` shows them and `docker image rm <image>` removes one.

## What stays on the VPS afterwards

A few things are left behind on purpose. The uninstaller lists them at the end, each with the command that removes it:

- **Your certificates.** Let's Encrypt limits how many you can request per week, so throwing away working ones would be wasteful if you reinstall. That includes the certificate for the VPS's address, `panelalpha-engine-ip-cert`; `certbot delete --cert-name panelalpha-engine-ip-cert` removes it.
- **The container runtime** (Sysbox), unless you pass `--remove-sysbox` (above), and the packages the installer added, such as `quota` and `fail2ban`.
- **Docker and the firewall.** Installed by the installer, but other things on the VPS may now depend on them. Remove them yourself if you want the machine completely clean, or pass `--remove-docker` and `--remove-firewall`. The firewall flag turns `ufw` off and drops the engine's fail2ban jail. `--restore-systemd-resolved` puts back the machine's own handling of domain name lookups.
- **A panel** installed on the same VPS (`app` or `app-lite`). The uninstaller does not touch it and warns that removing the engine breaks a panel that depends on this host.
- **Project files**, but only if something went wrong partway through. After a clean run they are gone.
- **Docker images**: the engine's own unless you pass `--purge-images`, and the public images project builds pulled in any case (see above). Nothing that was not installed by the engine is removed.
- **Docker volumes nothing uses any more.** The uninstaller lists them and leaves them; `docker volume prune` removes them.
- **Backups**, if there are any in `/opt/panelalpha/backups`: the engine's own update backups and the projects' backups in the default local store. They are listed when they are there; delete them yourself when you no longer need them. Empty store directories go.

## Troubleshooting

**I am moving the data elsewhere and want to keep the projects.**
This removes the engine software but leaves the project accounts, their files and the volumes with their MySQL and PostgreSQL databases on the disk. You are left with website files on a VPS with nothing running or managing them, so it is a step in a move rather than a way to pause the engine. A later install hands the same user IDs to new projects, so remove the old accounts by hand before you install again.

```bash
bash /opt/panelalpha/shared-hosting/uninstall.sh --keep-projects
```

**"No such file or directory."**
The engine is not installed, or a previous uninstall already removed it. Check with `ls /opt/panelalpha`.

**I want to reinstall from scratch.**
Uninstall, **restart the VPS**, then install again. The restart matters: the installer changes how the machine handles web addresses and network access, and restarting clears out anything left over, including the Docker Hub mirror entry the uninstaller removed from `daemon.json`.

**Something is still running afterwards.**
The engine could not remove some projects. Its message says whether it fell back to deleting an account by hand, and it lists the containers, volumes and home directories it left. Ask PanelAlpha before deleting anything by hand, especially if the VPS runs anything else.
