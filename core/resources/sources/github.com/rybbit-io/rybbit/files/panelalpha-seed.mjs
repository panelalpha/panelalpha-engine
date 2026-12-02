// Creates Rybbit's first account, which Rybbit makes the admin, with the login
// the engine generated into ~/.panelalpha/app-credentials.env
// (RYBBIT_ADMIN_EMAIL / RYBBIT_ADMIN_PASSWORD), through the app's own sign-up
// (better-auth, POST /api/auth/sign-up/email), and gives it an organization the
// way the sign-up page's next step does, so the admin lands on the site list.
// Runs in a container with no published port, so nobody signs up first; the
// backend and the site start only after this exits 0. Once any account exists
// nothing is created and no password is touched.
import pg from "pg";

const email = process.env.RYBBIT_ADMIN_EMAIL;
const password = process.env.RYBBIT_ADMIN_PASSWORD;
if (!email || !password) {
  console.error("rybbit: RYBBIT_ADMIN_EMAIL and RYBBIT_ADMIN_PASSWORD are required");
  process.exit(1);
}
const api = "http://127.0.0.1:3001/api";
// better-auth checks the Origin of these calls against BASE_URL.
const origin = process.env.BASE_URL;
const sleep = ms => new Promise(r => setTimeout(r, ms));

const pool = new pg.Pool({
  host: process.env.POSTGRES_HOST,
  port: parseInt(process.env.POSTGRES_PORT || "5432", 10),
  database: process.env.POSTGRES_DB,
  user: process.env.POSTGRES_USER,
  password: process.env.POSTGRES_PASSWORD,
});

let up = false;
for (let i = 0; i < 180 && !up; i++) {
  up = await fetch(`${api}/health`).then(r => r.ok, () => false);
  if (!up) await sleep(1000);
}
if (!up) {
  console.error("rybbit: the backend never became healthy");
  process.exit(1);
}

const { rows } = await pool.query('SELECT count(*)::int AS n FROM "user"');
await pool.end();
if (rows[0].n > 0) {
  console.log(`rybbit: ${rows[0].n} account(s) already there, nothing to create`);
  process.exit(0);
}

const post = (path, body, cookie) =>
  fetch(`${api}${path}`, {
    method: "POST",
    headers: { "Content-Type": "application/json", Origin: origin, ...(cookie ? { Cookie: cookie } : {}) },
    body: JSON.stringify(body),
  });

const signUp = await post("/auth/sign-up/email", { email, password, name: "Admin" });
if (!signUp.ok) {
  console.error(`rybbit: sign-up answered ${signUp.status}: ${await signUp.text()}`);
  process.exit(1);
}
const cookie = signUp.headers.getSetCookie().map(c => c.split(";")[0]).join("; ");
console.log(`rybbit: created the first account ${email} (admin)`);

const org = await post("/auth/organization/create", { name: "My Organization", slug: "my-organization" }, cookie);
if (!org.ok) {
  console.error(`rybbit: organization/create answered ${org.status}: ${await org.text()}`);
  process.exit(1);
}
console.log("rybbit: created the admin's organization");

const signIn = await post("/auth/sign-in/email", { email, password });
if (!signIn.ok) {
  console.error(`rybbit: sign-in answered ${signIn.status}`);
  process.exit(1);
}
console.log(`rybbit: ${email} signs in`);
process.exit(0);
