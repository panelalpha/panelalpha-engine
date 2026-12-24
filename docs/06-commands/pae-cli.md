# CLI commands

`pae` runs engine operations from your VPS. Use it when you have no AI assistant connected, or when you want to check something directly over SSH.

**Most of what is here can also be done by asking your assistant**, usually with less typing. A new install exposes every tool. If the assistant refuses, you have limited what it may do: [what it is allowed to do](../04-connecting-your-ai/your-assistant.md#decide-what-the-assistant-may-do). If you are reading this because you are stuck, try asking first: [What to ask](../04-connecting-your-ai/your-assistant.md#what-to-ask).

You do not need a token. `pae` runs as the engine itself.

This page groups the commands by what you are doing. The ones you will use day to day are in the sections above [Advanced and server maintenance](#advanced-and-server-maintenance); that section names the rest. Every command explains itself:

```bash
pae <command> --help
```

Throughout this page, `{project}` means the project's name, the value shown as `username` in the engine's output.

## Configuring the engine

| Command | What it does |
|---|---|
| `pae configure` | Opens the menu: address and certificate, assistant tokens, API tokens, the queue, backup priority, the Docker Hub login, prewarmed images, the site database caches, PostgreSQL, app recipes, telemetry, and the projects allowed to call the engine's API. Pick one, do it, come back for the next. |
| `pae configure address` | The address clients connect to, the certificate on that name, and whether a new project without a tunnel is published under a free PanelAlpha name or under the engine's own name. |
| `pae configure api-access` | Let a project call the engine's API, rotate its token, or take that access away. Same as [Engine API for projects](#engine-api-for-projects). |
| `pae configure mcp-tokens` | Connect an assistant, or change what assistants may use. |
| `pae configure api-tokens` | Mint a token for your own software, and limit it to part of the API. |
| `pae configure queue` | How many deploys, backups or staging jobs run at once. A number from 1 to 32. Left unset, it is 1 on a server with less than 4 GB of RAM and 2 otherwise. |
| `pae configure backups` | How hard a backup or a restore may push: the CPU priority (`nice`, 0-19) and disk priority (`ionice` best-effort or idle) its archives run at. Both unset by default. |
| `pae configure docker-hub` | The Docker Hub account image downloads go out under. |
| `pae configure prewarm` | Which base images are kept ready before a deploy asks, and the disk budget and reserve for them. None by default. |
| `pae configure sites-db` | How much memory the database for hosted PHP sites keeps for its caches. Defaults are 32M, 8M and 8M. Changing one restarts that database for a few seconds. |
| `pae configure pgsql` | Whether projects can have PostgreSQL databases. Off by default; while off, every PostgreSQL API call is refused. |
| `pae configure recipes` | Whether app recipes are downloaded, and from which repository and branch. On, from [panelalpha-engine-recipes](https://github.com/panelalpha/panelalpha-engine-recipes) `master`, by default: [App recipes](../07-supported-projects/app-recipes.md). |
| `pae configure telemetry` | Whether reports are sent, and how much they carry. |
| `pae configure --dry-run` | Any of the above. Shows what it would write, and writes nothing. |

The menu, and what each line does: [Configure the engine](../02-getting-started/configure-the-engine.md).

Choosing assistant tokens, then **Global scope**, opens:

```text
 Groups      40 of 40 groups on
 Commands    319 of 319 commands on
 Ceiling     full — they may do anything, including delete
 Review and save
 Back
```

**Groups** and **Commands** are checkboxes. Groups ticks whole groups on and off at once; Commands asks which group you want, then lists that group's commands with a box each and what each one does to the server:

```text
 ◼ app_info                     read
 ◼ app_install                  write
 ◻ app_user_delete              write
```

Tick what the assistant may use and untick what it may not. You never have to think about which settings file line carries which decision. The wizard works that out when it saves.

**Tokens**, on that same assistant menu, asks the same thing one token at a time: pick an assistant's token, tick what that one may use. It can only narrow. An assistant cannot be given a command the engine is not offering. Ticking everything means "no limit", so that token keeps following the engine. `pae mcp:token:list` shows the result in its **Commands** column, as `all` or `40 of 196`.

**Ceiling** is the one thing that is not a tick, and it is worth setting first. It is a ceiling on what a ticked command may *do*: at `readonly` the assistant can look and change nothing, whatever you have ticked. Nothing below it can raise it.

Nothing is written until you pick **Review and save** and confirm it, and the settings it replaces are printed so you can put them back. When you save, you land back on the first menu.

The wizard takes over the terminal while it runs. Each step is drawn over the last, so you always see the current one and nothing else. What it wrote is printed once more as it exits, and that is what stays on your screen afterwards.

The settings themselves are ordinary lines in `.env-core` and you can still edit them by hand: [Decide what the assistant may do](../04-connecting-your-ai/your-assistant.md#decide-what-the-assistant-may-do).

## Projects and deploys

| Command | What it does |
|---|---|
| `pae project:rebuild --project={project}` | Rebuilds from the last shipped plan. This is how you update a site deployed from a repository. |
| `pae project:deploy:log {project}` | Prints a deploy log. `--id=` picks one deploy. Without it, the latest. |
| `pae project:deploy:check {project}` | Opens the site and reports what it is actually serving. |
| `pae project:deploy:timings {project}` | Shows where the last deploy spent its time, stage by stage. |
| `pae project:health:report` | Checks every deployed application and reports the ones that have stopped serving themselves. |
| `pae project:staging {project}` | Creates a linked staging copy. |
| `pae project:push {project} {target}` | Pushes state between a staging pair. |
| `pae project:push-rollbacks:discard {target}` | Removes the database dumps a failed push kept because it could not restore the target's databases from them. Until they are gone, every push to that target is refused. Run it once the target's databases are as they should be, restored from the dumps by hand or from a backup. Asks you to confirm; without a terminal it refuses unless you add `--force`. A push whose rollback restored the databases keeps no dumps, even if the target could not be started again. |
| `pae project:maintenance {project} on\|off\|status` | Closes the site at the proxy with a `503` maintenance page while its containers keep running. `on` takes `--page=file.html`, `--retry-after=`, `--bypass-ip=` (repeatable), `--until=` and `--rotate-bypass`. `off` turns it off; `status` prints the current window. `--force` skips the confirmation. Needs nginx-proxy in front of the site. |
| `pae project:limit:get --project={project}` | Shows disk, memory and CPU limits. |
| `pae project:limit:set --project={project} --memory-limit=512` | Changes a limit. Memory is in megabytes, at least 32 (256 for a container project), and may not exceed what projects may have on this server. Every project has a memory limit, so it can be changed but not removed. Any other limit takes `-1` for unlimited. Asks you to confirm; `--force` skips that. |
| `pae project:cpu-limit:apply --project={project}` | Puts the stored CPU limit of a container project on its running account. Use it when a limit was changed after the project was created and the project still runs with the old one. |
| `pae project:network:move --all` | Moves running projects created before this version onto the isolated network. The project container stays up. An application using the server's MySQL may restart, and its site is unavailable until it answers again. A stopped project moves the next time it starts. `--project={project}` moves one. |
| `pae project:ssh {project} '{command}'` | Runs one command inside the project. `--timeout` (300 seconds by default) bounds it, and it ends with its caller: if that connection goes away, the command is stopped instead of left running. |
| `pae project:delete {project}` | Deletes the project and everything in it. Asks you to confirm. Without a terminal, such as in a script, it refuses and changes nothing unless you add `--force`. Work still queued for the project is cancelled first. While a deploy or rebuild, staging copy, push, backup or restore is running on it, the delete is refused and changes nothing; cancel that task or wait for it, then delete again. `--keep-backups` keeps its completed backups, and prints their ids: [Backups of a deleted project](../05-capabilities/backups.md#backups-of-a-deleted-project). |
| `pae project:orphan:list` | Names on this server that no project has but something the engine made still holds: an account, a home directory, a project directory or a container left behind by a create or a delete that did not finish. A name only the server's own accounts or files hold, such as its admin user, is not listed. A create refuses such a name and says which of the four holds it. |
| `pae project:orphan:delete {name}` | Frees such a name: its container first, then its account, its home and its project directory. Asks you to confirm; without a terminal it refuses unless you add `--force`. It refuses a name a project still has (delete that project instead) and it leaves alone an account the engine did not make (remove it with `userdel <name>`), a home directory without the engine's `.panelalpha` folder and no engine account (remove it with `rm -rf /home/<name>`), or a container the engine did not start from the project's directory (remove it with `docker rm -f <name>`). |

Create a project from a public repository and wait until it is up:

```bash
pae project:create --repo=https://github.com/org/app
```

What this does: creates the hosting account and deploys the repository in this command. Leave out the project name and the domain and the engine assigns them.

What you should see: a summary with the project name and the address to open. The deploy log prints while it runs. `--quiet-deploy` hides that log. `--json` prints the project as JSON instead of the summary.

A private repository. The URL must be `https://`, with no username or password in it:

```bash
pae project:create --repo=https://github.com/org/private-app --git-token=<token>
```

`--branch` picks a branch, tag or commit. `--project` and `--domain` set the name and hostname when you do not want them generated. `--env-var=KEY=VALUE` can be repeated. `--workload=worker` deploys a long-running process with no port, such as a bot or a queue consumer: it gets no domain and is judged by its process staying up ([Workers](../07-supported-projects/workers.md)).

An application that manages the engine, such as a hosting panel:

```bash
pae project:create --repo=https://github.com/org/panel --full-privileges
```

What this does: before the first deploy, it does what `pae system:api-access:allow {project} --scope=all --mcp` and `pae system:public-routing:allow {project} --host-domain --ports` do, so that deploy already hands the application its Engine API token, with full privileges, which may also call and mint MCP tokens, and can move it to the server's own name. Once the application is live, it is a system project as with `pae project:settings:set system on`: hidden from every token but its own, and protected. If the deploy fails, it is neither. `--full-privileges` needs a container project: `--repo`, or `--template=dind`.

`--no-domain`, with `--full-privileges`, creates the project with no domain: it is served on the server's own address, as the PanelAlpha panel the installer deploys from an edition image is (`https://<address>`, its Admin Area on port 8443). Its name is only reserved, so no certificate is made and no deploy warns about a name no one is sent to. A domain added later and made its main domain with `pae project:domain:main` serves it again. `--no-domain` is refused together with `--domain`, `--tunnel=panelalpha` or `--workload=worker`.

To deploy the project that already runs this repository again, instead of creating a second one:

```bash
pae project:create --repo=https://github.com/org/panel --full-privileges --update-existing
```

The project keeps its name, domain, settings, data and git token, so `--email`, `--branch`, `--env-var` and `--git-token` from this run are not applied. If more than one project deploys the repository, nothing is changed and the command names them, so you can run `pae project:rebuild --project={project}` on the one you mean.

Deploy a local archive into a project that was created without a repository:

```bash
pae project:deploy-archive --project={project} --file=/opt/panelalpha/app.tar.gz
```

What this does: puts the archive into the project and queues its deploy, as the API does. The engine's queue worker runs it and removes the archive once the deploy has ended, whether it worked, failed or was cancelled. `.zip`, `.tar.gz` and `.tgz` are accepted. `pae` runs inside the engine's container, so the file must be somewhere that container can read; anything under `/opt/panelalpha` is. A project that deploys from a repository refuses an archive: push the change and rebuild instead. While another task of the project holds its account (a deploy, an environment or an API-access apply) the command refuses at once with one plain line naming that task and what to do, and a deploy asked for through the API meanwhile is refused with this one's task.

What you should see: `Queued the deploy of <file> to <project> as task <id>.`, the deploy log as the worker writes it, then `Deployed <file> to <project>.` When the deploy fails or is cancelled, the command prints why on one line and exits non-zero. Ctrl-C stops only the printing: the deploy goes on, and the command names its task. While no queue worker has taken the deploy, it says so once. `--timeout` (default 1800 seconds, the wait for a worker included) stops watching the same way and exits non-zero. `--no-wait` returns as soon as the deploy is queued. `--quiet-deploy` hides the log but still waits for the result. `--mode=replace` (the default) makes `~/project` the archive and removes every file it does not carry; `--mode=overwrite` writes the archive over `~/project` and removes nothing. `--recipe` and `--env-var=KEY=VALUE` work as they do for `project:create`.

The usual way to deploy is to ask your assistant: [Connecting with Git](../05-capabilities/connecting-with-git.md).

More project commands:

| Command | What it does |
|---|---|
| `pae project:deploy:list` | Lists every project that has deploy logs. Pass a name for that project's kept deploys: status, install or redeploy, source, branch, trigger, commit and times. `DEPLOY_LOG_KEEP` in `.env-core` sets how many each project keeps (10). |
| `pae project:attach {project}` | Opens a shell inside the project's container. `--u=root` to attach as another user. |
| `pae projects:php-config:refresh` | On traditional PHP hosting, makes projects created before this version write PHP errors to a log file of their own, which the assistant can then read, and re-read a domain's PHP settings within seconds instead of minutes. `--project={project}` does one, `--all` every project. Safe to run again. A project whose PHP files it changed has the PHP handlers its domains use restarted, so the change applies at once; a handler that cannot restart is a warning, and picks the change up at its next restart. |
| `pae projects:domain-config:refresh` | On traditional PHP hosting behind nginx-proxy, writes the Apache config of each domain inside the project again from the current template and reloads that Apache, so a fix to the template reaches domains created before it. Certificates, PHP handlers and container projects are not touched. `--project={project}` does one, `--all` every project; an update runs it for every project. Safe to run again. |
| `pae projects:wp-config:restrict` | On traditional PHP hosting, makes the `wp-config.php` in each domain's document root, and in the folder above it, readable by the project's own user only, as the engine writes new ones: one written before this version is readable by every other project. A link at that name is left alone. `--project={project}` does one, `--all` every project; an update runs it for every project. Safe to run again. |
| `pae projects:config-mounts:restrict` | On traditional PHP hosting, mounts the engine's own configuration read-only inside existing projects, so a project cannot change it. Each project picks it up when its container is next recreated. `--recreate` does that now for running projects, which restarts their sites. `--project={project}` does one, `--all` every project. Safe to run again. |
| `pae projects:install-once` | On container projects deployed only once, by a version before 2.5.5, stops a restart from running the `install` commands of that first deploy again, which could empty the app's database. Nothing is restarted. An app built into its own image that is not running cannot be changed, and the command says to rebuild it instead of starting it. `--project={project}` does one, `--all` every project; an update runs it for every project. Safe to run again. |
| `pae project:dind:recover --project={project}` | Brings back a container project whose account stopped answering. `--detect` only lists the stuck ones and `--all-stuck` recovers every one. `--recreate` recreates the account only when it was stuck or its container is gone: a healthy account is left alone and the command says so. A recovery without `--recreate` leaves the account down, and says so; on an account whose container is gone it says that `--recreate` brings it back from its compose file. |
| `pae system:nat:prune` | Removes stored IPv4 address maps that a project could never use. The installer runs it on an update, so you rarely need it. |

## Environment variables and settings

These are the values your application reads when it starts. Change one, then rebuild, or the running application will not see it.

| Command | What it does |
|---|---|
| `pae project:settings:list --project={project}` | Lists the project's stored settings. |
| `pae project:settings:get {name} --project={project}` | Prints one setting. |
| `pae project:settings:set {name} {value} --project={project}` | Sets one setting. For a secret setting (`cloudflare-api-token` or `registry-auth`), the value can be `vault:<key>` from `pae vault:secret:create` instead of the secret itself. Other settings store `vault:...` as plain text. |
| `pae project:settings:unset {name} --project={project}` | Removes one setting. |
| `pae project:settings:set system on --project={project}` | Marks the project a system project. No API or assistant token but the project's own then lists it or reaches it, and it is protected. A token cannot turn it off. `pae project:settings:unset system --project={project}` turns it off; protection then stays only if it was set on its own. |
| `pae project:settings:set protected on --project={project}` | Marks the project protected. While it is on, an assistant or API token can no longer delete, stop or redeploy it, and the answer says the project is protected. Your own `pae` commands are not affected, and a token cannot turn it off. `pae project:settings:unset protected --project={project}` turns it off. |
| `pae project:settings:set mail.sender_domains_extra brand.example,shop.example.org --project={project}` | Lets the project send mail from these domains and their subdomains as well as its own. Domain names only: no IP address, no wildcard, nothing under `panelalpha.online` or `panelalpha.direct`. Applies from the next message: [Sending mail through the server](../05-capabilities/projects.md#sending-mail-through-the-server). |
| `pae project:settings:set mail.any_sender on --project={project}` | Lets the project send mail from any domain, never the server's own sending name, a system project's domain or a name under `panelalpha.online` or `panelalpha.direct`. `off` or `unset` returns it to its own domains. |
| `pae project:settings:set persist-paths /app/storage,/app/public/uploads --project={project}` | Keeps what the application writes under these container paths across redeploys and rebuilds, on volumes of the project's own. Takes effect from the next deploy. A project that brings its own `docker-compose.yml` declares its volumes there instead. |
| `pae project:settings:set serve spa --project={project}` | Serves a build made on the server as `static` (a site of pages), `spa` (a single-page app) or `server` (its `start` script), over what the engine decides. Takes effect from the next deploy: [Choosing how it is served](../07-supported-projects/project-types.md#choosing-how-it-is-served). |
| `pae project:settings:set output-directory dist --project={project}` | The folder inside the application whose files are served. |
| `pae project:settings:set workload worker --project={project}` | Runs the project as a worker: no domain, no route and no HTTP health check, judged by its process staying up. `web` makes it a website again. A deployed project is redeployed at once and its domain follows: [Workers](../07-supported-projects/workers.md). |
| `pae project:settings:set registry-auth "ghcr.io {user} {token}" --project={project}` | Logs the project in to private image registries, one `host username token` line per registry. The deploy uses it to pull images and build from them; the Docker login file is present in the project only while a deploy runs, and an image it covers never goes through the server's shared registries. |

Context: [Environment variables](../05-capabilities/projects.md#environment-variables).

## Repository projects

For projects deployed from git, these act on the checkout the engine owns. A pull, a branch change or a revert on that checkout rebuilds the running site. `pae project:rebuild` rebuilds without changing the checkout.

| Command | What it does |
|---|---|
| `pae git:status {project}` | Shows the checkout's branch and whether it has local changes. |
| `pae git:pull {project}` | Pulls the latest commit, then rebuilds the application from it. |
| `pae git:branches {project}` | Lists the branches on the remote. |
| `pae git:change-branch {project} --branch={branch}` | Switches the checkout to another branch, then rebuilds. |
| `pae git:commits {project}` | Lists recent commits. `--branch` picks another branch; one the checkout has not fetched is fetched for the listing. |
| `pae git:revert {project}` | Returns the checkout to the last deployed commit, then rebuilds. |
| `pae git:update-credentials {project}` | Replaces the stored git access token. |
| `pae git:connect {project} --repo-url={url}` | Connects a folder of the project to a git repository. `--path=` picks the folder: by default the project folder of a container project, or the main domain's document root on traditional PHP hosting. `--branch=` names the branch and `--token=` the access token of a private repository. `--repair` connects again from the stored settings. |
| `pae git:disconnect {project}` | Disconnects git from that folder. `--path=` as above. |
| `pae git:push {project}` | Pushes the folder's local changes to the remote. `--path=` as above. |
| `pae git:deploy-hook {project}` | Creates the push-to-deploy hook and prints its URL and secret; the secret is shown only this once. Run again, it prints the same URL without the secret. `--register` also adds the webhook at GitHub, GitLab or Bitbucket with the project's git token, `--rotate` issues a new URL and secret, `--delete` removes the hook, `--path` picks another checkout, `--provider` narrows the TLS setup notes to one git host. |
| `pae git:deploy-key {project}` | Creates the project's SSH deploy key and prints its public half to add to the repository. Run again, it prints the same key. `--host` also trusts a git server other than github.com, gitlab.com and bitbucket.org, `--delete` removes the key. |

Context: [Connecting with Git](../05-capabilities/connecting-with-git.md), [Push to deploy](../05-capabilities/push-to-deploy.md).

## Backups

| Command | What it does |
|---|---|
| `pae backup:container:create --name= --driver= --location=` | Creates a place to store backups. `--driver` is `local`, `s3`, `ftp`, `ftps` or `sftp`. The first store on a server is the default one. `--read-only` makes a [read-only store](../05-capabilities/backups.md#a-read-only-store), which is never the default. |
| `pae backup:container:list` | Lists your backup stores and marks the default one and the read-only ones. |
| `pae backup:container:test {store}` | Checks the engine can reach that store. A read-only store is listed, never written to. |
| `pae project:backup:create {project} --container={store}` | Takes a full backup of the project. Without `--container` it goes to the default store. |
| `pae project:backup:list {project}` | Lists that project's backups. |
| `pae project:backup:schedule {project} --container={store} --cron='0 3 * * *' --keep=7` | Sets the project's automatic backup, or replaces it. The time is in UTC, and a backup may run at most once an hour. `--keep` is how many finished automatic backups are kept, 1 to 365. Without `--container` the schedule keeps its store, and a new one uses the default store. `--disable` turns the schedule off. |
| `pae project:backup:download {project} {id} {item} --output=/opt/panelalpha/file` | Copies one item of a finished backup to a file. Write it under `/opt/panelalpha`, which the engine's container can reach. Without `--output` the file contents go to the screen. `pae project:backup:show {project} {id}` lists the item numbers. |
| `pae project:backup:show {project} {id}` | Shows one backup's details. |
| `pae project:backup:restore {project} {id}` | Restores a backup. **This overwrites the live site.** |
| `pae project:backup:restore-into {project} {id} --as={new project} [--domain={domain}] [--disk-space-limit=MB ...]` | Restores a backup into a new project of the same kind, leaving the original project and its backups alone. Its databases get the new project's prefix, and a WordPress answers on the new domain. The new project's limits take the options of `pae project:limit:set`. |
| `pae project:backup:delete {project} {id}` | Deletes one backup. |
| `pae backup:container:show {store}` | Shows a store's settings, and whether it is the default or read-only. |
| `pae backup:container:update {store}` | Changes a store's connection details. `--default` makes it the store a panel uses when nobody configured one. `--read-only` stops every write into it and delete from it, `--writable` allows them again. |
| `pae backup:container:delete {store}` | Removes a store. The oldest store left becomes the default. A store a project's enabled automatic backup schedule uses is refused, naming the projects; a disabled schedule does not hold it and is removed with the store. A read-only store that still holds backups is refused. |
| `pae backup:container:ensure-default` | Creates the default local store on a server that has none it can write into; an install and an update run it. |
| `pae backup:kept:list [--project={name}] [--json]` | Lists the backups kept from deleted projects (`project:delete --keep-backups`), with when each project was deleted and when its backup expires. |
| `pae backup:kept:show {id}` | Shows one kept backup and its items. |
| `pae backup:kept:restore-into {id} --as={new project} [--domain={domain}] [--disk-space-limit=MB ...]` | Restores a kept backup into a new project of the deleted project's kind, as `project:backup:restore-into` does for a project that still exists, and leaves the kept backup as it is. The deleted project's MySQL users are made again from what the backup recorded of them. The new project's limits take the options of `pae project:limit:set`. |
| `pae backup:kept:delete {id}` | Deletes a kept backup and its files. Asks you to confirm; `--force` skips that. |
| `pae backup:kept:prune` | Deletes the kept backups older than the retention, `deleted_project_backup_days` (30 days unless set, 0 keeps them). It runs once a day by itself. |
| `pae backup:failed:clean` | Removes what a failed backup left in its store when its own cleanup could not, such as a store that was down or read-only at the time. It runs once an hour by itself; a backup whose store still refuses is tried again the next hour. |
| `pae backup:template:create {project} {name} [--container={store}]` | Writes the whole project into the store (the default one when omitted) as the template `{name}`. A name that already holds anything there is refused. |
| `pae backup:template:list [--container={store}] [--json]` | Lists the templates in the store, read from the store itself, with whether each has its manifest. |
| `pae backup:template:show {name} [--container={store}] [--json]` | Shows a template: where it was made, its runtime, WordPress and WooCommerce versions, its items and any that are missing. `--json` prints the manifest too. |
| `pae backup:template:restore-into {name} --as={new project} [--container={store}] [--domain={domain}] [--admin-user= --admin-email=] [--disk-space-limit=MB ...]` | Makes a new project from the template. A WordPress template takes `--admin-user` and `--admin-email` and asks for the password. |
| `pae backup:template:fill {name} --into={project} [--container={store}] [--admin-user= --admin-email=]` | Fills a project that holds nothing yet from the template, keeping its name, domains, limits and settings. The template must be of the project's runtime. A WordPress template takes `--admin-user` and `--admin-email` and asks for the password. A fill that fails puts the project back to empty. Asks you to confirm; `--force` skips that. |
| `pae backup:template:delete {name} [--container={store}]` | Deletes the template from the store, its manifest last. Asks you to confirm; `--force` skips that. |
| `pae backup:stored:list [--container={store}] [--project={name}] [--json]` | Lists the project backups the store holds, read from the store by their manifests, whichever Engine wrote them. |
| `pae backup:stored:show {project} {backup} [--container={store}] [--json]` | Shows one of them: when it was taken, its runtime, its items and any that are missing, and whether a project can be made from it. `--json` prints the manifest too. |
| `pae backup:stored:restore-into {project} {backup} [--as={new project}] [--container={store}] [--domain={domain}] [--disk-space-limit=MB ...]` | Makes a new project from the backup, under the name the project had unless `--as` gives another. A WordPress keeps its users, passwords and salts. Nothing in the store, and no backup this Engine has, is changed. |
| `pae backup:stored:fill {project} {backup} --into={project} [--container={store}]` | Fills a project that holds nothing yet from the backup, keeping its name, domains, limits and settings. A fill that fails puts the project back to empty. |
| `pae backup:key:show [--json]` | Shows which backup key seals the secret values of manifests: the current key's fingerprint and the earlier keys kept for reading. Never a key. |
| `pae backup:key:set [--key-stdin] [--vault=vault:<key>] [--reading-only]` | Sets the backup key, 32 random bytes in base64: asks for it, reads it with `openssl rand -base64 32 \| pae backup:key:set --key-stdin`, or reads it from a global vault entry of type `encryption_key`. The key itself is never taken as an argument. The key it replaces is kept for reading. With `--reading-only` the key is added for reading only and the current key does not change. |
| `pae backup:key:forget {fingerprint}` | Removes a backup key. Backups and templates sealed with it are not restored here until it is set again; removing the current key makes new manifests plain. Asks you to confirm; `--force` skips that. |

After an install there is a store named `local` in `/opt/panelalpha/backups/local`, and it is the default. An update creates it only on a server that has no store at all, and never changes a store you made: yours are kept, the oldest as the default. A backup that a panel takes without being given a store goes to the default one; `GET /system/info` names it in `default_backup_container`.

A remote store needs its own connection details. `pae backup:container:create --help` lists the ones for each driver. Context: [Backups](../05-capabilities/backups.md).

## Domains and HTTPS

| Command | What it does |
|---|---|
| `pae domain:list --project={project}` | Lists a project's hostnames. |
| `pae domain:show {domain}` | Shows how that hostname is routed. |
| `pae domain:create {domain} --project={project}` | Adds a domain to a project. |
| `pae domain:delete {domain}` | Removes a hostname from the project that owns it; `--project={project}` refuses a domain of any other project. Its folder and document root stay in the project home. |
| `pae project:domain:withdraw --project={project}` | Serves the engine-hosted PanelAlpha panel on the server's own address only: removes the main domain the engine generated for it (such as `panel.<address>.panelalpha.direct`) with its certificate, tunnel and rules, and the engine's own names stop redirecting to it. Refused for any other project, for a domain someone gave the panel, and while the panel has other domains. The installer runs it when it updates a panel that answers on the address. A second run has nothing to do. |
| `pae project:domain:main {domain} --project={project}` | Makes an addon domain of a project its main domain; the old main domain stays as an addon. Redeploys a container project so its application is told the new address; on PHP hosting each domain keeps its own document root and nothing is redeployed. |
| `pae project:domain:https-ports {domain} --project={project} --ports=443,8443 --main=8443` | Shows or changes the ports a container project's domain answers HTTPS on, and the one its address names. A port other than 443 needs `system:public-routing:allow --ports`. |
| `pae ssl:project-cert:request {domain}` | Requests a Let's Encrypt certificate for a site. |
| `pae ssl:project-cert:auto` | Requests a Let's Encrypt certificate for every site still on a self-signed one whose DNS points here; runs every five minutes on its own. |
| `cat cert.pem key.pem \| pae ssl:project-cert:install {domain}` | Installs a certificate of your own on a site, read as PEM from standard input: the certificate, its chain and its private key. Works for the engine-hosted PanelAlpha panel too. The engine does not renew it. |
| `pae ssl:project-cert:remove {domain}` | Removes the certificate installed on a site and puts it back on the engine's own. |
| `pae ssl:project-cert:renew --domain={domain} --force` | Renews a site's certificate now. |
| `pae ssl:check {domain}` | Connects to the site over HTTPS and reports the certificate it really serves. Exits 1 unless visitors get a trusted one. `--json` prints everything. |
| `pae ssl:engine-cert:request --domain={domain}` | Requests a certificate for the engine itself. |
| `pae domain:tunnel:create {hostname} --project={project} --domain={domain}` | Attaches a public hostname through a tunnel. |
| `pae domain:tunnel:delete {hostname}` | Removes a tunnel hostname from the project that owns it; `--project={project}` refuses a tunnel of any other project. |
| `pae project:settings:set cloudflare-api-token <token> --project={project}` | Saves a Cloudflare API token on the project. Cloudflare checks it before it is stored. |
| `pae domain:set-proxy --domain={domain} --proxy-to={port}` / `pae domain:unset-proxy --domain={domain}` | Turns a proxy layer in front of a domain on or off. |
| `pae sites:base-domain {domain}` | Shows or sets the name new projects are given a site under. |
| `pae domain:php-directives {domain}` | Shows the PHP settings for that hostname, on traditional PHP hosting. |
| `pae domain:php-directives:set {domain} --settings='{"memory_limit":"256M"}'` | Replaces the whole set of PHP settings for that hostname. `--clear` removes them. Naming one setting drops the others. The site reads the new set on its next request. |
| `pae domain:php-version {domain} {version?}` | Shows the PHP version of that hostname, on traditional PHP hosting. With a version, switches the hostname to that installed version. |
| `pae project:php-directives {project} {version}` | Shows the project's own PHP settings for one PHP version, on traditional PHP hosting. |
| `pae project:php-directives:set {project} {version} --settings='{"memory_limit":"256M"}'` | Replaces the project's whole set of PHP settings for that version. `--clear` leaves it empty. |
| `pae domain:wp-cli {domain} {command}` | Deprecated: use `pae wordpress:command` below. Runs a WP-CLI command on a WordPress site. |
| `pae project:set-cloudflare-api-token {token} --project={project}` | Deprecated: use `pae project:settings:set cloudflare-api-token` above. |

Extra routing is managed with `pae proxy:rule:list`, `pae proxy:rule:create`, `pae proxy:rule:update` and `pae proxy:rule:delete`. Most sites never need one.

Context: [Domains and HTTPS](../05-capabilities/domains-and-ssl.md) · [Cloudflare](../05-capabilities/cloudflare.md).

## WordPress

Every command takes the project first. They work on traditional PHP hosting and on WordPress in the project's own containers. Each one also takes `--path=` (the WordPress directory), `--service=` (the Compose service that runs WordPress) and `--skip-plugins` (load WordPress without its plugins and themes, for a site a broken plugin stops).

A WP-CLI flag it does not name itself goes after `--`, or the engine's own command line reads it first and refuses it: `pae wordpress:command shop -- core version --version=6.8.2`, `pae wordpress:search-replace shop old.example new.example -- --dry-run`.

| Command | What it does |
|---|---|
| `pae wordpress:command {project} {args}` | Runs any WP-CLI command, for example `pae wordpress:command shop plugin list`. Its flags follow `--`, as every WP-CLI flag here does. |
| `pae wordpress:plugin:list {project}` | Lists plugins. `--fields=` and `--status=` narrow it. Also `plugin:get`, `plugin:search {term}` (`--per-page=`), `plugin:is-installed`, `plugin:install` (`--force`), `plugin:activate`, `plugin:deactivate`, `plugin:update` and `plugin:delete`, each with the plugin's slug. `plugin:install` takes `--url=` (an HTTPS link to a ZIP) or `--file=` (a ZIP in the project, removed afterwards) in place of the slug, for a plugin that is not on wordpress.org; with `--force` it replaces the installed copy and an active plugin stays active. |
| `pae wordpress:theme:list {project}` | Lists themes, with the same options. Also `theme:get`, `theme:search`, `theme:is-installed`, `theme:install`, `theme:activate`, `theme:update` and `theme:delete`. `theme:install` takes `--url=` or `--file=` like `plugin:install`. |
| `pae wordpress:user:list {project}` | Lists users. `--role=` and `--fields=` narrow it. Also `user:create {login} {email} {password}` (`--role=`, `--send-email`), `user:update {user}`, `user:password {user} {password}`, `user:delete {user}` (`--reassign=`) and `user:sso {user}` for a one-time login link. |
| `pae wordpress:user:application-password:list {project} {user}` | Lists a user's application passwords. Also `:create {user} {name}` and `:delete {user} {uuid}`. |
| `pae wordpress:core:status {project}` | Whether WordPress is installed, and the `state` when it is not. Also `core:check-update`, `core:update {version}`, `core:install {url} {title} {admin_user} {admin_email} {admin_password}` (`--skip-email`) and `core:download` (`--locale=`, `--wp-version=`; traditional PHP hosting only, never over an existing WordPress). |
| `pae wordpress:cache:flush {project}` | Flushes the object cache and the page caches of the known caching plugins. |
| `pae wordpress:maintenance:get {project}` / `maintenance:set {project} {1\|0}` | Reads or switches maintenance mode. |
| `pae wordpress:config:list {project}` | Lists `wp-config.php` entries; `DB_PASSWORD` and every `*_KEY` and `*_SALT` read as masked. Also `config:get`, `config:set`, `config:delete` (`--type=constant`, `variable` or `all`) and `config:create {dbname} {dbuser}`. |
| `pae wordpress:option:list {project}` | Lists options. Also `option:get {option}` and `option:set {option} {value}`. |
| `pae wordpress:auto-update:get {project}` / `auto-update:set {project} {core} {plugins} {themes}` | Reads or sets automatic updates: core `off`, `on` or `minor`; plugins and themes `off` or `on`. `auto-update:set {project} --plugin=akismet=on --theme=astra=off` sets single plugins and themes instead, leaving the others as they are; repeat the option for more. |
| `pae wordpress:language:set {project} {language}` | Sets the site language, for example `pl_PL`. |
| `pae wordpress:search-replace {project} {search} {replacement}` | Replaces a string in the database. After that, table names, and its flags (`--dry-run`, `--precise`, `--all-tables`, `--all-tables-with-prefix`, `--regex`, `--skip-columns=`, `--regex-delimiter=`) following `--`. |
| `pae wordpress:database:export {project} {file}` | Exports the database to a file only the project's user can read. `--tables=` (comma-separated) limits it. Also `database:import {project} {file}`. |

### Importing a site

| Command | What it does |
|---|---|
| `pae wordpress:migrate {url} {username}` | Starts an import and prints its id. `{username}` is the wp-admin user. `--login-url=`, `--source-ip=`, `--domain=`, `--project=`, `--project-name=`. The password comes from `WORDPRESS_MIGRATE_PASSWORD` or a prompt; it is never taken on the command line. |
| `pae wordpress:migrate:status {id}` | Shows how far an import is, its target, the preview address and the DNS record to set. |
| `pae wordpress:migrate:resume {id}` | Resumes a failed or stalled import. |
| `pae wordpress:migrate:cancel {id}` | Cancels an import and removes what it made here. |
| `pae wordpress:migrate:delete {id}` | Deletes the record of a finished, failed or cancelled import. |

Scheduled: `wordpress:migrate:dns-switch` (every 15 minutes: requests the certificate and removes the preview once an imported domain points here) and `wordpress:migrate:expire-secrets` (every hour: clears the passwords and tokens of imports idle for 7 days).

Context: [WordPress and known apps](../05-capabilities/wordpress-and-apps.md).

## Tokens

| Command | What it does |
|---|---|
| `pae connect` | Same command as `pae mcp:connect`. Shows the assistants; pick one with the arrow keys. Pass a name (`claude`, `claude-desktop`, `codex`, `chatgpt-desktop`, `gemini`, `grok`, `opencode`, `vscode`, `cursor`, `windsurf`, `pi`, `hermes`, `openclaw`) to create a token and print that assistant's command. |
| `pae mcp:token:create {name}` | Creates a token for an AI assistant, and prints a setup command for every assistant. Shown once. The token reaches every project; a token limited to some projects is made through the engine's API ([Create a token](../04-connecting-your-ai/create-a-token.md#a-token-limited-to-some-projects)). `--client=claude` prints only one. `--expires=90d` makes it temporary; `--api` also lets it call the API directly. |
| `pae mcp:token:list` | Lists assistant tokens. |
| `pae mcp:token:revoke {id}` | Stops a token working immediately. |
| `pae mcp:token:delete {id}` | Removes a token from the list. |
| `pae mcp:check` | Checks HTTPS, the token, and that an assistant can connect. Asks for the token, or reads it with `--stdin`. |
| `pae mcp:tool:list` | Lists what a connected assistant is currently allowed to do. |
| `pae configure mcp-tokens` | Changes that, by asking. See [Configuring the engine](#configuring-the-engine). |
| `pae mcp:log:list` | Lists recent assistant requests. `--limit=` sets how many (20 by default). `--token-id=` keeps the requests made with that token, even one deleted since; repeat it for several. `--token-name=` keeps the requests whose token name contains that text, ignoring case. `--project=` keeps the requests that named that project. |
| `pae api:token:create {name}` | Creates a token for your own software. Not for assistants. It is refused at the assistant endpoint unless you pass `--mcp`, and without `--mcp` it cannot mint assistant tokens over the API either. `--expires=90d` makes it temporary. |
| `pae api:token:list` | Lists those software tokens. A project's Engine API token is on it while it works; one that was replaced, denied, or whose project was deleted is removed, so no token that no longer works is left looking live. A revoked token stays on the list with the time it was revoked under `Revoked At`. |
| `pae api:token:delete {id}` | Removes a software token. |

Setup: [Create a token](../04-connecting-your-ai/create-a-token.md).

## Engine API for projects

An application that manages the engine itself, such as a dashboard or an agent running as a project, can be given its own access to the engine's API. The engine makes a token for it, opens the way from the project to the API, and puts the address and token into the project's environment. Only container projects can be allowed.

| Command | What it does |
|---|---|
| `pae system:api-access:allow {project} --scope=self` | Allows a project. `--scope` is `self` (only that project, the default), a comma-separated list of project names, or `all`: full privileges, an unscoped token that can do everything you can as the operator, on every project and on the server itself (firewall, tokens, mail, images, updates). `--mcp` lets the token call assistant tools as well. Run again with the same scope, nothing changes. A different scope makes a new token. |
| `pae system:api-access:list` | Lists the allowed projects, their scope, whether they have assistant tools, and the token ids. Never the token itself. |
| `pae system:api-access:rotate {project}` | Replaces the project's token and keeps its scope, less any project deleted since. The old token stops working, and leaves the token list, once the application runs on the new one. If that fails, both stay valid and the task says why. |
| `pae system:api-access:refresh` | Gives every allowed project the address and certificate it should use now, keeping its token. Only a project whose application holds another address restarts. An update runs it for you. |
| `pae system:api-access:deny {project}` | Takes the access away: every token the project was given is revoked and removed, and the way to the API is closed. |

Deleting a project takes it out of every other project's scope, so a project created later under the same name is not reached. A scope left with no project reaches none until you allow the project again with a new one.

The project's environment gets `PANELALPHA_ENGINE_URL`, `PANELALPHA_ENGINE_TOKEN`, `PANELALPHA_ENGINE_CA` and `PANELALPHA_ENGINE_PUBLIC_URL` on every deploy. `GET /api/tokens/current` with that token answers the project's own name.

The address is the engine's internal name, `https://engine.panelalpha.internal:2011/api`, and `PANELALPHA_ENGINE_CA` is the engine's own internal CA. The engine points that name at the server in each of the project's containers (`extra_hosts`), and serves the API under the internal certificate to clients that ask for it. That certificate never changes with the public one, so requesting a certificate for the engine's name, renewing it, or moving the engine to another name or address never cuts a project, such as the panel, off the API. Everything outside the server keeps using `https://<engine address>:2011`, and `PANELALPHA_ENGINE_PUBLIC_URL` is that address, `https://<engine name or address>:2011/api`: take the server's public name or address from it, never from `PANELALPHA_ENGINE_URL`. While the internal certificate is missing (core makes it every time it starts, `pae system:local-api:certificate`), or for a project not on the tenant network, the project is given the public address, with `PANELALPHA_ENGINE_CA` only when its certificate is not one the project could verify on its own. A token limited to a project cannot change that project's limits or suspend it.

## Public ports and the server's name for projects

A project's `panelalpha.yaml` can ask for TCP or UDP ports on the server (`public_ports:`) and for the server's own name (`domain: host`). It gets them only once you allow it: [Ports and the server's name an application asks for](../05-capabilities/domains-and-ssl.md#ports-and-the-servers-name-an-application-asks-for).

| Command | What it does |
|---|---|
| `pae system:public-routing:allow {project} --ports --host-domain` | Allows one or both. Ports its last deploy declared open at once; the server's name is taken at its next deploy. |
| `pae system:public-routing:deny {project}` | Takes both back at once, or only `--ports` or `--host-domain`. The ports close and the project's domains go back to HTTPS on 443 alone; a project on the server's name goes back to the name it had, and an addon or alias of that name is removed. Redeploy it so the application uses that address. |
| `pae system:public-routing:list` | Lists the projects allowed either, or asking for either, with their main domain and each port's state. |

Deleting a project takes its permission with it, so a project created later under the same name has none.

## Secrets

A paste link for a Git or Cloudflare token. The value is never printed back.

| Command | What it does |
|---|---|
| `pae vault:secret:create {type} --purpose=` | Prints a paste link and the reference (`vault:<key>`). `{type}` is `git_token`, `cloudflare_api_token` or `registry_auth`. By default the secret belongs to the first project given it; `--project=NAME` makes it that project's from the start (the project need not exist yet), and deleting that project deletes it; `--scope=global` lets any project use it. `--expires-in=SECONDS` makes the secret expire and be deleted automatically; without it the secret is kept until deleted. The link expires in an hour. |
| `pae vault:secret:list` | Lists entries: reference, type, purpose, scope, the project that owns it, and whether it is filled. Never the secret. `--scope=` or `--type=` narrows the list. |
| `pae vault:secret:delete {ref}` | Deletes one entry and its secret. `{ref}` is the `vault:<key>` from the list. Projects that already used it keep their copy. Asks you to confirm. `--force` skips that. |
| `pae vault:config` | Lists the global secrets. A project uses one only when it is given that secret's `vault:<key>`. |

Context: [A token shared by several projects](../05-capabilities/connecting-with-git.md#a-token-shared-by-several-projects) · [Cloudflare](../05-capabilities/cloudflare.md).

## Files

| Command | What it does |
|---|---|
| `pae project:file:upload {project} {file} --path=` | Copies a local file into the project. |
| `pae project:file:download {project} --path= --out=` | Fetches one file out of the project. |
| `pae project:file:fetch {project} --url= --path=` | Downloads an `http` or `https` address into a directory that already exists. `--filename=` sets the name when the address has none. This does not deploy the file. |
| `pae project:file:chmod {project} --path= --mode=755` | Sets the mode of one file or directory. Three or four octal digits. It does not walk into folders inside it. |
| `pae project:file:move-contents {project} --source= --dest=` | Moves the immediate children of a directory into a destination that already exists. A name that is already there is replaced. `--override=0` leaves the existing file. |
| `pae project:metrics:history {project} [--range=24h]` | CPU, memory and disk use over `1h`, `24h`, `7d` or `30d`, as JSON. Disk use is kept per hour. |
| `pae project:usage {project}` | Resource usage, including this month's transfer against the bandwidth limit, and the disk its own Docker takes (images, build cache, volumes) apart from its files. Disk figures are measured every 15 minutes. |
| `pae project:bandwidth {project} --start= --end= --group-by=day` | Transfer series for the project, in bytes. |
| `pae project:domain:bandwidth {project} {domain} --start= --end=` | Transfer series for one hostname. |
| `pae project:domain:visitors {project} {domain} --start= --end=` | Visitor overview for one hostname (`domain_visitors`). Daily hits and visits clip to the range; unique visitors and session length are calendar months. |
| `pae project:domain:visitors-breakdown {project} {domain} {dimension} --start= --end=` | Visitor breakdown (`domain_visitors_breakdown`): pages, countries, continents, regions, referrers, os or browsers, at month grain; or `status_codes`, requests and bytes per HTTP status for exactly the range. |
| `pae geolocation:database update` | Downloads the local City MMDB used for country / continent / region. Not scheduled. Geo lists stay empty until this has run. `--accept-terms` for scripts; `--force` to replace this month's file. |

Country charts still need a visible [DB-IP](https://db-ip.com) backlink: [Visitor statistics](../05-capabilities/visitor-statistics.md).

## Security

| Command | What it does |
|---|---|
| `pae project:set-password --project={project}` | Asks visitors for a password on every address of that project. Prompts for the password. `--password=` sets it without a prompt. `--force` skips the confirmation. |
| `pae project:unset-password --project={project}` | Removes that password. `--force` skips the confirmation. |
| `pae project:overlay:set --project={project} --html=<html>` | Writes that HTML into every HTML page of that project, before `</body>`. `--file=` reads it from a file; `--position=head_end` puts it before `</head>`. `--hide-global` keeps the global overlay off that project. |
| `pae project:overlay:show --project={project}` | Shows that project's overlay, and whether the global one reaches it. `--json` for scripts. |
| `pae project:overlay:unset --project={project}` | Removes that project's own overlay and shows the global one on it again. |
| `pae system:overlay:set --html=<html>` | Writes that HTML into every HTML page of every project, before `</body>`. `--file=` and `--position=` as above. |
| `pae system:overlay:show` | Shows the global overlay. `--json` for scripts. |
| `pae system:overlay:unset` | Removes the global overlay. |
| `pae modsec:log:show` | Lists the ModSecurity audit log files. Pass a filename to print one. |
| `pae project:domain:log {project} {domain}` | Lists the webserver logs for a hostname. Pass a filename to print one. |
| `pae system:egress:list` | Shows whether the outbound limits are in place, their settings, and the projects and builds they are stopping now. `--days=7` lists every time they stopped one in the last 7 days. `--json` for scripts. |
| `pae system:egress:unblock {project}` | Lifts a project's or a build's outbound block before it ends, and starts its count of new addresses again. |

Context: [Security](../05-capabilities/security.md), [Limits on outbound connections](../05-capabilities/security.md#limits-on-outbound-connections).

## Telemetry and the engine itself

| Command | What it does |
|---|---|
| `pae recipes:update` | Downloads the app recipes now when the recipes repository's branch moved; the engine also does this at install, at every update and daily. A failure keeps the recipes in use. |
| `pae recipes:status` | Shows where app recipes come from, the commit in use, the last check and how many recipes are downloaded, left out and your own. |
| `pae telemetry:status` | Shows whether reports are being sent, the notification email, and what is queued. |
| `pae telemetry:disable` | Stops sending reports. Takes effect immediately. Monitoring is told to stop email probes. |
| `pae telemetry:enable` | Turns sending back on and syncs preferences to monitoring. |
| `pae telemetry:email get` | Prints the notification email, or `(not set)`. |
| `pae telemetry:email set {address}` | Stores a notification email and sends it to monitoring. |
| `pae telemetry:email clear` | Removes the notification email and tells monitoring to stop mailing it. |
| `pae telemetry:show` | Prints one queued report exactly as it would be sent. |
| `pae telemetry:ship` | Sends queued reports now. `--dry-run` shows the batch without sending it. |
| `pae telemetry:bug-report {project}` | Files a bug about one deployed application. |
| `pae system:version` | Prints the engine version. |
| `pae system:update --check` | Says whether a newer engine release is available, as the PanelAlpha Hub publishes it, and changes nothing. The answer is kept for an hour; `--refresh` asks again, `--json` prints it for scripts. |
| `pae system:update` | Updates the engine to the newest release, after asking (`--force` does not ask). It runs the updater whatever `--check` says, as the API does: the updater refuses an older release and changes nothing when the newest is already running. `pae system:update --status` says how the last update ended. |
| `pae settings:get {name}` / `pae settings:set {name} {value}` | Reads and writes an engine setting. |
| `pae settings:set default_tunnel none` | A new project created without naming a tunnel is published under the engine's own name (the certificate name, or the base domain if one is set), and nothing is registered with PanelAlpha Online. `panelalpha` is the default: a base domain if there is one, otherwise a free `panelalpha.online` name. Any other value is refused. A tunnel named in the request always wins. |

Context: [Telemetry](../02-getting-started/what-is-collected.md).

## PanelAlpha Connect

| Command | What it does |
|---|---|
| `pae hub:connect CODE` | Connects this engine to the PanelAlpha Connect account that created the code (**Connect engine** in Connect). `--ip`, `--replace`. |
| `pae hub:status` | Shows the connection, Connect's own view of it, the last reports and the last admin logins. `--local` skips asking Connect. |
| `pae hub:report` | Sends the minute report now. It runs every minute by itself; `--now` skips waiting for this engine's second of the minute. |
| `pae hub:sso-routes` | Gives every app domain the route Connect's admin login arrives on. It runs by itself once after connecting; `--force` renders them again. |
| `pae hub:disconnect` | Stops reporting and forgets the connection at once, then tells Connect. |

Context: [Connect to PanelAlpha Connect](../02-getting-started/connect-to-panelalpha-connect.md).

## Docker Hub login

Every image download on your server goes to Docker Hub under one login. Without one, your server shares Docker Hub's anonymous limit with everything else on its address.

| Command | What it does |
|---|---|
| `pae docker-hub:login` | Asks for a Docker Hub username and access token, checks them with Docker Hub, and starts using them. |
| `echo "$TOKEN" \| pae docker-hub:login --username={name} --token-stdin` | The same from a script. The token never appears on the command line. |
| `pae docker-hub:status` | Which login is in use, and how many downloads it has left this hour. |
| `pae docker-hub:logout` | Goes back to anonymous downloads. |

Create the token on Docker Hub under **Account settings → Personal access tokens**, with the **Public Repo Read-only** scope. If the token can read private repositories, `docker-hub:login` lists them and stops: every project on your server could download them. `--allow-private` saves it anyway.

## Base images for every project

Images you keep in the server's image cache for every project's Dockerfile to start `FROM`. Everything in it is readable by every project on the server: no secrets. Context: [Your own base images](../05-capabilities/base-images.md).

| Command | What it does |
|---|---|
| `pae system:image:add {name:tag} --build < Dockerfile` | Builds the Dockerfile on the server, with no build context, and publishes it. `--build-arg=NAME=value` as often as needed, `--why="..."` for a note. |
| `pae system:image:add {name:tag} --pull` | Downloads a public image and publishes it. |
| `pae system:image:add {name:tag} --local` | Publishes an image you already built on the server. |
| `pae system:image:list` | Your images and the engine's, whether the image cache holds each now, size, last refresh. `--operator` shows only yours. |
| `pae system:image:update {name:tag} --build < Dockerfile` | Replaces the Dockerfile and rebuilds. `--build-arg`, `--no-build-args` and `--why` change the rest. |
| `pae system:image:refresh {name:tag}` | Builds again from scratch, downloads again, or publishes your copy again, as the weekly refresh does. |
| `pae system:image:remove {name:tag}` | Takes the image out of the image cache and forgets it. A new build `FROM` it then fails. |

## Databases

| Command | What it does |
|---|---|
| `pae mysql:users:cap-connections` | Caps every project MySQL user that may still open connections without limit at 50. Every install and update runs it; a limit set on a user by hand is kept. |
| `pae mysql:grants:repair` | Grants each project and phpMyAdmin MySQL user its databases again with `_` and `%` escaped, where a grant still reads them as wildcards, and takes from a project MySQL user named `sso_*` every database its project does not own, naming that project in the output and the log. Every update runs it; running it again changes nothing. |
| `pae mysql:database:export {project} {database}` | Writes the MySQL database to `~/exports/<database>-<timestamp>.sql.gz` in the project's home, owned by the project, readable by it alone and counted against its disk space. `--table=` dumps one table. |

```bash
pae mysql:database:export tshop shop --table=wp_posts
```

What you should see: `Exported <database> to <path>`, then the size and the file's sha256. A database name is accepted with or without the project's prefix. The command waits for nothing: it fails at once while a deploy, a backup or another export holds the project's deploy lock, and it holds that lock while it reads, so a rename, a push or a deploy of the project is refused until it finishes. Creating databases, users and permissions is asked of your assistant: [Databases](../05-capabilities/databases.md).

## PostgreSQL

| Command | What it does |
|---|---|
| `pae pgsql:enable` | Starts the shared PostgreSQL server and opens the PostgreSQL API. |
| `pae pgsql:disable` | Stops it and refuses the PostgreSQL API again. Its data is kept. Refused while a project still has a PostgreSQL database or user. |

## Build caches for public repositories

A build cache lets every project that deploys the same public repository start its image build from layers the server already built, instead of building from nothing. It covers the repository's own Dockerfile, each compose service that builds from the repository, and a Railpack build. The server builds the repository in an isolated container with no access to the server itself, and projects only ever read the cache.

| Command | What it does |
|---|---|
| `pae system:build-cache:build {https-url}` | Builds the repository's default branch the way a deploy would and publishes its caches. `--branch={name}` for another branch. |
| `pae system:build-cache:list` | The build caches the image cache holds, one per repository, branch and build. |
| `pae system:build-cache:remove {https-url}` | Removes the repository's build caches. `--branch={name}` removes only that branch's. |

A cache helps a deploy of the same commit; once the repository moves on, build it again. The weekly image refresh keeps build caches; only `system:build-cache:remove` takes them away. The same three operations are on the API (`GET`, `POST` and `DELETE /system/build-caches`; a build answers with a task) and in MCP (`system_build_cache_list`, `system_build_cache_build`, `system_build_cache_remove`).

## Advanced and server maintenance

The engine ships more commands than belong on a daily list. Most are for support to point you at, or for server upkeep the engine normally handles on its own. Each one describes itself with `pae <command> --help`. The main groups:

- **Server upkeep:** `system:version`, `system:update`, `system:database:test`, `system:ip:sync`, `system:domain:rebuild`, `system:php-webserver:render` (writes the configuration of the PHP webserver behind nginx-proxy without reloading anything; `webserver.sh --php-webserver` runs it before it starts that webserver), `system:modsec:rebuild`, `system:sftp:rebuild`, `system:exim:rebuild`, `system:webserver:update`, `system:domain:cleanup` (removes the webserver configuration of hostnames the engine no longer has, on the whole server; `project:domain:cleanup` does it for one project), `system:nat:build` (finds the public IPv4 address each local address of the server is mapped to, and stores it; the installer runs it when NAT is on), `system:registry-proxy:trim` (empties the Docker Hub cache of the image proxy; `--dry-run` only prints), `system:example:create` and `system:example:delete` (the example project: WordPress, or a repository named with `--git-repo=`).
- **Scheduled jobs:** `backups:run-scheduled` (every minute: starts the automatic backups that are due, set with `project:backup:schedule`), `backup:kept:prune` (once a day at 04:45 UTC: deletes the backups kept from deleted projects that are past their retention), `metrics:projects:disk` (every 15 minutes: measures each project's disk use for `project:usage` and `project:metrics:history`), `metrics:projects:sample` (every minute: CPU and memory of each project and its containers), `metrics:projects:rollup` (every hour: hourly averages of those), `metrics:projects:traffic` (every hour: this month's transfer and visitors on each project), `tunnels:expire` (every five minutes: removes a tunnel whose lifetime has passed and whose removal at that lifetime, which the engine queues when it creates one, did not run), `proxy:rule:refresh-certificates` (every hour: serves each extra route on port 443 with the certificate on the server that covers it now, so a renewed, removed or newly added one is picked up), `git:credentials:sweep` (every hour: removes leftover git credential helpers and deploy keys from account homes), `task:reconcile` (every minute: closes tasks and deploys whose process ended without finishing, for example after a reboot or when the server ran out of memory), `deploy:generations:sweep` (every minute: cleans up after a redeploy that was interrupted while the new version was taking over), `system:egress:sync` (every minute: records the projects and builds the outbound limits stopped, for `system:egress:list`), `projects:app-type:sample` (every minute: records which traditional PHP projects hold WordPress), `webserver:reload-after-php-start` (every minute, when OpenLiteSpeed or LiteSpeed serves PHP: reloads it once after a traditional PHP project's container started, because it finds that container by name only when it loads its configuration and answers 503 while the container has a new address), `stats:update` (once a day: reads the access logs into the visitor statistics; `--project=` and `--domain=` limit it), `system:image:prewarm` (every Sunday at 03:30 UTC, with `--refresh`: builds and downloads the base images chosen in `pae configure prewarm`; `--dry-run` prints the plan).
- **Scheduled cleanup:** `task:prune` (keeps the newest tasks of each project; a deleted project's tasks stay as its record, and `--project=<name> --keep=0 --keep-other=0` removes them), `metrics:prune`, `deploy:cache:prune` (runs once a day and empties build caches unused for 24 hours; `--older-than=7d` changes the window, `--dry-run` only prints), `system:image:prune` (runs once a day; while a deploy is running the image half waits and is retried the next hour: removes deploy base images and host build images (`panelalpha/build-node`, `panelalpha/build-rust`) not selected in `pae configure prewarm` that no deploy has pulled, built or named for 3 days, except the newest of each kind (an old PHP recipe goes once unused), never your own base images, their tags in the cache registry (then garbage-collected), and host build cache unused for 24 hours; `--older-than`, `--build-cache-older-than` and `--dry-run` as above, `--due-after=20h` skips the image half when it last completed within that window, `--until-free=35G` (or a share, 15%) repeats the image half with the window halved, down to any age, until that much is free on the Docker root and is not deferred by a deploy, which keeps only what its log names, defaults in `DEPLOY_HOST_IMAGE_RETENTION` and `DEPLOY_HOST_BUILD_CACHE_RETENTION`), `system:disk:guard` (every five minutes: keeps host build cache under `DEPLOY_HOST_BUILD_CACHE_MAX`, 10G, and while free space on the Docker root or /home is below `DEPLOY_DISK_PRESSURE_FREE`, 15% by default, prunes the oldest build cache and then base images unused for 6 hours, 3, 1.5 and less until enough is free; `--dry-run` only prints), `deploy:log:prune`, `acme:challenge:prune`, `vault:purge` (removes expired paste slots, never a filled engine-wide secret), `ssl:kept:prune` (every hour: removes the certificate and key a deleted domain kept to be added back, once its 10 minutes have passed), `uploads:prune` (every hour: deletes archives uploaded for a project create and never used), `hub:prune` (once a day: removes PanelAlpha Hub log entries older than 30 days).
- **Per-project repair:** `project:permission:fix`, `project:quota:rebuild`, `project:domain:fix`, `project:domain:rebuild`, `project:domain:cleanup`, `project:mapping:check` (every five minutes: recreates a running project container whose image the container runtime no longer maps, or that started before the container runtime's file layer last did, which a runtime restart or a host crash leaves behind, and prints what it found in each; `--dry-run` only prints), `project:domain:add-www-alias` (adds the missing `www.` aliases to a project's domains; `--project=` or `--all`), `project:migrate-engine-artifacts` (moves a container project's compose and composer files to the names the engine reserves; a project name or `--all`).
- **PHP Apache modules (inside a project, not on the VPS):** `apache:mod:enable`, `apache:mod:disable`.
- **Engine settings:** `settings:get`, `settings:set`, `settings:exists`.
- **Root actions:** `pae-broker`, a separate command registered with `pae`, runs one of the engine's root actions on the server the way the engine runs it, for example `pae-broker --host host.applyTenantNetworkFirewall --` to re-apply the projects' network firewall. It is for support, and each run is logged with the engine's other root actions.

Only run one of these when you understand what it does, or when support hands you the exact line.

## Anything not on this page

A few operations have no command of their own: most database work, cron jobs, FTP accounts. **Ask your assistant to do those.**

Installing, updating and removing the engine are scripts rather than `pae` commands: [Install](../02-getting-started/install.md), [Updating](../02-getting-started/updating.md), [Uninstall](../02-getting-started/uninstall.md).

## Troubleshooting

**`pae: command not found`** (or `pae-broker: command not found`).
The registration step did not finish during install. Run it yourself:

```bash
bash /opt/panelalpha/shared-hosting/scripts/pae-command.sh register
```

**A command needs a project name and I do not know it.**
List them with `pae project:deploy:list`. The name you want is the one in the `Project` column.

**A destructive command is asking me to confirm and I am in a script.**
Most take `--force` to skip the prompt. Run with `--no-interaction` and without `--force`, such a command changes nothing, says so on stderr and exits with 1. Be certain before you use `--force`: `pae project:delete --all --force` deletes every project on your VPS with no further questions.

**A project name is refused although the project is gone.**
An account, a home directory, a project directory or a container still holds the name. `pae project:orphan:list` shows each name with what holds it, and `pae project:orphan:delete <name> --force` frees it. Nothing else uses those names while they are held, and the refusal a create gives names the holder and the same command.
