# What the error means

When a deploy fails, the engine tries to turn the wall of build output into one plain sentence. This page lists those sentences and what to do about each.

Start with your assistant. It reads the same log, matches the same causes and can usually apply the fix:

```text
That deploy failed. Read the deploy log and tell me what went wrong, then fix
what you can.
```

If PanelAlpha already knows the fix for this failure, the deploy log ends with `Known problem:`, why it happened and how to fix it. Your assistant sees it too. See [What it gives you](what-is-collected.md#what-it-gives-you).

## Codes and hints

Every failure, warning and refusal also carries a short, stable **code**, such as `host_disk_low`, and a list of **hints**: what to do next. Your assistant reads both and can act on them. On the server, `pae project:deploy:log <project>` and `pae project:create` print each sentence followed by the commands that act on it. The sentence can change between releases. The code does not, so quote the code when you ask for help.

Come back here when you want to look up the sentence yourself. If none of the rows below match, the log usually says `A build step failed (exit code N)`. That means the engine did not recognise the cause, not that there is no cause. The command that failed is in the log just above it. This page is the common wording, not every sentence the engine can produce.

## Wrong version of something

| The message | What it means | What to do |
|---|---|---|
| This project needs PHP x, but it was built with PHP y | Your `composer.json` asks for a PHP version the engine did not pick. | Check what version your project really needs and make `composer.json` say so clearly. |
| This project needs Node … | Your `engines.node` does not match the Node version used. | Same idea: set `engines.node` or add a `.nvmrc`. |
| This project needs Go x, but it was built with Go y | Your `go.mod` asks for a newer Go than the build used. In a Dockerfile or compose deploy the build's Go comes from your own Dockerfile's `FROM golang:` line, not from the engine. | Raise that `FROM golang:` line to a Go release that satisfies `go.mod`, then deploy again: the official Go images set `GOTOOLCHAIN=local`, so they never fetch a newer toolchain themselves. The engine's own generated Go build takes the version from the `go` directive, so there keep `go.mod` at a version the engine offers. |
| This project needs the PHP extension … | Your application needs a PHP extension the engine did not install. | Ask your assistant. If the extension is a common one, this is worth reporting as a bug. |
| This project has to be compiled for Java … | The project asks for a newer Java than the image the engine builds with. | Lower the Java release in the project, or report it if that release is the one you have to use. |

## Dependencies will not install

| The message | What it means | What to do |
|---|---|---|
| This project's Composer dependencies cannot all be installed together | Two packages need incompatible versions of a third. | Resolve it in your repository. It would fail on your own machine too. |
| The project's dependencies conflict with each other | The same thing for npm or yarn. | Fix the versions in `package.json`, then commit the updated lockfile. |
| A required package was missing when the app started | The install did not finish, but the start was attempted anyway. | Read the install section of the log. The real error is further up. |
| Bun lockfile / frozen lockfile | Your `bun.lock` no longer matches `package.json`. | Run bun locally, commit the updated lockfile. |

## Out of resources

| The message | What it means | What to do |
|---|---|---|
| The build ran out of disk space because the server's disk is full | The server's disk filled up while the build ran. A project over its own disk limit is stopped with the message below instead. | Free disk on the server; `pae system:image:prune` removes base images no project has used recently. Then deploy again. |
| Deploy refused before it started: the engine host has … free | The server itself is nearly full (below `DEPLOY_HOST_MIN_FREE`, 3G by default). Nothing was built. | Free disk on the server; `pae system:image:prune` removes base images no project has used recently. Then deploy again. |
| The deploy was stopped because the engine host has … free / the project uses … over its disk limit | Disk ran out while the deploy was downloading or building: the server fell below `DEPLOY_HOST_MIN_FREE`, or the project passed its disk limit. The project's unused Docker storage was cleared afterwards. | Free disk on the server, or raise the project's disk limit, then deploy again. |
| The build ran out of memory | The build needed more than it is given: the project's memory limit or the server's build memory (`DEPLOY_BUILD_MEMORY`; by default 8 GB, or half the server's RAM when that is less), whichever is lower. Common with large JavaScript builds. | The message ends with the figure the build had ("This build had 4096 MB"), as does the `Image build memory` line in the deploy log. Raise the memory limit if that is the lower one; otherwise the server operator can raise `DEPLOY_BUILD_MEMORY`. |
| The build ran out of memory in the engine's build container | The build ran on the server, outside the project, and needed more than the server gives one build (`DEPLOY_BUILD_MEMORY`; by default 8 GB, or half the server's RAM when that is less). | Raising the project's memory limit does not help. The server operator can raise `DEPLOY_BUILD_MEMORY`. |
| The server ran out of memory while this project was building | The whole server ran out of memory while the build was still within its own limit, and the kernel stopped the build first, as it does with every build. The memory was in use by the server's other projects and builds. | Neither the project's memory limit nor `DEPLOY_BUILD_MEMORY` helps. Deploy again when the server is less busy; if it keeps happening, give the server more memory or move projects off it. |
| The Java build ran out of heap / The Node build ran out of heap | The compiler or Node was given less heap than this project needs. That cap is inside the engine, not the project's plan. | Raising the project's memory limit does not fix this. Deploy again after an engine update, or report it: [Tell PanelAlpha the engine got it wrong](what-happens.md#step-5-tell-panelalpha-the-engine-got-it-wrong). |
| The Node build in the project's image ran out of heap | A `RUN` step of the project's own image build (its `Dockerfile`, or a compose `build:`) needed more JavaScript heap than it had: the `--max-old-space-size` the build sets, or Node's default of about 4 GB when it sets none. The engine does not size this heap, and the image build is held to the project's memory limit. | Give the build step a larger heap, e.g. `RUN NODE_OPTIONS=--max-old-space-size=6144 npm run build`, below the project's memory limit; raise the limit if the heap does not fit it. Or make the build need less (skip type checking in the image build, split the bundle). |
| Docker Hub temporarily refused further downloads | A public download rate limit, not your fault. | Wait a few minutes and deploy again. To raise the limit for good, give the engine a Docker Hub login: `pae docker-hub:login`. |
| A base image this project asks for could not be downloaded | Your `Dockerfile` names an image that does not exist or is private. | Check the image name and tag in your `Dockerfile`. |
| The image name "*name*" is not valid: Docker image names must be lowercase | The compose file or `Dockerfile` spells an image with capitals, such as `Owner/app:1`. Docker reads `Owner` as the address of a registry and fails to find it. | Use the lowercase name the message gives. |

## The server, not the project

The deploy is refused before it starts, with a message that begins like this:

```text
The sysbox runtime is not running on the engine host
```

The runtime the engine starts projects with is stopped, so no project can start or build. A project that lost its connection to it says the same, with "function not implemented" in its log. Restart the runtime as `root` on the VPS, then deploy again:

```bash
systemctl restart sysbox
```

In the second case, recreate the project's container instead:

```bash
pae project:dind:recover --project=<name> --recreate
```

A third sentence there, "The account container could not start: sysbox-fs failed to set up its FUSE mount for it", is the same kind of host problem: the container runtime's FUSE helper (`fusermount3`) is confined by an AppArmor profile that does not allow the mount sysbox-fs makes under `/var/lib/sysboxfs`. Ubuntu 25.10 and later ship that profile. The engine's sysbox installer allows the path; run it again as `root` on the VPS, then deploy again:

```bash
bash /opt/panelalpha/shared-hosting/scripts/install-sysbox.sh
```

If the deploy still fails the same way, `dmesg | grep fusermount3` shows the denial (`apparmor="DENIED" ... failed mntpnt match`), and the sentence is not this cause: [tell PanelAlpha](what-happens.md#step-5-tell-panelalpha-the-engine-got-it-wrong).

## The repository

| The message | What it means | What to do |
|---|---|---|
| The repository could not be read | The engine could not access the repository. | Check the URL. If it is private, supply an access token. |
| The repository was not found | Wrong address, or private with no access. | Paste the URL into a browser in a private window. If you cannot see it, neither can the engine. |
| The repository's submodules could not be fetched | A submodule is private, no longer exists at the commit the repository records, or sits on a host the git token does not cover. The reason from git follows the sentence. | Give the engine a token that can read the submodule; a private submodule addressed over SSH on another host needs a deploy key. If the application does not need it, name the ones it does under `git: {submodules: [...]}` in `.panelalpha/panelalpha.yaml`: [Connecting with Git](../05-capabilities/connecting-with-git.md#troubleshooting). |
| The repository is refused with `host_refused` | The address leads to the engine's own machine or a private network, which the engine does not fetch from, or the host name does not resolve, so the engine cannot check it. | Check the spelling, or use a repository on a public address: [Connecting with Git](../05-capabilities/connecting-with-git.md#troubleshooting). |
| The repository is refused with `git_remote_private` | The git server has only private network addresses. The project's git runs in its own container, which reaches public addresses only. | Use a repository on a public address: [Connecting with Git](../05-capabilities/connecting-with-git.md#troubleshooting). |

## The application refuses to start

| The message | What it means | What to do |
|---|---|---|
| The image built from the repository's Dockerfile has no start command | Neither the stage your `Dockerfile` builds nor its base image sets `CMD` or `ENTRYPOINT`, so Docker has nothing to run. A `Dockerfile` that ends in `FROM scratch` usually only collects binaries or files for `docker build --output`; it is not a service. | Add a `CMD` (or `ENTRYPOINT`) that starts your web server on its port. If the repository is a command-line tool or a library, it is not something to deploy as a website. |
| The application refused to start because one of its settings is missing or still has a placeholder value | Your app needs an environment variable that is missing or still says something like `changeme`. | Set the real value: [Environment variables](../05-capabilities/projects.md#environment-variables). On a container project the assistant can apply it in place; a value the build reads needs a rebuild. |
| The service … did not start (…) … Its health check said: … | A service the application depends on, often a database, never became healthy. The quote is the answer its own health check gave. | Read the quote: a refused login or a timeout points at the password or at a service that needs longer to start. The full output is in the deploy log. |
| The application could not sign in to its database | The application's password and the database's password no longer match. | The password is stored inside the database from when it was first created, so changing the setting does not change it. Either set the setting back to the original password, or delete the database's stored data and let it be recreated. |
| The app runs in production without RAILS_MASTER_KEY, the key Rails decrypts its credentials with | A Rails app in production needs that key to decrypt `config/credentials.yml.enc`. Rails' own wording for it is "Missing encryption key to decrypt file with. Ask the team for your master key …". Nothing in the project's environment provides it: the engine generates only `SECRET_KEY_BASE`, which does not decrypt credentials. | Set `RAILS_MASTER_KEY` under the application's environment variables to the value in `config/master.key`, the file Rails writes beside `config/credentials.yml.enc`. Git ignores that file, so a fresh clone carries no copy of it. Without that file, run `bin/rails credentials:edit` in a copy of the project and use the `config/master.key` it writes. [Environment variables](../05-capabilities/projects.md#environment-variables). |
| The app could not reach its database: it asks for host … | The host name your app uses for its database is not a service this project has. Often a host name from the repository's own `.env.example`, meant for its own compose file. | Point the app's database settings (`DB_HOST`, `DATABASE_URL`) at a database the project has, or add a service with that name to the compose file: [Databases](../05-capabilities/databases.md). |
| The app could not read a database address | Your Procfile's `release:` line runs a migration or another task that needs a database, and the address the app was given is blank or not a full URL. A Rust app's `url` crate reports that as `RelativeUrlWithoutBase`. | Set `DATABASE_URL` under the application's environment variables to a full address. A Postgres one written as `postgres://user:password@localhost/dbname` makes the engine start a Postgres beside the app. [Databases](../05-capabilities/databases.md) |
| The app was given no database address | Your Procfile's `release:` line runs a migration or another task that needs a database, and the app has no `DATABASE_URL` (or no host in its database settings). Its database client then looks for a Postgres or MySQL socket inside the app's own container, where none runs: `connection to server on socket "/var/run/postgresql/.s.PGSQL.5432" failed`. | Set `DATABASE_URL` under the application's environment variables, to a database you already run or to `postgres://user:password@localhost/dbname` (`mysql://…` for MySQL), which makes the engine start that database beside the app and point the app at it. [Databases](../05-capabilities/databases.md) |
| The app's image does not contain the gems its lockfile requires | Your Procfile's `release:` line runs `bundle exec`, and Bundler found the `Gemfile.lock` but none of the gems it names. The image is built from your Dockerfile, and one that sets `BUNDLE_PATH` without running `bundle install` (a buildpack-era Dockerfile) ships the lockfile alone. | Add `bundle install` to the Dockerfile, or point `BUNDLE_PATH` at a bundle the image really contains, and deploy again. |
| The project's release task exited with code N | Your Procfile's `release:` line (migrations, a build step, a seeding task) failed and the message quotes the first line the app printed. The engine's own `The Procfile release process exited with code N` line says only that it failed, so the app's line follows it. | Fix what the quoted line reports; the whole output is under it in the deploy log. |

## Build tooling

| The message | What it means | What to do |
|---|---|---|
| The build needs the git binary | Usually a Git hook installer such as husky. Those cannot run during a hosting build. | Make the `prepare` script in your `package.json` tolerate not having Git. |
| A package.json "prepare" script failed | The same cause. | The same fix. |
| The project has no "build" script in package.json | The engine expected a build step and there is none. | Add a `build` script, or check whether this project needs one at all. |
| No runnable program was found in this Go repository | The engine could not find a program to start. | Make sure your `main` package is where the engine will look. |
| This project embeds files that have to be produced by an earlier build step | Your build expects files another build step was supposed to generate first. | Commit the generated files, or add a Dockerfile that does both stages. |
| A dependency has to be compiled … needs development headers / no C or C++ compiler / no Python or C toolchain | A native library has to be built during install, and the build image does not have the tools for it. | Prefer a release that ships a prebuilt binary. A project that builds its own Dockerfile (Dockerfile and Compose projects) adds the tools to it, for example `RUN apt-get update && apt-get install -y --no-install-recommends python3 make g++` (`apk add --no-cache python3 make g++` on Alpine). If the repository is fine and the engine mishandled it, report it. |
| The build step "…" printed nothing for … and was stopped | That step went silent, usually on a download or network call, and the engine stopped it. | Deploy again. If it stalls at the same point, that step is the problem. |

## Nothing matched

| The message | What to do |
|---|---|
| A build step failed (exit code N) | The engine did not recognise this one. Read the log around that point. The failing command is right there. Then ask your assistant. |
| Failed to build app: … | The build failed: an install or a compile step, before anything ran. The rest of the sentence is one of the causes above. |
| Failed to start app: … | The app was built but did not start. The rest of the sentence is one of the causes above. |

## The site is up but the page is wrong

If your deploy **succeeded** and the page is still wrong (a placeholder, a directory listing, someone else's welcome page, a PHP error), that is not a build failure and it will never appear here. The build worked.

The "Project not configured" page is the engine's own placeholder for a repository it could not recognise. It answers 404 on every address, so the project counts as not healthy and the deploy does not report plain success. An app's own error page served with a 200 counts as not serving, too. A project of the general build (Railpack) shows the placeholder after a rebuild that did not ask for Railpack again: [How detection works](../07-supported-projects/how-detection-works.md).

The engine has a separate check for exactly that, and it can usually name what is being served instead: [What the engine checks](../05-capabilities/monitoring-and-logs.md#what-the-engine-checks).

## If you think the engine is wrong

Not every failure is your repository. If your project is fine and the engine mishandled it, report it: [Tell PanelAlpha the engine got it wrong](what-happens.md#step-5-tell-panelalpha-the-engine-got-it-wrong).

## From the server

Reading the deploy log: [CLI commands](../06-commands/pae-cli.md#projects-and-deploys).
