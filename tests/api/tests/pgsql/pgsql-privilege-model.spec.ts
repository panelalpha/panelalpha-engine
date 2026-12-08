import { expect, test } from '@/fixtures/test-options';
import type { EngineApi } from '@/clients/engine-api';
import { CleanupSteps } from '@/helpers/cleanup-step';
import type { HostExec, HostExecResult } from '@/helpers/host-exec';
import { skipUnless } from '@/helpers/test-helpers';
import type { PgsqlCredentials, PgsqlFactory } from '@/test-data/factories';
import { skipUnlessPgsqlEnabled } from '@/helpers/pgsql-helpers';

const ENGINE_COMPOSE_FILE = '/opt/panelalpha/shared-hosting/docker-compose.yml';
const HOST_EXEC_SKIP =
  'pae-artisan is not reachable from this runner. The test logs in to sites-pgsql.';

/** One login of a project user to a project database, made the way an application makes it. */
interface Login {
  host: string;
  database: string;
  credentials: PgsqlCredentials;
}

/**
 * Runs `sql` with psql inside sites-pgsql as the given user, over TCP to the
 * address server-info reports, so the password is checked (loopback is trust).
 */
async function psql(hostExec: HostExec, login: Login, sql: string): Promise<HostExecResult> {
  return hostExec.run('docker', [
    'compose',
    '-f',
    ENGINE_COMPOSE_FILE,
    'exec',
    '-T',
    '-e',
    `PGPASSWORD=${login.credentials.password}`,
    'sites-pgsql',
    'psql',
    '-h',
    login.host,
    '-U',
    login.credentials.user,
    '-d',
    login.database,
    '-X',
    '-q',
    '-t',
    '-A',
    '-v',
    'ON_ERROR_STOP=1',
    '-c',
    sql,
  ]);
}

/** Runs `sql` and returns its unaligned rows; fails the test when psql does. */
async function query(hostExec: HostExec, login: Login, sql: string): Promise<string> {
  const result = await psql(hostExec, login, sql);
  expect(result.exitCode, `${login.credentials.user}: ${sql}\n${result.stderr}`).toBe(0);
  return result.stdout.trim();
}

/** Runs `sql`, expects psql to fail, and returns what it printed on stderr. */
async function refusal(hostExec: HostExec, login: Login, sql: string): Promise<string> {
  const result = await psql(hostExec, login, sql);
  expect(result.exitCode, `${login.credentials.user} was allowed: ${sql}`).not.toBe(0);
  return result.stderr;
}

interface Fixture {
  host: string;
  database: string;
  owner: PgsqlCredentials;
  reader: PgsqlCredentials;
  stranger: PgsqlCredentials;
}

/**
 * A database with three users of the project: one with ALL PRIVILEGES, one
 * with SELECT only, and one with nothing on it.
 */
async function buildFixture(
  api: EngineApi,
  pgsqlFactory: PgsqlFactory,
  username: string,
  created: { database?: string; users: string[] }
): Promise<Fixture> {
  const host = (await api.getPgsqlServerInfo(username)).data.host;
  const database = await pgsqlFactory.createDatabase(username);
  created.database = database;
  const owner = await pgsqlFactory.createUser(username);
  created.users.push(owner.user);
  const reader = await pgsqlFactory.createUser(username);
  created.users.push(reader.user);
  const stranger = await pgsqlFactory.createUser(username);
  created.users.push(stranger.user);

  await api.updatePgsqlPrivileges(username, owner.user, database, ['ALL PRIVILEGES']);
  await api.updatePgsqlPrivileges(username, reader.user, database, ['SELECT']);

  return { host, database, owner, reader, stranger };
}

test.beforeEach(async ({ api, setupUser }) => {
  await skipUnlessPgsqlEnabled(api, setupUser.username);
});

/**
 * The grants the API reports are the ones PostgreSQL enforces: each project
 * user logs in to sites-pgsql with its own password and is allowed exactly
 * what its privileges say.
 */
