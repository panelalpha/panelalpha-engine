import { expect, test } from '@/fixtures/test-options';
import { Timeouts } from '@/config/timeouts';
import { expectBackupPhaseCompleted, waitForBackupPhase } from '@/helpers/backup-helpers';
import { expectStatus } from '@/helpers/expect-status';
import { expectFileContentEquals, getDomainBasePath } from '@/helpers/file-path-helpers';
import { rand, randomUsername } from '@/helpers/random';
import type { StoredBackup, StoredBackupSummary } from '@/types';

interface Raw {
  status: number;
  body: unknown;
}

function firstProblem(raw: Raw): [string, string] {
  const problem = (raw.body as { problems: { field: string; code: string }[] }).problems[0];

  return [problem.field, problem.code];
}

/**
 * Project backups read from a backup store by their manifests: GET
 * /backup-containers/{container}/stored-backups[/{project}/{backup}], and a project made or filled from one with a
 * `backup` source. One engine stands in for two here: the backup is addressed through the store, never through its
 * row. The MCP side is tests/mcp/mcp-backup-stored.spec.ts.
 */
test.describe('project backups in a backup store', () => {
  test('the engine says it restores backups from a store', async ({ api }) => {
    const info = await api.get('system/info');
    await expectStatus(info, 200, 'system/info');
    expect(JSON.stringify(await info.json()), 'the feature flag').toContain('backup_source_stored');
  });

  test(
    'a backup is listed and read from the store, makes a new project and fills an empty one',
    { tag: ['@slow'] },
    async ({ api, userFactory }) => {
      test.setTimeout(Timeouts.deploy * 6);
      const user = await userFactory.createSimpleUser();
      const storeName = `pa-api-${rand('sb')}`;
      const store = await api.createBackupContainer({
        name: storeName,
        driver: 'local',
        location: `/opt/panelalpha/backups/${storeName}`,
      });
      const marker = `stored-${rand()}`;
      const made = randomUsername(12);
      const empty = randomUsername(12);
      let backupId: number | undefined;

      try {
        await api.putFileContents(
          user.username,
          `${getDomainBasePath(user.domain)}/stored.txt`,
          marker
        );
        const database = (await api.createMySqlDatabase(user.username, rand('db'))).data.database;
        const suffix = database.slice(database.indexOf('_') + 1);
        const created = await api.createProjectBackup(user.username, {
          container: String(store.data.id),
        });
        backupId = created.data.id;
        const finished = await waitForBackupPhase(api, user.username, created.data.id, 'backup');
        await expectBackupPhaseCompleted(api, user.username, finished, 'backup');
        const source = {
          type: 'backup',
          container: String(store.data.id),
          project: user.username,
          backup: String(created.data.id),
        };

        await test.step('the store lists it, and narrows to one project', async () => {
          const listed = await api.listStoredBackupsRaw(storeName);
          await expectStatus(listed, 200, JSON.stringify(listed.body));
          const row = (listed.body as { data: StoredBackupSummary[] }).data.find(
            (entry) => entry.project === user.username && entry.backup === created.data.id
          );
          expect(row, 'the backup, read from its manifest').toBeDefined();
          expect(row?.kind).toBe('manual');
          expect(row?.contents).toEqual({ files: true, databases: true });
          expect(row?.runtime).toBe('php_hosting');

          const others = await api.listStoredBackupsRaw(store.data.id, 'nosuchproject999');
          await expectStatus(others, 200, JSON.stringify(others.body));
          expect((others.body as { data: unknown[] }).data).toEqual([]);
        });

        await test.step('it reads back whole and restorable', async () => {
          const shown = await api.getStoredBackupRaw(store.data.id, user.username, created.data.id);
          await expectStatus(shown, 200, JSON.stringify(shown.body));
          const stored = (shown.body as { data: StoredBackup }).data;
          expect(stored.missing, 'every item is there').toEqual([]);
          expect(stored.items_present).toContain('home.tar.gz');
          expect(stored.items_present).toContain(`database-${database}.sql.gz`);
          expect(stored.restorable).toBe(true);
          expect(stored.refusal).toBeNull();
          expect((stored.manifest.project as { username: string }).username).toBe(user.username);
        });

        await test.step('a new project is made from it, with the files and the database', async () => {
          const accepted = await api.createTypedProjectRaw({ name: made, source });
          await expectStatus(accepted, 202, JSON.stringify(accepted.body));
          const task = await api.followDeployTask(accepted.body, 'project from a stored backup');
          expect((task.details as { action: string }).action).toBe('create_from_backup');
          const project = (await api.getUser(made)).data;
          expectFileContentEquals(
            await api.getFileContent(made, `${getDomainBasePath(project.domain)}/stored.txt`),
            marker
          );
          const databases = (await api.listMySqlDatabases(made)).data.map((row) => row.database);
          expect(databases, 'the database, under the new prefix').toContain(`${made}_${suffix}`);
        });

        await test.step('an empty project is filled from it', async () => {
          const target = await api.createTypedProjectRaw({
            name: empty,
            runtime: 'php_hosting',
            domain: { tunnel: 'none' },
          });
          await expectStatus(target, 202, JSON.stringify(target.body));
          await api.followDeployTask(target.body, 'empty project');
          const domain = (await api.getUser(empty)).data.domain;

          const fill = await api.setProjectSourceRaw(empty, { source });
          await expectStatus(fill, 202, JSON.stringify(fill.body));
          await api.followDeployTask(fill.body, 'fill from a stored backup');
          expectFileContentEquals(
            await api.getFileContent(empty, `${getDomainBasePath(domain)}/stored.txt`),
            marker
          );

          const twice = await api.setProjectSourceRaw(empty, { source });
          await expectStatus(twice, 409, JSON.stringify(twice.body));
          expect(firstProblem(twice)).toEqual(['source.type', 'project_not_empty']);
        });

        await test.step('the backup and its row are as they were', async () => {
          const record = (await api.getProjectBackup(user.username, created.data.id)).data;
          expect(record.size_bytes, 'the row').toBe(finished.size_bytes);
          const shown = await api.getStoredBackupRaw(store.data.id, user.username, created.data.id);
          expect((shown.body as { data: StoredBackup }).data.missing).toEqual([]);
        });
      } finally {
        await api.deleteUserSafe(made);
        await api.deleteUserSafe(empty);
        if (backupId !== undefined) {
          await api.deleteProjectBackupRaw(user.username, backupId);
        }
        await api.deleteBackupContainerSafe(store.data.id);
      }
    }
  );

  test('a name that is not one, a backup that is not there and a wrong source are refused before any task', async ({
    api,
  }) => {
    const storeName = `pa-api-${rand('sv')}`;
    const store = await api.createBackupContainer({
      name: storeName,
      driver: 'local',
      location: `/opt/panelalpha/backups/${storeName}`,
    });

    try {
      const listed = await api.listStoredBackupsRaw(store.data.id);
      await expectStatus(listed, 200, JSON.stringify(listed.body));
      expect((listed.body as { data: unknown[] }).data).toEqual([]);

      const badProject = await api.listStoredBackupsRaw(store.data.id, 'Not A Name');
      await expectStatus(badProject, 422, JSON.stringify(badProject.body));
      expect(firstProblem(badProject)).toEqual(['project', 'project_name_invalid']);

      for (const [project, backup] of [
        ['nosuchproject999', '1'],
        ['nosuchproject999', 'latest'],
        ['Not-A-Name', '1'],
      ]) {
        const missing = await api.getStoredBackupRaw(store.data.id, project, backup);
        await expectStatus(missing, 404, JSON.stringify(missing.body));
        expect(firstProblem(missing)).toEqual(['backup', 'stored_backup_not_found']);
      }
      await expectStatus(
        await api.listStoredBackupsRaw('no-such-store'),
        404,
        'a store that is not there'
      );

      const name = randomUsername(12);
      const create = await api.createTypedProjectRaw({
        name,
        source: { type: 'backup', container: storeName, project: 'nosuchproject999', backup: '1' },
      });
      await expectStatus(create, 422, JSON.stringify(create.body));
      expect(firstProblem(create)).toEqual(['source.backup', 'stored_backup_not_found']);

      const path = await api.createTypedProjectRaw({
        name,
        source: { type: 'backup', container: storeName, project: 'shop', backup: '../1' },
      });
      await expectStatus(path, 422, JSON.stringify(path.body));
      expect(firstProblem(path)).toEqual(['source.backup', 'source_backup_invalid']);

      const admin = await api.createTypedProjectRaw({
        name,
        source: {
          type: 'backup',
          container: storeName,
          project: 'shop',
          backup: '1',
          wordpress: {
            admin_user: 'a',
            admin_email: 'a@example.test',
            admin_password: 'long enough',
          },
        },
      });
      await expectStatus(admin, 422, JSON.stringify(admin.body));
      expect(firstProblem(admin)[1]).toBe('unknown_field');
    } finally {
      await api.deleteBackupContainerSafe(store.data.id);
    }
  });
});
