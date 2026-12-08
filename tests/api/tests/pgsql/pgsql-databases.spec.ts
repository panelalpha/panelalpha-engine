import { expect, test } from '@/fixtures/test-options';
import { CleanupSteps } from '@/helpers/cleanup-step';
import { expectStatus } from '@/helpers/expect-status';
import { rand } from '@/helpers/random';
import { waitForCondition } from '@/helpers/retry';
import { pgsqlDatabaseListSchema, pgsqlDatabaseSchema, pgsqlServerInfoSchema } from '@/schemas';
import { skipUnlessPgsqlEnabled } from '@/helpers/pgsql-helpers';

/** PostgreSQL's identifier limit minus the `:owner` suffix of the database's owner role. */
const MAX_DATABASE_NAME = 57;

/** The `problems` array of a 422, for asserting on its machine-readable codes. */
async function problemsOf(response: { json(): Promise<unknown> }): Promise<unknown[]> {
  return ((await response.json()) as { problems?: unknown[] }).problems ?? [];
}

test.beforeEach(async ({ api, setupUser }) => {
  await skipUnlessPgsqlEnabled(api, setupUser.username);
});

test.describe('PostgreSQL databases', () => {
  test('server info names the shared PostgreSQL host and port', async ({ api, setupUser }) => {
    const info = pgsqlServerInfoSchema.parse(await api.getPgsqlServerInfo(setupUser.username));
    expect(info.data.host).toBe('database-pgsql.shared-hosting.palocal');
    expect(info.data.port).toBe('5432');
  });

  test('a database is created under the project prefix, listed with its size, and deleted', async ({
    api,
    pgsqlFactory,
    settings,
    setupUser,
  }, testInfo) => {
    const requested = rand('db');
    const created = await api.createPgsqlDatabase(setupUser.username, requested);
    const database = pgsqlDatabaseSchema.parse(created.data).database;
    const cleanup = new CleanupSteps(testInfo);

    try {
      expect(database, 'the engine adds the project prefix').toBe(
        `${setupUser.username}_${requested}`
      );
      expect(
        pgsqlDatabaseSchema.parse((await api.getPgsqlDatabase(setupUser.username, database)).data)
          .database
      ).toBe(database);
      expect(
        (await api.getPgsqlDatabase(setupUser.username, requested)).data.database,
        'the unprefixed name resolves to the same database'
      ).toBe(database);

      const listed = pgsqlDatabaseListSchema.parse(
        await api.listPgsqlDatabases(setupUser.username)
      );
      const entry = listed.data.find((row) => row.database === database);
      expect(entry, `${database} is listed`).toBeDefined();
      expect(
        entry!.size_bytes,
        'an empty database still takes space on the server'
      ).toBeGreaterThan(0);

      await api.deletePgsqlDatabase(setupUser.username, database);

      let names: string[] = [];
      await waitForCondition(
        async () => {
          names = (await api.listPgsqlDatabases(setupUser.username)).data.map(
            (row) => row.database
          );
          return !names.includes(database);
        },
        {
          timeout: settings.timing.propagationDelay,
          interval: 500,
          message: `Database ${database} still listed after delete`,
          describeLast: () => `listed databases: ${names.join(', ') || '(none)'}`,
        }
      );
    } catch (error) {
      cleanup.bodyFailed(error);
      throw error;
    } finally {
      await cleanup.run('delete the database the test created', () =>
        pgsqlFactory.deleteDatabase(setupUser.username, database)
      );
      await cleanup.finish();
    }
  });

  for (const method of ['get', 'delete'] as const) {
    test(`${method === 'get' ? 'reading' : 'deleting'} an unknown database returns 404`, async ({
      authedRequest,
      setupUser,
    }) => {
      const path = `projects/${setupUser.username}/pgsql/databases/nonexistent_db_xyz`;
      const response =
        method === 'get' ? await authedRequest.get(path) : await authedRequest.delete(path);
      await expectStatus(response, 404);
    });
  }

  test('creating the same database twice is refused as name_taken', async ({
    authedRequest,
    pgsqlFactory,
    setupUser,
  }) => {
    const requested = rand('dup');
    const database = await pgsqlFactory.createDatabase(setupUser.username, requested);

    try {
      const response = await authedRequest.post(`projects/${setupUser.username}/pgsql/databases`, {
        data: { name: requested },
      });
      await expectStatus(response, 422);
      expect(await problemsOf(response)).toContainEqual(
        expect.objectContaining({ field: 'name', code: 'name_taken' })
      );
    } finally {
      await pgsqlFactory.deleteDatabase(setupUser.username, database);
    }
  });

  const invalidNames = [
    ['empty', '', 'name_required'],
    ['containing a space', 'db with space', 'name_regex'],
    ['containing a dollar sign', 'db$', 'name_regex'],
    ['starting with a digit', '1db', 'name_regex'],
    ['containing a quote', 'db"x', 'name_regex'],
    ['over the request limit', 'x'.repeat(MAX_DATABASE_NAME + 1), 'name_max'],
  ] as const;

  for (const [label, name, code] of invalidNames) {
    test(`a database name ${label} is refused as ${code}`, async ({
      api,
      authedRequest,
      setupUser,
    }) => {
      const before = (await api.listPgsqlDatabases(setupUser.username)).data.length;
      const response = await authedRequest.post(`projects/${setupUser.username}/pgsql/databases`, {
        data: { name },
      });
      await expectStatus(response, 422);
      expect(await problemsOf(response)).toContainEqual(
        expect.objectContaining({ field: 'name', code })
      );
      expect((await api.listPgsqlDatabases(setupUser.username)).data.length).toBe(before);
    });
  }

  test('a name that only exceeds the limit with the prefix is refused as name_too_long', async ({
    authedRequest,
    setupUser,
  }) => {
    const prefix = `${setupUser.username}_`;
    const name = 'x'.repeat(MAX_DATABASE_NAME - prefix.length + 1);
    const response = await authedRequest.post(`projects/${setupUser.username}/pgsql/databases`, {
      data: { name },
    });
    await expectStatus(response, 422);
    expect(await problemsOf(response)).toContainEqual(
      expect.objectContaining({ field: 'name', code: 'name_too_long' })
    );
  });

  test('a name exactly at the limit with the prefix is accepted', async ({
    api,
    pgsqlFactory,
    setupUser,
  }) => {
    const prefix = `${setupUser.username}_`;
    const database = await pgsqlFactory.createDatabase(
      setupUser.username,
      'x'.repeat(MAX_DATABASE_NAME - prefix.length)
    );

    try {
      expect(database.length).toBe(MAX_DATABASE_NAME);
      expect((await api.getPgsqlDatabase(setupUser.username, database)).data.database).toBe(
        database
      );
    } finally {
      await pgsqlFactory.deleteDatabase(setupUser.username, database);
    }
  });

  /**
   * A name PostgreSQL itself uses is only ever created under the project prefix,
   * so the server's own database of that name is out of reach.
   */
  for (const name of ['template1', 'postgres', 'pg_catalog']) {
    test(`asking for ${name} creates a prefixed database of the project`, async ({
      api,
      pgsqlFactory,
      setupUser,
    }) => {
      const database = await pgsqlFactory.createDatabase(setupUser.username, name);

      try {
        expect(database).toBe(`${setupUser.username}_${name}`);
        expect((await api.getPgsqlDatabase(setupUser.username, database)).data.database).toBe(
          database
        );
      } finally {
        await pgsqlFactory.deleteDatabase(setupUser.username, database);
      }
    });
  }
});

