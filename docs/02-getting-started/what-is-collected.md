# Telemetry

Telemetry is reports your engine sends to PanelAlpha about deploys and about projects that later stopped serving themselves. It exists so a failure that shows up on many installs can be fixed in the product, instead of looking like one broken repository. It is on after install, and reports do leave your VPS unless you change that: [How to turn telemetry off](how-to-turn-it-off.md).

```text
Is telemetry on on this engine, and what does it send?
```

What this does: the assistant checks whether reports are being sent, and summarises what a report contains.

What you should see: whether sending is on, and that reports include the public names of your projects, not your source code.

## What it is

A small, automatic record of how a deploy went, plus a later check that the site is still serving itself. Your VPS is identified by a fingerprint, not by name. The public names of your sites are included, because a report has to say which site it is about. Nobody reads a report and replies to you.

Three things it is not:

- **Not visitor analytics.** Nothing about the people who visit your sites is collected.
- **Not crash reporting for the applications you host.** Their errors stay yours.
- **Not a support ticket.** An automatic report does not open a conversation.

There are three kinds of report. **Deploy reports** are sent when a deploy finishes, including a successful one. **Health reports** are sent when the six-hourly check finds a site that is no longer serving itself; only broken ones are reported. **Bug reports** you file yourself, when the engine got something wrong. See [Bug reports](#bug-reports).

## Why it is there

A failed deploy on one server could be that repository. The same failure on thirty servers is a bug in detection, in a framework recipe, or in a known-app config. Without the reports, those two cases look identical, and the product cannot tell which apps to fix next.

The loop is: the engine reports what happened, PanelAlpha sees the shape of it across installs, and a platform fix ships as an update. The engine never edits your application. When *your* repository is the problem, that is still yours to fix: [When a deploy fails](what-happens.md).

## What it gives you

Four things, and none of them is a reply in your inbox.

**A product that improves from what happens on every install.** Repeating detection misses and recipe failures become something PanelAlpha can see. When that becomes a product fix, it arrives as an engine update, not as a reply to your report.

**A check that a site is still serving itself after the deploy already succeeded.** A deploy log is a photograph of one moment. It says nothing about the site a month later, after a database filled up, a certificate lapsed or someone deleted the index page over FTP. Every six hours the engine opens each deployed application and lists the ones that are not serving themselves any more. It also checks that the public name for the project serves this application, not a different one. That sweep does not run when telemetry is fully off. You can still ask about any site whenever you want: [Monitoring and logs](../05-capabilities/monitoring-and-logs.md). To keep the sweep without sending anything off your VPS: [Keep the checks, send nothing](how-to-turn-it-off.md#keep-the-checks-send-nothing).

**The fix for a failure PanelAlpha already knows.** A failed deploy's report is sent the moment the deploy fails. If PanelAlpha already has a fix for that failure, it comes back in the answer. The deploy log then ends with `Known problem:` and what to do, and carries the same fix as `problem`, so you or your assistant can apply it straight away. A failed deploy waits up to 5 seconds for that answer. If nothing answers in time, the report is queued as usual and the deploy has no fix attached. With telemetry off nothing is sent, so no fix comes back.

**A way to say the engine was wrong.** When a deploy "succeeded" and the engine mishandled the project, nothing automatic will catch it, because from the engine's point of view nothing failed. You file a bug report and the engine attaches the evidence. See [Bug reports](#bug-reports).

## What is sent, and what is not

Your VPS is identified by a fingerprint rather than by name: the engine combines a few facts about the machine and stores a one-way hash of them. The facts themselves never leave your VPS.

The installer also gives the engine a random ID, `APP_UID` in `.env-core`. It is sent in the `X-Engine-App-UID` header with every report and every request to PanelAlpha Connect, so both can tell one installation from another. That includes checking for a newer release (`pae system:update --check`), which asks the PanelAlpha Hub for its public release list and sends nothing else. It is not derived from anything on the machine. A value that is already set is never replaced, so you can choose it before installing.

A report contains what kind of application it was, whether it runs as a web application or as a [worker](../07-supported-projects/workers.md), how long things took, and the project's limits, with the memory its image build was given. It also includes the **public website names** the project answers on, such as `shop.example.com` or `blog-4f2a.panelalpha.online`. Those names leave your VPS in readable form, exactly as a visitor types them. They are how a report says which site it is about. A name the engine gave the project contains the project's name, and some contain the server's address too, such as `blog.203-0-113-7.panelalpha.direct`.

Everywhere else in the report, such as a deploy log line, an error message or a certificate's issuer, three parts of a name are replaced: the project's name by `<account>`, an IP address the name spells by `<ip>`, and the server's own name, the one the engine's certificate is issued for, by `<server>`. For a project named `blog`, a log line quoting `blog.203-0-113-7.panelalpha.direct` says `<account>.<ip>.panelalpha.direct`.

A failed or partial deploy also includes which stage failed and the end of the deploy log, with sensitive values removed. A successful deploy is reported without that log.

When a deploy tried more than one way to run the project ([When the first match fails](../07-supported-projects/how-detection-works.md#when-the-first-match-fails)), or started with the one an earlier deploy fell back to, the report also lists each attempt: the kind of project, the package manager, and the name of the rule its failure matched, such as `composer-package-not-found`. That holds for a deploy that succeeded in the end too. It carries no log lines.

Every deploy that read the project's files starts from a plan: the kind of project, the package manager, whether it builds on the server or into an image, how it is served (static files, a single-page app or a running process), the output folder, the start command and the port ([The deploy plan](how-a-deploy-works.md#the-deploy-plan)). Its report lists `plan_corrections`: each way the deploy ended up other than the plan said, as the field, what was planned and what happened, for example `serve_mode` planned `spa`, actual `process`. When the project was served another way than planned, the folder or the start command the plan had no use for is sent as planned `none`: a site that ran as a server also sends `start_command` planned `none`, and a server built as a site `output_dir` planned `none`. A deploy that went as planned sends an empty list, and so does one whose project settings said how it is served. Only the deploy's own report carries the list: a health report or a short report sent after it does not repeat it. When a deploy that switched the project between website and [worker](../07-supported-projects/workers.md) failed and the previous version was started again, the report lists `workload`, for example planned `worker`, actual `web`. A worker serves nothing, so a worker's deploy never sends `serve_mode`, `output_dir` or `port`. Workloads, kinds of project, package managers, build and serving modes and ports are sent as they are. An output folder or a start command is your project's own, so it is sent only with the end of the log, with sensitive values removed, and as `***` otherwise. Each correction of a deploy that serves is also sent as a short report of its own, so the same correction on many installs groups as one. A port correction groups by where the planned port came from, not by its numbers: `declared` by the recipe or the repository's Dockerfile, `detected` in its compose file, or `recipe-default` when nothing named one.

**None of this is sent:**

- Project names outside the website names above, replaced with `<account>`
- Tokens, passwords, secrets and email addresses found in logs
- Your VPS's own IP address or hostname in readable form, outside the website names above
- Private repository names, which are hashed
- Filenames from your projects
- Your source code

Two addresses can identify a person, and only if you give them. One is a contact on a bug report you file yourself. The other is a notification email you set so monitoring can write to you when this engine or a site it checks looks down. Neither is filled in unless you type it.

There is a setting that allows a copy of your source to be attached to a failed deploy. It is **off**, and the only reason to turn it on is if PanelAlpha support asks you to during an investigation. Set it back afterwards.

## The installer's own report

When the installer finishes an install or an update, it sends one short report to `monitoring.panelalpha.com`, whether the run worked or not. The installer sends it, not the running engine, so `pae telemetry:disable` does not stop it. It holds:

- whether it was an install or an update, when it started and ended, and the exit code
- the engine version it was installing and, when something failed, a short message saying what
- the email you gave with `--email`, if any
- with `--repo`: the branch or tag, the repository address with any user name or token in it replaced by `***`, and `deploy_result`, which is `deployed`, `updated`, `failed` or `not_run`
- `software`, which is `engine`, or `single-server` when `--full-privileges` deployed the PanelAlpha panel

When the run installed or updated the PanelAlpha panel (`--edition`, or `--repo`/`--image` with `--full-privileges`), a second report about the panel goes in the same request, so a panel install or update is reported on its own even when the engine part worked. It holds:

- whether the panel was installed or updated, when the run started and ended, and the panel's own exit code: the installer's when it failed, `1` when only the panel's deploy failed
- `deploy_result` (`deployed`, `updated`, `failed`, or `not_run` when the installer stopped during the panel's deploy) and, when it failed, the short reason the installer printed
- the edition and image, the panel release it deployed and the one the panel ran before an update, and the engine version
- the panel's address, and with `--repo` the same branch or tag and repository address as above

It does not repeat your email. A run that stopped before it reached the panel sends only the engine report.

**The repository address is not hashed here.** It is sent as you typed it, so the name of a private repository leaves your VPS in this one report. No source code is sent, and neither are the values of `--git-token`, `--password` or `--env-var`.

## An email for alerts

Optional. Monitoring can write to you if this engine, or a site it probes, looks down. The address leaves your VPS.

```bash
pae telemetry:email set you@example.com
```

What this does: stores the address on this engine and sends it to monitoring.

What you should see: `Notification email set to you@example.com`, then a line that preferences were synced.

To read the address currently stored:

```bash
pae telemetry:email get
```

What you should see: the address, or `(not set)`. `pae telemetry:status` shows the same value as `Notify email`. Turning telemetry off tells monitoring to stop those emails: [How to turn telemetry off](how-to-turn-it-off.md).

To withdraw the address, so monitoring stops writing to it:

```bash
pae telemetry:email clear
```

What you should see: `Notification email cleared`, then a line that preferences were synced.

To see whether sending is on, and what is queued:

```bash
pae telemetry:status
```

What this does: prints whether reports are being sent, and how many are waiting.

What you should see: `Sending reports: yes` on a default install. After `pae telemetry:disable`, `Sending reports: no`. The table also shows `Notify email` and how many site addresses monitoring is asked to probe.

To print one queued report exactly as it would leave your VPS:

```bash
pae telemetry:show
```

What this does: dumps one report from the queue, already redacted.

What you should see: the same JSON that would be posted to PanelAlpha. If the queue is empty: `Nothing queued.`

## Bug reports

Use these when your project is fine and the engine mishandled it. Typical cases: it identified your application as the wrong type, or it served a placeholder over a site that was complete.

Ask your assistant:

```text
File a bug: the engine treated this project wrongly. Here is what happened,
and here is what should have happened instead.
```

Or from the server:

```bash
pae telemetry:bug-report <project>
```

What this does: asks you for a title and a description, then gathers the evidence itself: what it identified your application as, what your site is actually returning and the end of the last deploy log. A project on traditional PHP hosting has no container, so its report says nothing about what the application was identified as or returns. A project with no deploy log, such as PHP hosting without git or a project never deployed, has no log in its report.

What you should see: `Bug report queued.` It is not sent immediately. It goes out with the next delivery, within five minutes.

Two options are worth knowing:

| Option | What it does |
|---|---|
| `--dry-run` | Shows exactly what would be sent, and files nothing. **Do this once before your first real report.** Only this command can do it: a report filed through the assistant or the API is sent as soon as it is asked for, and the answer shows what was queued. |
| `--contact you@example.com` | An address support can reply to. Nothing else in a report identifies anyone. |

**Filing is refused entirely if telemetry is switched off**, because nothing would ever deliver it. Turn it back on with `pae telemetry:enable`, or contact PanelAlpha at [manage.panelalpha.com/contact](https://manage.panelalpha.com/contact).

## Where reports go

Reports are sent to `monitoring.panelalpha.com`, over HTTPS. If you set a notification email, that address is sent there too.

If that address cannot be reached, reports wait in a queue on your VPS rather than being thrown away.

## The local record

Every deploy is recorded in a log file inside the engine, **whether or not sending is switched on**. Turning telemetry off stops reports being *sent*. It does not stop that file being written.

## Turning it off

[How to turn telemetry off](how-to-turn-it-off.md). The usual command is `pae telemetry:disable`. It takes effect immediately.

## From the server

Status, enable, disable, the notification email, the queue and filing a bug as `pae` commands: [CLI commands](../06-commands/pae-cli.md#telemetry-and-the-engine-itself).
