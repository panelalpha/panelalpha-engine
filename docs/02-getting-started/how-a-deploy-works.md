# How a deploy works

When you ask your assistant to put a project online, the engine runs one process from start to finish. That process is a **deploy**. You stay in the chat. You do not pick a webserver, write a Dockerfile or create a database first unless you want to.

```text
Deploy my application https://github.com/org/app on this PanelAlpha Engine.
```

What this does: the assistant creates a project and starts a deploy.

What you should see: progress in the chat, then a web address to open.

## What happens after you ask

**1. A project is created.** A project is one application or website on your VPS. It gets its own isolated container, so a broken app cannot take the others down. The deploy log names each step as it starts: the project's folders and user, its compose file, its container and its disk quota. It also says how long the project's own Docker took to answer. If it never answers, the log warns and the deploy goes on.

**2. The engine fetches the code.** For git, it clones the repository and fetches its submodules. A submodule that cannot be fetched fails the deploy, and the message says why. For a zip, it unpacks the files you pointed at. A private repository needs a git token first, pasted on a page the assistant sends you, not in the chat: [Connecting with Git](../05-capabilities/connecting-with-git.md).

**3. It works out what the application is.** Laravel, Next.js, Django, Rails, Go, WordPress, a plain `Dockerfile` or `Containerfile` and many more. It also reads which language versions your project asks for. The file that identifies the application (`package.json`, `composer.json`, `go.mod`, and so on) has to sit at the top level of the repository: [What your repository needs](../07-supported-projects/what-your-repo-needs.md).

**4. It builds and starts the application.** Dependencies are installed, the application is built and it is started inside that container.

**5. It gives the project an address and HTTPS.** The engine's webserver sends that hostname to the container and requests a free Let's Encrypt certificate. If you did not name a domain, it picks a public name and tells you what it chose. Do not name a domain unless that domain already points at this VPS. Naming one that is not set up yet turns a working deploy into a failed one: [Looking after your project](looking-after-your-project.md).

**6. It checks that the address is really your application.** The engine opens the project from inside the account and checks that what answers is your app, not a placeholder page or an error.

If the project needs a database or another service that does not come up healthy, the deploy fails and quotes what that service's own health check answered, so a wrong password or a slow start is named instead of only the start-up output.

**What counts as serving.** A page that answers with an error does not count, and neither does an app that answers once and then keeps restarting: the engine confirms a restart loop before it reports one. An app's own error page served with a success code (200) counts as not serving. So does the engine's "Project not configured" page, which shows when it could not recognise the repository. That page answers 404 on every address, and the project counts as not healthy.

If nothing answered, or the hostname cannot be opened from the internet, the deploy finishes as **partial** rather than successful and says in plain sentences what is wrong. See [Monitoring and logs](../05-capabilities/monitoring-and-logs.md) and [When a deploy fails](what-happens.md).

**Refused before it starts.** A deploy is refused up front when the container runtime the engine starts projects with is not running on the host, because no project container could start or build. The message says so and names the fix. Run this on the VPS as `root`, then deploy again:

```bash
systemctl restart sysbox
```

**Railpack only when asked.** The general build, Railpack, is never chosen on its own. Ask for it in the request, for example `Deploy https://github.com/org/app as railpack`. The choice is not saved, so every redeploy has to ask for it again. A Railpack build that fails fails the deploy with the build's own reason, for example npm's `E404` and the package it could not find, and a redeploy leaves the running app as it was. So does an image that starts nothing, unless the repository ships an `index.html` to serve instead. Only a repository no language file says anything about gets the "Project not configured" page.

**A push to your git host cannot ask for Railpack, so it replaces a Railpack project with the "Project not configured" page.** For such a project, give the repository a `Dockerfile`, a Compose file or a `panelalpha.yaml`: [How detection works](../07-supported-projects/how-detection-works.md).

## The deploy plan

Once the engine has worked out what the application is, it writes down what it expects to do: the kind of project and the ones it was chosen over, the package manager, whether it builds on the server or into an image, the install and build commands, how it is served (static files, a single-page app or a running process), the output folder, the start command, the port, the folder the application lives in, and whether it runs as a website or as a [worker](../07-supported-projects/workers.md) (`workload`, with the compose services run as workers in `worker_services`). A worker serves nothing, so its plan has no serve mode, no output folder and no port. For a project built on the server, how it is served and on which port is what the build would be served as if it writes what detection expects, and a `serve` or `output-directory` setting, or `serve` in the app config, is part of the plan: you said it before the build. Inspecting a repository shows the same plan as `plan`, before anything is deployed.

Some deploys have to correct that plan on the way, and still work: the build wrote a Node server where static files were expected, the application listens on another port than the one detected, or the first kind of project failed and another one started. At the end the deploy compares the plan with what happened and writes one line per difference into its log:

```text
Plan said a single-page app in build/, the build wrote a Node server: running node build/index.js
Plan said no process to start, running node build/index.js instead
Plan said port 8080, the application listens on 3000
```

A deploy that switched a project between website and worker and failed starts the previous version again, as it ran: its log then says `Plan said run as a worker, the previous version runs again as a web project`, and the deploy still fails.

The deploy log's `plan` holds the plan (`planned`), what the deploy did (`actual`) and each difference as a `corrections` entry; a deploy that went as planned has none. A correction is not a problem with your project. It means the engine guessed wrong and put it right, and with telemetry on it is reported so the guess can be fixed: [Telemetry](what-is-collected.md).

## What you do next

Open the address in a browser.

