// Creates Noisedash's first user, its admin, from ~/.panelalpha/app-credentials.env
// (NOISEDASH_ADMIN_USERNAME / NOISEDASH_ADMIN_PASSWORD). Runs the app's own server
// in a container with no published port and posts the app's own first-user
// registration (POST /users answers anyone while the users table is empty, the
// /register screen a bare deploy shows every visitor), then signs in with it.
// An account whose database already had users (deployed before this recipe)
// gets the admin added the way that route adds one, if no user has its name;
// an existing user of that name is left as it is.
const { spawn } = require('child_process');
const crypto = require('crypto');

const URL = 'http://127.0.0.1:1432';
// The SPA's history fallback answers a request that accepts */* (fetch's default)
// with the client page, so every call asks for JSON as the client's own does.
const JSON_ACCEPT = 'application/json, text/plain';
const username = process.env.NOISEDASH_ADMIN_USERNAME || '';
const password = process.env.NOISEDASH_ADMIN_PASSWORD || '';
if (!username || !password) {
  console.error('noisedash: NOISEDASH_ADMIN_USERNAME and NOISEDASH_ADMIN_PASSWORD are required');
  process.exit(1);
}
// The route's own default (server/routes/users.js).
const PREFERENCES = '{"accentColor":{"alpha":1,"hex":"#607D8B","hexa":"#607D8BFF","hsla":{"h":200,"s":18,"l":46,"a":1},"hsva":{"h":200,"s":31,"v":55,"a":1},"hue":200,"rgba":{"r":96,"g":125,"b":139,"a":1}}}';

const server = spawn('node', ['server/bin/www.js'], { stdio: 'inherit' });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function setup() {
  const r = await fetch(`${URL}/setup`, { headers: { Accept: JSON_ACCEPT } });
  if (!r.ok) throw new Error(`/setup answered ${r.status}`);
  return (await r.json()).setup;
}

async function login() {
  const r = await fetch(`${URL}/login/password`, {
    method: 'POST',
    headers: { Accept: JSON_ACCEPT, 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({ username, password }),
  });
  return r.status;
}

function insertDirect() {
  const sqlite3 = require('@vscode/sqlite3');
  const db = new sqlite3.Database('db/db.sqlite3');
  return new Promise((resolve, reject) => {
    db.get('SELECT id FROM users WHERE username = ?', [username], (err, row) => {
      if (err) return reject(err);
      if (row) return resolve(false);
      const salt = crypto.randomBytes(16);
      const hashed = crypto.pbkdf2Sync(password, salt, 10000, 32, 'sha256');
      db.run(`INSERT INTO users (username, hashed_password, salt, name, is_admin, dark_mode, can_upload, preferences)
        VALUES (?, ?, ?, ?, 1, 0, 1, ?)`, [username, hashed, salt, 'Admin', PREFERENCES], (e) => (e ? reject(e) : resolve(true)));
    });
  }).finally(() => db.close());
}

(async () => {
  let first;
  for (let i = 0; i < 120; i++) {
    try { first = await setup(); break; } catch { await sleep(1000); }
  }
  if (first === undefined) throw new Error('Noisedash did not answer /setup within 120 s');

  if (first) {
    const r = await fetch(`${URL}/users`, {
      method: 'POST',
      headers: { Accept: JSON_ACCEPT, 'Content-Type': 'application/json' },
      body: JSON.stringify({ name: 'Admin', username, password, isAdmin: 1, darkMode: 0, canUpload: 1 }),
    });
    console.log(`noisedash: first-user registration answered ${r.status} for ${username}`);
    if (r.status !== 200) throw new Error('registration failed');
  }

  let status = await login();
  let kept = false;
  if (status !== 200 && !first) {
    if (await insertDirect()) {
      console.log(`noisedash: added admin ${username} to the existing users`);
      status = await login();
    } else {
      console.log(`noisedash: user ${username} already exists with another password; left as it is`);
      kept = true;
    }
  }
  if (status !== 200 && !kept) throw new Error(`sign-in as ${username} answered ${status}`);
  if (await setup()) throw new Error('/setup still says the first user is missing');
  console.log(kept ? 'noisedash: setup closed' : `noisedash: ${username} signs in, setup closed`);
})()
  .then(() => { server.kill('SIGTERM'); process.exit(0); })
  .catch((e) => { console.error(`noisedash: ${e.message}`); server.kill('SIGTERM'); process.exit(1); });
