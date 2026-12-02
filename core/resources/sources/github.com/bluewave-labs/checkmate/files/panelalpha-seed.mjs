#!/usr/bin/env node
// Completes Checkmate's own first-run setup with the login from
// ~/.panelalpha/app-credentials.env: POST /api/v1/auth/register makes the first
// account the super admin, which also closes registration to anyone without an
// invite token. This runs in the app's own image, whose server the seed
// container started privately on 127.0.0.1:52345 (no published port) against
// the same MongoDB, before the checkmate service starts: nobody else can
// register first. On a database that already has a super admin it only checks
// that the stored login still signs in, and changes nothing.
//
// The values never reach a command line: they are read from the environment.

const base = "http://127.0.0.1:52345/api/v1";
const email = (process.env.CHECKMATE_ADMIN_EMAIL ?? "").trim();
const password = process.env.CHECKMATE_ADMIN_PASSWORD ?? "";
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

if (!email || !password) {
	console.error("checkmate: CHECKMATE_ADMIN_EMAIL / CHECKMATE_ADMIN_PASSWORD missing");
	process.exit(1);
}

// No credentials and no secrets in anything this prints.
const call = async (path, init) => {
	const res = await fetch(base + path, init);
	const body = await res.json().catch(() => ({}));
	return { status: res.status, body };
};

// /api/v1/health carries no auth rate limit; /auth/* allows 15 requests a
// minute per address, which polling would exhaust.
let up = false;
for (let i = 0; i < 180 && !up; i++) {
	up = await call("/health").then((r) => r.status === 200, () => false);
	if (!up) await sleep(1000);
}
if (!up) {
	console.error("checkmate: the server never answered /api/v1/health");
	process.exit(1);
}

const exists = await call("/auth/users/superadmin");
if (exists.status !== 200 || typeof exists.body?.data !== "boolean") {
	console.error(`checkmate: /auth/users/superadmin answered ${exists.status}`);
	process.exit(1);
}

if (exists.body.data === true) {
	console.log("checkmate: a super admin already exists; leaving it alone");
} else {
	const reg = await call("/auth/register", {
		method: "POST",
		headers: { "Content-Type": "application/json" },
		body: JSON.stringify({
			user: { firstName: "Admin", lastName: "User", email, password },
		}),
	});
	if (reg.status !== 200 || reg.body?.success !== true) {
		console.error(`checkmate: register answered ${reg.status}: ${JSON.stringify(reg.body)}`);
		process.exit(1);
	}
	console.log(`checkmate: super admin ${email} created (role ${reg.body?.data?.user?.role ?? "?"})`);
}

// Prove the login works, whichever path got here.
const login = await call("/auth/login", {
	method: "POST",
	headers: { "Content-Type": "application/json" },
	body: JSON.stringify({ email, password }),
});
const signedIn = login.status === 200 && login.body?.success === true;
if (exists.body.data === true && !signedIn) {
	// The owner changed the password; overwriting it is not this seed's job.
	console.log(`checkmate: ${email} does not sign in with the stored password; the account was left as it is`);
} else if (!signedIn) {
	console.error(`checkmate: login answered ${login.status} for ${email}`);
	process.exit(1);
} else {
	console.log(`checkmate: ${email} signs in (role ${login.body?.data?.user?.role ?? "?"})`);
}

const after = await call("/auth/users/superadmin");
if (after.body?.data !== true) {
	console.error("checkmate: no super admin exists after the seed");
	process.exit(1);
}
console.log("checkmate: setup complete; /register now needs an invite token");