test.describe('PostgreSQL privileges are enforced by the server', () => {
  test('ALL PRIVILEGES owns the database, SELECT only reads, no privilege cannot connect', async ({
    api,
    hostExec,
    pgsqlFactory,
    setupUser,
  }, testInfo) => {
    skipUnless(hostExec, HOST_EXEC_SKIP);
    const created: { database?: string; users: string[] } = { users: [] };
    const cleanup = new CleanupSteps(testInfo);

    try {
      const fx = await buildFixture(api, pgsqlFactory, setupUser.username, created);
      const as = (credentials: PgsqlCredentials): Login => ({
        host: fx.host,
        database: fx.database,
        credentials,
      });

      await test.step('the ALL PRIVILEGES user works as the database owner role', async () => {
        expect(await query(hostExec, as(fx.owner), 'SELECT session_user, current_user')).toBe(
          `${fx.owner.user}|${fx.database}:owner`
        );
        await query(
          hostExec,
          as(fx.owner),
          'CREATE TABLE pa_probe (id int PRIMARY KEY); INSERT INTO pa_probe VALUES (1), (2)'
        );
        expect(
          await query(
            hostExec,
            as(fx.owner),
            "SELECT tableowner FROM pg_tables WHERE tablename = 'pa_probe'"
          ),
          'what it creates belongs to the database, not to the user'
        ).toBe(`${fx.database}:owner`);
      });

      await test.step('the SELECT user reads a table created after its grant', async () => {
        expect(await query(hostExec, as(fx.reader), 'SELECT count(*) FROM pa_probe')).toBe('2');
        expect(await query(hostExec, as(fx.reader), 'SELECT current_user')).toBe(fx.reader.user);
      });

      await test.step('the SELECT user cannot write or change the schema', async () => {
        expect(await refusal(hostExec, as(fx.reader), 'INSERT INTO pa_probe VALUES (3)')).toMatch(
          /permission denied/i
        );
        expect(await refusal(hostExec, as(fx.reader), 'DELETE FROM pa_probe')).toMatch(
          /permission denied/i
        );
        expect(await refusal(hostExec, as(fx.reader), 'CREATE TABLE pa_reader (id int)')).toMatch(
          /permission denied/i
        );
        expect(await query(hostExec, as(fx.owner), 'SELECT count(*) FROM pa_probe')).toBe('2');
      });

      await test.step('a user with no privileges on the database cannot connect', async () => {
        expect(await refusal(hostExec, as(fx.stranger), 'SELECT 1')).toMatch(
          /permission denied for database|not have CONNECT privilege/i
        );
      });

      await test.step('narrowing ALL PRIVILEGES to SELECT takes the owner role away', async () => {
        await api.updatePgsqlPrivileges(setupUser.username, fx.owner.user, fx.database, ['SELECT']);
        expect(await query(hostExec, as(fx.owner), 'SELECT current_user')).toBe(fx.owner.user);
        expect(await query(hostExec, as(fx.owner), 'SELECT count(*) FROM pa_probe')).toBe('2');
        expect(await refusal(hostExec, as(fx.owner), 'DROP TABLE pa_probe')).toMatch(
          /must be owner|permission denied/i
        );
      });

      await test.step('revoking the grant shuts the user out', async () => {
        await api.deletePgsqlPrivileges(setupUser.username, fx.reader.user, fx.database);
        expect(await refusal(hostExec, as(fx.reader), 'SELECT 1')).toMatch(
          /permission denied for database|not have CONNECT privilege/i
        );
      });
    } catch (error) {
      cleanup.bodyFailed(error);
      throw error;
    } finally {
      await cleanup.run('delete the PostgreSQL users the test created', async () => {
        for (const user of created.users) {
          await pgsqlFactory.deleteUser(setupUser.username, user);
        }
      });
      if (created.database !== undefined) {
        await cleanup.run('delete the database the test created', () =>
          pgsqlFactory.deleteDatabase(setupUser.username, created.database!)
        );
      }
      await cleanup.finish();
    }
  });

  test('a password change and a rename take effect on the server', async ({
    api,
    hostExec,
    pgsqlFactory,
    setupUser,
  }, testInfo) => {
    skipUnless(hostExec, HOST_EXEC_SKIP);
    const created: { database?: string; users: string[] } = { users: [] };
    const cleanup = new CleanupSteps(testInfo);

    try {
      const fx = await buildFixture(api, pgsqlFactory, setupUser.username, created);
      const login = (credentials: PgsqlCredentials): Login => ({
        host: fx.host,
        database: fx.database,
        credentials,
      });
      const before = fx.reader;

      await test.step('a wrong password is refused', async () => {
        expect(
          await refusal(hostExec, login({ ...before, password: 'NotThePassword123!' }), 'SELECT 1')
        ).toMatch(/password authentication failed/i);
      });

      const changed = await test.step('only the new password works after a change', async () => {
        const password = pgsqlFactory.generatePassword();
        await api.changePgsqlUserPassword(setupUser.username, before.user, password);
        expect(await refusal(hostExec, login(before), 'SELECT 1')).toMatch(
          /password authentication failed/i
        );
        const next = { user: before.user, password };
        expect(await query(hostExec, login(next), 'SELECT current_user')).toBe(before.user);
        return next;
      });

      await test.step('a renamed user logs in under its new name and keeps its grant', async () => {
        const renamed = (
          await api.renamePgsqlUser(setupUser.username, changed.user, `${changed.user}r`)
        ).data.user;
        created.users = created.users.map((user) => (user === changed.user ? renamed : user));
        expect(await refusal(hostExec, login(changed), 'SELECT 1')).toMatch(
          /password authentication failed|role .* does not exist/i
        );
        expect(
          await query(hostExec, login({ ...changed, user: renamed }), 'SELECT current_user')
        ).toBe(renamed);
        expect((await api.getPgsqlPrivileges(setupUser.username, renamed, fx.database)).data).toBe(
          'SELECT'
        );
      });
    } catch (error) {
      cleanup.bodyFailed(error);
      throw error;
    } finally {
      await cleanup.run('delete the PostgreSQL users the test created', async () => {
        for (const user of created.users) {
          await pgsqlFactory.deleteUser(setupUser.username, user);
        }
      });
      if (created.database !== undefined) {
        await cleanup.run('delete the database the test created', () =>
          pgsqlFactory.deleteDatabase(setupUser.username, created.database!)
        );
      }
      await cleanup.finish();
    }
  });
});
