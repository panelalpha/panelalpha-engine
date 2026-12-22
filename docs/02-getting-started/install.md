# Install

This is the one-time setup. Check your VPS against the list below, log in as `root` over SSH, run one command and wait for it to print your engine's addresses and a command to connect your assistant.

Expect it to take several minutes. It asks you nothing along the way.

When it is done, the software lives in `/opt/panelalpha/shared-hosting`, the `pae` command is available from anywhere and nginx-proxy is running as the public webserver that serves your sites. That is the only supported webserver.

## Before you start

Starting many servers from one disk, or listing the engine on a cloud marketplace: [VM images](vm-images.md).

You need a VPS that meets all five:

| Requirement | What you need |
|---|---|
| **Operating system** | Debian 12 or 13, or Ubuntu 22.04, 24.04 or 26.04 |
| **Access** | Logged in as `root` over SSH, not `sudo` |
| **The VPS** | Brand new, with nothing else running on it |
| **Memory** | 2 GB of RAM, more as you add projects |
| **Network** | A public IPv4 address |

The installer checks the operating system and refuses anything else. It does not check the rest, so check them yourself.

> **Why the VPS has to be brand new.** The installer takes the machine over: it installs Docker with the Sysbox runtime (0.7.2 or newer), a firewall and a watchdog, turns on disk quota and mounts `/home` with `nosuid,nodev` (see [Troubleshooting](#troubleshooting)), and it takes over how the machine looks up domain names. That is fine on an empty VPS and destructive on one already doing a job. Do not use your laptop, a VPS already running a website or control panel, or anything you would mind reinstalling.

**With no public IPv4 address,** the engine still works, but the install command is different. Read [Troubleshooting](#troubleshooting) before you install.

**Your provider may put a firewall in front of the VPS.** Some do, for example Hetzner Cloud Firewalls or AWS security groups. The engine cannot see or change that firewall, so open the ports in [A firewall in front of the VPS](#a-firewall-in-front-of-the-vps) yourself.

## 1. Run the installer

```bash
curl --proto '=https' -fsSL https://get.panelalpha.com/engine | sh
```

A few minutes later the engine is running. It prints its addresses and a command to connect your assistant. For a name of your own, or a VPS the internet cannot reach by IP, read [Troubleshooting](#troubleshooting) before you install.

**Choose the PHP webserver now.** PHP sites are served by Apache inside each project's container unless you pick one shared webserver for all of them. Picking it at install time costs nothing, because there are no projects yet. Switching later rebuilds every project, and each site is down while its own project is rebuilt. Add `--php-webserver` with `apache`, `nginx`, `litespeed` or `openlitespeed`:

```bash
curl --proto '=https' -fsSL https://get.panelalpha.com/engine | sh -s -- --php-webserver openlitespeed
```

`account`, the default, keeps Apache in each container. LiteSpeed starts on its trial. On an engine that is already installed, the option changes nothing, and the installer prints the command that switches instead. How each choice serves a request: [Request flow](../05-capabilities/request-flow.md).

## One-line app installation command

You can install the engine and put an application from a git repository online in one command. Use the web address of the repository, the one you would open in a browser. The installer finishes setting up the engine, then creates a new **project** from that repository. It picks the project name and the site's address for you.

Pass flags after `sh -s --` so they reach the installer:

```bash
curl --proto '=https' -fsSL https://get.panelalpha.com/engine | sh -s -- \
  --repo https://github.com/n8n-io/n8n
```

When it finishes, it prints the web address of your new site (it starts with `https://`). Unless you passed `--no-password`, it also prints the password that opens the site: the one you gave with `--password`, or one the installer made up. Copy it from the screen. If the installer could not set the password, it says so and prints the command to try again. Below that comes the same information for connecting your AI assistant as after a normal install. Continue with [Connect your AI assistant](#2-connect-your-ai-assistant) on your own computer.

<img src="../assets/installer-repo-success.png" alt="Installer finished: the address and password of the deployed application, then the Claude Code command" style="max-width: 100%; height: auto; margin-top: 1.5em; margin-bottom: 1.5em;">

`--repo` is the application you want hosted. It is not where the engine software comes from. You do not pass a licence key.

| Flag | What it does |
|---|---|
| `--repo URL` | Git repository to deploy. Its `https://` address, or `owner/repo` for a repository on GitHub. Addresses that start with `git@` do not work. |
| `--branch REF` | Branch, tag or commit to deploy. Omit to use the repository default. |
| `--git-token TOKEN` | Access token that lets the installer read a private repository. Without it, a private or missing repository is refused before the install starts. |
| `--password PASS` | Site password for the new project. |
| `--no-password` | Do not set a site password on the project. |
| `--email ADDR` | Contact email for install and monitoring notices. |
| `--full-privileges` | Trust the project with this engine: it is the PanelAlpha panel. The project gets an Engine API token with full privileges (scope `all`: everything the operator can do), may take the server's own name and its public ports, and once it is live is a system project: hidden from every API and assistant token but its own, and protected. The installer makes no panel admin: you create your account in the panel's setup wizard, at the address printed at the end. `--hub-code` goes to the panel, which connects itself to PanelAlpha Hub on its first start (the engine is not connected) and once the Hub accepts it, makes your PanelAlpha account its admin; otherwise the setup wizard opens. It needs `--email`, the address of that account. No site password is set unless you pass `--password`. It needs `--repo`. Run the install again with the same `--repo` and `--full-privileges` and it deploys that project again instead of making a second one. The project keeps its admin, settings and data. Give it only to an application you trust with the whole server. |
| `--env-var KEY=VALUE` | An environment variable for the project. Repeat it for more. It needs `--repo`, and the value is never printed. |

If the deploy fails, the engine is still installed and usable. The installer prints what went wrong. Deploy again from the VPS:

```bash
pae project:create --repo https://github.com/org/app
```

Or connect an assistant and ask in chat: [Put your project online](../README.md#3-put-your-project-online).

**The engine is already on this VPS.** Run the same `curl` line with `--repo` again. If a newer engine build is available, the installer asks whether to update the engine and deploy, or only deploy the project. Without an interactive terminal it deploys the project only. Pass `--update-engine` to update and deploy without being asked, or `--deploy-only` to deploy without updating.

**Connect it to PanelAlpha Connect in the same run.** Add `--hub-code CODE` with the code from **Connect engine** in PanelAlpha Connect: [Install and connect in one step](connect-to-panelalpha-connect.md#install-and-connect-in-one-step).

## 2. Connect your AI assistant

Connecting happens on **your own computer**, not on your VPS. After install you get a screen like this, with a ready-made command for Claude Code. Copy that command and run it on your computer. It holds a token and is shown only this once. The install log in `/opt/panelalpha/log/engine-installs/` keeps neither the command nor the site password, and the next install or update blanks them out of older logs.

<img src="../assets/installer-success.jpg" alt="Installer finished: copy the Claude Code command it printed" style="max-width: 100%; height: auto; margin-top: 1.5em; margin-bottom: 1.5em;">

If you use a different assistant, run this on your VPS. It prints the exact line to run on your computer, with your address and a token already filled in:

```bash
pae connect
```

<img src="../assets/pae-connect-picker.png" alt="pae connect on your VPS: arrow keys to choose an assistant, Enter to connect" style="max-width: 100%; height: auto; margin-top: 1.5em; margin-bottom: 1.5em;">

> **Run `pae connect` on your VPS, not on your own computer.**

Each assistant has a setup page with how to check it worked and what usually goes wrong: [Connecting your AI](../04-connecting-your-ai/your-assistant.md).

**Before you connect**, decide what the assistant may do. By default it can permanently delete an entire project: [Decide what the assistant may do](../04-connecting-your-ai/your-assistant.md#decide-what-the-assistant-may-do).

If your assistant refuses to connect and mentions a certificate, see [If connecting asks you to trust a certificate](#if-connecting-asks-you-to-trust-a-certificate).

## What happens afterwards

The installer keeps downloading commonly-used software in the background so your first deploy is fast. You can start using the engine straight away.

A first install also leaves mail, FTP and SFTP logins, phpMyAdmin, server metrics and Lighthouse reports to the background: they start a few minutes after the installer finishes, and the installer's last lines say where their log is (`/opt/panelalpha/log/optional-services/latest`). Until then, creating an FTP account or a Lighthouse report answers with an error, and the metrics are empty. If one has not started, `bash /opt/panelalpha/shared-hosting/scripts/start-optional-services.sh --foreground` starts it and says why it could not. An update brings these up to date with the rest.

The installer also creates a local backup store and makes it the default, so a backup that names no store goes there: [Backups](../05-capabilities/backups.md#first-somewhere-to-put-them).

Telemetry is on: anonymous reports about deploys and later health checks leave your VPS unless you turn it off. Those reports include the public names of your sites. [What is collected](what-is-collected.md) · [How to turn it off](how-to-turn-it-off.md).

## Change a setting

Most VPS installs never need this. Come here to change the address your assistant connects to, or when another page tells you to edit a line in the settings file.

All settings live in `/opt/panelalpha/shared-hosting/.env-core`. There is a second file next to it called `.env`. That one holds internal passwords. **Do not edit it** unless PanelAlpha support asks you to.

**Keep the file owned by root and not writable by anyone else.** The same goes for the engine's scripts, `.env` and compose files in that folder. The installer sets this, and the engine refuses a file that fails it, with a message that names the `chown` and `chmod` that fix it. Editing in `nano` as `root` keeps it as it is.

**Editing the file does nothing on its own.** The engine reads its settings when it starts, so your change sits there doing nothing until you tell it to reload.

**1. Open the file.**

```bash
nano /opt/panelalpha/shared-hosting/.env-core
```

Find the line with the setting name on it and change the value after the `=`. If there is no such line, add it at the end. Save with `Ctrl+O`, then close with `Ctrl+X`.

**2. Tell the engine to reload.**

```bash
docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec core php artisan queue:restart
```

Copy that line exactly. The API picks up the change on its next request. Background workers pick it up once the job they are running finishes, so a deploy already in progress is not interrupted. The websites you host are not affected.

**3. Check it worked.** For telemetry, `pae telemetry:status`. For what the assistant is allowed to do, `pae mcp:tool:list`. If it still shows the old value, the restart did not take. Run step 2 again.

`APP_URL` is the address people and software reach the engine on, including the port, for example `APP_URL=https://panel.example.com:2011`. Your AI assistant connects to it, and the links the engine hands out, such as deploy hook and secret paste links, are built from it. The installer sets this for you and keeps it up to date whenever the engine gets a certificate for a new name. You only need to touch it if you are changing that address yourself. The new address has to be one your certificate covers and one your computer can reach.

What the assistant is allowed to do lives in the same file: [Decide what the assistant may do](../04-connecting-your-ai/your-assistant.md#decide-what-the-assistant-may-do). To stop telemetry, the usual command does not need this file: [How to turn telemetry off](how-to-turn-it-off.md).

## Memory the engine keeps for itself

The engine runs as several containers, each with a memory cap. By default the engine's own container may use 6 GB (`MEM_LIMIT_CORE`) and the root broker 4 GB (`MEM_LIMIT_ROOT_BROKER`, with `MEMSWAP_LIMIT_ROOT_BROKER` for its swap). They are caps, not memory set aside, so a quiet engine uses far less. They sit in `/opt/panelalpha/shared-hosting/.env`, the file with the internal settings, so change one only when PanelAlpha support asks you to. Count them when you plan the VPS's memory beside your projects.

## When the VPS runs short of memory

The installer sets up monit to watch the VPS's memory. When more than 91% of it has been in use for three checks in a row (about 6 minutes), the engine records it and leaves your sites running:

- a line in `/var/log/panelalpha/memory-pressure.log` and in the system log (`journalctl -t panelalpha-memory`) with the memory and swap in use and the sites using the most;
- the full process list in `/var/log/panelalpha/monit_psdump_<time>.log`, kept 7 days.

While it lasts it adds a line every 30 minutes, and one more when memory is back under the limit. No site is restarted: when the VPS as a whole is short of memory, restarting the biggest site frees little, for a few minutes, and takes that site offline. Add memory, or move sites to another server. Earlier engines restarted the two sites using the most memory every 2 minutes. An update moves a VPS still on that default to this one; a copy you changed is kept, and the update warns when it still restarts sites.

To change the limit or what happens, edit the VPS's own copies, which updates keep:

- `/opt/panelalpha/shared-hosting/scripts/monit.conf`: the limit and how often. Every install and update copies it over `/etc/monit/conf.d/panelalpha.conf`, so a change made in `/etc` is lost. Apply a change with `sudo bash /opt/panelalpha/shared-hosting/scripts/configure-monit.sh`.
- `/opt/panelalpha/shared-hosting/scripts/monit-script.sh`: what runs. Uncomment `export MEMORY_PRESSURE_ACTION=restart` to let the engine restart a site that is at its own memory limit (95% of it). That is one site at a time, the same site at most once an hour and at most two an hour in all, never one of the engine's own containers, and every restart, or why there was none, is logged. A site without a memory limit of its own is never restarted. `scripts/memory-pressure.sh` lists the settings.

## Outgoing email

Your engine can send email. Ask your assistant:

```text
Show me this engine's outgoing email settings, then send a test message to me@example.com.
```

To send through a provider, tell the assistant which one and give it your details. Avoid pasting live passwords or keys into a chat you might share later.

Applications in container projects send through the engine's own mail relay, which the engine hands them as `PA_SMTP_HOST` and `PA_SMTP_PORT`. By default a project cannot send mail straight to other servers on port 25: [Sending mail through the server](../05-capabilities/projects.md#sending-mail-through-the-server) · [Security](../05-capabilities/security.md).

## A firewall in front of the VPS

The engine runs its own firewall on the VPS (see [Security](../05-capabilities/security.md)). Some providers add a second one in front of the VPS, set in their control panel: Hetzner Cloud Firewalls, AWS security groups, DigitalOcean Cloud Firewalls and similar. The engine does not see that one. When it blocks a port, everything works from your own address and times out from everywhere else.

Open these inbound ports in the provider's firewall:

| Port (TCP) | Who connects | Who must be allowed |
|---|---|---|
| 80 | Visitors, and Let's Encrypt checking that a domain is yours | Everyone, if you want Let's Encrypt certificates |
| 443 | Visitors to your sites | Everyone who should see your sites |
| 2011 | Your AI assistant, REST API clients and git hosts calling a [push-to-deploy](../05-capabilities/push-to-deploy.md) hook | Your own addresses, plus the addresses of those services |
| 22 | You, over SSH | Your own addresses |
| 2222 | SFTP clients | Whoever uploads files over SFTP |
| 21 and 30000-30009 | FTP clients | Whoever uploads files over FTP |
| Each `listen_port` of a proxy rule | Whatever the rule serves, such as a port an application publishes | Whoever should reach it |

Port 80 needs the most care. Let's Encrypt checks a domain from several places on the internet and does not publish their addresses, so it cannot be allowed one address at a time. The engine also renews every certificate on its own before it expires, and each renewal is checked the same way. Keep port 80 open to everyone for as long as you use Let's Encrypt certificates, not only for the first request. If you cannot, install your own certificate instead (see [Domains and SSL](../05-capabilities/domains-and-ssl.md)), or publish the site through a [Cloudflare tunnel](../05-capabilities/cloudflare.md), which needs no inbound port at all.

A `panelalpha.online` name reaches the VPS through PanelAlpha Online's proxy, which connects to ports 80 and 443 like any visitor. Keep those ports open to it too, or those sites stop answering.

Port 2011 can stay closed to the rest of the internet. For push-to-deploy, allow only the addresses your git host sends webhooks from. GitHub lists them under `hooks` at `https://api.github.com/meta`. GitLab.com and Bitbucket publish theirs in their own documentation. These lists change from time to time, so check them again if deliveries start to fail.

Signs that a firewall in front of the VPS is the problem:

- A Let's Encrypt request fails with `Timeout during connect (likely firewall problem)`, although the domain points at the VPS.
- A webhook delivery in GitHub shows `failed to connect to host`.
- Your assistant connects from your office but not from home, or the other way round.

The engine's own firewall also lets a blocked connection time out, so check it first: `ufw status` on the VPS shows what it allows. When it allows the port and the connection still times out from outside, the block is in front of the VPS.

## Next

[Put your project online](../README.md#3-put-your-project-online).

Another token later, or one for a second computer: [Create a token](../04-connecting-your-ai/create-a-token.md).

## If connecting asks you to trust a certificate

Most installs do not need this. You copy the command, run it on your computer and the assistant connects.

Sometimes the assistant refuses and talks about a certificate. That means the engine is using a temporary certificate your computer does not know yet. It is normal on a VPS with no public address. The engine still runs.

Tell your computer to trust the engine: [Trust a self-signed certificate](../04-connecting-your-ai/claude-code.md#trust-a-self-signed-engine-certificate). Or give the engine a name on the internet and request a trusted certificate, in [Troubleshooting](#troubleshooting).

On a VPS with a public IPv4 address, the engine gets a trusted certificate by itself. For the IP address it lasts about six days and renews on its own. For a name of your own it lasts longer, also renewed automatically.

## Troubleshooting

**I already have a domain pointed at the VPS.**
Install with it and you skip the self-signed step entirely. Set the DNS record up before you install, or the certificate request will fail.

```bash
curl --proto '=https' -fsSL https://get.panelalpha.com/engine | sh -s -- --domain panel.example.com
```

**My VPS has no public IPv4 address.**
This covers offices, home connections, some cloud providers and a VPS with only an IPv6 address. Point a name at the VPS, then tell the installer that the address on its network card is not how the world reaches it. The `--domain` part is what gets you a real certificate.

```bash
curl --proto '=https' -fsSL https://get.panelalpha.com/engine | sh -s -- --domain panel.example.com --no-local-ip --enable-nat
```

**The panel's setup wizard refuses the address I opened, or the panel is at an address no one reaches (NAT).**
The panel finishes its setup and logs in only at its own address (`APP_URL`), the one the install printed. With no `--panel-url` the panel has no domain of its own: it answers on the server's address, and a panel an earlier install gave a generated `panel.<address>.panelalpha.direct` name loses that name on its next update. With no `--panel-url`, a server behind NAT gets the public address of its network only when that address leads back to the server (443 forwarded to it, or a 1:1 NAT); otherwise it gets the server's own address, and the install says which one it chose and why. A later run without `--panel-url` (an update or redeploy of the panel) keeps the address the panel already has. To move the panel to another name or address, run its install line again with `--panel-url`; the panel and its data stay as they are:

```bash
curl --proto '=https' -fsSL https://get.panelalpha.com/single-server-community | sh -s -- --panel-url https://panel.example.com
```

Use your own edition in the address (`single-server-pro`, `single-server-business`, `multi-server-business`). Do not edit the panel's `.env` or run `docker compose up` for the panel on the server itself: the engine renders that `.env` again from its own record, and a `docker compose up` on the server starts a second panel container (`project-panel-1`) that cannot take ports 80 and 443. Remove such a leftover with `docker rm -f project-panel-1`.

**I want a real certificate on an engine that is already self-signed.**
Point a name of your own at the VPS at your DNS provider and wait until it resolves. **Getting the certificate stops the web server for every site while Let's Encrypt checks the name.** The engine stops a request that hangs after 600 seconds (120 for a renewal), and the sites come back. When the certificate already covers that name and is not due for renewal, the request changes nothing and the sites keep running.

Then run:

```bash
pae ssl:engine-cert:request --domain panel.example.com
```

**I was told to use another installer option.**
The installer has a handful more, for testing and for support to point you at. Some of them switch off the protections that keep projects separated from each other, so use one only when support gives you the exact line to run.

**I used `--repo` and the deploy failed.**
The engine itself is up. Read the message at the end of the install, or run `pae project:create --repo …` again with the same URL. For a private repository, include `--git-token`. If the deploy finished but the application does not look right, ask your assistant to read the deploy log, or see [Reading errors](reading-errors.md).

**The installer warned that project disk limits will not be enforced.**
The installer turns on disk quota for the disk that holds `/home`, so a project's disk and file-count limits actually stop it writing. It does this with its own service, `panelalpha-quota`, which turns quota back on at every boot before Docker starts the projects and keeps the limits already set; `/etc/fstab` is not changed, and a quota option an older version added there is left as it is. It only does this itself on ext4. On XFS the warning tells you the one setting to add and asks for a restart. On anything else, or inside a container, limits are recorded but not enforced. To leave quota off on purpose, install with `--no-quota`. Ubuntu's cloud kernels keep the quota module in `linux-modules-extra-<kernel>`, which cloud images leave out, so the installer adds that package for the running kernel (about 110 MB) when the module is missing. It starts downloading the package in the background right after fetching the engine, while the engine's images are pulled, so a slow package mirror does not add minutes to the install. A kernel update does not bring the package along for the new kernel, so the engine checks at every start and daily, installs the package for the kernel it booted into, and turns quota back on; when it cannot, `system_info` reports `quota_module` as failing, with the reason.

**The project homes are mounted `nosuid,nodev`.**
The installer mounts `/home` with those two options, so a file a project leaves in its home can never run as a privileged program or act as a device on the server. Applications in projects are not affected. It does this with its own service, `panelalpha-home-mounts`, which runs at every boot before Docker starts the projects; `/etc/fstab` is not changed. When `/home` is a folder on the system disk, the service mounts it onto itself with the two options; when it is a disk of its own, the service remounts that disk with them. `systemctl status panelalpha-home-mounts` shows whether it worked. To leave `/home` as it is, run the installer with `PANELALPHA_HOME_HARDENING=0` set, for example `curl --proto '=https' -fsSL https://get.panelalpha.com/engine | PANELALPHA_HOME_HARDENING=0 sh`. The uninstaller removes the service.

**A container project's disk limit and its own Docker storage.**
Disk quota counts the files a project writes as its own user. The images and build layers of a container project are written by its own Docker, which quota does not count. The engine covers that during a deploy instead: it measures every 15 seconds, and stops the deploy when the project passes its disk limit or the server falls below `DEPLOY_HOST_MIN_FREE` (3G by default). It then clears the project's unused Docker storage. A running application that grows its own data after the deploy is still bounded only by quota.

For a hard limit that also covers Docker storage, use ext4 project quota. It needs the `project` feature, which can only be turned on while the disk is unmounted, so plan it on a fresh server before you install, with `/home` on its own ext4 disk: `tune2fs -O project,quota -Q prjquota /dev/<disk>`, then mount it with `prjquota` in `/etc/fstab`. Per project, tag its home and set the limit, in KB: `chattr -R -p <uid> +P /home/<project>` and `setquota -P <uid> 0 <limit-in-KB> 0 0 /home`. The engine does not do these two steps itself.

**A download or repository address on my own network is refused with `host_refused`.**
The engine will not fetch from an address that stays inside a network: the engine's own host, the private ranges (`10.x`, `172.16.x` to `172.31.x`, `192.168.x`) and similar internal addresses. This keeps a public link from reaching services inside your server. If a server the engine has to fetch from is one of those on purpose, add one of these lines to `.env-core` and reload, with the three steps in [Change a setting](#change-a-setting):

```bash
EGRESS_ALLOW_PRIVATE=true
EGRESS_ALLOW_HOSTS=git.internal,files.internal
```

The first allows every private address. The second allows only the names you list, and it takes names, not addresses. Loopback, link-local and other reserved addresses stay refused either way.

Both lines are about what the engine fetches itself, such as a file or an archive by URL. They do not let a project into your network: its git runs in its own container, which reaches public addresses only, so a repository on a private git server cannot be cloned or pulled into a project ([`git_remote_private`](../05-capabilities/connecting-with-git.md#troubleshooting)).

A WordPress import follows the same rule for its source: the site's URL, every address it redirects to and `source_ip`. It also refuses the engine's own addresses. A refused URL gets the same answer, "Source WordPress URL must lead to a public address", whatever is listening there.

The source site sends the import to the engine's default IPv4, or to the public address the IPv4 NAT map gives it (`pae system:nat:build` fills that map on a server behind 1:1 NAT). When that address is private, an import is refused with `engine_address_private` before anything is installed on the source, because a site on the internet cannot reach it. Set the engine's public address as its default IPv4 or map it in the NAT map, or, with the source on the same private network, set `EGRESS_ALLOW_PRIVATE=true`.

**I want a different webserver.**
A request goes proxy server → PHP webserver → PHP. The proxy server, nginx-proxy, always answers on 80 and 443: it does TLS, the Docker projects and the panel. The PHP webserver behind it, which serves your PHP sites, is your choice. By default (`account`) that is Apache inside each project's container. To serve every PHP site with one Apache, nginx, LiteSpeed or OpenLiteSpeed instead, install with `--php-webserver <apache|nginx|litespeed|openlitespeed>`, or on an installed engine run `bash /opt/panelalpha/shared-hosting/webserver.sh --php-webserver <apache|nginx|litespeed|openlitespeed>` (`--php-webserver account` goes back), or use `PUT /api/system/php-webserver`. The site files and PHP stay in each project; only the webserver in between changes. LiteSpeed takes a serial number with `--serial-no=<serial>` and otherwise starts on its trial. An Engine 2.x that had another webserver on 80 and 443 keeps it this way on its update; an Engine 1.0 is not updated in place. If you would rather keep that webserver on 80 and 443 itself, as before 2.5, `bash /opt/panelalpha/shared-hosting/webserver.sh --proxy-server <apache|nginx|litespeed|openlitespeed>` does it, and nginx-proxy then works internally for Docker projects and the panel only; `--proxy-server nginx-proxy` goes back. The whole flow, and what a switch does: [Request flow](../05-capabilities/request-flow.md).

**The installer refuses my operating system.**
It is not one of the five listed in [Before you start](#before-you-start). Use a supported version.

**I got a self-signed certificate but expected a real one.**
Either the VPS has no public IPv4 address, or the name you gave was not yet pointing at the VPS when the installer checked. Fix the DNS record, wait for it to take effect, then request the certificate as above.

**The installer complains that port 53 is in use.**
Something else on the VPS is already handling web-address lookups. This is a sign the VPS was not empty. Use a fresh one.

**The install failed partway through.**
Do not run it again on top. [Remove the engine](uninstall.md), restart the VPS, then install again.

**The installer did not print a Claude Code command.**
The token step did not finish, or the installer ran with `--no-tui` and no terminal to show it on. Create one yourself:

```bash
pae connect claude
```

**`pae: command not found` after a successful install.**
The command registration step did not finish. Run it yourself:

```bash
bash /opt/panelalpha/shared-hosting/scripts/pae-command.sh register
```

**I changed a setting and nothing happened.**
You have not restarted the engine. Do all three steps in [Change a setting](#change-a-setting).

**It still shows the old value after restarting.**
Restart once more and check again. If it is still wrong, you edited the wrong file. Make sure it was `.env-core`, not `.env`.

**A paste page for a secret will not save.**
The page keeps a `Secure` cookie, so it works only over `https`. Open the link on its `https://` address. If `.env-core` has `SESSION_SECURE_COOKIE=false`, remove the line, reload the engine as in [Change a setting](#change-a-setting), then open the link again.

**I changed `APP_URL` and my assistant stopped connecting.**
The new address has to be one your certificate covers and one your computer can reach. Put the old value back, then sort the certificate out first: [Domains and HTTPS](../05-capabilities/domains-and-ssl.md).
