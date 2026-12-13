# Configure the engine

`pae configure` on your VPS walks through the engine's own settings: the address assistants use, which projects may call the engine's own API, what those assistants are allowed to do, tokens for your own software, how many jobs run at once, the Docker Hub login image downloads go out under, which base images are kept ready, the memory the site database keeps for caches, the firewall's web interface, and what the engine reports about itself. You pick one area, change it and come back for the next.

```bash
pae configure
```

What you should see: a menu. The arrow keys move, Enter opens the line you are on. The line under the box says what that choice changes.

<img src="../assets/pae-configure.png" alt="pae configure on your VPS: arrow keys to choose an area, Enter to start" style="max-width: 100%; height: auto; margin-top: 1.5em; margin-bottom: 1.5em;">

When you leave, the wizard prints what it wrote. If you changed nothing, it says so.

## What each choice does

- **Address and certificate.** The address an assistant is told to connect to, including `https://` and the port, and the certificate on that name. The certificate has to cover the name in the address, or the assistant refuses the connection. Asking for a certificate takes the engine's own address down for a moment. **New project tunnel** sets how a project created without a tunnel is published. `panelalpha` is the default: under your base domain if you have set one, otherwise under a free `panelalpha.online` name. `none` publishes it under the engine's own name and registers nothing with PanelAlpha Online. A tunnel named in a request always wins.
- **Engine API access.** Which projects may call this engine's API, for an application that manages the engine itself. Allowing a project makes a token for it, with a scope of that project only, a list of projects, or all: full privileges, everything you can do as the operator. You can add assistant tools to the token, replace a token, or take the access away. Only container projects can be allowed. The commands for the same work: [Engine API for projects](../06-commands/pae-cli.md#engine-api-for-projects).
- **MCP tokens.** Connect an assistant, decide which commands every assistant is offered or give one assistant fewer of those. A token can only receive commands the engine is offering to everyone.
- **API tokens.** A token for software you run yourself, not for an assistant. You can limit which parts of the engine that token may call, or revoke it.
- **Queue.** How many deploys, backups or staging copies run at the same time. They share one queue. The wizard asks for a number from 1 to 32 and applies it.
- **Backups.** How hard a backup or a restore may push on this server: the CPU priority (`nice`, 0 to 19) and the disk priority (`ionice` best-effort or idle) its archive commands run at. Both are off by default, so an archive competes with every live site; raise them on a busy server: [Backups](../05-capabilities/backups.md#backups-and-the-live-sites-on-the-same-server).
- **Docker Hub.** The Docker Hub account every image download on this server goes out under. Without one, all projects share one anonymous limit for your server's address, and busy servers hit it: deploys then fail with "Docker Hub temporarily refused further downloads". Use a Docker Hub access token with the **Public Repo Read-only** scope. The wizard checks the token with Docker Hub, and warns you if it can read private repositories, because every project on this server could then download them.
- **Prewarmed images.** Which base images the server keeps ready before any project asks for them, and how much disk that may use. By default it keeps none. The first deploy that needs an image builds or downloads it, later deploys reuse it, and the server deletes it again after a few days without use. A later deploy still downloads a newer release of the same version, such as a Node.js security release, when one is out. Pick the images your projects use when you want their first deploy to skip that wait: a PHP version costs about 1 GB, and the server downloads PanelAlpha's published copy instead of compiling it for several minutes (`DEPLOY_BASE_IMAGE_REGISTRY`, `none` to always compile). The **budget** is the most disk one prewarm run may spend (6G by default, `none` for no limit), and the **reserve** is the free disk it always leaves (10G by default). Changes apply at the next weekly prewarm, or straight away with `pae system:image:prewarm`. To keep an image of your own ready for every project, see [Your own base images](../05-capabilities/base-images.md).
- **Site database.** How much memory the database for hosted PHP sites keeps for its caches: the InnoDB buffer pool (32M by default), the MyISAM key buffer (8M) and the Aria page cache (8M). Raise them when hosted sites have large databases. A size is written like `64M` or `1G`. Saving one restarts that database, so sites lose it for a few seconds; the wizard asks first. The engine's own containers have separate memory caps: [Memory the engine keeps for itself](install.md#memory-the-engine-keeps-for-itself).
- **PostgreSQL.** Whether projects can have PostgreSQL databases. Off by default. Turning it on starts the shared PostgreSQL server (about 16 MB of memory while idle) and opens the PostgreSQL API and assistant tools; while it is off they are refused. Turning it off is refused while a project still has a PostgreSQL database or user, and keeps the server's data. [Databases](../05-capabilities/databases.md#postgresql).
- **App recipes.** Whether the engine downloads its app recipes, and from which Git repository and branch: on, from [panelalpha-engine-recipes](https://github.com/panelalpha/panelalpha-engine-recipes) `master`, by default. Turning it off stops using the downloaded recipes at once; your own stay: [App recipes](../07-supported-projects/app-recipes.md).
- **Telemetry.** Whether reports leave this server, how much a report carries and whether bug reports are allowed. Recording a deploy on the server itself carries on either way: [Telemetry](what-is-collected.md).

**Nothing more** closes the menu.

To open one area without the menu, name it:

```bash
pae configure mcp-tokens
```

The names are `address`, `api-access`, `mcp-tokens`, `api-tokens`, `queue`, `backups`, `docker-hub`, `prewarm`, `sites-db`, `pgsql`, `recipes` and `telemetry`. Add `--dry-run` to see what would be written and write nothing.

The wizard needs the terminal you have over SSH. It will not run from a script.

## Offer the assistant fewer commands

A new install offers every command. Untick the ones you do not use and the assistant is offered a shorter list.

```bash
pae configure mcp-tokens
```

Choose **Global scope**. **Groups** ticks whole areas on and off. **Commands** lists one area and lets you untick single commands. **Ceiling** is how far a ticked command may go: look only, change but not delete or everything including deletion. The hint under the menu counts how many commands would be offered.

Nothing there is written until you pick **Review and save** and say yes. An assistant that is already connected keeps the list it was given when it connected. Reconnect it to see the change.

To give one assistant less than the others, choose **Tokens** on the same menu, pick that assistant and untick. This can only take commands away. It cannot offer a command you turned off for everyone. `pae mcp:token:list` shows the result in its **Commands** column.

The same limits, written out as settings: [Decide what the assistant may do](../04-connecting-your-ai/your-assistant.md#decide-what-the-assistant-may-do).

## Troubleshooting

**It says the wizard needs a terminal.**
Run `pae configure` in the SSH session on the VPS. A script cannot answer the menu.

**I saved new limits and the assistant still does the old things.**
Reconnect it. It keeps the command list from when it connected.

**I asked for a certificate and could not reach the engine for a moment.**
That is the request. The engine's own address on port 2011 stops briefly while the certificate is fetched, then comes back.

## More requests to try

**Mode** is the lowest permission mode that allows it: read, modify or full ([Decide what the assistant may do](../04-connecting-your-ai/your-assistant.md#decide-what-the-assistant-may-do)).

**What this engine is**

```text
Tell me about this engine: version, webserver, address and what it runs on.
```

Mode: read. Tools: `system_info`. Check: the version matches `pae system:version` on the server, and the webserver is nginx-proxy.

## From the server

The same areas as single commands: [CLI commands](../06-commands/pae-cli.md#configuring-the-engine).

## From the API

A panel or a script can read every area, and change most of them. A token limited to some projects is refused all of them.

| Area | Read | Change |
|---|---|---|
| Address and certificate | `GET /system/engine-address` | `PUT /system/engine-address`: `cert_domain`, `cert_email`, `default_tunnel`. Requesting the certificate is `PUT /system/engine-certificate`. The address itself is not a setting: the engine is bound to it, and the API refuses `url`. |
| Engine API access | `GET /system/api-access` | `PUT`, `POST …/rotate` and `DELETE /system/api-access/{project}` |
| MCP tokens | `GET /mcp-tokens`, `GET /mcp-tokens/commands`, `GET /system/mcp-scope` | `PUT /system/mcp-scope`: `permission_mode`, `commands`. `POST /mcp-tokens` (with `expires_in`, `projects`, `commands`), `PUT /mcp-tokens/{id}/commands`, `/projects` and `/revoke`, `DELETE /mcp-tokens/{id}` |
| API tokens | `GET /api-tokens`, `GET /api-tokens/operations`, `GET /api-tokens/openapi` (this API's OpenAPI document) | `POST /api-tokens` (with `expires_in`, `routes`, `projects`), `PUT /api-tokens/{id}/routes` and `/revoke`, `DELETE /api-tokens/{id}`. These are not MCP tools. |
| Prewarmed images | `GET /system/prewarm` | `PUT /system/prewarm`: `images`, `budget`, `reserve` |
| Site database | `GET /system/sites-db` | `PUT /system/sites-db`: `innodb_buffer_pool_size`, `key_buffer_size`, `aria_pagecache_buffer_size`. The database restarts, as from the wizard. |
| App recipes | `GET /system/recipes` | `PUT /system/recipes`: `download`, `source`, `branch` |
| Telemetry | `GET /system/telemetry` | `PUT /system/telemetry`: `sending`, `tier`, `source_bundle`, `bug_reports` |

A token you mint or change over the API stays within the token that makes the call, so you can hand out a token with a lower scope than yours and nothing more:

- It gets only what your token has: MCP only if your token has MCP, only the operations, MCP commands and projects your token is limited to, and an expiry no later than your token's. Asking for MCP your token lacks is refused with 403. Asking for more of the rest is refused with 422, naming the field.
- Your token sees, changes, revokes and deletes only the tokens that stay within it, itself included. Any other token is refused with 403 and left out of the list.
- Your token can narrow itself but never widen itself.
- `routes` names at least one operation. An empty list is refused with 422. Leave it out or send `null` for every operation your token has, or revoke the token to stop it.
- A token limited by `routes` that also has MCP is held to the same operations there: it lists and calls only the tools of the operations it names.
- A token scoped to some projects is refused on these routes altogether.
- Revoking a token does not revoke the tokens it minted; revoke those too.

What the API and the wizard change is kept in the engine database, and it wins over the same key in `.env-core`. Each value in a read says where it came from: `setting` for the database, `env` for `.env-core`, `default` for the engine's own. Sending `null` for a field removes it from the database, so `.env-core` or the default applies again. A change applies on the engine's next request; a deploy already running in the queue keeps what it started with. Secrets are never read back.

The site database's cache sizes are read by compose, outside the engine, so they stay in the engine's `.env`. The API writes them through the engine's root helper, which accepts those three keys in that file and nothing else, and never writes `.env-core`.

A token limited to part of the API cannot widen another token's commands. The token routes and `/system/mcp-scope` are for a panel and are not assistant tools.
