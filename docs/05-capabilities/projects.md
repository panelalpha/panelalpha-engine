# Projects

A project is one hosting account: one website or application. Everything else on the engine belongs to a project: its domains, its databases, its files, its FTP logins.

This page covers creating, inspecting, rebuilding, copying, suspending, protecting and deleting them. Backups have their own page: [Backups](backups.md).

## Creating one

A project is created in one request, together with its code. Creating a project from a repository *is* the deploy, and it is covered in full on [Connecting with Git](connecting-with-git.md). Looking after WordPress you already host is on [WordPress](wordpress-and-apps.md).

The code can come from any of these:

- **A git repository.** Over HTTPS the assistant asks for a token on a paste page, if the repository is private. An SSH address (`git@git.example.com:team/app.git`) needs a **deploy key**, and the engine refuses it without one. The assistant has the engine make the key and shows you its public half, and you add it to the repository as a read-only deploy key. Then the project is created. The private half is kept by the engine and is never shown. For a git server other than GitHub, GitLab.com or Bitbucket, the engine reads and remembers that server's SSH host key when it makes the deploy key.
- **An archive.** A `.zip`, `.tar.gz` or `.tgz`. The assistant either uploads it first, or gives the engine a web address to download it from. An upload nobody uses expires after 24 hours and is deleted.
- **A published image.** An image from Docker Hub, ghcr.io, quay.io, GitLab or a registry of your own runs as it is published; nothing is built. The engine asks the registry first and refuses an image it does not have, one it will not hand over, and one not published for the server's platform. The port is the one the image exposes; name it when the image exposes none or several. Every path the image keeps data in (its `VOLUME`s), and any you name, is a volume that survives a redeploy. For a private image the assistant asks for the registry's user name and a token that may pull it; the project keeps them as its registry login, which you can also change later as the `registry-auth` setting.
- **A copy of another project.** It is made in the background, with its databases if you ask for them. It is the same copy as [Cloning](#cloning).
- **A new WordPress site.** On traditional PHP hosting. The request needs a title (up to 255 characters) and the administrator's login, email and password. The login is 1 to 60 letters, digits, spaces or `_ . @ -`, and the password has at least 8 characters. You can also name a language (`de_DE`) and a WordPress version (`6.6.2`); the default is the latest release in `en_US`. The engine keeps the password out of its task records. If the install fails, the project is removed.

```text
Create a project called tshop from https://example.com/files/shop.tar.gz.
```

```text
Create a project called tapp from git@git.example.com:team/app.git. Make a
deploy key for it first and show me the public half.
```

```text
Create a WordPress site called tblog titled "My blog", with admin you@example.com.
```

```text
Create a project called tn8n that runs the n8n image, n8nio/n8n:latest, and keeps
/home/node/.n8n between deploys.
```

A project created with nothing to deploy is an empty container project, unless you ask for traditional PHP hosting: "Create it on traditional PHP hosting." That is how the assistant creates one. Over the REST API, `POST /projects` with neither a `template` nor a repository creates a traditional PHP hosting project. A request with a field the engine does not know, or one that does not fit the source (a build recipe for an empty project, say), is refused with the field named, and nothing is created.

An empty container project can be given its code later. Ask for a git repository, an archive or an image as its source, and the engine deploys it. An archive or an image replaces the files in `~/project`. It is refused on a traditional PHP project, and on a project that deploys from a git repository: push the change to the repository and rebuild instead.

A project that runs an image moves to another version the same way: ask for the new tag as its source. The volumes stay. A rebuild pulls the tag again, so a project on a moving tag such as `latest` gets the newest image; the one already running keeps serving if the pull fails.

```text
Use this repository as the source of tshop.
```

A project that holds nothing yet can also be filled with a copy of another project on the same engine, of the same kind: a traditional PHP project from a traditional PHP project, a container project from a container project. The project to copy may be suspended, which is how a site kept as a template is usually stored; it is left as it is. "Empty" means a traditional PHP project whose sites show only the placeholder page, or a container project with no source that has never run an application. The project keeps its name, domains, limits and settings; it takes the files, and new databases and database users under its own prefix. A WordPress in the copy is pointed at those databases and answers on the project's main domain. If the copy fails, the project is put back to empty, with the reason on the task. A project on another engine cannot be copied this way.

```text
Fill tshop with a copy of the wp-template project.
```

To see what you already have:

```text
List the projects on this engine.
```

Projects on traditional PHP hosting are reported as WordPress or as plain PHP. A WordPress the engine installed into a subfolder of the site's folder, such as `<domain>/blog`, is reported as WordPress together with the folder it was installed in, and the WordPress operations use that folder when they are not given one. Ask the assistant for the project's app type.

## Inspecting one

Inspecting tells you what a project contains right now, without redeploying anything.

```text
Inspect this project. Tell me the stack, and whether it still matches the last
deploy.
```

**That last part is the interesting one.** The inspection compares how the app would be run now (strategy, runtime, port) and the commit with what the last deploy recorded. The platform is reported next to them, but not compared. A difference means the files changed after the deploy, for example over FTP, or a different commit is checked out. It does not compare file contents. When a site is behaving unexpectedly and nobody deployed recently, that is the first thing to check.

## The application's login

Many ready-made applications start with an administrator account. The engine makes up the username and a strong password, sets the application up with them and keeps them, so a rebuild does not change them.

```text
What is the admin login for this project?
```

The assistant answers with the sign-in address, the username and the password. If the application has no generated login, it says so. The password is the one the application started with. If you changed it inside the application later, the engine does not know the new one. Some applications take the password only when they first create their database. For one installed before the engine set its login, the answer leaves the password out and says to use the one you set, or how to reset it. The engine never resets it. The password is never written to the deploy log. An assistant set to `readonly` cannot read it: [How far it may go](../04-connecting-your-ai/your-assistant.md#how-far-it-may-go).

## Rebuilding

A rebuild replays the exact plan from the last successful deploy against the current files. On a project connected to git, the current files are a fresh clone of its branch: anything changed in `~/project` on the server is replaced by what the repository holds.

```text
Rebuild this project.
```

Use it after you change files directly on a project without a repository, after you change an environment variable or when a site has degraded and you want it put back the way it shipped.

A new version of a project without a repository can come as an archive, deployed in one of two ways. **Replace** (the default) makes `~/project` exactly the archive: every file the archive does not carry is removed, including what the application wrote there since the last deploy, such as uploads, logs or a cache. **Overwrite** writes the archive's files over the ones of the same name and removes nothing, so an archive of only the changed code is enough. Neither can be undone, so say which one you mean.

```text
Deploy /project/update.zip over this project, keeping the files it does not carry.
```

A rebuild runs in the background, and so does deploying an uploaded archive. The engine answers the assistant at once and the assistant follows the deploy until it ends, however long the build takes. Asking again while one is still running is refused and points at the one already under way, so a slow deploy is never started twice.

On the server, `pae project:deploy-archive` queues the deploy and follows it; `--mode=overwrite` keeps the files the archive does not carry. Add `--no-wait` to print the task and return, or `--timeout` to stop watching after that many seconds (1800 by default). Pressing Ctrl-C stops only the printing: the deploy carries on.

A rebuild does not wipe what the application keeps. For applications with a ready-made recipe, the passwords and keys the engine generated and the files people uploaded stay as they were. A project you set up yourself keeps only the storage you declared for it.

A rebuild judges itself on what the site is actually serving afterwards, not merely on whether the process started. So a rebuild that "succeeded" but left a broken page will be marked `partial` and tell you why. See [What the engine checks](monitoring-and-logs.md#what-the-engine-checks).

## Staging

Staging is a linked copy of a live site, for trying changes where visitors cannot see them.

```text
Make a staging copy of this project.
```

You get a second project with its own hostname: `staging.` in front of the live one's, or, for a project on a free `panelalpha.online` name, a new name of its own there. Break it freely. When you are happy:

```text
Push the staging copy live.
```

You can push in either direction between the pair: staging to live to release changes, or live to staging to refresh your test copy with real data.

A project can have **one** staging copy, and a staging copy cannot itself have one. A staging copy is refused while the live project is busy, for example during a deploy.

A copy, staging or clone, keeps the main domain's redirect but gets none of the project's other names: addon domains, subdomains and the main domain's aliases (other than its `www.`) belong to the project that holds them. Their files are copied, and the copy's warnings name the domains and aliases it left out. A name you give the copy is held to the rules an added domain is: it must have at least two labels without its `www.`, and it cannot be inside a domain another project holds. A copy whose MySQL database or user names are already taken on the server is refused before anything is made.

The staging copy runs the live project's PHP version and custom PHP settings. It gets the live project's cron jobs turned off, so nothing runs twice; the copy's warnings name each one, and you add a job again on the staging copy to run it there. It is closed the way the live project is: its site password, IP access rules, a maintenance window still running (with a bypass cookie of its own) and file logins turned off come with it. A push carries none of these: each side keeps its own.

**On a traditional PHP project, the copy gets its own databases.** Every MySQL database the project owns is copied into the staging copy, with new database users, new passwords and the same permissions. The staging copy then serves the copied site, not a placeholder page. A database the project does not own is not copied, and the assistant says so. PostgreSQL databases are copied on every kind of project, under the copy's prefix, with the same users, passwords and permissions. On a container project the copy's files and environment variables are changed to the copied names; on a traditional PHP project, point the copy's settings at them, or it keeps using the live ones ([Databases](databases.md#postgresql)). To leave the databases out:

```text
Make a staging copy of this project without its databases.
```

On a container project, every MySQL database the project owns is copied too, the database the engine made for the app and any other, under the copy's prefix with the users that reach them. The copy uses its own databases, not the live ones: its files and environment variables are changed to the copied names, for its PostgreSQL databases and users too. An environment variable that is a path in the live project's home, such as `/home/shop/project/data`, becomes the same path in the copy's. Each copied user keeps the live user's password, so the settings that sign in still work. That password is still the live one, so anyone who can read the copy's files can also sign in as the live user. Give the live user a new password if that matters. A user that signs in some other way than with a MySQL native password gets a new password instead, and the copy's warnings name it: set a password for it and put that in the copy's settings. The warnings also say when a file could not be changed. A staging copy made before engine 2.5.5 still names the live databases until you change its settings. Its stored data volumes are copied whether or not the databases are: leaving the databases out leaves out only the databases.

A WordPress site on a traditional PHP project is the exception: its copy is pointed at the databases copied for it, so a staging copy or a clone of it without its databases is refused before anything is copied. The engine rewrites the `wp-config.php` of the copied WordPress, in its WordPress directory, a subdirectory included, and the addresses the copy answers on; a copy whose `wp-config.php` it cannot find there is refused, so it never keeps writing to the live database. A WordPress the engine did not install itself is looked for up to three folders below the document root and remembered as the project's WordPress directory. A copy is refused before anything is copied when there is more than one WordPress there, or a `wp-config.php` that no WordPress loads.

**A push replaces the other side's files and databases.** Both are pushed unless you say otherwise. A domain's own PHP settings (`pae domain:php-directives`) are the project's own and are not among the files a push carries: each side keeps its set, so a push neither clears the other side's nor brings its own there. Before it replaces a database, the engine saves a copy of the one it is about to overwrite, and puts it back if the push fails. On a container project the pushed app has to come up: one that keeps restarting, is stopped or still listens on no port after the time a deploy gives it to start, fails the push, and the other side is put back as it was. Once the other side is running the pushed site, the push is done: a leftover copy the engine then fails to remove is reported as a warning on the push, and nothing is put back. The other project keeps its own database users and passwords, so the site there keeps connecting. A database the other side does not have yet is created there, and its users get the permissions the pushed project's users had on it. If the push fails, that database is dropped again and those permissions are taken back.

```text
Push the staging copy live, files only.
Push the staging copy live, databases only.
```

On a traditional PHP project you can also push only some tables, and leave the rest of the other side's database as it is. Ask what differs first:

```text
Which database tables differ between this project and its staging copy? Then
push only those tables.
```

Each table you push is named by its database and its name. After a full database push, the diff can still list tables. On a WordPress site, the push keeps the other side's own site address, so the data there differs from the pushed side by that address.

Container projects have no table push. On a container project, `databases` covers two things. The MySQL database the engine made for the app is pushed on its own, so a databases-only push carries it. The stored data volumes go only together with the files, so a push with both left on carries both. A databases-only push from a container project that has no such database has nothing to carry, and is refused before either app is stopped. The project's deploy settings, such as how it is built and which commit it runs, go with the files: a databases-only push leaves the other side's own. Where the app wrote its database login into its own files, a push with files rewrites it to the other side's own login, as a clone does, so the other side keeps using its own database.

Only the volumes your compose file names are copied. An anonymous volume, such as the data directory a database image declares for itself when the compose file gives that service no volume, or an entry that gives only the path inside the container (`- /var/lib/mysql`), is left out of a staging copy, a clone, a push and a backup, and the result's warnings name each one that held data. Name the volume in your compose file to have it copied.

**A container project's environment variables go with its files.** A staging copy starts with the live project's variables, and a push that includes the files gives the other side the pushed project's variables, so a later rebuild keeps them. A value that names the project's own address or the database the engine made for it is changed to the copy's, both in the stored variables and in the copied `.env` files, so the copy answers as itself from the start. A push that includes the files changes the names of the pushed project's other MySQL databases, its PostgreSQL databases, and their users back to the other side's own, in its files and stored variables, so live keeps using the live databases. It does so only for databases and users the other side has, and only when each user has the same password on both sides. Otherwise the names are left as they are, and the push's warnings say which. A push from a staging copy made before engine 2.5.5 finds no copied names in its files and leaves them as they are. A push does not carry the data of those other MySQL databases.

## Cloning

A clone is an independent copy, with no ongoing link and no later push.

The clone gets a hostname of its own: `clone.` in front of its source's, or, for a project on a free `panelalpha.online` name, a new name of its own there. It never takes the `staging.` address, so a staging copy of the same project can still be made afterwards. Give the clone an address of your own when you make it, and it uses that.

```text
Clone this project.
```

It copies the files, the stored data, the environment variables, the plan limits, the PHP version and the custom PHP settings. The cron jobs come turned off, so nothing runs twice; the clone's warnings name each one, and you add a job again on the clone to run it there. It is closed the way its source is: the site password, IP access rules, a maintenance window still running (with a bypass cookie of its own) and file logins turned off come with it. On a traditional PHP project it also copies the MySQL databases, with new users, new passwords and the same permissions, and the clone serves the copied site. To leave the databases out, say so: "Clone this project without its databases." A WordPress site on a traditional PHP project cannot be cloned without them, as for [staging](#staging).

**It does not copy** addon domains, subdomains, the main domain's aliases, or FTP or SFTP accounts (see [Staging](#staging)). On a container project it copies the MySQL databases as a staging copy does, and the clone's files and environment variables name its own copies ([Staging](#staging)); its stored data volumes come with it unless you ask to leave the databases out. PostgreSQL databases are copied on both kinds of project; a container clone's files and environment variables name its own copies of them too. Use clone as a starting template, not as a backup.

## Suspending

Suspending takes a site offline without deleting anything. The usual reason is non-payment.

```text
Suspend this project.
Unsuspend this project.
```

A suspended project is also skipped by the engine's automatic health checks, because an application stopped deliberately is not a fault to report.

Its FTP and SFTP accounts stop logging in as well, and the sessions already open end. The accounts, their passwords and their keys are kept: after the unsuspend the same logins work again.

To end the file logins of a project without taking its sites offline, for example when its owner leaves, turn them off on their own:

```text
Turn off the FTP and SFTP logins of this project.
Turn them back on.
```

While the project is suspended its file logins stay off, even when they are turned on; the unsuspend brings them back.

A project that is busy is not suspended or unsuspended: the engine refuses with `409` and changes nothing, so ask again once the work has finished. Any project is busy while a restore, a deploy, a rebuild or a database import of it is queued or running, and while a restore into it or a staging copy is still making it. A container project is also busy while a backup is queued or running. Two suspends or unsuspends of one project run one after the other; one that has waited about 20 seconds for the other is refused with `409` too.

While it is suspended, an API or MCP token cannot change it: its files, databases, cron jobs, FTP and SFTP accounts, domains (their PHP version and PHP settings included), deploys and WordPress are refused with `project_suspended` until it is unsuspended. Reading it still works, and so do unsuspending, deleting, changing its limits or settings, backing it up, copying it (a clone, which comes out suspended too, or a template), cancelling a deploy and stopping its containers. ACME challenges for its domains are still written, so its certificates keep renewing. A staging copy of it is refused with `409` and `project_suspended`, as the copy would serve its site; unsuspend it first. A push from a staging copy into it is refused. Your own `pae` commands on the server are not affected.

## Maintenance mode

Maintenance mode closes a project's sites for planned work. nginx-proxy answers `503` with a maintenance page for the project's domains and sets `Retry-After`, while the application's containers keep running. Unlike suspension it does not touch phpMyAdmin or the database. A suspended project shows the suspension page, whether it is in maintenance or not.

A custom HTML page is optional; without one the engine serves its own. Visitors from listed IP addresses or CIDR ranges, and browsers holding the bypass cookie, reach the application instead. The cookie is returned when maintenance is turned on and can be rotated.

```text
Put this project into maintenance mode until tomorrow at 06:00.
Turn off maintenance mode for this project.
```

What you should see: visitors get the maintenance page, and the answer carries the bypass cookie.

A window with an end time (`ends_at`) closes on its own, to the minute, without another call. Projects in maintenance are skipped by the automatic health report, because the proxy's `503` is deliberate and not a fault. A Cloudflare tunnel of the project is sent through nginx-proxy while maintenance is on, so its visitors get the page too.

Maintenance mode needs nginx-proxy in front of the site. With your own webserver at the edge (see [Request flow](request-flow.md#keep-your-webserver-at-the-edge)), a Docker or git project can still go into maintenance, because the internal nginx-proxy routes it; a PHP site is served by your webserver itself and answers `409`. This is not WordPress's own maintenance mode (`wp_maintenance_set`), which WordPress shows from inside the site.

## Protecting

A project can be marked protected. While it is, an assistant or any other tool using a token cannot delete the project, suspend it, stop or restart it, rebuild or redeploy it, change its environment variables, push into it, make another domain its main one, change its main domain's HTTPS ports, or make or rotate a deploy hook. The engine refuses with `project_protected` and nothing runs. Starting it (`up`) is refused too when that would write its run file again from the compose file, so environment variables saved without applying them cannot be applied that way.

Only you can turn protection on or off, on the server, so a tool cannot lift it. The assistant can read the setting but not change it.

A staging copy, a clone or a push from a protected project is still allowed. A container project is paused while its data is copied and then started again exactly as it was: environment variables saved without applying them stay unapplied.

```bash
pae project:settings:set protected on --project=<name>
pae project:settings:unset protected --project=<name>
```

Your own `pae` commands on the server are not affected. Details: [CLI commands](../06-commands/pae-cli.md).

## System projects

A system project is the engine's own application, such as the PanelAlpha panel that `--full-privileges` installs. No token sees it: it is left out of every project list, task list and API access list, and a call that names it, its domains or its tasks is answered exactly as for a project that does not exist. The one exception is the project's own API token, which still reaches it by name, so the application can manage its own domains. Even that token does not find it in a list.

A system project is always protected ([Protecting](#protecting)), and protection cannot be turned off while it is a system project. Its own token may still make another domain its main one and change its main domain's HTTPS ports, which is how the panel moves to a new address. Only you can turn it on or off, on the server.

```bash
pae project:settings:set system on --project=<name>
pae project:settings:unset system --project=<name>
```

`--full-privileges` makes the panel a system project once it is live. An engine update does the same for a panel installed earlier with that flag: a project with a full-privileges API token (scope `all`) that is protected.

An application reads its own project name from `GET /api/tokens/current`, which answers `project` for the token its API access holds and null for any other token.

### Switching the panel's edition

The panel the engine hosts can move to another single-server edition in place, with its data.

```text
Switch the panel on this PanelAlpha Engine to Single Server Pro.
```

What you should see: the switch starts in the background and takes a few minutes. Ask how it went afterwards.

Over the API it is `PUT /system/panel-edition` with `{"edition": "single-server-pro"}`, or the `panel_edition_switch` tool. This is the one change a token may make to the panel's system project, and only the panel's own token or a token with full access may make it. The edition is one of `single-server-community`, `single-server-pro` and `single-server-business`. The image is always `ghcr.io/panelalpha/<edition>` with the tag the panel runs now: no other image can be named, and a Multi Server panel is not switched. The answer is `202` with the run's `run_id`. The same edition, a running engine update or another switch answers `409`.

The switch runs on the server in the background:

1. The panel stops for a few seconds while its data (`/app/data`) is saved under `/opt/panelalpha/backups/panel-edition/<run_id>/`. The last 3 snapshots are kept.
2. The installer deploys the edition as `installer.sh --edition <edition>` would, with the Admin Area on port 8443 for a paid edition. The new panel moves its data across on its first start.
3. The panel must run the new image and answer `200` at its own address. If it does not, the switch puts the saved data back, deploys the previous image again and restores the Admin Area port settings: the result is `rolled_back`.

`GET /system/panel-edition` (the `panel_edition_status` tool) says how the latest switch went: `queued`, `running`, `succeeded`, `failed` or `rolled_back`, `idle` when there has been none, with the images and the reason. It is read from `/opt/panelalpha/log/panel-edition/`, so it answers after the panel was replaced; `installer.log` there holds the installer's output. A paid edition without a licence opens on its licence screen.

## Overlays

An overlay is a piece of HTML, such as a banner, a notice or a script, that the engine's webserver writes into every page a site serves. The application is not changed. There is one global overlay for every project, and each project can have its own.

```text
Put a banner reading "Maintenance tonight at 22:00" at the bottom of every site.
Add a "Staging copy" banner to tshop only.
Do not show the global banner on tshop.
```

- The overlay goes directly before `</body>` by default, or directly before `</head>` (`position: head_end`) for a stylesheet or a script.
- On a project's pages the global overlay comes first, then the project's own. A project can hide the global one.
- Only HTML pages (`text/html`) get it, on the project's addresses on ports 80 and 443. A page without the closing tag is left as it is. Files, JSON and other answers are left as they are, and so are extra ports, redirects and a suspended project's page.
- The webserver asks the application for uncompressed pages, so it can find the tag. It then compresses the page for the visitor.
- An overlay does not change how a Cloudflare tunnel reaches the site. A tunnel goes straight to the application, so its visitors do not see the overlay, unless a site password already routes the tunnel through the engine's webserver.
- The HTML is written as you give it, up to 16 KB. The visitor's browser runs any script in it on the site's own address, so give it only HTML you trust.

The pages change within seconds: the webserver reloads in the background.

## Deleting

```text
Delete this project.
```

**This removes the entire hosting account:** its database records, the MySQL user its phpMyAdmin sign-in created, its configuration and its home directory with every file in it, and its backups. There is no undo. If there is any doubt, take a backup first and ask to keep the backups with the delete (`keep_backups`): they stay for 30 days by default, [Backups of a deleted project](backups.md#backups-of-a-deleted-project). The assistant lists what will be lost and asks you to confirm before it deletes.

A live project that still has a staging copy is not deleted: delete the staging copy first. A project deleted while a command such as `pae project:rebuild --all` is running is skipped by it, not rebuilt. A project is not deleted while another project is being made or filled from it (a copy, a fill, or a restore of one of its backups into a new project): wait for that to finish.

Until the delete has finished, its name cannot be given to a new project: a create, copy or restore under that name is refused, with `409` (the project is being deleted) once the project itself is gone. Send it again once the delete has answered.

## Environment variables

Environment variables are settings your application reads when it starts: a database connection string, an API key, a mode switch.

```text
Set APP_ENV to production on this project.
```

If the assistant cannot change these, those tools have been turned off: [Decide what the assistant may do](../04-connecting-your-ai/your-assistant.md#decide-what-the-assistant-may-do).

The engine stores the value and restarts only the parts of the application that use the changed variable, without a rebuild. Almost every application reads these once at startup, so the restart is what makes the new value take effect. A value the build itself reads still needs a rebuild: ask for one after the change.

A website made only of files (a static site) gets them too: the container serving it loads `.env` from the project folder when it starts, so a rebuild keeps them.

Only the keys you name are changed; the rest are left alone. To see what is set, ask the assistant to list the project's environment variables. Values are hidden in the list.

On a Docker Compose project, a value that would make the compose file mount, read or build from something hosting does not allow is not applied. That is a path on the server outside the project's folder, which a mount source written as `${DATA_DIR:-./data}` would take from the variable. The task fails and names the entry, and the running app is left as it was. The value stays stored, and the next deploy drops that entry from the compose file with a warning.

If your repository commits its own `.env` file, the engine leaves that file exactly as committed. Your environment variables go into a separate file, `.env.panelalpha`, together with a generated value for each of the app's own secrets (such as `JWT_SECRET` or `SESSION_SECRET`) that your `.env.example` names and the committed `.env` leaves out, which each service that loads `.env` loads after it, so your values win. Code that reads `.env` straight from disk does not see them, and neither does a build step that reads `.env` while the site is being built, as Vite and Next.js do. Only the running application's environment has them. If you need a value at build time, either stop committing `.env`, or make the build read the value from the environment rather than from the file.

The `.env`, `.env.default` and `.env.panelalpha` files the engine creates in the project folder are readable only by the project's own user, and so is a project-folder `.env` that an app config's `files` put there. Compose reads them as that user and hands the values to the application. A `.env` it creates in a subfolder, from that folder's `.env.example` or empty because a compose `env_file:` names it, is readable by every user on the account, secrets included, because a Docker image may copy it in and read it as a user other than root. No other project can read either kind, and a symlink to another project's file does not make the engine read it for a project either: detection, inspection and the deploy all refuse a file that a link puts in another project's home. A file that already exists keeps its permissions and is never made more readable, so a subfolder `.env` you made private stays private.

If your application refuses to start because a setting is missing or still has a placeholder value, the engine recognises that specifically and says so: [Reading errors](../02-getting-started/reading-errors.md).

### A secret of the project's own

Every project's application is served from `/app`, the same path on every project on the server. An application that builds a salt, a key or a session name from its own install path therefore builds the same one everywhere. Kirby's content salt and Atheos's session cookie name are two examples.

So the engine gives every project's application `PA_INSTANCE_SECRET`: 64 hexadecimal characters, different for every project and the same on every deploy and rebuild of that project. Use it, or a hash of it, where the application would otherwise use its path. In PHP, read it with `getenv('PA_INSTANCE_SECRET')`. Under Apache it is not in `$_SERVER`.

You cannot set it yourself: names starting with `PA_` belong to the engine. Three kinds of project do not receive it: services from your own Docker Compose file, apps from the general build (`railpack` in the log), and websites made only of files. It changes only if the engine's own key changes.

It belongs to the project, not to its name: a project created under the name of a deleted project gets a value of its own, and so do a staging copy, a clone and a project made from a template, whose application is switched to it. A project restored from a backup is that project coming back: restored under the backed-up project's name, it has the value that project had, so its application can still read what it encrypted. The `SECRET_KEY_BASE` the engine generates for a Rails application behaves the same way. A project created by an earlier engine version keeps the value it has.

### Sending mail through the server

A container project's application is handed the server's own mail relay, so an application that sends mail does not have to be told an address or reach out to a mail provider. Projects built from a recipe (PHP, Node.js, Python, Ruby and the other detected stacks), from the repository's own `Dockerfile` and from your own Docker Compose file receive it; apps from the general build (`railpack` in the log) and websites served as plain files (`static` or `fallback` in the log) do not:

- `PA_SMTP_HOST` is the relay's address: the gateway of the network the server's projects run on, which the server's mail service listens on beside its loopback and which an application reaches from inside the project. It is read from the server when the project is deployed, so it differs between installs. It is not the server's `docker0` address or `host.docker.internal`: each project has its own Docker inside it, whose own bridge usually takes Docker's default first address, so on most servers that address leads back into the project itself.
- `PA_SMTP_PORT` is `25`.

In PHP, read them with `getenv('PA_SMTP_HOST')` and `getenv('PA_SMTP_PORT')`. The connection is plain SMTP: no user name, no password, no TLS. It never leaves the server.

A project deployed from your own Docker Compose file receives both in `.env.panelalpha`, which the engine's app service loads after `.env`, so a value of either name in your own `.env` or in the project's environment variables does not replace it. Names starting with `PA_` belong to the engine here too.

The relay takes up to 100 connections at once and at most 10 from one project's address. It keeps the last 10 for the engine and the panel it hosts, so a site that holds connections open slows only itself. A bounce the relay cannot deliver is dropped at the first queue run after an hour, and any other message frozen in its queue after a day.

The address is only the relay. Whether the message arrives is decided by the outgoing-mail settings: the smarthost or relay configured for the server, and the sender domain's SPF, DKIM and DMARC records. Mail a domain has no records for is refused, bounced or filed as spam by the receiver.

**A project sends mail only from its own domains.** The relay passes a project's message only when both its envelope sender and its `From:` address are at one of the project's own domains: its main domain, an alias or an additional domain, or a subdomain of one of them (`news.shop.example` for `shop.example`). A domain under the server's own sites base domain counts as the project's own. Anything else is refused with `550 Sender domain is not a domain of this project`, and the application sees the refusal at once. The relay changes no address: a message that passes keeps its envelope sender and its `From:`, `Reply-To:` and `Sender:` headers as the application wrote them. A message with more than one `From:` address is refused, and a bounce (an empty envelope sender) passes when its `From:` is the project's own. Three kinds of sender are never a project's, whatever the settings below say:

- A name under `panelalpha.online` or `panelalpha.direct`, zones many unrelated servers share, even when it is the project's own domain.
- The server's own sending name.
- Any domain of a system project, such as the panel the engine hosts, so no site can send as the panel's own notification address.

The engine itself and a system project follow their own rule. A sender at a system project's own domain leaves unchanged when the engine can show the domain is this server's:

- It is below the server's sites base domain or the server's own name.
- A tunnel of the project holds it.
- Its A or AAAA record names one of this server's addresses (checked at most every 10 minutes).

Any other sender of theirs leaves at the server's own sending name. That is the first of these the server has:

1. The sender domain set in the server's mail settings.
2. The name the server's own certificate is issued for.
3. The server's `.panelalpha.direct` name, derived from its address.

A server with none of the three sends as `panelalpha-sender.invalid`, a reserved name no receiver accepts.

The relay learns a project's domains and address as soon as a domain is added, removed or given an alias, and when the project starts, stops, is deleted, suspended or unsuspended; every minute it checks all of them again. A suspended project sends from none of its domains: its mail is refused until it is unsuspended.

**A contact form sends from the project's own address.** Put the visitor's address in `Reply-To:`, not in `From:`: send as `noreply@shop.example` (or any address at the project's domain) with `Reply-To: visitor@example.org`, and a reply still reaches the visitor. A form that sends as the visitor is refused.

**Sending from other domains.** Two project settings widen the rule for one project. They are set over the Engine API (`PUT /projects/{name}/settings/{key}` with `{"value": "..."}`, MCP `project_setting_set`) or with `pae project:settings:set` on the server, and cleared with `DELETE /projects/{name}/settings/{key}` (MCP `project_setting_delete`) or `pae project:settings:unset`. A token limited to projects can read them, and is refused a change with `403 setting_operator_only`. Both are empty by default, which is the rule above.

- `mail.sender_domains_extra`: domain names, separated by commas, the project may also send from, each with its subdomains: `brand.example,shop.example.org`. Each must be a domain name: an IP address, a wildcard (`*.example.com`; subdomains are always included) or a name under `panelalpha.online` or `panelalpha.direct` is refused with `422`, and the list is stored only when every name passes. Setting it again replaces the list.
- `mail.any_sender`: `on` lets the project send from any domain except the three above; `off` returns it to the rule.

A change applies from the next message. The relay reads the list for every message from a file the engine replaces in one step, so nothing restarts and no message in flight is affected.

What the receiver still checks, and the engine does not give it: an SPF record for that sending domain that names this server's address or the relay's, a DKIM signature from this server or its relay, and a reverse DNS name (PTR) on the address the message leaves from. Publish SPF, DKIM and DMARC for every domain a project sends as, as [the mail DNS records](domains-and-ssl.md#mail-from-a-domain) describes, and give the server's own address a PTR that names it; without them the message leaves with a sender that exists and resolves, and a receiver may still refuse it or file it as spam.

A project on traditional PHP hosting receives no environment from the engine, so it cannot read these two: its PHP's own `mail()` (and anything else using `sendmail`) already goes through the same relay from inside the account.

**A failed delivery shows in `GET /system/mail/failures`** (MCP `system_mail_failure_list`). A message the relay took and could not deliver, because the receiver refused it, the address does not route or the relay gave up retrying, is listed there with the time, the relay's message id (the `id=` in its `250 OK` answer to the sender), the sender, the recipient and the error, never the message itself. When the sender was rewritten to the server's own `.panelalpha.direct` name, the bounce goes nowhere on purpose, so this list is the only place the failure shows. It is read from the relay's log in `logs/exim` in the engine directory, which is rotated daily and kept for 30 days.

## Limits

Every project has plan limits: disk, memory, CPU, bandwidth and how many databases, FTP accounts, subdomains and domains it may have.

**The bandwidth limit is reported, not enforced.** The engine measures each project's transfer every hour and shows this month's total against the limit (`bandwidth.usage` against `bandwidth.maximum` in the project's usage). A project that goes past it keeps serving: nothing slows it down, suspends it or sends a warning. If going over should have consequences, the software that sells the plan has to read the usage and act on it.

```text
Show this project's limits. Raise its memory limit to 2048 MB and rebuild.
```

**-1 means unlimited.** Every limit except memory takes `-1` for unlimited, a number of 0 or more or nothing (`null`), which means no limit was set. Any other negative number is refused. The engine stores and answers `-1` as it is: an unlimited project reports `disk.limit_bytes: -1`, and its usage reports `-1` as the maximum. `pae project:limit:get` prints "no limit" for both. An unlimited CPU or disk I/O limit is left out of the project's container settings.

**The rebuild is not optional.** The new limit is written into the running application when it is deployed, so changing the number without rebuilding changes nothing you can see.

**A container project's CPU limit applies at once.** It is put on the running project without a rebuild, and removing it gives the running project every CPU of the server again. When the engine's root broker cannot change the running project, the limit is still saved and applies the next time the project's container is recreated; the answer says so. A limit that was changed before 2.3.0 and never reached the running project is applied by `pae project:cpu-limit:apply --all`; the update runs it.

On a traditional PHP project, the rebuild recreates the site's container when a limit changed. The site does not answer for a few seconds while the new container starts. A rebuild with no change does not restart the site.

**Every project has a memory limit.** It is at least 32 MB, the least a traditional PHP hosting account runs its web server, PHP-FPM and Redis with (below that its site stops answering), and at least 256 MB for a container project, whose account runs its own Docker: measured, that Docker was stopped for lack of memory at 112 MB and barely ran a small static site at 128 MB. No project may have more than the server's RAM less what is kept for the engine, 512 MB by default; on a 4 GB server that is about 3.3 GB. A project created without a limit gets exactly that maximum. How much memory is free at the moment does not matter: a project is not refused because others are using memory, so projects together can be given more than the server has. Ask for the server's current metrics to see the numbers; they are under `memory_budget`.

To keep more for the engine, or for other things the server runs, set `DEPLOY_ENGINE_MEMORY` (in MB) in the engine's environment; that lowers the maximum for every project. `DEPLOY_PROJECT_MEMORY_DEFAULT` gives projects created without a limit a smaller default.

The application gets a little less than the number you set. The project itself needs some memory to keep running, so a 2048 MB limit leaves the application with about 1792 MB. That is expected. A compose file that gives a service more (`mem_limit`, `mem_reservation` or `deploy.resources`) is lowered to that figure. A size set through a variable (`${APP_MEMORY:-8g}`) is lowered only when every value the variable can take from `.env`, `.env.example` or the project's environment variables is larger.

Memory limits are the ones that bite. A build that runs out of memory fails with a message that looks like a code problem but is not: [Reading errors](../02-getting-started/reading-errors.md).

**A build gets the server's build memory, not the whole server.** When `DEPLOY_BUILD_MEMORY` in `.env-core` is left empty, the default, a build gets 8192 MB. Set or not, it never gets more than half the server's RAM, nor the server's RAM less `DEPLOY_ENGINE_MEMORY` (512 MB by default). Setting `DEPLOY_BUILD_MEMORY` fixes the figure for every build on the server, up to that ceiling. Whatever the figure, if memory runs out while a build runs, the build is what the kernel stops first, before the application.

Frontend assets, Java, Rust and PHP dependencies are often built before the application starts, in a separate build container inside the project. That build gets the build memory above, but never more than the project's own memory limit, and only one such build runs on the server at a time. The deploy log states the figure, and where it came from, in a line starting `Build container memory`.

The image a project builds itself, from its `Dockerfile`, its compose file or an automatic build, is built inside the project. It gets the same build memory, but never more than the project's own memory limit. The deploy log states the figure in a line starting `Image build memory`.

If a build runs out of memory, raise the project's memory limit when that is the lower of the two, otherwise raise `DEPLOY_BUILD_MEMORY` (it helps up to that ceiling), or deploy on a server with more RAM.

## Cron jobs

Scheduled commands that belong to the application, such as clearing a cache, sending a digest or running a queue worker.

```text
List the cron jobs on this project.
Create one that runs /usr/bin/php /home/tshop/script.php every hour, on the hour.
```

On a project deployed into its own container (from a repository or an archive), each cron job runs in one of the project's services, so name the service as well:

```text
Every five minutes, run php artisan schedule:run in the app service of this project.
```

The command runs in that service's running container, as that container's own user and in its own working directory, so it sees the application's files and environment. A job never overlaps itself: while a run is still going, the next one is skipped. If the service is not running when a job is due, that run is skipped too. Every run, and every skipped one, is written to `~/.panelalpha/cron/cron.log` in the project's home, together with the command's output. The schedule is in UTC.

On traditional PHP hosting the job runs inside the project's own container, as the project's own user and in its home directory, so it sees the project's files. Its output goes to the same log: every run is appended to `~/.panelalpha/cron/cron.log` in the project's home, with the time it started and the status it exited with. Nothing is mailed there: cron would answer a failing job's output to the bare account name, which the mail server refuses, so the engine turns that mail off and the log is where a job that produced nothing on the site explains itself. Read it in the panel's file manager, in `.panelalpha/cron` in the project's home; it holds both streams of the run. A command never overlaps itself: while a run is still going, the next is skipped and the log says so, and two jobs with the same command count as one here, even on different schedules.

A command can be up to 640 bytes. On traditional PHP hosting, a job written before the engine logged its runs whose command is longer than that keeps running as it did, but its runs are not logged. A container project has no cron jobs until its first deploy has run, and a job asked for before that is refused. The log rolls over at 1 MB.

On traditional PHP hosting, write a `%` in a command as it is: the engine writes it so cron does not read it as a line break.

Describe the schedule in plain words and the assistant will work out the timing for you. If the assistant cannot manage cron jobs, see [Decide what the assistant may do](../04-connecting-your-ai/your-assistant.md#decide-what-the-assistant-may-do).

**This is not a backup schedule.** Backups have their own schedule, set per project. See [Backups](backups.md#scheduled-backups).

## Troubleshooting

**"That name is taken" when creating a project.**
The domain you specified is already in use, or is not allowed. Leave the domain out and let the engine assign a name, then attach your domain afterwards: [Looking after your project](../02-getting-started/looking-after-your-project.md).

**A project name is refused although the project is gone.**
An account, a home folder, a project folder or a container from an earlier create or delete still holds the name, and the refusal names which. `pae project:orphan:list` shows each such name, and `pae project:orphan:delete <name> --force` frees it. It leaves alone anything the engine did not make.

**"Project already has a staging."**
One staging copy per project. Push to the existing pair, or delete the existing staging copy first.

**"Project is busy".**
A staging copy or a push is already running on this project. Wait for it to finish and try again.

**"A copy of it needs its own databases" (`wordpress_copy_needs_databases`).**
You asked for a staging copy or a clone of a WordPress site on a traditional PHP project without its databases. Without them the copy would use the live site's database. Ask again with the databases.

**"There is more than one WordPress below ..." or "... is loaded by no WordPress" (`wordpress_install_unclear`).**
The engine could not tell which WordPress on the traditional PHP project to point at its own database: there are several up to three folders below the document root, or a `wp-config.php` there belongs to none of them. Move each extra WordPress into a project of its own, or remove the `wp-config.php` no site uses, then ask again.

**"The copy of ... holds no wp-config.php of its WordPress".**
The engine points a WordPress copy at the databases copied for it by rewriting that WordPress's `wp-config.php`, which it finds in the project's WordPress directory, a subdirectory included. It found none in the copy, so the copy was stopped rather than left on the live site's database. Check that the copied project's WordPress directory holds `wp-config.php`, then make the copy again.

**I cloned a project and the site cannot reach its database.**
A clone of a container project does not copy MySQL databases. Create the database and user on the clone, then update its environment variables to point at the new one: [Databases](databases.md). A traditional PHP project is copied with its databases, unless you asked for them to be left out. The copy has new database names and passwords, so a site that stores the old ones in its own files needs them updated.

**A push fails with "the copied home holds a symbolic link at its top level".**
The top level of a project's home holds only what the engine puts there, and the engine never puts a link there. A link at that level of the pushed project is refused before anything on the other side is replaced. Remove the named link from `/home/<project>/` on the server, then push again.

**My staging copy or clone starts with an empty database.**
The database kept its data in an anonymous volume, which a copy leaves out; the copy's warnings name it. Give that service a named volume in your compose file (for example `db_data:/var/lib/mysql`). The redeploy starts it on that new, empty volume, so export the data first and import it afterwards. Then make the copy again.

**A push or a delete is refused with "project_protected".**
The project is protected. Turn it off on the server, then ask again: [Protecting](#protecting).

**I changed an environment variable and nothing happened.**
The application reads that value while it is being built, so it needs a rebuild. See [Environment variables](#environment-variables).

**I raised the memory limit and the application still runs out.**
You did not rebuild, or the application needs more than the limit you set. See [Limits](#limits). The application gets a little less than the number you chose. If it is the *build* that runs out, check the deploy log for `Build container memory` or `Image build memory`: they say how much the build was given and why. See [Limits](#limits).

**The assistant says stored secrets cannot be decoded.**
Ask the assistant to list the affected secrets and check the engine's system information. The engine's encryption key, `APP_KEY` in `/opt/panelalpha/shared-hosting/.env-core`, may be invalid or may have changed since the secrets were stored. The project's environment variables, Git token, Cloudflare token, registry login or site password then read as empty, and the next save of the project, a redeploy included, stores them empty. Put the previous `APP_KEY` back before you change or redeploy the project. If you no longer have it, ask the assistant to set each named secret again. The application's database password is the exception: it is kept, and deploys are refused until it can be read, because a new one would lock the application out of its own database.

## More requests to try

**Mode** is the lowest permission mode that allows it: read, modify or full ([Decide what the assistant may do](../04-connecting-your-ai/your-assistant.md#decide-what-the-assistant-may-do)). Examples assume a project named `tshop`.

**What is on this engine**

```text
List the projects on this engine, with their domain names. Then give me the
short summary view of the same thing.
```

Mode: read. Tools: `project_list` (with `per_page`), `project_list_all` (with `with_domain_names`), `project_list_summary`. Check: the three views agree on the set of projects, and the paged one is paged.

**One project in full**

```text
Show everything about project tshop: domain, template, limits, deploy status.
```

Mode: read. Tools: `project_get`. Check: the domain, the template and the deployment status match what `domain_list` and `deploy_log_get` say.

**Change a limit and make it real**

```text
Show tshop's limits. Raise its memory limit to 2048 MB, its FTP accounts to 3
and its databases to 2, then rebuild.
```

Mode: modify. Tools: `project_get`, `project_update`, `project_rebuild`, `task_get`. Check: the new numbers read back from `project_get`, the rebuild completes and a value above the server's maximum is refused.

**Usage against limits**

```text
How close is tshop to its limits this month? Include transfer.
```

Mode: read. Tools: `project_usage`. Check: `bandwidth.usage` against `bandwidth.maximum` (-1 means unlimited, null means no limit was set), and the log disk use is shown.

**Offline and back**

```text
Suspend tshop. Check that the site no longer opens. Then unsuspend it.
```

Mode: modify. Tools: `project_suspend`, `project_unsuspend`, `project_get`. Check: nothing is deleted, the project reads suspended and after the unsuspend the site opens again.

**Site password**

```text
Put the password ShopTest-2026 on tshop. Check that the site asks for it.
Then remove it.
```

Mode: modify to set it, full to remove it. Tools: `project_password_set`, `project_password_unset`. Check: while set, an anonymous request to the site is refused and the page says "This site is password protected." After the removal it opens without a prompt. The password is not repeated in the assistant's answer.

**Only some addresses**

```text
Let only my office, 203.0.113.0/24, open tshop. Then show the rules and remove them.
```

Mode: modify to add a rule, full to remove one. Tools: `ip_access_rule_add`, `ip_access_list`, `ip_access_rule_delete`. Check: from another address the site answers 403, and `ip_access_list` reads `enforced: true`. After the removal it opens for everyone again.

**Banner on every site**

```text
Put a fixed banner reading "Maintenance tonight at 22:00" at the bottom of every site.
Then hide it on tshop and give tshop its own "Staging copy" banner.
```

Mode: modify. Tools: `system_overlay_set`, `project_overlay_set`, `project_overlay_get`. Check: a page of another project shows the maintenance banner directly before `</body>`, a page of tshop shows only its own and `project_overlay_get` reads `show_global: false`. Remove them with `project_overlay_delete` and `system_overlay_delete` (mode: full).

**Settings of a project**

```text
List the settings of tshop, read one, change it, then clear it.
```

Mode: full. Tools: `project_setting_list`, `project_setting_get`, `project_setting_set`, `project_setting_delete`. Check: a secret value comes back redacted, and the list says whether a value is present. Clearing a Cloudflare token while tunnels exist is refused unless forced: [Cloudflare](cloudflare.md#remove-a-hostname-or-the-token).

**Generated login**

```text
What is the admin login for tshop?
```

Mode: modify (held back in `readonly`). Tools: `app_credentials_get`. Check: the answer has the sign-in address, the username and the password or says the application declares none. In `readonly` mode the tool is not offered.

**Environment variables without a rebuild**

```text
Show the environment variables of tshop, then set APP_DEBUG to false.
```

Mode: modify. Tools: `env_var_list`, `env_var_set`, `task_get`. Check: the list hides the values, the change finishes as a task without a rebuild, and the new value reads back. The same request on a traditional PHP project is refused.

**Clone**

```text
Clone tshop as tshopcopy. List what was not copied.
```

Mode: modify. Tools: `project_clone`, `project_get`, `domain_list`, `mysql_database_list`, `ftp_account_list`. Check: the copy has the same limits and files, a staging-style domain (a new `panelalpha.online` name when the source has one), and no subdomains or FTP or SFTP accounts. A traditional PHP project's databases are copied under the new prefix with new users; a container project's are not.

**Staging and back**

```text
Make a staging copy of tshop called tshopstage. When it is ready, push staging
live. Later, push live back to staging.
```

Mode: modify. Tools: `project_staging`, `project_get` (until the staging copy is completed), `project_push` with `target`, `project_get` (until the push is completed). Check: the pair is linked, a second staging copy of the same project is refused, and a push while another runs is answered "busy".

**Staging and push with databases**

```text
On the traditional PHP project tphpsite, make a staging copy called tphpstage
with its databases. Then push only the files from live to staging, and then
only the databases.
```

Mode: modify. Tools: `project_staging` with `copy_databases`, `mysql_database_list`, `project_push` with `files` and `databases`. Check: the copy lists databases under its own prefix, the pushed side keeps its own database users, and a push with both `files` and `databases` off is refused as "nothing to push".

**Push only some tables**

```text
On tphpsite, list the database tables that differ from tphpstage, then push
only the changed tables to staging.
```

Mode: read for the first part, modify for the push. Tools: `project_push_diff`, `project_push` with `tables`. Check: the list names the differing tables, each one sent to `project_push` with its `database` and `name`, only those are replaced and a container project is refused. After a full database push on a WordPress site the diff may still list tables, because the other side keeps its own site address.

**A protected project**

```text
Delete tshop. Then turn protection on tshop off.
```

Mode: full. Tools: `project_delete`, `project_setting_set`. Check: with `pae project:settings:set protected on --project=tshop` run on the server first, the delete, a rebuild or a stop sent by the assistant is refused as `project_protected`, and the assistant cannot turn protection off.

**Name checks**

```text
Create a project called x with no repository.
```

Mode: modify. Tools: `project_verify_name`, `project_create`. Check: a too-short name is refused with the rule (3 to 15 lowercase letters and digits, starting with a letter), and nothing is created.

**Cron jobs**

```text
On the traditional PHP project tphpsite, list the cron jobs, add one that runs
/usr/bin/php /home/tphpsite/cron.php every hour on the hour, change it to every
30 minutes, then delete it.
```

Mode: full. Tools: `cron_job_list`, `cron_job_create`, `cron_job_update`, `cron_job_delete`. Check: the job is addressed by its `hash`, and the schedule reads back as asked.

**Cron jobs in a container project**

```text
On the container project tshop, add a cron job that runs date every minute in
its app service, show me what it wrote after two minutes, then delete it.
```

Mode: full. Tools: `container_list`, `cron_job_create`, `cron_job_list`, `file_download`, `cron_job_delete`. Check: the job lists with `service: app`, `~/.panelalpha/cron/cron.log` in the project's home shows a `start` and an `exit 0` line for it, and a job without a service is refused with the reason.

**Create from an archive address**

```text
Create a project called tarch from the archive at https://github.com/FreshRSS/FreshRSS/archive/refs/heads/edge.zip. Follow the deploy and open the site.
```

Mode: modify. Tools: `project_create` with an archive source and `url`, `task_get`. Check: the project is created as a container project, the deploy completes and the site answers.

**Create from a published image**

```text
Create a project called timg that runs ghcr.io/nginxinc/nginx-unprivileged:stable-alpine. Follow the deploy and open the site.
```

Mode: modify. Tools: `project_create` with an image source, `task_get`. Check: the deploy completes without a build, the site answers with the nginx welcome page, and the project's source shows the image and port 8080. An image that does not exist is refused before anything is created.

**Create from git over SSH with a deploy key**

```text
Create a project called tapp from git@git.example.com:team/app.git. Make a deploy
key first and show me the public half. I will add it to the repository, then you
create the project.
```

Mode: modify. Tools: `vault_deploy_key_create`, `project_create` with a git source and a deploy key. Check: the assistant shows only the public key and waits for you, the private half is never printed and an SSH address without a deploy key is refused with the reason. Skip when you have no repository that takes a deploy key.

**Upload an archive first**

```text
Upload the archive https://github.com/FreshRSS/FreshRSS/archive/refs/heads/edge.zip
to the engine without creating a project yet. Show me when the upload expires,
then delete it.
```

Mode: modify for the upload, full for the delete. Tools: `upload_create`, `upload_get`, `upload_delete`. Check: the upload reads back with its file name and an expiry about 24 hours away, and after the delete `upload_get` finds nothing.

**Copy a project in one request**

```text
Create tcopy as a copy of tshop, without its databases.
```

Mode: modify. Tools: `project_create` with a project source, `task_get`. Check: the copy runs in the background and finishes as a task, and the copy has the files and limits of tshop.

**WordPress in one request**

```text
Create a WordPress site called tblog on traditional PHP hosting, titled "Test
blog", with administrator you@example.com. Choose a strong password for the
administrator and tell me it once.
```

Mode: modify. Tools: `project_create` with a WordPress source, `task_get`. Check: the site opens and the administrator can sign in with that password.

**Give an empty project its code**

```text
Create an empty project called tempty. Then use the archive at
https://github.com/FreshRSS/FreshRSS/archive/refs/heads/edge.zip as its source.
```

Mode: modify. Tools: `project_create`, `project_source_set`, `task_get`. Check: the empty project is a container project and the archive is deployed into it.

**Fill an empty project with a copy of a template**

```text
Create an empty project called tfill on traditional PHP hosting. Then fill it
with a copy of tshop.
```

Mode: modify. Tools: `project_create`, `project_source_set` with a project source, `task_get`. Check: the copy finishes as a task, tfill shows tshop's site on its own domain, its databases are named with tfill's prefix, and a second fill of tfill is refused because it is no longer empty.

**A cron job in a service, refused before the first deploy**

```text
On the empty container project tempty, add a cron job that runs date every minute.
```

Mode: modify. Tools: `cron_job_create`. Check: the job is refused, with the reason that the project has not been deployed yet.

**Staging and delete order**

```text
Make a staging copy of tshop. Then try to delete tshop.
```

Mode: full. Tools: `project_staging`, `project_delete`. Check: the delete of the live project is refused and says to delete the staging copy first; deleting the staging copy and then tshop works.

**Delete**

```text
Delete the project tshopcopy and everything in it.
```

Mode: full. Tools: `project_delete`, `project_list`. Check: the assistant states that there is no undo and asks first. The project is gone from the list and its address no longer answers.

## From the server

Most of this is available as a `pae` command: [CLI commands](../06-commands/pae-cli.md).
