// Creates ToolJet's super admin through its own first-run endpoint
// (POST /api/onboarding/setup-super-admin, the call the /setup page makes) with
// the login the engine generated into ~/.panelalpha/app-credentials.env
// (TOOLJET_ADMIN_EMAIL / TOOLJET_ADMIN_PASSWORD). Runs as the command of a
// container with no published port, after the image's entrypoint migrated the
// database, so nobody else can reach the setup page meanwhile; the app service
// starts only after this exits 0. A database that already has a user (an
// account deployed before, or a password changed since) is left alone.
const { spawn } = require('node:child_process');
const { Client } = require('/app/server/node_modules/pg');

const email = process.env.TOOLJET_ADMIN_EMAIL || '';
const password = process.env.TOOLJET_ADMIN_PASSWORD || '';
const URL = 'http://127.0.0.1:3000';

function fail(message) {
  console.error(`tooljet: ${message}`);
  process.exit(1);
}

async function userCount() {
  const client = new Client({
    host: process.env.PG_HOST,
    port: Number(process.env.PG_PORT || 5432),
    user: process.env.PG_USER,
    password: process.env.PG_PASS,
    database: process.env.PG_DB,
  });
  await client.connect();
  try {
    const { rows } = await client.query('SELECT count(*)::int AS n FROM users');
    return rows[0].n;
  } finally {
    await client.end();
  }
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

(async () => {
  if (!email || !password) fail('TOOLJET_ADMIN_EMAIL and TOOLJET_ADMIN_PASSWORD are required');

  if ((await userCount()) > 0) {
    console.log('tooljet: a user already exists, setup is closed');
    process.exit(0);
  }

  // The image's own server, as the app service starts it; private to this container.
  const server = spawn('npm', ['run', 'start:prod'], { cwd: '/app', stdio: 'inherit' });
  server.on('exit', (code) => fail(`the server exited (${code}) before setup finished`));

  let up = false;
  for (let i = 0; i < 300 && !up; i++) {
    try {
      up = (await fetch(`${URL}/api/health`)).ok;
    } catch {}
    if (!up) await sleep(2000);
  }
  if (!up) fail('the server did not answer /api/health in 10 minutes');

  const res = await fetch(`${URL}/api/onboarding/setup-super-admin`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ email, password, name: 'Admin', workspaceName: 'My workspace' }),
  });
  console.log(`tooljet: setup answered ${res.status} for ${email}`);
  if (!res.ok) fail(await res.text());

  if ((await userCount()) < 1) fail('no user after setup');
  console.log('tooljet: super admin created, setup is closed');
  process.exit(0);
})().catch((error) => fail(error.stack || String(error)));
