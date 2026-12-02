#!/bin/sh
# Registers RSSMonster's first account (the first registration becomes the
# admin) through its own API, POST /api/auth/register, with the login the
# engine generated into ~/.panelalpha/app-credentials.env, proves it signs in
# and dismisses the new account's "Getting started" picker. Runs in a
# container with no published port, so nobody else can register first; the
# app service starts only after this exits 0.
set -eu
: "${RSSMONSTER_ADMIN_USERNAME:?missing}" "${RSSMONSTER_ADMIN_PASSWORD:?missing}"

# The image's own start: migrations, then the server, here in the background.
npm run db
node bootstrap.js &

exec node --input-type=module -e '
const url = "http://127.0.0.1:3000/api";
const username = process.env.RSSMONSTER_ADMIN_USERNAME;
const password = process.env.RSSMONSTER_ADMIN_PASSWORD;
const post = (path, body) => fetch(url + path, {
  method: "POST",
  headers: { "Content-Type": "application/json" },
  body: JSON.stringify(body),
});
let up = false;
for (let i = 0; i < 120 && !up; i++) {
  up = await fetch(url + "/health").then(r => r.ok, () => false);
  if (!up) await new Promise(r => setTimeout(r, 1000));
}
if (!up) { console.error("rssmonster: the server never became healthy"); process.exit(1); }

const reg = await post("/auth/register", { username, password, password_repeat: password });
console.log(`rssmonster: register answered ${reg.status} for ${username}: ${await reg.text()}`);
if (reg.status !== 201 && reg.status !== 409) process.exit(1);

const login = await post("/auth/login", { username, password });
const body = await login.json().catch(() => ({}));
if (login.status !== 200) { console.error(`rssmonster: login answered ${login.status}`); process.exit(1); }
console.log(`rssmonster: ${username} signs in, role ${body.user?.role ?? body.role ?? "?"}`);

// A new account opens on the "Getting started" feed picker until it is
// dismissed; dismiss it once, as its own "Skip for now" button does, so the
// admin lands on the reader. Feeds are added from the sidebar.
if (reg.status === 201) {
  const skip = await fetch(url + "/setting/onboarding", {
    method: "PATCH",
    headers: { Authorization: `Bearer ${body.token}` },
  });
  console.log(`rssmonster: getting-started skipped: ${skip.status}`);
  if (skip.status !== 200) process.exit(1);
}
process.exit(0);
'
