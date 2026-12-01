import { createHash, randomBytes } from 'node:crypto';
import { expect, test } from '@/fixtures/test-options';
import { Timeouts } from '@/config/timeouts';
import { expectBackupPhaseCompleted, waitForBackupPhase } from '@/helpers/backup-helpers';
import { expectStatus } from '@/helpers/expect-status';
import { expectFileContentEquals, getDomainBasePath } from '@/helpers/file-path-helpers';
import { rand, randomUsername } from '@/helpers/random';
import type { BackupKey, StoredBackup, StoredBackupSummary } from '@/types';

interface Raw {
  status: number;
  body: unknown;
}

interface Problem {
  field: string;
  code: string;
  key_fingerprint?: string;
}

function firstProblem(raw: Raw): Problem {
  return (raw.body as { problems: Problem[] }).problems[0];
}

function held(raw: Raw): BackupKey {
  return (raw.body as { data: BackupKey }).data;
}

function newKey(): { encoded: string; fingerprint: string } {
  const bytes = randomBytes(32);

  return {
    encoded: bytes.toString('base64'),
    fingerprint: createHash('sha256').update(bytes).digest('hex').slice(0, 16),
  };
}

const SEALED = { encrypted: true };

/**
 * The backup key, GET and PUT /system/backup-key and DELETE /system/backup-key/{fingerprint}: with one set a backup's
 * manifest has its secret values sealed, and the engine restores it only while it holds that key. The MCP side is
 * tests/mcp/mcp-backup-key.spec.ts.
 */