- **It opens and looks right.** The first deploy is done. Add your own domain, take a backup or make a test copy: [Looking after your project](looking-after-your-project.md).
- **The address ends in `.local`.** Nobody on the internet can open that project. The application is fine; it has no public name. Point DNS at your VPS, then add a domain: [Domains and HTTPS](../05-capabilities/domains-and-ssl.md).
- **The deploy failed, or came back "partial".** [When a deploy fails](what-happens.md). Each failure, warning and refusal carries a short code and a list of what to do next, which your assistant reads and acts on: [Codes and hints](reading-errors.md#codes-and-hints).
- **It opens but is not your application** (a placeholder, a directory listing, an error page). Ask:

```text
This project does not open properly. Read the deploy log, check what it is
actually serving, and tell me what is wrong.
```

## A project that waits for its files

A container project created without a repository has nothing to build yet. Its first deploy sets the account up, gives the project its address and stops on `Environment ready, waiting for project files`. Nothing has failed: the project waits for the files you send, and one that never receives any keeps waiting.

While it waits, every client sees the same thing. The deploy log and the deploy history list one deploy, `waiting`, kind `install`, source `template`, with no task and no finish time, and its log ends on that line. The project's app status is `none`: nothing is deployed yet. There is no process behind it, so there is nothing to cancel, and the engine never closes it as interrupted. Commands you run on the project meanwhile, such as `up`, do not write into it. Its domain shows the same welcome page the account's own site serves.

The deploy that brings the files, an archive upload or a rebuild, does not continue that one. It opens a deploy of its own, with its own id and log, and the waiting deploy is closed first as `cancelled` with the sentence `The project waited for its files, and a later deploy brought them.` The history then lists both: the install that waited, and the deploy that came next. `cancelled` is the engine's word for a deploy that ended before it finished; nothing about the project is wrong.

## Deploying again later

At the end of a successful deploy the engine saves the exact plan it used. A **rebuild** replays that saved plan, so it runs what shipped last time rather than deciding again from scratch. Once a project is deployed from a repository, updating it is a rebuild.

```text
Rebuild this project.
```

If the project is connected to git, ask the assistant to pull the latest commit. That pull rebuilds the site: [Connecting with Git](../05-capabilities/connecting-with-git.md). A rebuild of such a project clones its branch again first, so files changed in `~/project` on the server are replaced by what the repository holds. A project deployed from an archive or written file by file is rebuilt from the files already in `~/project`.

The version already online keeps serving while a rebuild runs. The new version starts beside it, and the site moves over only once the new version answers with a page: a server error or an empty page does not count. If it never does, the deploy fails with what it printed and the old version stays online. If the new version answers beside the old one but not on its own port once it has replaced it, the old version is started again and the site moves to it once it answers; the deploy fails and says so. The site never moves to a version that does not answer: while nothing else answers, the new version's second copy keeps serving, and if the old version cannot be started again it serves until the app answers on its own port. Proxy rules you added yourself that point at the app's port move with the site, including to a new port when the new version listens on another one; rules to any other port are left as they are. Some projects cannot run two copies side by side: one behind a Cloudflare tunnel, or a repository compose file with several services. Those are replaced in place, with a short gap, and the deploy log says why. So is an app whose new version stops beside the old one while both write to the same named volume: an app that locks its data there (a LevelDB queue, a SQLite or bbolt file, as Gitea and AdGuard Home do) can never run twice. Replaced in place, the new version must then answer on its port; if it does not, the old version is started again and the deploy fails and says so. If the engine stops in the middle of a rebuild, within a minute or two the deploy is marked failed and its log says which version serves and why: the old one while it still runs or can be started again, the new one only when it passed its health check and still answers, or when nothing of the old one is left. When the version chosen does not answer and the new version's second copy does, the copy keeps serving until it does.

## Cancelling a deploy

```text
Cancel the deploy that is running on this project.
```

A cancel ends the deploy at any step, including the final check. It never takes down a version that was already online. A cancelled rebuild removes only what it started itself, and a project that was stopped before stays stopped. When the engine could not read what was running as the rebuild started, the cancel removes nothing, since what the rebuild started may be what serves the site. The project keeps the deployment status of the version still online; only the deploy's own log says it was cancelled. A cancelled first deploy, with nothing online yet, counts as failed.

## Past deploys

The engine keeps the log of the last 10 deploys of each project, a limit the server operator can change with `DEPLOY_LOG_KEEP` in `/opt/panelalpha/shared-hosting/.env-core`. Older ones are deleted when a new deploy starts, except the newest install: the deploy that first set the project up stays, however many deploys followed it.

```text
List the recent deploys of this project and show the log of the last failed one.
```

Each deploy is listed with its result and the branch and commit it ran. It also says what started it: your assistant, your own software through the API, a command on the server or a push to your git host.

## More requests to try

**Mode** is the lowest permission mode that allows it: read, modify or full ([Decide what the assistant may do](../04-connecting-your-ai/your-assistant.md#decide-what-the-assistant-may-do)). Examples assume a repository project named `tshop`.

**Why a deploy failed, and what to do next**

```text
The last deploy of tshop failed. Read its log, tell me the code and the reason and list what I can do about it.
```

Mode: read. Tools: `deploy_list`, `deploy_log_get` or `deploy_log_read`. Check: the answer quotes the failure sentence and its code, and lists the next steps the log gives, not guesses of its own.

**A project that serves the placeholder**

```text
tshop does not open properly. Check what it is serving and whether the engine counts it as healthy.
```

Mode: read. Tools: `app_health_check`, `project_inspect`. Check: for a project the engine could not recognise, the answer says it serves the "Project not configured" page with a 404 and that this is not healthy, and it names a way to fix it, such as adding a `Dockerfile`.

**The preparing stage in the log**

```text
Deploy https://github.com/org/app as tshop and show me what the preparing stage did in the deploy log.
```

Mode: modify. Tools: `project_create`, `task_get`, `deploy_log_get`. Check: the log lists the account folders, the compose file and the wait for the account's Docker before the build starts.
