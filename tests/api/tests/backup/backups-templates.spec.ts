import { expect, test } from '@/fixtures/test-options';
import { Timeouts } from '@/config/timeouts';
import { expectStatus } from '@/helpers/expect-status';
import { expectFileContentEquals, getDomainBasePath } from '@/helpers/file-path-helpers';
import { rand, randomUsername } from '@/helpers/random';
import { waitForCondition } from '@/helpers/retry';
import type { BackupTemplate, BackupTemplateSummary } from '@/types';

interface Raw {
  status: number;
  body: unknown;
}

function firstProblem(raw: Raw): [string, string] {
  const problem = (raw.body as { problems: { field: string; code: string }[] }).problems[0];

  return [problem.field, problem.code];
}

/**
 * Named templates in a backup store: POST /projects/{username}/templates, GET, list and DELETE under
 * /backup-containers/{container}/templates, and a project made or filled from one. The MCP side is
 * tests/mcp/mcp-backup-templates.spec.ts.
 */
test.describe('templates in a backup store', () => {
  test('the engine says it writes templates', async ({ api }) => {
    const info = await api.get('system/info');
    await expectStatus(info, 200, 'system/info');
    expect(JSON.stringify(await info.json()), 'the feature flag').toContain('backup_templates');
  });

  test(
    'a php_hosting project written as a template makes a new project and fills an empty one',
    { tag: ['@slow'] },
    async ({ api, userFactory }) => {
      test.setTimeout(Timeouts.deploy * 6);
      const user = await userFactory.createSimpleUser();
      const storeName = `pa-api-${rand('tp')}`;
      const store = await api.createBackupContainer({
        name: storeName,
        driver: 'local',
        location: `/opt/panelalpha/backups/${storeName}`,
      });
      const name = `tpl-${rand()}`;
      const marker = `template-${rand()}`;
      const made = randomUsername(12);
      const empty = randomUsername(12);

      try {
        await api.putFileContents(
          user.username,
          `${getDomainBasePath(user.domain)}/template.txt`,
          marker
        );
        const database = (await api.createMySqlDatabase(user.username, rand('db'))).data.database;
        const suffix = database.slice(database.indexOf('_') + 1);

        await test.step('the template is written as a task carrying its manifest', async () => {
          const accepted = await api.createTemplateRaw(user.username, {
            container: String(store.data.id),
            name,
          });
          await expectStatus(accepted, 202, JSON.stringify(accepted.body));
          const task = await api.followDeployTask(accepted.body, 'template create');
          const details = task.details as {
            name: string;
            size_bytes: number;
            manifest: { backup: { kind: string } };
          };
          expect(details.name).toBe(name);
          expect(details.size_bytes, 'what was stored').toBeGreaterThan(0);
          expect(details.manifest.backup.kind).toBe('template');
        });

        await test.step('it reads back whole, and is listed', async () => {
          const shown = await api.getTemplateRaw(store.data.id, name);
          await expectStatus(shown, 200, JSON.stringify(shown.body));
          const template = (shown.body as { data: BackupTemplate }).data;
          expect(template.missing, 'every item is there').toEqual([]);
          expect(template.items_present).toContain('home.tar.gz');
          expect(template.items_present).toContain(`database-${database}.sql.gz`);
          expect((template.manifest.project as { runtime: string }).runtime).toBe('php_hosting');

          const listed = await api.listTemplatesRaw(storeName);
          await expectStatus(listed, 200, JSON.stringify(listed.body));
          expect((listed.body as { data: BackupTemplateSummary[] }).data).toContainEqual({
            name,
            complete: true,
            size_bytes: template.size_bytes,
          });
        });

        await test.step('a second template under the name is refused', async () => {
          const again = await api.createTemplateRaw(user.username, {
            container: String(store.data.id),
            name,
          });
          await expectStatus(again, 409, JSON.stringify(again.body));
          expect(firstProblem(again)).toEqual(['name', 'template_exists']);
        });

        await test.step('a new project is made from it, with the files and the database', async () => {
          const accepted = await api.createTypedProjectRaw({
            name: made,
            domain: { tunnel: 'none' },
            source: { type: 'template', container: String(store.data.id), name },
          });
          await expectStatus(accepted, 202, JSON.stringify(accepted.body));
          await api.followDeployTask(accepted.body, 'project from template');
          const project = (await api.getUser(made)).data;
          expectFileContentEquals(
            await api.getFileContent(made, `${getDomainBasePath(project.domain)}/template.txt`),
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

          const fill = await api.setProjectSourceRaw(empty, {
            source: { type: 'template', container: storeName, name },
          });
          await expectStatus(fill, 202, JSON.stringify(fill.body));
          await api.followDeployTask(fill.body, 'fill from template');
          expectFileContentEquals(
            await api.getFileContent(empty, `${getDomainBasePath(domain)}/template.txt`),
            marker
          );

          const twice = await api.setProjectSourceRaw(empty, {
            source: { type: 'template', container: storeName, name },
          });
          await expectStatus(twice, 409, JSON.stringify(twice.body));
          expect(firstProblem(twice)).toEqual(['source.type', 'project_not_empty']);
        });

        await test.step('deleting it is a task, and then it is gone', async () => {
          const removal = await api.deleteTemplateRaw(store.data.id, name);
          await expectStatus(removal, 202, JSON.stringify(removal.body));
          await api.followDeployTask(removal.body, 'template delete');
          await waitForCondition(
            async () => (await api.getTemplateRaw(store.data.id, name)).status === 404,
            {
              timeout: Timeouts.deploy,
              interval: 2_000,
              message: `Template ${name} was not deleted`,
            }
          );
          const listed = await api.listTemplatesRaw(store.data.id);
          expect(
            (listed.body as { data: BackupTemplateSummary[] }).data.map((row) => row.name)
          ).not.toContain(name);
        });
      } finally {
        await api.deleteUserSafe(made);
        await api.deleteUserSafe(empty);
        await api.deleteTemplateRaw(store.data.id, name);
        await api.deleteBackupContainerSafe(store.data.id);
      }
    }
  );

  test('a bad name, an unknown template and a wrong source are refused before any task', async ({
    api,
    userFactory,
  }) => {
    const user = await userFactory.createSimpleUser();
    const storeName = `pa-api-${rand('tv')}`;
    const store = await api.createBackupContainer({
      name: storeName,
      driver: 'local',
      location: `/opt/panelalpha/backups/${storeName}`,
    });

    try {
      for (const name of ['Has-Caps', '-dash', '123', 'a'.repeat(65)]) {
        const refused = await api.createTemplateRaw(user.username, { container: storeName, name });
        await expectStatus(refused, 422, JSON.stringify(refused.body));
        expect(firstProblem(refused)[0]).toBe('name');
      }
      const unknownStore = await api.createTemplateRaw(user.username, {
        container: 'no-such-store',
        name: 'shop',
      });
      expect(firstProblem(unknownStore)).toEqual(['container', 'container_not_found']);

      const missing = await api.getTemplateRaw(store.data.id, 'nothing-here');
      await expectStatus(missing, 404, JSON.stringify(missing.body));
      expect(firstProblem(missing)).toEqual(['name', 'template_not_found']);
      await expectStatus(
        await api.deleteTemplateRaw(store.data.id, 'nothing-here'),
        404,
        'nothing to delete'
      );
      const listed = await api.listTemplatesRaw(store.data.id);
      await expectStatus(listed, 200, JSON.stringify(listed.body));
      expect((listed.body as { data: unknown[] }).data).toEqual([]);

      const create = await api.createTypedProjectRaw({
        name: randomUsername(12),
        source: { type: 'template', container: storeName, name: 'nothing-here' },
      });
      await expectStatus(create, 422, JSON.stringify(create.body));
      expect(firstProblem(create)).toEqual(['source.name', 'template_not_found']);
    } finally {
      await api.deleteBackupContainerSafe(store.data.id);
    }
  });
});