test.describe('the backup key for the secrets in a manifest', () => {
  test('the engine says it seals manifests with a backup key', async ({ api }) => {
    const info = await api.get('system/info');
    await expectStatus(info, 200, 'system/info');
    expect(JSON.stringify(await info.json()), 'the feature flag').toContain('backup_manifest_key');
    expect(JSON.stringify(await info.json()), 'the reading-only flag').toContain(
      'backup_key_reading_only'
    );

    const shown = await api.getBackupKeyRaw();
    await expectStatus(shown, 200, JSON.stringify(shown.body));
    expect(Object.keys(held(shown)).sort()).toEqual([
      'cipher',
      'earlier',
      'fingerprint',
      'set',
      'set_at',
      'unreadable',
    ]);
    expect(held(shown).cipher).toBe('xchacha20-poly1305-ietf');
  });

  test('what is not a key is refused, and so is a fingerprint the engine does not hold', async ({
    api,
  }) => {
    const before = held(await api.getBackupKeyRaw());
    const key = newKey();
    const bodies: Record<string, unknown>[] = [
      {},
      { encryption_key: '' },
      { encryption_key: 'not-a-key' },
      { encryption_key: key.encoded.replace(/=+$/, '') },
      { encryption_key: Buffer.from(key.encoded, 'base64').toString('hex') },
      { encryption_key: Buffer.alloc(32, 7).toString('base64') },
      { encryption_key: randomBytes(31).toString('base64') },
      { key: key.encoded },
      { encryption_key: key.encoded, current: 'no' },
    ];

    for (const body of bodies) {
      const refused = await api.setBackupKeyRaw(body);
      await expectStatus(refused, 422, JSON.stringify(body));
      expect(JSON.stringify(refused.body), 'the answer repeats no key').not.toContain(key.encoded);
    }
    for (const fingerprint of [
      key.fingerprint,
      'not-a-fingerprint',
      key.fingerprint.toUpperCase(),
    ]) {
      const missing = await api.deleteBackupKeyRaw(fingerprint);
      await expectStatus(missing, 404, JSON.stringify(missing.body));
      expect(firstProblem(missing).code).toBe('backup_key_not_found');
    }
    expect(held(await api.getBackupKeyRaw()), 'nothing was changed').toEqual(before);
  });

  test(
    'a backup written with a key is sealed, and restored only while the engine holds that key',
    { tag: ['@slow'] },
    async ({ api, userFactory }) => {
      const before = held(await api.getBackupKeyRaw());
      test.skip(
        before.set || before.earlier.length > 0 || before.unreadable,
        'This engine holds a backup key of its own, which a test cannot put back after changing it.'
      );
      test.setTimeout(Timeouts.deploy * 6);
      const user = await userFactory.createSimpleUser();
      const storeName = `pa-api-${rand('bk')}`;
      const store = await api.createBackupContainer({
        name: storeName,
        driver: 'local',
        location: `/opt/panelalpha/backups/${storeName}`,
      });
      const key = newKey();
      const other = newKey();
      const reading = newKey();
      const marker = `sealed-${rand()}`;
      const made = randomUsername(12);
      let backupId: number | undefined;

      try {
        await api.putFileContents(
          user.username,
          `${getDomainBasePath(user.domain)}/sealed.txt`,
          marker
        );

        await test.step('setting the key answers its fingerprint and never the key', async () => {
          const set = await api.setBackupKeyRaw({ encryption_key: key.encoded });
          await expectStatus(set, 200, JSON.stringify(set.body));
          expect(held(set).set).toBe(true);
          expect(held(set).fingerprint).toBe(key.fingerprint);
          expect(held(set).earlier).toEqual([]);
          const shown = await api.getBackupKeyRaw();
          expect(held(shown)).toEqual(held(set));
          expect(JSON.stringify([set.body, shown.body])).not.toContain(key.encoded);
        });

        await test.step('a key added for reading only leaves the current key as it is', async () => {
          const current = held(await api.getBackupKeyRaw());
          for (const sent of [reading, reading, key]) {
            const added = await api.setBackupKeyRaw({
              encryption_key: sent.encoded,
              current: false,
            });
            await expectStatus(added, 200, JSON.stringify(added.body));
            expect(held(added).fingerprint).toBe(current.fingerprint);
            expect(held(added).set_at).toBe(current.set_at);
            expect(held(added).earlier.map((earlier) => earlier.fingerprint)).toEqual([
              reading.fingerprint,
            ]);
            expect(JSON.stringify(added.body)).not.toContain(sent.encoded);
          }
          const removed = await api.deleteBackupKeyRaw(reading.fingerprint);
          await expectStatus(removed, 200, JSON.stringify(removed.body));
          expect(held(removed)).toEqual(current);
        });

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

        await test.step('the manifest is sealed with that key and shown without a secret value', async () => {
          const shown = await api.getStoredBackupRaw(store.data.id, user.username, created.data.id);
          await expectStatus(shown, 200, JSON.stringify(shown.body));
          const stored = (shown.body as { data: StoredBackup }).data;
          expect(stored.encryption).toEqual({
            cipher: 'xchacha20-poly1305-ietf',
            key_fingerprint: key.fingerprint,
            readable: true,
          });
          expect(stored.restorable).toBe(true);
          expect(stored.manifest.schema_version).toBe(2);
          expect((stored.manifest.project as { username: string }).username).toBe(user.username);
          const access = stored.manifest.access as { site_password: { hash: unknown } };
          expect(access.site_password.hash).toEqual(SEALED);
          expect(JSON.stringify(shown.body), 'no envelope is shown').not.toContain('$encrypted');

          const listed = await api.listStoredBackupsRaw(store.data.id, user.username);
          const row = (listed.body as { data: StoredBackupSummary[] }).data[0];
          expect(row.encryption?.readable).toBe(true);

          const own = await api.getProjectBackup(user.username, created.data.id);
          expect(own.data.encryption, 'recorded on the backup when it was written').toEqual(
            stored.encryption
          );
        });

        await test.step('without the key it is still listed and inspected, and not restored', async () => {
          const removed = await api.deleteBackupKeyRaw(key.fingerprint);
          await expectStatus(removed, 200, JSON.stringify(removed.body));
          expect(held(removed).set).toBe(false);
          const own = await api.getProjectBackup(user.username, created.data.id);
          expect(own.data.encryption, 'the key is no longer held').toEqual({
            cipher: 'xchacha20-poly1305-ietf',
            key_fingerprint: key.fingerprint,
            readable: false,
          });

          for (const holding of [undefined, other]) {
            if (holding !== undefined) {
              await expectStatus(
                await api.setBackupKeyRaw({ encryption_key: holding.encoded }),
                200,
                'another key'
              );
            }
            const shown = await api.getStoredBackupRaw(
              store.data.id,
              user.username,
              created.data.id
            );
            await expectStatus(shown, 200, JSON.stringify(shown.body));
            const stored = (shown.body as { data: StoredBackup }).data;
            expect(stored.encryption?.readable).toBe(false);
            expect(stored.encryption?.key_fingerprint).toBe(key.fingerprint);
            expect(stored.restorable).toBe(false);
            expect(stored.refusal?.code).toBe('backup_key_mismatch');

            const refused = await api.createTypedProjectRaw({ name: made, source });
            await expectStatus(refused, 409, JSON.stringify(refused.body));
            expect(firstProblem(refused).field).toBe('source.backup');
            expect(firstProblem(refused).code).toBe('backup_key_mismatch');
            expect(firstProblem(refused).key_fingerprint).toBe(key.fingerprint);
            await expectStatus(await api.getUserRaw(made), 404, 'nothing was made');
          }
        });

        await test.step('with the key back, beside another one, a project is made from it', async () => {
          const set = await api.setBackupKeyRaw({ encryption_key: key.encoded });
          await expectStatus(set, 200, JSON.stringify(set.body));
          expect(held(set).fingerprint).toBe(key.fingerprint);
          expect(held(set).earlier.map((earlier) => earlier.fingerprint)).toEqual([
            other.fingerprint,
          ]);

          const accepted = await api.createTypedProjectRaw({ name: made, source });
          await expectStatus(accepted, 202, JSON.stringify(accepted.body));
          const task = await api.followDeployTask(accepted.body, 'project from a sealed backup');
          expect(JSON.stringify(task), 'the task holds no key').not.toContain(key.encoded);
          const project = (await api.getUser(made)).data;
          expectFileContentEquals(
            await api.getFileContent(made, `${getDomainBasePath(project.domain)}/sealed.txt`),
            marker
          );
        });
      } finally {
        await api.deleteBackupKeyRaw(key.fingerprint);
        await api.deleteBackupKeyRaw(other.fingerprint);
        await api.deleteBackupKeyRaw(reading.fingerprint);
        await api.deleteUserSafe(made);
        if (backupId !== undefined) {
          await api.deleteProjectBackupRaw(user.username, backupId);
        }
        await api.deleteBackupContainerSafe(store.data.id);
      }
    }
  );
});
