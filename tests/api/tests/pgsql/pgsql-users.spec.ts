import { expect, test } from '@/fixtures/test-options';
import { CleanupSteps } from '@/helpers/cleanup-step';
import { expectStatus } from '@/helpers/expect-status';
import { rand } from '@/helpers/random';
import { waitForCondition } from '@/helpers/retry';
import { pgsqlUserListSchema, pgsqlUserSchema } from '@/schemas';
import { skipUnlessPgsqlEnabled } from '@/helpers/pgsql-helpers';

/** The `problems` array of a 422, for asserting on its machine-readable codes. */
async function problemsOf(response: { json(): Promise<unknown> }): Promise<unknown[]> {
  return ((await response.json()) as { problems?: unknown[] }).problems ?? [];
}

test.beforeEach(async ({ api, setupUser }) => {
  await skipUnlessPgsqlEnabled(api, setupUser.username);
});

test.describe('PostgreSQL users', () => {
  test('the user list matches its schema', async ({ api, setupUser }) => {
    pgsqlUserListSchema.parse(await api.listPgsqlUsers(setupUser.username));
  });

  /**
   * The full account lifecycle in one pass: each step needs the name the
   * engine assigned in the previous one, and renaming changes it.
   */
  test('a user is created, renamed, given a new password, then deleted', async ({
    api,
    pgsqlFactory,
    settings,
    setupUser,
  }, testInfo) => {
    const requested = rand('pu');
    const created = await api.createPgsqlUser(
      setupUser.username,
      requested,
      pgsqlFactory.generatePassword()
    );
    let account = pgsqlUserSchema.parse(created.data).user;
    const cleanup = new CleanupSteps(testInfo);

    try {
      expect(account, 'the engine adds the project prefix').toBe(
        `${setupUser.username}_${requested}`
      );
      expect((await api.getPgsqlUser(setupUser.username, account)).data.user).toBe(account);

      const newName = rand('ren');
      const renamed = await api.renamePgsqlUser(setupUser.username, account, newName);
      expect(renamed.data.user).toBe(`${setupUser.username}_${newName}`);
      await expectStatus(
        await api.get(`projects/${setupUser.username}/pgsql/users/${account}`),
        404,
        'the old name is gone after the rename'
      );
      account = renamed.data.user;

      const changed = await api.changePgsqlUserPassword(
        setupUser.username,
        account,
        pgsqlFactory.generatePassword()
      );
      expect(changed.data.user).toBe(account);

      await api.deletePgsqlUser(setupUser.username, account);

      let names: string[] = [];
      await waitForCondition(
        async () => {
          names = (await api.listPgsqlUsers(setupUser.username)).data.map((row) => row.user);
          return !names.includes(account);
        },
        {
          timeout: settings.timing.propagationDelay,
          interval: 500,
          message: `PostgreSQL user ${account} still listed after delete`,
          describeLast: () => `listed users: ${names.join(', ') || '(none)'}`,
        }
      );
    } catch (error) {
      cleanup.bodyFailed(error);
      throw error;
    } finally {
      await cleanup.run('delete the PostgreSQL user the test created', () =>
        pgsqlFactory.deleteUser(setupUser.username, account)
      );
      await cleanup.finish();
    }
  });

  test('a listed user names the databases it holds privileges on', async ({
    api,
    pgsqlFactory,
    setupUser,
  }, testInfo) => {
    const database = await pgsqlFactory.createDatabase(setupUser.username);
    const { user } = await pgsqlFactory.createUser(setupUser.username);
    const cleanup = new CleanupSteps(testInfo);

    const listedDatabases = async (): Promise<string[] | undefined> =>
      pgsqlUserListSchema
        .parse(await api.listPgsqlUsers(setupUser.username))
        .data.find((row) => row.user === user)?.databases;

    try {
      expect(await listedDatabases(), 'a new user holds nothing').toEqual([]);

      await api.updatePgsqlPrivileges(setupUser.username, user, database, ['SELECT']);
      expect(await listedDatabases()).toEqual([database]);

      await api.deletePgsqlPrivileges(setupUser.username, user, database);
      expect(await listedDatabases(), 'a revoked grant is no longer listed').toEqual([]);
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

  const unknownUserOperations = [
    ['reading', 'get'],
    ['renaming', 'rename'],
    ['changing the password of', 'password'],
    ['deleting', 'delete'],
  ] as const;

  for (const [label, operation] of unknownUserOperations) {
    test(`${label} an unknown user returns 404`, async ({ authedRequest, setupUser }) => {
      const base = `projects/${setupUser.username}/pgsql/users/nonexistent_user_xyz`;

      const response = await (async () => {
        switch (operation) {
          case 'get':
            return authedRequest.get(base);
          case 'rename':
            return authedRequest.put(`${base}/rename`, { data: { name: 'renamed_xyz' } });
          case 'password':
            return authedRequest.put(`${base}/change-password`, {
              data: { password: 'NewPass123!' },
            });
          case 'delete':
            return authedRequest.delete(base);
        }
      })();

      await expectStatus(response, 404);
    });
  }

  test('creating the same user twice is refused', async ({
    authedRequest,
    pgsqlFactory,
    setupUser,
  }) => {
    const requested = rand('dup');
    const { user } = await pgsqlFactory.createUser(setupUser.username, requested);

    try {
      const response = await authedRequest.post(`projects/${setupUser.username}/pgsql/users`, {
        data: { name: requested, password: pgsqlFactory.generatePassword() },
      });
      await expectStatus(response, 422);
      expect(await problemsOf(response)).toContainEqual(expect.objectContaining({ field: 'name' }));
    } finally {
      await pgsqlFactory.deleteUser(setupUser.username, user);
    }
  });

  const invalidUsers = [
    ['an empty name', { name: '' }, 'name'],
    ['a name with a space', { name: 'user with space' }, 'name'],
    ['a name with a dollar sign', { name: 'user$' }, 'name'],
    ['a name starting with a digit', { name: '1user' }, 'name'],
    ['a name over 63 characters', { name: 'u'.repeat(64) }, 'name'],
    ['a password under 8 characters', { password: 'short' }, 'password'],
    ['an empty password', { password: '' }, 'password'],
  ] as const;

  for (const [label, override, field] of invalidUsers) {
    test(`a user with ${label} is refused`, async ({
      api,
      authedRequest,
      pgsqlFactory,
      setupUser,
    }) => {
      const before = (await api.listPgsqlUsers(setupUser.username)).data.length;
      const response = await authedRequest.post(`projects/${setupUser.username}/pgsql/users`, {
        data: { name: rand('iv'), password: pgsqlFactory.generatePassword(), ...override },
      });
      await expectStatus(response, 422);
      expect(await problemsOf(response)).toContainEqual(expect.objectContaining({ field }));
      expect((await api.listPgsqlUsers(setupUser.username)).data.length).toBe(before);
    });
  }
});

test.describe('PostgreSQL rename and password validation', () => {
  const invalidRenames = ['', ' ', 'user with space', 'user$'];

  for (const name of invalidRenames) {
    test(`renaming to ${JSON.stringify(name)} is refused`, async ({
      api,
      authedRequest,
      pgsqlFactory,
      setupUser,
    }) => {
      const { user } = await pgsqlFactory.createUser(setupUser.username);

      try {
        const response = await authedRequest.put(
          `projects/${setupUser.username}/pgsql/users/${user}/rename`,
          { data: { name } }
        );
        await expectStatus(response, 422);
        expect((await api.getPgsqlUser(setupUser.username, user)).data.user).toBe(user);
      } finally {
        await pgsqlFactory.deleteUser(setupUser.username, user);
      }
    });
  }

  test('renaming onto another user of the project is refused', async ({
    api,
    authedRequest,
    pgsqlFactory,
    setupUser,
  }) => {
    const first = await pgsqlFactory.createUser(setupUser.username);
    const second = await pgsqlFactory.createUser(setupUser.username);

    try {
      const response = await authedRequest.put(
        `projects/${setupUser.username}/pgsql/users/${first.user}/rename`,
        { data: { name: second.user } }
      );
      await expectStatus(response, 422);
      expect((await api.getPgsqlUser(setupUser.username, first.user)).data.user).toBe(first.user);
    } finally {
      await pgsqlFactory.deleteUser(setupUser.username, first.user);
      await pgsqlFactory.deleteUser(setupUser.username, second.user);
    }
  });

  const invalidPasswords = ['', 'short', '       '];

  for (const password of invalidPasswords) {
    test(`changing the password to ${JSON.stringify(password)} is refused`, async ({
      authedRequest,
      pgsqlFactory,
      setupUser,
    }) => {
      const { user } = await pgsqlFactory.createUser(setupUser.username);

      try {
        const response = await authedRequest.put(
          `projects/${setupUser.username}/pgsql/users/${user}/change-password`,
          { data: { password } }
        );
        await expectStatus(response, 422);
      } finally {
        await pgsqlFactory.deleteUser(setupUser.username, user);
      }
    });
  }
});
