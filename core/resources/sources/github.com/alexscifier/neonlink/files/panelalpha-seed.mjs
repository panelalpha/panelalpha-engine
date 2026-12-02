// Creates NeonLink's first account (upstream makes the first registered user
// the admin) from ~/.panelalpha/app-credentials.env, through the app's own
// POST /api/users. Runs in the one-shot `seed` service: the image's server is
// started here on 127.0.0.1 only, in a container with no published port, so
// the registration screen is never open to a visitor.
import { spawn } from "node:child_process";

const username = process.env.NEONLINK_USERNAME;
const password = process.env.NEONLINK_PASSWORD;
if (!username || !password) {
  console.error("neonlink seed: NEONLINK_USERNAME/NEONLINK_PASSWORD missing");
  process.exit(1);
}

const base = `http://127.0.0.1:${process.env.PORT || 3333}`;
const server = spawn("node", ["server.js"], { cwd: "/app", stdio: "inherit" });
let serverExit = null;
server.on("exit", (code) => (serverExit = code ?? 1));

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function call(method, path, body) {
  const res = await fetch(base + path, {
    method,
    headers: body ? { "content-type": "application/json" } : {},
    body: body ? JSON.stringify(body) : undefined,
  });
  let json = null;
  try {
    json = await res.json();
  } catch {}
  return { status: res.status, json };
}

async function stop(code) {
  if (serverExit === null) {
    server.kill("SIGTERM");
    for (let i = 0; i < 50 && serverExit === null; i++) await sleep(100);
  }
  process.exit(code);
}

// GET /api/users/me answers 200 once the server is up, users or not.
let up = false;
for (let i = 0; i < 180 && !up; i++) {
  if (serverExit !== null) {
    console.error(`neonlink seed: the server exited (${serverExit})`);
    process.exit(1);
  }
  try {
    up = (await call("GET", "/api/users/me")).status === 200;
  } catch {}
  if (!up) await sleep(1000);
}
if (!up) {
  console.error("neonlink seed: the server did not answer in 180 s");
  await stop(1);
}

// The first-run screen: authentication on and no admin yet. The settings
// endpoint then answers 404 (no user/admin registered), or 200 with
// forceRegistration once a user exists but none of them is an admin.
const settings = await call("GET", "/api/settings/application");
if (settings.status === 404 || settings.json?.forceRegistration) {
  const r = await call("POST", "/api/users", { username, password });
  if (r.status !== 200) {
    console.error(`neonlink seed: creating ${username} answered ${r.status}`);
    await stop(1);
  }
  console.log(`neonlink seed: created the admin ${username}`);
} else if (settings.status === 200) {
  console.log("neonlink seed: an admin already exists, nothing to create");
} else {
  console.error(`neonlink seed: /api/settings/application answered ${settings.status}`);
  await stop(1);
}

const after = await call("GET", "/api/settings/application");
if (after.status !== 200 || after.json?.forceRegistration) {
  console.error("neonlink seed: the first-run registration is still open");
  await stop(1);
}

// A person may have changed the password in the app since: only report it.
const login = await call("POST", "/api/users/login", { username, password });
console.log(`neonlink seed: sign-in as ${username} answered ${login.status}`);
await stop(0);
