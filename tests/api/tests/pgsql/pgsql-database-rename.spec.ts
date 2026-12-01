import { expect, test } from '@/fixtures/test-options';
import { CleanupSteps } from '@/helpers/cleanup-step';
import { expectStatus } from '@/helpers/expect-status';
import { rand } from '@/helpers/random';
import { skipUnlessPgsqlEnabled } from '@/helpers/pgsql-helpers';

test.beforeEach(async ({ api, setupUser }) => {
  await skipUnlessPgsqlEnabled(api, setupUser.username);
});

/**
 * PUT /projects/{username}/pgsql/databases/{dbname}/rename answers 202 with a
 * task. The task renames the database on the server, rewrites the stored row
 * and keeps every grant of the project's users.
 */
test.describe('PostgreSQL database rename', () => {
  test('a database is renamed and its grants follow', async ({
    api,
    authedRequest,
    pgsqlFactory,
    setupUser,
  }, testInfo) => {
    const database = await pgsqlFactory.createDatabase(setupUser.username, rand('rn'));
    const reader = await pgsqlFactory.createUser(setupUser.username, rand('rr'));
    const owner = await pgsqlFactory.createUser(setupUser.username, rand('ro'));
    const cleanup = new CleanupSteps(testInfo);
    let current = database;

    try {
      await api.updatePgsqlPrivileges(setupUser.username, reader.user, database, [
        'SELECT',
        'INSERT',
      ]);
      await api.updatePgsqlPrivileges(setupUser.username, owner.user, database, ['ALL PRIVILEGES']);

      const requested = rand('rnnew');
      const task = await api.renamePgsqlDatabase(setupUser.username, database, requested);
      const details = task.details as { action?: string; from?: string; to?: string };
      expect(details.action, 'the task says which operation it ran').toBe('pgsql_database_rename');
      expect(details.from, 'the task names the database it moved').toBe(database);
      expect(details.to, 'the task names the new, prefixed database').toBe(
        `${setupUser.username}_${requested}`
      );
      current = details.to!;
      const renamed = current;

      await test.step('the new name is stored and the old one is gone', async () => {
        expect((await api.getPgsqlDatabase(setupUser.username, renamed)).data.database).toBe(
          renamed
        );
        const names = (await api.listPgsqlDatabases(setupUser.username)).data.map(
          (row) => row.database
        );
        expect(names).toContain(renamed);
        expect(names).not.toContain(database);
        await expectStatus(
          await authedRequest.get(
            `projects/${setupUser.username}/pgsql/databases/${encodeURIComponent(database)}`
          ),
          404
        );
      });

      await test.step('every grant moved with the database', async () => {
        expect((await api.getPgsqlPrivileges(setupUser.username, reader.user, renamed)).data).toBe(
          'SELECT, INSERT'
        );
        expect((await api.getPgsqlPrivileges(setupUser.username, owner.user, renamed)).data).toBe(
          'ALL PRIVILEGES'
        );
        await expectStatus(
          await authedRequest.get(
            `projects/${setupUser.username}/pgsql/privileges/${reader.user}/${encodeURIComponent(database)}`
          ),
          404
        );
      });
    } catch (error) {
      cleanup.bodyFailed(error);
      throw error;
    } finally {
      await cleanup.run('delete the PostgreSQL users the test created', async () => {
        await pgsqlFactory.deleteUser(setupUser.username, reader.user);
        await pgsqlFactory.deleteUser(setupUser.username, owner.user);
      });
      await cleanup.run('delete the database the test created', () =>
        pgsqlFactory.deleteDatabase(setupUser.username, current)
      );
      await cleanup.finish();
    }
  });

  test('renaming onto an existing database is refused', async ({
    api,
    authedRequest,
    pgsqlFactory,
    setupUser,
  }) => {
    const database = await pgsqlFactory.createDatabase(setupUser.username, rand('rt'));
    const occupant = await pgsqlFactory.createDatabase(setupUser.username, rand('ro'));

    try {
      const response = await authedRequest.put(
        `projects/${setupUser.username}/pgsql/databases/${encodeURIComponent(database)}/rename`,
        { data: { name: occupant } }
      );

      await expectStatus(response, 422, await response.text());
      expect(((await response.json()) as { problems?: unknown[] }).problems).toContainEqual(
        expect.objectContaining({ field: 'name', code: 'name_taken' })
      );
      expect((await api.getPgsqlDatabase(setupUser.username, database)).data.database).toBe(
        database
      );
    } finally {
      await pgsqlFactory.deleteDatabase(setupUser.username, database);
      await pgsqlFactory.deleteDatabase(setupUser.username, occupant);
    }
  });

  test('a name over the limit with the prefix is refused', async ({
    authedRequest,
    pgsqlFactory,
    setupUser,
  }) => {
    const database = await pgsqlFactory.createDatabase(setupUser.username, rand('rl'));
    const name = 'x'.repeat(57 - `${setupUser.username}_`.length + 1);

    try {
      const response = await authedRequest.put(
        `projects/${setupUser.username}/pgsql/databases/${encodeURIComponent(database)}/rename`,
        { data: { name } }
      );

      await expectStatus(response, 422, await response.text());
      expect(((await response.json()) as { problems?: unknown[] }).problems).toContainEqual(
        expect.objectContaining({ field: 'name', code: 'name_too_long' })
      );
    } finally {
      await pgsqlFactory.deleteDatabase(setupUser.username, database);
    }
  });

  test('renaming an unknown database returns 404', async ({ authedRequest, setupUser }) => {
    const response = await authedRequest.put(
      `projects/${setupUser.username}/pgsql/databases/nonexistent_db_xyz/rename`,
      { data: { name: rand('rx') } }
    );
    await expectStatus(response, 404);
  });
});
