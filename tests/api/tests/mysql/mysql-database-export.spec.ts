import { expect, test } from '@/fixtures/test-options';
import { CleanupSteps } from '@/helpers/cleanup-step';
import { expectStatus } from '@/helpers/expect-status';
import { rand } from '@/helpers/random';
import { waitForTask } from '@/helpers/task-helpers';

/**
 * POST /projects/{username}/mysql/databases/{dbname}/export answers 202 with a
 * task. The task writes a gzip dump into ~/exports of the project, owned by the
 * project's account, and its details carry the path, the size and the digest.
 */
test.describe('MySQL database export', () => {
  test('a database export lands in the project home as the account', async ({
    api,
    mysqlFactory,
    setupUser,
  }, testInfo) => {
    const database = await mysqlFactory.createDatabase(setupUser.username, rand('ex'));
    const cleanup = new CleanupSteps(testInfo);
    let dumpPath: string | undefined;

    try {
      const task = await api.exportMySqlDatabase(setupUser.username, database);
      const details = task.details as {
        action?: string;
        database?: string;
        path?: string;
        size_bytes?: number;
        sha256?: string;
      };

      expect(details.action, 'the task says which operation it ran').toBe('mysql_database_export');
      expect(details.database, 'the task names the database it dumped').toBe(database);
      expect(details.path, 'the dump is written into ~/exports of the project').toMatch(
        new RegExp(`/exports/${database}-\\d{8}T\\d{6}Z\\.sql\\.gz$`)
      );
      expect(
        Number(details.size_bytes),
        'an empty database still dumps its header'
      ).toBeGreaterThan(0);
      expect(details.sha256, 'the digest is a sha256').toMatch(/^[0-9a-f]{64}$/);
      dumpPath = details.path;

      await test.step('the file is in the project with the reported size and mode', async () => {
        const stat = await api.getFileStat(setupUser.username, details.path!);

        expect(stat.type).toBe('file');
        expect(stat.mode, 'only the account reads the dump').toBe('0600');
        expect(Number(stat.size), 'the size on disk is the size the task reported').toBe(
          Number(details.size_bytes)
        );
      });
    } catch (error) {
      cleanup.bodyFailed(error);
      throw error;
    } finally {
      if (dumpPath !== undefined) {
        const path = dumpPath;
        await cleanup.run('delete the dump from the shared project', () =>
          api.removeFile(setupUser.username, path)
        );
      }
      await cleanup.run('delete the exported database', () =>
        mysqlFactory.deleteDatabase(setupUser.username, database)
      );
      await cleanup.finish();
    }
  });

  test('a table the database does not have fails the task', async ({
    api,
    authedRequest,
    mysqlFactory,
    setupUser,
  }) => {
    const database = await mysqlFactory.createDatabase(setupUser.username, rand('et'));

    try {
      const response = await authedRequest.post(
        `projects/${setupUser.username}/mysql/databases/${encodeURIComponent(database)}/export`,
        { data: { table: 'no_such_table' } }
      );
      await expectStatus(response, 202, await response.text());
      const body = (await response.json()) as { data: { id: number } };

      const task = await waitForTask({ getTaskRaw: (id) => api.getTaskRaw(id) }, body.data.id);

      expect(task.status, 'a dump of a missing table cannot complete').toBe('failed');
    } finally {
      await mysqlFactory.deleteDatabase(setupUser.username, database);
    }
  });

  test('an export of a database the project does not own is not found', async ({
    authedRequest,
    setupUser,
  }) => {
    const database = `${setupUser.username}_${rand('em')}`;

    const response = await authedRequest.post(
      `projects/${setupUser.username}/mysql/databases/${encodeURIComponent(database)}/export`
    );

    await expectStatus(response, 404, await response.text());
  });
});
