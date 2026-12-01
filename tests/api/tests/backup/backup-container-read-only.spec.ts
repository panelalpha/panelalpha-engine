import { expect, test } from '@/fixtures/test-options';
import { Timeouts } from '@/config/timeouts';
import { expectBackupPhaseCompleted, waitForBackupPhase } from '@/helpers/backup-helpers';
import { expectStatus } from '@/helpers/expect-status';
import { rand } from '@/helpers/random';

interface Raw {
  status: number;
  body: unknown;
}

const CODE = 'backup_container_read_only';

async function expectReadOnly(raw: Raw, store: string, what: string): Promise<void> {
  await expectStatus(raw, 409, `${what}: ${JSON.stringify(raw.body)}`);
  const body = raw.body as { code?: string; message?: string; problems?: { code: string }[] };
  expect(body.code, `${what}: the code`).toBe(CODE);
  expect(body.problems?.[0]?.code, `${what}: the problem`).toBe(CODE);
  expect(body.message, `${what}: the refusal names the store`).toContain(`'${store}'`);
}

/**
 * A read-only backup store: `read_only` on POST and PUT /backup-containers. Everything that would write into the
 * store or delete from it answers 409 `backup_container_read_only`; reading, downloading and restoring still work.
 * The MCP side is tests/mcp/mcp-backup-container-read-only.spec.ts.
 */
test.describe('a read-only backup store', () => {
  test('the engine says it knows read-only stores', async ({ api }) => {
    const info = await api.get('system/info');
    await expectStatus(info, 200, 'system/info');
    expect(JSON.stringify(await info.json()), 'the feature flag').toContain(CODE);
  });

  test('a store created read-only is shown so, is not the default and is tested without a write', async ({
    api,
  }) => {
    const name = `pa-api-${rand('ro')}`;
    const created = await api.createBackupContainer({
      name,
      driver: 'local',
      location: `/opt/panelalpha/backups/${name}`,
      read_only: true,
    });

    try {
      expect(created.data.read_only, 'created read-only').toBe(true);
      expect(created.data.default, 'never the default').toBe(false);
      expect((await api.getBackupContainer(created.data.id)).data.read_only).toBe(true);

      await expectReadOnly(
        await api.updateBackupContainerRaw(created.data.id, { default: true }),
        name,
        'making it the default'
      );

      const probed = await api.testBackupContainerRaw(created.data.id);
      await expectStatus(
        probed,
        422,
        'its folder was never created, and the test does not create it'
      );
      expect(String((probed.body as { message?: unknown }).message)).toContain('does not exist');
    } finally {
      await api.deleteBackupContainerSafe(created.data.id);
    }
  });

  test(
    'a store switched to read-only keeps what it holds and refuses every write and delete',
    { tag: ['@slow'] },
    async ({ api, userFactory }) => {
      test.setTimeout(Timeouts.deploy * 4);
      const user = await userFactory.createSimpleUser();
      const name = `pa-api-${rand('ro')}`;
      const store = await api.createBackupContainer({
        name,
        driver: 'local',
        location: `/opt/panelalpha/backups/${name}`,
      });
      const id = store.data.id;

      try {
        const taken = await api.createProjectBackup(user.username, { container: String(id) });
        const backup = await waitForBackupPhase(api, user.username, taken.data.id, 'backup');
        await expectBackupPhaseCompleted(api, user.username, backup, 'backup');

        const switched = await api.updateBackupContainerRaw(id, { read_only: true });
        await expectStatus(switched, 200, JSON.stringify(switched.body));
        expect((switched.body as { data: { read_only: boolean } }).data.read_only).toBe(true);

        await test.step('writes are refused', async () => {
          await expectReadOnly(
            await api.createProjectBackupRaw(user.username, { container: String(id) }),
            name,
            'a backup'
          );
          await expectReadOnly(
            await api.setBackupScheduleRaw(user.username, { container: name, cron: '0 3 * * *' }),
            name,
            'a schedule'
          );
          await expectReadOnly(
            await api.createTemplateRaw(user.username, { container: String(id), name: 'ro-tpl' }),
            name,
            'a template'
          );
        });

        await test.step('deletes are refused and the backup stays as it was', async () => {
          await expectReadOnly(
            await api.deleteProjectBackupRaw(user.username, backup.id),
            name,
            'a backup delete'
          );
          await expectReadOnly(await api.deleteUserRaw(user.username), name, 'a project delete');
          await expectReadOnly(await api.deleteBackupContainer(id), name, 'the store delete');
          await expectReadOnly(
            await api.deleteBackupContainer(id, { deleteBackups: true }),
            name,
            'the store delete with its backups'
          );

          const kept = (await api.getProjectBackup(user.username, backup.id)).data;
          expect(kept.async_status?.delete, 'no delete was started').toBeUndefined();
          expect(kept.error, 'no error was recorded').toBeNull();
          expect((await api.listProjectBackups(user.username)).data.map((row) => row.id)).toContain(
            backup.id
          );
        });

        await test.step('reading, downloading and restoring still work', async () => {
          const probed = await api.testBackupContainerRaw(id);
          await expectStatus(probed, 200, JSON.stringify(probed.body));

          const item = (backup.items ?? []).find((row) => row.details?.type === 'files');
          const download = await api.downloadProjectBackupItemRaw(
            user.username,
            backup.id,
            item?.id ?? 0
          );
          await expectStatus(download, 200);
          expect((await download.body()).length, 'the whole item').toBe(item?.size_bytes);

          await api.restoreProjectBackup(user.username, backup.id, { confirm: true });
          const restored = await waitForBackupPhase(api, user.username, backup.id, 'restore');
          await expectBackupPhaseCompleted(api, user.username, restored, 'restore');
        });

        await test.step('turning read-only off lets the backup be deleted', async () => {
          const writable = await api.updateBackupContainerRaw(id, { read_only: false });
          await expectStatus(writable, 200, JSON.stringify(writable.body));
          await expectStatus(await api.deleteProjectBackupRaw(user.username, backup.id), 202);
        });
      } finally {
        await api.updateBackupContainerRaw(id, { read_only: false });
        await api.deleteUserSafe(user.username);
        await api.deleteBackupContainerSafe(id);
      }
    }
  );
});
