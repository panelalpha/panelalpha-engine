// Completes Kaneo's first run with the login the engine generated into
// ~/.panelalpha/app-credentials.env, through the app's own HTTP API:
//
//   POST /api/auth/sign-up/email           the first account, which Kaneo
//                                          promotes to instance admin
//   POST /api/auth/organization/create     the workspace the dashboard needs
//   POST /api/project                      one project, so the admin lands on
//                                          a board instead of an empty list
//
// then proves the login signs in. A database that already has users is left
// alone: the script only signs in, and only creates a workspace when there is
// none (an install whose first run died between the two steps). A password the
// owner changed later is not overwritten and does not fail the deploy.
//
// The values never reach a command line: they are read from the environment.

const base = "http://127.0.0.1:5173";
const origin = (process.env.KANEO_CLIENT_URL || "").replace(/\/+$/, "");
const email = process.env.KANEO_ADMIN_EMAIL;
const password = process.env.KANEO_ADMIN_PASSWORD;

if (!email || !password) {
  console.error("kaneo: KANEO_ADMIN_EMAIL and KANEO_ADMIN_PASSWORD are required");
  process.exit(1);
}

const log = (...parts) => console.log("kaneo:", ...parts);
const fail = (...parts) => {
  console.error("kaneo:", ...parts);
  process.exit(1);
};

let cookie = "";

async function call(path, { method = "GET", body } = {}) {
  const headers = { Accept: "application/json" };
  if (origin) headers.Origin = origin;
  if (body !== undefined) headers["Content-Type"] = "application/json";
  if (cookie) headers.Cookie = cookie;

  const response = await fetch(base + path, {
    method,
    headers,
    body: body === undefined ? undefined : JSON.stringify(body),
  });

  const setCookies =
    typeof response.headers.getSetCookie === "function"
      ? response.headers.getSetCookie()
      : [response.headers.get("set-cookie")].filter(Boolean);
  for (const raw of setCookies) {
    const pair = raw.split(";")[0];
    if (pair.includes("session_token=")) cookie = pair;
  }

  const text = await response.text();
  let json = null;
  try {
    json = text ? JSON.parse(text) : null;
  } catch {}
  return { status: response.status, json, text };
}

const describe = (result) =>
  `${result.status} ${(result.text || "").slice(0, 300)}`;

async function instanceStatus() {
  const result = await call("/api/instance/status");
  if (result.status !== 200) fail(`instance status answered ${describe(result)}`);
  return result.json ?? {};
}

const before = await instanceStatus();
const hadUsers = before.hasUsers === true;
let claimed = false;

if (hadUsers) {
  log("the instance already has users; leaving the accounts alone");
} else {
  // The first non-guest signup is promoted to instance admin; with no SMTP
  // configured Kaneo signs in with a password, so this account is complete.
  const signUp = await call("/api/auth/sign-up/email", {
    method: "POST",
    body: { email, password, name: "Admin" },
  });
  if (signUp.status !== 200) {
    fail(`sign-up answered ${describe(signUp)}`);
  }
  claimed = true;
  log(`created the first account, ${email}`);
}

const signIn = await call("/api/auth/sign-in/email", {
  method: "POST",
  body: { email, password },
});
if (signIn.status !== 200) {
  if (claimed) fail(`the account was created but sign-in answered ${describe(signIn)}`);
  log(
    `sign-in with the stored login answered ${describe(signIn)}; ` +
      "the password may have been changed in the app, leaving it alone",
  );
  process.exit(0);
}
log(
  `the generated login signs in as ${signIn.json?.user?.email ?? email} ` +
    `(role ${signIn.json?.user?.role ?? "?"})`,
);

// The dashboard sends a signed-in user with no workspace to /onboarding.
let workspaces = (await call("/api/auth/organization/list")).json ?? [];
let workspace = Array.isArray(workspaces) ? workspaces[0] : null;
let createdWorkspace = false;

if (!workspace) {
  const created = await call("/api/auth/organization/create", {
    method: "POST",
    body: { name: "My Workspace", slug: "my-workspace" },
  });
  if (created.status !== 200 || !created.json?.id) {
    if (claimed) fail(`workspace creation answered ${describe(created)}`);
    log(`workspace creation answered ${describe(created)}; leaving it alone`);
    process.exit(0);
  }
  workspace = created.json;
  createdWorkspace = true;
  log(`created the workspace ${workspace.name} (${workspace.id})`);
} else {
  log(`the instance already has the workspace ${workspace.name} (${workspace.id})`);
}

// Only a workspace created in this run gets a starter project: an install the
// owner already uses keeps whatever project list they made it have.
if (createdWorkspace) {
  const projects = await call(
    `/api/project?workspaceId=${encodeURIComponent(workspace.id)}`,
  );
  const list = Array.isArray(projects.json) ? projects.json : [];
  if (list.length === 0) {
    const created = await call("/api/project", {
      method: "POST",
      body: {
        name: "My Project",
        slug: "my-project",
        icon: "Layout",
        workspaceId: workspace.id,
      },
    });
    if (created.status !== 200) {
      if (claimed) fail(`project creation answered ${describe(created)}`);
      log(`project creation answered ${describe(created)}; leaving it alone`);
      process.exit(0);
    }
    log(`created the project ${created.json.name}`);
  }
}

const after = await instanceStatus();
log(`instance status: hasUsers=${after.hasUsers} hasAdmin=${after.hasAdmin}`);
if (claimed && !after.hasAdmin) {
  fail("the first account was created but is not the instance admin");
}
