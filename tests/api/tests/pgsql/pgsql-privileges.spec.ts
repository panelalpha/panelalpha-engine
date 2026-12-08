import { expect, test } from '@/fixtures/test-options';
import { CleanupSteps } from '@/helpers/cleanup-step';
import { expectStatus } from '@/helpers/expect-status';
import { rand } from '@/helpers/random';
import { pgsqlPrivilegesSchema } from '@/schemas';
import { skipUnlessPgsqlEnabled } from '@/helpers/pgsql-helpers';

test.beforeEach(async ({ api, setupUser }) => {
  await skipUnlessPgsqlEnabled(api, setupUser.username);
});

/**
 * Privileges only exist for a (user, database) pair of one project, so each
 * test builds both, exercises the grant, and tears the pair down again.
 */
test.describe('PostgreSQL privileges', () => {
  test('a grant can be read back, narrowed, widened to ALL PRIVILEGES, and revoked', async ({
    api,
    pgsqlFactory,
    setupUser,
  }, testInfo) => {
    const database = await pgsqlFactory.createDatabase(setupUser.username);
    const { user } = await pgsqlFactory.createUser(setupUser.username);
    const cleanup = new CleanupSteps(testInfo);

    const held = async (): Promise<string> =>
      pgsqlPrivilegesSchema.parse(await api.getPgsqlPrivileges(setupUser.username, user, database))
        .data;

    try {
      expect(await held(), 'a new user holds nothing on the database').toBe('');

      await api.updatePgsqlPrivileges(setupUser.username, user, database, [
        'SELECT',
        'INSERT',
        'UPDATE',
        'DELETE',
      ]);
      expect(await held()).toBe('SELECT, INSERT, UPDATE, DELETE');

      await api.updatePgsqlPrivileges(setupUser.username, user, database, ['INSERT', 'SELECT']);
      expect(await held(), 'a PUT replaces the grant, reported in a fixed order').toBe(
        'SELECT, INSERT'
      );

      await api.updatePgsqlPrivileges(setupUser.username, user, database, ['SELECT', 'TEMPORARY']);
      expect(await held()).toBe('SELECT, TEMPORARY');

      await api.updatePgsqlPrivileges(setupUser.username, user, database, ['ALL PRIVILEGES']);
      expect(await held()).toBe('ALL PRIVILEGES');

      await api.deletePgsqlPrivileges(setupUser.username, user, database);
      expect(await held(), 'nothing is left after the revoke').toBe('');
    } catch (error) {
      cleanup.bodyFailed(error);
      throw error;
    } finally {
      await cleanup.run('delete the PostgreSQL user the test created', () =>
        pgsqlFactory.deleteUser(setupUser.username, user)
      );
      await cleanup.run('delete the database the test created', () =>
        pgsqlFactory.deleteDatabase(setupUser.username, database)
      );
      await cleanup.finish();
    }
  });

  test('every table privilege is accepted and reported back', async ({
    api,
    pgsqlFactory,
    setupUser,
  }, testInfo) => {
    const all = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'];
    const database = await pgsqlFactory.createDatabase(setupUser.username);
    const { user } = await pgsqlFactory.createUser(setupUser.username);
    const cleanup = new CleanupSteps(testInfo);

    try {
      await api.updatePgsqlPrivileges(setupUser.username, user, database, [...all, 'TEMPORARY']);
      expect((await api.getPgsqlPrivileges(setupUser.username, user, database)).data).toBe(
        [...all, 'TEMPORARY'].join(', ')
      );
    } catch (error) {
      cleanup.bodyFailed(error);
      throw error;
    } finally {
      await cleanup.run('delete the PostgreSQL user the test created', () =>
        pgsqlFactory.deleteUser(setupUser.username, user)
      );
      await cleanup.run('delete the database the test created', () =>
        pgsqlFactory.deleteDatabase(setupUser.username, database)
      );
      await cleanup.finish();
    }
  });

  const invalidPrivileges = [
    ['an unknown privilege', 'INVALID_PRIV'],
    ['a known privilege beside an unknown one', 'SELECT,DROP'],
    ['a MySQL-only privilege', 'CREATE VIEW'],
    ['an empty list', ''],
  ] as const;

  for (const [label, privileges] of invalidPrivileges) {
    test(`${label} is refused and leaves the grant as it was`, async ({
      api,
      authedRequest,
      pgsqlFactory,
      setupUser,
    }, testInfo) => {
      const database = await pgsqlFactory.createDatabase(setupUser.username);
      const { user } = await pgsqlFactory.createUser(setupUser.username);
      const cleanup = new CleanupSteps(testInfo);

      try {
        await api.updatePgsqlPrivileges(setupUser.username, user, database, ['SELECT']);

        const response = await authedRequest.put(
          `projects/${setupUser.username}/pgsql/privileges/${user}/${database}`,
          { data: { privileges } }
        );
        await expectStatus(response, 422);
        expect(((await response.json()) as { problems?: unknown[] }).problems).toContainEqual(
          expect.objectContaining({ field: 'privileges' })
        );
        expect((await api.getPgsqlPrivileges(setupUser.username, user, database)).data).toBe(
          'SELECT'
        );
      } catch (error) {
        cleanup.bodyFailed(error);
        throw error;
      } finally {
        await cleanup.run('delete the PostgreSQL user the test created', () =>
          pgsqlFactory.deleteUser(setupUser.username, user)
        );
        await cleanup.run('delete the database the test created', () =>
          pgsqlFactory.deleteDatabase(setupUser.username, database)
        );
        await cleanup.finish();
      }
    });
  }

  const unknownPairOperations = ['get', 'put', 'delete'] as const;

  for (const method of unknownPairOperations) {
    test(`${method.toUpperCase()} on a pair with an unknown database returns 404`, async ({
      authedRequest,
      pgsqlFactory,
      setupUser,
    }) => {
      const { user } = await pgsqlFactory.createUser(setupUser.username);
      const path = `projects/${setupUser.username}/pgsql/privileges/${user}/${rand('missing')}`;

      try {
        const response =
          method === 'get'
            ? await authedRequest.get(path)
            : method === 'put'
              ? await authedRequest.put(path, { data: { privileges: 'SELECT' } })
              : await authedRequest.delete(path);
        await expectStatus(response, 404);
      } finally {
        await pgsqlFactory.deleteUser(setupUser.username, user);
      }
    });
  }

  test('a pair with an unknown user returns 404', async ({
    authedRequest,
    pgsqlFactory,
    setupUser,
  }) => {
    const database = await pgsqlFactory.createDatabase(setupUser.username);

    try {
      await expectStatus(
        await authedRequest.get(
          `projects/${setupUser.username}/pgsql/privileges/${rand('nouser')}/${database}`
        ),
        404
      );
    } finally {
      await pgsqlFactory.deleteDatabase(setupUser.username, database);
    }
  });
});
