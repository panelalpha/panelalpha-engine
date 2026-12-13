import { expect, test } from '@/fixtures/test-options';
import { CleanupSteps } from '@/helpers/cleanup-step';
import { expectStatus } from '@/helpers/expect-status';
import { getDomainBasePath } from '@/helpers/file-path-helpers';
import { runSitesDbSql } from '@/helpers/host-exec';
import { rand } from '@/helpers/random';
import { skipUnless } from '@/helpers/test-helpers';

const HOST_EXEC_SKIP = 'pae-artisan is not reachable from this runner. The test reads sites-db.';

/** A mysqldump-shaped file: a table, a row, and a trigger whose DEFINER is root. */
const DUMP = [
  'CREATE TABLE `imported` (`a` INT, `note` VARCHAR(64));',
  'DELIMITER ;;',
  '/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `imported_ins` BEFORE INSERT ON `imported` FOR EACH ROW SET NEW.a = NEW.a + 100 */;;',
  'DELIMITER ;',
  "INSERT INTO `imported` VALUES (1, 'from the dump');",
  '',
].join('\n');

/**
 * POST /projects/{username}/mysql/databases/{dbname}/import answers 202 with a
 * task that loads a SQL file from the project home into the database, as the
 * project's own SSO MySQL account, so nothing the dump creates runs as root.
 * The dump goes under the site folder: the home itself is root-owned, so the
 * account cannot make a folder directly in it, and such an upload is refused.
 */
test.describe('MySQL database import', () => {
  test('a dump in the home is imported and its trigger runs as the project', async ({
    api,
    hostExec,
    mysqlFactory,
    setupUser,
  }, testInfo) => {
    skipUnless(hostExec, HOST_EXEC_SKIP);
    const database = await mysqlFactory.createDatabase(setupUser.username, rand('im'));
    const directory = `${getDomainBasePath(setupUser.domain)}/${rand('import')}`;
    const cleanup = new CleanupSteps(testInfo);

    try {
      const upload = await api.uploadFileFromBuffer(
        setupUser.username,
        directory,
        'dump.sql',
        Buffer.from(DUMP)
      );
      await expectStatus(upload, 200, 'the dump is uploaded');

      const task = await api.importMySqlDatabase(
        setupUser.username,
        database,
        `${directory}/dump.sql`
      );
      const details = task.details as { action?: string; database?: string };
      expect(details.action, 'the task says which operation it ran').toBe('mysql_database_import');
      expect(details.database, 'the task names the database it filled').toBe(database);

      const rows = await runSitesDbSql(hostExec, `SELECT a, note FROM \`${database}\`.imported;`);
      expect(rows, 'the row from the dump is there').toBe('101\tfrom the dump');

      const definer = await runSitesDbSql(
        hostExec,
        `SELECT DEFINER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = '${database}';`
      );
      expect(definer, 'the trigger runs as the project, not root').toBe(
        `sso_${setupUser.username}@%`
      );
    } catch (error) {
      cleanup.bodyFailed(error);
      throw error;
    } finally {
      await cleanup.run('remove the uploaded dump', () =>
        api.removeFile(setupUser.username, directory, true)
      );
      await cleanup.run('delete the imported database', () =>
        mysqlFactory.deleteDatabase(setupUser.username, database)
      );
      await cleanup.finish();
    }
  });

  test('a file that is not in the home is refused before any task', async ({
    authedRequest,
    mysqlFactory,
    setupUser,
  }) => {
    const database = await mysqlFactory.createDatabase(setupUser.username, rand('in'));

    try {
      for (const file of [`${rand('missing')}.sql`, '../../etc/shadow']) {
        const response = await authedRequest.post(
          `projects/${setupUser.username}/mysql/databases/${encodeURIComponent(database)}/import`,
          { data: { file } }
        );

        await expectStatus(response, 422, await response.text());
        expect(((await response.json()) as { problems?: unknown[] }).problems).toContainEqual(
          expect.objectContaining({ field: 'file', code: 'file_not_found' })
        );
      }
    } finally {
      await mysqlFactory.deleteDatabase(setupUser.username, database);
    }
  });
});
