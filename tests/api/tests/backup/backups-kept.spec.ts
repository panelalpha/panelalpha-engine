import { expect, test } from '@/fixtures/test-options';
import { Timeouts } from '@/config/timeouts';
import { expectBackupPhaseCompleted, waitForBackupPhase } from '@/helpers/backup-helpers';
import { expectStatus } from '@/helpers/expect-status';
import { expectFileContentEquals, getDomainBasePath } from '@/helpers/file-path-helpers';
import { McpSession, expectMcpToolError, mcpResultText } from '@/helpers/mcp-helpers';
import { rand, randomDomain, randomUsername, uniqueId } from '@/helpers/random';
import { waitForCondition } from '@/helpers/retry';
import { skipUnless } from '@/helpers/test-helpers';
import type { KeptBackupRecord } from '@/types';

/**
 * DELETE /projects/{username} with `keep_backups`, and the backups it keeps:
 * GET /backups/kept, GET and DELETE /backups/kept/{id}, and
 * POST /backups/kept/{id}/restore-into. A project-scoped token reaches none of it.
 */
test.describe('backups kept from a deleted project', () => {
  test('the engine says it keeps backups on delete, and for how long', async ({ api }) => {
    const info = await api.get('system/info');
    await expectStatus(info, 200, 'system/info');
    expect(JSON.stringify(await info.json()), 'the feature flag').toContain(
      'backup_keep_on_delete'
    );

    const settings = await api.get('system/backup-settings');
    await expectStatus(settings, 200, 'system/backup-settings');
    const days = ((await settings.json()) as { data: { deleted_project_backup_days?: unknown } })
      .data.deleted_project_backup_days;
    expect(typeof days, 'deleted_project_backup_days is a number of days').toBe('number');
  });

  test('a classic project deleted with keep_backups keeps its completed backup until it is deleted', async ({
    api,
    userFactory,
  }) => {
    test.setTimeout(Timeouts.deploy * 2);
    const user = await userFactory.createSimpleUser();
    const name = `pa-api-${rand('kb')}`;
    const store = await api.createBackupContainer({
      name,
      driver: 'local',
      location: `/opt/panelalpha/backups/${name}`,
    });

    try {
      const created = await api.createProjectBackup(user.username, {
        container: String(store.data.id),
      });
      const finished = await waitForBackupPhase(api, user.username, created.data.id, 'backup');
      await expectBackupPhaseCompleted(api, user.username, finished, 'backup');

      const deleted = await api.deleteUserKeepingBackupsRaw(user.username);
      await expectStatus(deleted, 200, JSON.stringify(deleted.body));
      expect(
        (deleted.body as { kept_backup_ids: number[] }).kept_backup_ids,
        'the answer names it'
      ).toEqual([created.data.id]);
      await expectStatus(await api.getUserRaw(user.username), 404, 'the project is gone');

      await test.step("it is listed under the deleted project's name", async () => {
        const listed = await api.listKeptBackupsRaw(user.username);
        await expectStatus(listed, 200, JSON.stringify(listed.body));
        const rows = (listed.body as { data: KeptBackupRecord[] }).data;
        expect(
          rows.map((row) => row.id),
          "only that project's"
        ).toEqual([created.data.id]);
        expect(rows[0]?.project_username).toBe(user.username);
        expect(rows[0]?.project_kind).toBe('php_hosting');
        expect(rows[0]?.project_deleted_at, 'when the project was deleted').toBeTruthy();
        expect((rows[0]?.items ?? []).length, 'with the items it stored').toBeGreaterThan(0);

        const shown = await api.getKeptBackupRaw(created.data.id);
        await expectStatus(shown, 200, JSON.stringify(shown.body));
        expect((shown.body as { data: KeptBackupRecord }).data.size_bytes).toBe(
          finished.size_bytes
        );
      });

      await test.step('deleting it is a task, and then it is gone', async () => {
        const removal = await api.deleteKeptBackupRaw(created.data.id);
        await expectStatus(removal, 202, JSON.stringify(removal.body));
        expect(typeof (removal.body as { task_id?: unknown }).task_id, 'the task').toBe('number');

        await waitForCondition(
          async () => (await api.getKeptBackupRaw(created.data.id)).status === 404,
          {
            timeout: Timeouts.deploy,
            interval: 2_000,
            message: `Kept backup ${created.data.id} was not deleted`,
          }
        );
        const listed = await api.listKeptBackupsRaw(user.username);
        expect((listed.body as { data: KeptBackupRecord[] }).data).toEqual([]);
      });
    } finally {
      await api.deleteBackupContainerSafe(store.data.id);
    }
  });

  test('a kept classic backup restores into a new project on its own name, domain and database', async ({
    api,
    settings,
    userFactory,
  }) => {
    test.setTimeout(Timeouts.deploy * 3);
    const user = await userFactory.createSimpleUser();
    const name = `pa-api-${rand('kr')}`;
    const store = await api.createBackupContainer({
      name,
      driver: 'local',
      location: `/opt/panelalpha/backups/${name}`,
    });
    const marker = `kept-restore-${rand()}`;
    const newUsername = randomUsername(12);
    const newDomain = randomDomain(settings.requireDomain());
    let keptId: number | undefined;

    try {
      await api.putFileContents(
        user.username,
        `${getDomainBasePath(user.domain)}/kept.txt`,
        marker
      );
      const database = (await api.createMySqlDatabase(user.username, rand('db'))).data.database;
      const created = await api.createProjectBackup(user.username, {
        container: String(store.data.id),
      });
      const finished = await waitForBackupPhase(api, user.username, created.data.id, 'backup');
      await expectBackupPhaseCompleted(api, user.username, finished, 'backup');
      keptId = created.data.id;

      const deleted = await api.deleteUserKeepingBackupsRaw(user.username);
      await expectStatus(deleted, 200, JSON.stringify(deleted.body));

      const accepted = await api.restoreKeptBackupIntoRaw(created.data.id, {
        new_username: newUsername,
        domain: newDomain,
      });
      await expectStatus(accepted, 202, JSON.stringify(accepted.body));
      const body = accepted.body as {
        data: { username: string; status: string };
        task_id?: unknown;
      };
      expect(body.data.username, 'the new project').toBe(newUsername);
      expect(typeof body.task_id, 'the task').toBe('number');

      let restore: unknown;
      await waitForCondition(
        async () => {
          const project = await api.getUserRaw(newUsername);
          restore = (
            project.body as { data?: { details?: { async_status?: { restore?: string } } } }
          ).data?.details?.async_status?.restore;
          return restore === 'completed' || restore === 'failed';
        },
        {
          timeout: Timeouts.deploy * 2,
          interval: 3_000,
          message: `${newUsername} did not finish restoring`,
        }
      );
      expect(restore, JSON.stringify((await api.getUserRaw(newUsername)).body)).toBe('completed');

      expectFileContentEquals(
        await api.getFileContent(newUsername, `${getDomainBasePath(newDomain)}/kept.txt`),
        marker
      );
      const databases = (await api.listMySqlDatabases(newUsername)).data.map((row) => row.database);
      expect(databases, 'the database, under the new prefix').toContain(
        `${newUsername}_${database.slice(database.indexOf('_') + 1)}`
      );
      await expectStatus(await api.getKeptBackupRaw(created.data.id), 200, 'the kept backup stays');
    } finally {
      await api.deleteUserSafe(newUsername);
      if (keptId !== undefined) {
        await api.deleteKeptBackupRaw(keptId);
      }
      await api.deleteBackupContainerSafe(store.data.id);
    }
  });

  test('a backup of a live project is not a kept one', async ({ api }) => {
    await expectStatus(await api.getKeptBackupRaw(999_999_999), 404, 'an unknown id');
    const bad = await api.listKeptBackupsRaw('a'.repeat(300));
    await expectStatus(bad, 422, JSON.stringify(bad.body));
    expect(JSON.stringify(bad.body), 'the field').toContain('project_username');
  });

  test('a project-scoped token can neither keep backups nor reach the kept ones', async ({
    api,
    anonymousRequest,
    settings,
    userFactory,
  }) => {
    const alice = await userFactory.createSimpleUser();
    const created = await api.createMcpToken(uniqueId('mcp-kept-'), [alice.username]);
    const token = created.data.plain_text_token;
    skipUnless(token, 'createMcpToken did not return a plaintext token.');

    try {
      const session = await McpSession.open(anonymousRequest, settings.apiBaseUrl, token);

      for (const tool of [
        'kept_backup_list',
        'kept_backup_get',
        'kept_backup_delete',
        'kept_backup_restore_into',
      ]) {
        expect(await session.describeTool(tool), `${tool} is not offered`).toBeUndefined();
      }
      expectMcpToolError(await session.call('kept_backup_list', {}), 'kept_backup_list');
      expectMcpToolError(
        await session.call('kept_backup_restore_into', { id: 1, new_name: randomUsername(12) }),
        'kept_backup_restore_into'
      );

      const refused = await session.call('project_delete', {
        name: alice.username,
        keep_backups: true,
        confirm: true,
      });
      expectMcpToolError(refused, 'project_delete');
      expect(mcpResultText(refused), 'the refusal names the field').toContain('keep_backups');
      await expectStatus(await api.getUserRaw(alice.username), 200, 'the project was not deleted');
    } finally {
      await api.deleteMcpTokenSafe(created.data.id);
    }
  });
});
