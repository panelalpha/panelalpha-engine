// Makes sure 4ga Boards has the admin the engine generated
// (DEFAULT_ADMIN_USERNAME / _EMAIL / _PASSWORD from ~/.panelalpha/app-credentials.env).
// Runs after `node db/init.js`, which migrates and, on a database it creates,
// runs the app's own seed (db/seeds/default.js) with those same variables.
// For a database that already existed (an account deployed before this recipe,
// whose only admin is the public demo/demo) it adds the admin the same way that
// seed does. An existing admin is left as it is.
const bcrypt = require('bcrypt');
const initKnex = require('knex');
const knexfile = require('./db/knexfile');

const username = (process.env.DEFAULT_ADMIN_USERNAME || '').toLowerCase();
const email = (process.env.DEFAULT_ADMIN_EMAIL || '').toLowerCase();
const password = process.env.DEFAULT_ADMIN_PASSWORD || '';
if (!username || !email || !password) {
  console.error('4gaboards: DEFAULT_ADMIN_USERNAME, DEFAULT_ADMIN_EMAIL and DEFAULT_ADMIN_PASSWORD are required');
  process.exit(1);
}

const knex = initKnex(knexfile);

(async () => {
  try {
    const existing = await knex('user_account')
      .whereNull('deletedAt')
      .andWhere((q) => q.where({ username }).orWhere({ email }))
      .first('id', 'username', 'isAdmin');
    if (existing) {
      console.log(`4gaboards: admin ${existing.username} is there`);
      return;
    }
    const date = new Date().toUTCString();
    const [user] = await knex('user_account')
      .insert({
        email,
        password: bcrypt.hashSync(password, 10),
        isAdmin: true,
        name: process.env.DEFAULT_ADMIN_NAME || 'Admin',
        username,
        createdAt: date,
        createdById: 0,
      })
      .returning(['id']);
    await knex('user_account').where({ id: user.id }).update({ createdById: user.id });
    console.log(`4gaboards: created admin ${username}`);
  } catch (error) {
    process.exitCode = 1;
    throw error;
  } finally {
    await knex.destroy();
  }
})();
