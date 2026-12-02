// Creates LibreChat's first account (the first registered user becomes ADMIN)
// with the login the engine generated into ~/.panelalpha/app-credentials.env,
// the way upstream's config/create-user.js does: the app's own registerUser
// against MongoDB, e-mail marked verified. Mounted as config/panelalpha-seed.js
// so it resolves the app's modules like create-user.js. Runs before the app
// publishes its port; a database that already has a user is left alone, so a
// password the owner changed later is kept.
const path = require('path');
const mongoose = require('mongoose');
const { User } = require('@librechat/data-schemas').createModels(mongoose);
require('module-alias')({ base: path.resolve(__dirname, '..', 'api') });
const { registerUser } = require('~/server/services/AuthService');
const connect = require('./connect');

(async () => {
  const email = process.env.LIBRECHAT_ADMIN_EMAIL;
  const username = process.env.LIBRECHAT_ADMIN_USERNAME;
  const password = process.env.LIBRECHAT_ADMIN_PASSWORD;
  if (!email || !username || !password) {
    console.error('librechat: the login is missing from app-credentials.env');
    process.exit(1);
  }
  await connect();

  const users = await User.countDocuments();
  if (users > 0) {
    console.log(`librechat: ${users} account(s) exist; left alone`);
    process.exit(0);
  }

  const result = await registerUser(
    { email, password, name: 'Admin', username, confirm_password: password },
    { emailVerified: true },
  );
  const user = await User.findOne({ email }).lean();
  if (result.status !== 200 || !user) {
    console.error(`librechat: registerUser answered ${result.status}: ${result.message}`);
    process.exit(1);
  }
  console.log(`librechat: created ${email} (${user.role})`);
  process.exit(user.role === 'ADMIN' ? 0 : 1);
})().catch((err) => {
  console.error('librechat: seed failed:', err.message);
  process.exit(1);
});