test.describe('PostgreSQL database limit', () => {
  test('pgsql_databases_limit caps creation and the usage counter follows', async ({
    api,
    authedRequest,
    pgsqlFactory,
    userFactory,
  }) => {
    const project = await userFactory.createSimpleUser();

    await test.step('the limit round-trips through the project config', async () => {
      await api.updateUser(project.username, { pgsql_databases_limit: 1 });
      const { data } = await api.getUser(project.username);
      expect(data.config ?? data.details ?? {}).toMatchObject({
        pgsql_databases_limit: 1,
      });
    });

    const usage = await api.getUserUsage(project.username);
    expect(usage.pgsql_databases).toEqual({ usage: 0, maximum: 1 });

    const database = await pgsqlFactory.createDatabase(project.username, rand('lim'));
    try {
      expect((await api.getUserUsage(project.username)).pgsql_databases).toEqual({
        usage: 1,
        maximum: 1,
      });

      const refused = await authedRequest.post(`projects/${project.username}/pgsql/databases`, {
        data: { name: rand('over') },
      });
      await expectStatus(refused, 422);
      expect(await refused.json()).toMatchObject({ error_type: 'pgsql_databases_limit_reached' });
      expect((await api.listPgsqlDatabases(project.username)).data).toHaveLength(1);
    } finally {
      await pgsqlFactory.deleteDatabase(project.username, database);
    }

    expect((await api.getUserUsage(project.username)).pgsql_databases.usage).toBe(0);
  });
});
