#!/usr/bin/env node
// Gives Umami's built-in admin the password the engine generated
// (UMAMI_ADMIN_USERNAME / UMAMI_ADMIN_PASSWORD from ~/.panelalpha/app-credentials.env)
// instead of the public default admin / umami its first migration creates.
// Runs as the command of a container with no published port: it starts the
// image's own scripts/start-docker.sh (migrations, then the server), signs in
// with the default password through the app's API and changes it the way the
// app's own "change password" form does (POST /api/me/password). The app
// service starts only after this exits 0. An admin whose password is no longer
// the default (seeded before, or changed by its owner) is left alone.
import { spawn } from 'node:child_process';

const URL = 'http://127.0.0.1:3000';
const DEFAULT_PASSWORD = 'umami';
const username = process.env.UMAMI_ADMIN_USERNAME || '';
const password = process.env.UMAMI_ADMIN_PASSWORD || '';

function fail(message) {
  console.error(`umami: ${message}`);
  process.exit(1);
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function login(pass) {
  const res = await fetch(`${URL}/api/auth/login`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ username, password: pass }),
  });
  return res.ok ? res.json() : null;
}

if (!username || !password) fail('UMAMI_ADMIN_USERNAME and UMAMI_ADMIN_PASSWORD are required');

// The image's own start-up, private to this container.
const server = spawn('sh', ['scripts/start-docker.sh'], { cwd: '/app', stdio: 'inherit' });
server.on('exit', (code) => fail(`the server exited (${code}) before the admin was set`));

let up = false;
for (let i = 0; i < 150 && !up; i++) {
  try {
    up = (await fetch(`${URL}/api/heartbeat`)).ok;
  } catch {}
  if (!up) await sleep(2000);
}
if (!up) fail('the server did not answer /api/heartbeat in 5 minutes');

if (await login(password)) {
  console.log(`umami: ${username} already has the generated password`);
  process.exit(0);
}

const session = await login(DEFAULT_PASSWORD);
if (!session) {
  console.log(`umami: ${username} no longer has the default password, left alone`);
  process.exit(0);
}

const res = await fetch(`${URL}/api/me/password`, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${session.token}` },
  body: JSON.stringify({ currentPassword: DEFAULT_PASSWORD, newPassword: password }),
});
console.log(`umami: password change answered ${res.status} for ${username}`);
if (!res.ok) fail(await res.text());

if (!(await login(password))) fail('the generated password does not sign in');
if (await login(DEFAULT_PASSWORD)) fail('the default password still signs in');
console.log(`umami: ${username} has the generated password`);
process.exit(0);
