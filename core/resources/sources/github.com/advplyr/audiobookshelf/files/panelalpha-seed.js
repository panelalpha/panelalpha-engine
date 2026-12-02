// Creates Audiobookshelf's root user from ~/.panelalpha/app-credentials.env the
// way its first-run page does (POST /init), once: a server that already has a
// root user is left alone. Runs the server privately in a container with no
// published port, so nobody else can reach /init first.
const { spawn } = require('child_process')

const username = process.env.ABS_ROOT_USERNAME
const password = process.env.ABS_ROOT_PASSWORD
if (!username || !password) {
  console.error('audiobookshelf: ABS_ROOT_USERNAME / ABS_ROOT_PASSWORD missing')
  process.exit(1)
}
const url = 'http://127.0.0.1:' + (process.env.PORT || '80')
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))

// The credentials stay out of the server's environment.
const env = { ...process.env }
delete env.ABS_ROOT_USERNAME
delete env.ABS_ROOT_PASSWORD
const server = spawn('node', ['dist-server/index.js'], { cwd: '/app', env, stdio: ['ignore', 'ignore', 'inherit'] })
let exited = false
server.on('exit', () => { exited = true })

async function status() {
  try {
    const res = await fetch(url + '/status')
    return res.ok ? await res.json() : null
  } catch {
    return null
  }
}

async function main() {
  let state = null
  for (let i = 0; i < 180 && !state; i++) {
    if (exited) throw new Error('the server exited before it answered')
    state = await status()
    if (!state) await sleep(1000)
  }
  if (!state) throw new Error('the server never answered /status')
  if (state.isInit) {
    console.log('audiobookshelf: a root user already exists, left alone')
    return
  }
  const res = await fetch(url + '/init', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ newRoot: { username, password } })
  })
  if (!res.ok) throw new Error('creating the root user answered ' + res.status)
  const after = await status()
  if (!after || !after.isInit) throw new Error('the server is still not initialised')
  console.log('audiobookshelf: root user ' + username + ' created')
}

main()
  .then(() => { server.kill('SIGTERM'); process.exitCode = 0 })
  .catch((err) => { console.error('audiobookshelf: ' + err.message); server.kill('SIGTERM'); process.exitCode = 1 })
