# Workers

A worker is a project that runs one long-lived process and serves no website: a queue consumer, a scheduler, a Discord or Telegram bot, a crawler. It listens on no port, so there is nothing to route a domain to and nothing to answer an HTTP check.

Every project is a website unless you say otherwise. A worker deployed as a website waits up to five minutes for an answer that never comes, then finishes with warnings. Set it as a worker instead.

```text
Deploy https://github.com/owner/my-bot as a worker.
```

What this does: the assistant creates the project with `workload: worker`, and the deploy waits for the process to stay up rather than for a page.

What you should see: the deploy succeeds about half a minute after the process starts, and the project has no domain.

## What a worker gets, and what it does not

| | A website (`web`) | A worker (`worker`) |
|---|---|---|
| Domain, certificate, tunnel | yes | none |
| Route from a domain to a port | yes | none: no port is published |
| Health check | an HTTP request to its port | whether its process is running and not restarting |
| A deploy succeeds when | the app answers | the process stays running, without a restart, for 30 seconds |
| A process that exits | is restarted | is restarted, and reported, even with code 0 |
| Logs, environment variables, cron jobs, backups, redeploys | yes | yes |

A worker that does not stay up fails its deploy. The deploy log names the exit code and shows the last lines the process printed. On a redeploy the previous version of the worker is started again and checked the same way, so a broken change does not leave the worker down.

The six-hourly health check looks at the process too. A worker that keeps restarting is reported as `worker-restarting`, one that stopped as `worker-exited`. The project shows each worker's state, how often it restarted, how long it has been running and the last lines it printed, under `app.workers`.

## How to set it

On the project, when you create it or later:

- **When creating**: `build.workload: worker` in the typed create body, or `workload: worker` in the flat one. With a domain or a tunnel it is refused. `pae project:create --repo=<url> --workload=worker` on the VPS.
- **Later**: `PUT /projects/{name}` with `workload`, or the `workload` setting (`pae project:settings:set workload worker --project=<name>`). A deployed project is redeployed at once and its routes follow: a project that becomes a worker gives up its domain, its certificate and every rule to it; one that becomes a website again gets its domain back under its own name.

A switch that fails leaves the project as it was. When a website switched to a worker does not stay up, the website is started again with its domain, certificate and rules, and its workload is `web` again: the domain goes only once the worker has stayed up. When a worker switched to a website does not answer, the worker is started again, the domain it was given goes, and its workload is `worker` again. Either way the deploy fails, and its plan says so: `workload` planned `worker`, actual `web`, or the reverse ([The deploy plan](../02-getting-started/how-a-deploy-works.md#the-deploy-plan)). Its `actual` is the previous version as it runs again, on its own port or, for a worker, on none.

A worker cannot keep domains: remove any domain besides the main one first. Nor can a domain be added to a worker.

In the repository, `panelalpha.yaml` can say the same:

```yaml
workload: worker
```

The project's own setting, when set, wins over the file.

`POST /source/inspect` suggests a worker when a project names no port and depends on a bot or queue library (discord.js, telegraf, grammy, bullmq, celery, sidekiq and others) with no web framework beside it. It is a suggestion in `workload.suggested`, never applied by itself: a guess that hid a real website's missing port would be worse than a deploy that says it found none.

## A compose project with a worker beside a website

A compose file with a website and a worker, such as `web` and `queue`, stays a website. Mark the worker in `panelalpha.yaml`:

```yaml
services:
  queue:
    workload: worker
```

Or mark it in the compose file itself, with a label on the service, in either form compose takes:

```yaml
services:
  queue:
    labels:
      panelalpha.workload: worker   # or, as a list: - panelalpha.workload=worker
```

Where `panelalpha.yaml` names the same service, it wins over the label.

Only `web` is routed and checked over HTTP. `queue` publishes no port, is restarted when it exits and is judged by its process; one that does not stay up makes the deploy finish with warnings, as a failing check does. A compose project whose every long-running service is marked a worker is a worker project.

## One-shot jobs are not workers

A worker is meant to run until it is stopped, so a process that exits with code 0 is a failure too and is restarted. A job that does its work and ends belongs elsewhere:

- **On a schedule**: a cron job of the project: [Cron jobs](../05-capabilities/projects.md#cron-jobs).
- **Once per deploy**, such as a migration: an `install` or `upgrade` command in `panelalpha.yaml`: [Commands at each stage](panelalpha-yaml.md#commands-at-each-stage).

## Troubleshooting

**The deploy failed with "The worker did not stay running".** The line after it says what Docker reported, such as `app (exited with code 1, restarted 0 times)`, and the deploy log has what the process printed. A missing token or setting is the usual cause: set it as an environment variable and redeploy.

**The deploy finished with warnings that nothing answered.** The project is deployed as a website. Set its workload to `worker`.

**The worker restarts every few seconds.** Read the last lines in `app.workers` or the container logs. A process that ends on purpose is a one-shot job: see above.
