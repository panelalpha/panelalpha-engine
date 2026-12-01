import type { EngineApi } from '@/clients/engine-api';
import { expect, test } from '@/fixtures/test-options';
import { Timeouts } from '@/config/timeouts';
import { expectBackupPhaseCompleted, waitForBackupPhase } from '@/helpers/backup-helpers';
import { expectStatus } from '@/helpers/expect-status';
import { describeFrontPage, type FrontPage, readFrontPage } from '@/helpers/front-page';
import { rand, randomUsername } from '@/helpers/random';
import { waitForCondition } from '@/helpers/retry';

const WORDPRESS_REPO = 'https://github.com/WordPress/WordPress';

interface RestoredProject {
  domain: string;
  details?: { async_status?: { restore?: string }; error?: string | null };
}

async function expectRestored(api: EngineApi, username: string): Promise<RestoredProject> {
  let project: RestoredProject | undefined;
  await waitForCondition(
    async () => {
      project = ((await api.getUserRaw(username)).body as { data?: RestoredProject }).data;
      const restore = project?.details?.async_status?.restore;
      return restore === 'completed' || restore === 'failed';
    },
    {
      timeout: Timeouts.deploy * 2,
      interval: 3_000,
      message: `${username} did not finish restoring`,
    }
  );
  expect(project?.details?.async_status?.restore, JSON.stringify(project?.details)).toBe(
    'completed'
  );

  return project!;
}

function expectWordPressAnswers(page: FrontPage, domain: string): void {
  expect(describeFrontPage(page), 'it answers on its own domain').toContain(
    `200 https://${domain}/`
  );
  expect(page.body, describeFrontPage(page)).toContain('WordPress');
}

/** Both restore-into routes bring ~/.panelalpha, where a container WordPress from git keeps what its stack starts with. */
test.describe('a container backup restored into a new project', () => {
  test(
    'a WordPress from git starts in the new project, from a live backup and from a kept one',
    { tag: ['@slow'] },
    async ({ api, anonymousRequest }) => {
      test.setTimeout(Timeouts.deploy * 6);
      const source = randomUsername(12);
      const fromLive = randomUsername(12);
      const fromKept = randomUsername(12);
      const storeName = `pa-api-${rand('rc')}`;
      const store = await api.createBackupContainer({
        name: storeName,
        driver: 'local',
        location: `/opt/panelalpha/backups/${storeName}`,
      });
      let backupId: number | undefined;

      try {
        const created = await api.createTypedProjectRaw({
          name: source,
          source: { type: 'git', url: WORDPRESS_REPO },
        });
        await expectStatus(created, 202, JSON.stringify(created.body));
        await api.followDeployTask(created.body, 'WordPress from git');

        const backup = await api.createProjectBackup(source, { container: String(store.data.id) });
        const finished = await waitForBackupPhase(api, source, backup.data.id, 'backup');
        await expectBackupPhaseCompleted(api, source, finished, 'backup');
        backupId = backup.data.id;
        expect(
          (finished.items ?? []).map((item) => item.details?.type),
          'the backup holds ~/.panelalpha'
        ).toContain('config');

        await test.step('from the backup of the project that still exists', async () => {
          const accepted = await api.restoreProjectBackupIntoRaw(source, backup.data.id, {
            new_username: fromLive,
          });
          await expectStatus(accepted, 202, JSON.stringify(accepted.body));
          const { domain } = await expectRestored(api, fromLive);
          expectWordPressAnswers(
            await readFrontPage(anonymousRequest, `https://${domain}/`),
            domain
          );
        });

        await test.step('from the backup kept when the project is deleted', async () => {
          const deleted = await api.deleteUserKeepingBackupsRaw(source);
          await expectStatus(deleted, 200, JSON.stringify(deleted.body));
          const accepted = await api.restoreKeptBackupIntoRaw(backup.data.id, {
            new_username: fromKept,
          });
          await expectStatus(accepted, 202, JSON.stringify(accepted.body));
          const { domain } = await expectRestored(api, fromKept);
          expectWordPressAnswers(
            await readFrontPage(anonymousRequest, `https://${domain}/`),
            domain
          );
        });
      } finally {
        await api.deleteUserSafe(fromLive);
        await api.deleteUserSafe(fromKept);
        await api.deleteUserSafe(source);
        if (backupId !== undefined) {
          await api.deleteKeptBackupRaw(backupId);
        }
        await api.deleteBackupContainerSafe(store.data.id);
      }
    }
  );
});
