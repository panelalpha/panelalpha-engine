// Creates Docmost's workspace and its owner (the first-run /setup/register
// form, POST /api/auth/setup) with the login the engine generated into
// ~/.panelalpha/app-credentials.env (DOCMOST_ADMIN_EMAIL /
// DOCMOST_ADMIN_PASSWORD). Runs the app's own server (it migrates the
// database first) in a container with no published port, so nobody else can
// reach the setup meanwhile; the app service starts only after this exits 0.
// A database that already has a workspace is left alone: the setup endpoint
// answers 403 then, and a password changed later is never touched.
const { spawn } = require('child_process');

const URL = 'http://127.0.0.1:3000';
const email = process.env.DOCMOST_ADMIN_EMAIL || '';
const password = process.env.DOCMOST_ADMIN_PASSWORD || '';
if (!email || !password) {
  console.error('docmost: DOCMOST_ADMIN_EMAIL and DOCMOST_ADMIN_PASSWORD are required');
  process.exit(1);
}

const server = spawn('node', ['dist/main'], { stdio: 'inherit' });
let exited = false;
server.on('exit', () => { exited = true; });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const post = (path, body) => fetch(`${URL}${path}`, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
  body: JSON.stringify(body),
});

(async () => {
  let up = false;
  for (let i = 0; i < 240 && !exited; i++) {
    try { up = (await fetch(`${URL}/api/health`)).ok; } catch { /* not yet */ }
    if (up) break;
    await sleep(1000);
  }
  if (!up) throw new Error('Docmost did not become healthy within 240 s');

  const r = await post('/api/auth/setup', {
    name: 'Admin', email, password, workspaceName: process.env.DOCMOST_WORKSPACE_NAME || 'Docmost',
  });
  if (r.status === 200) {
    console.log(`docmost: workspace and owner ${email} created`);
  } else if (r.status === 403) {
    console.log('docmost: a workspace already exists, setup is closed; left as it is');
  } else {
    throw new Error(`setup answered ${r.status}: ${await r.text()}`);
  }

  const again = await post('/api/auth/setup', { name: 'x', email: 'x@example.com', password: 'xxxxxxxx' });
  if (again.status !== 403) throw new Error(`setup is still open (${again.status})`);
})()
  .then(() => { server.kill('SIGTERM'); process.exit(0); })
  .catch((e) => { console.error(`docmost: ${e.message}`); server.kill('SIGTERM'); process.exit(1); });
