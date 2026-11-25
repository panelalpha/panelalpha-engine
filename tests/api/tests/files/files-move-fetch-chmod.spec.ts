import { expect, test } from '@/fixtures/test-options';
import { CleanupSteps } from '@/helpers/cleanup-step';
import {
  fetchCouldNotDownload,
  getDomainBasePath,
  removeFileIfPresent,
} from '@/helpers/file-path-helpers';
import { uniqueId } from '@/helpers/random';
import { expectStatus } from '@/helpers/expect-status';
import { testNetwork } from '@/helpers/test-network';

const INTERNAL_TARGET = `http://${testNetwork.LOOPBACK}/`;

/** Public redirectors to an internal target, tried in turn: some refuse one or are unreachable. */
const REDIRECTORS = [
  'https://postman-echo.com/redirect-to?url=',
  'https://httpbin.dev/redirect-to?url=',
  'https://httpbin.org/redirect-to?url=',
];

async function redirectsInternally(url: string): Promise<boolean> {
  try {
    const response = await fetch(url, { redirect: 'manual', signal: AbortSignal.timeout(15_000) });
    return (
      response.status >= 300 &&
      response.status < 400 &&
      response.headers.get('location') === INTERNAL_TARGET
    );
  } catch {
    return false;
  }
}

async function internalRedirects(): Promise<string[]> {
  const urls = REDIRECTORS.map((redirector) => redirector + encodeURIComponent(INTERNAL_TARGET));
  const working = await Promise.all(urls.map(redirectsInternally));
  return urls.filter((_, index) => working[index]);
}

test.describe('move contents, fetch and chmod', () => {
  test('move-contents moves children and leaves the source directory', async ({
    api,
    userFactory,
  }) => {
    const user = await userFactory.createSimpleUser();
    const root = `${getDomainBasePath(user.domain)}/${uniqueId('mv-')}`;
    const source = `${root}/source`;
    const dest = `${root}/dest`;

    const cleanup = new CleanupSteps();
    try {
      await api.createDirectory(user.username, source, true);
      await api.createDirectory(user.username, dest, true);
      await api.putFileContents(user.username, `${source}/a.txt`, 'new');
      await api.putFileContents(user.username, `${source}/b.txt`, 'b');
      await api.putFileContents(user.username, `${dest}/a.txt`, 'old');

      const kept = await api.moveDirectoryContentsRaw(user.username, {
        source_path: source,
        dest_path: dest,
        override: false,
      });
      await expectStatus(kept, 200);
      expect(await api.getFileContent(user.username, `${dest}/a.txt`)).toBe('old');
      expect(await api.getFileContent(user.username, `${source}/a.txt`)).toBe('new');
      expect(await api.getFileContent(user.username, `${dest}/b.txt`)).toBe('b');

      await api.moveDirectoryContents(user.username, source, dest, true);
      expect(await api.getFileContent(user.username, `${dest}/a.txt`)).toBe('new');
      expect((await api.fileExists(user.username, `${source}/a.txt`)).exists).toBe(false);
      expect((await api.fileExists(user.username, source)).exists).toBe(true);

      const missing = await api.moveDirectoryContentsRaw(user.username, {
        source_path: source,
        dest_path: `${root}/missing`,
      });
      await expectStatus(missing, 400);
    } catch (error) {
      cleanup.bodyFailed(error);
      throw error;
    } finally {
      await cleanup.run(`remove ${root}`, () => api.removeFile(user.username, root, true));
      await cleanup.finish();
    }
  });

  test('chmod accepts an octal mode and fetch refuses a non-http URL', async ({
    api,
    userFactory,
  }) => {
    const user = await userFactory.createSimpleUser();
    const path = `${getDomainBasePath(user.domain)}/${uniqueId('mode')}.sh`;

    const cleanup = new CleanupSteps();
    try {
      await api.putFileContents(user.username, path, '#!/bin/sh\n');
      await api.chmodFile(user.username, path, '755');
      expect(await api.getFileContent(user.username, path)).toContain('#!/bin/sh');

      const badMode = await api.chmodFileRaw(user.username, { path, mode: '999' });
      await expectStatus(badMode, 422);

      const fetched = await api.fetchFileRaw(user.username, {
        url: 'file:///etc/passwd',
        path: getDomainBasePath(user.domain),
        filename: 'stolen.txt',
      });
      await expectStatus(fetched, 422);
      expect(
        (await api.fileExists(user.username, `${getDomainBasePath(user.domain)}/stolen.txt`)).exists
      ).toBe(false);
    } catch (error) {
      cleanup.bodyFailed(error);
      throw error;
    } finally {
      await cleanup.run(`remove ${path}`, () => api.removeFile(user.username, path));
      await cleanup.finish();
    }
  });

  test('fetch refuses an internal address', async ({ api, userFactory }) => {
    const user = await userFactory.createSimpleUser();
    const dir = getDomainBasePath(user.domain);

    const cleanup = new CleanupSteps();
    try {
      for (const url of [
        `http://${testNetwork.LOOPBACK}/`,
        `http://${testNetwork.METADATA}/latest/meta-data/`,
        'http://[::1]/',
        `http://${testNetwork.PRIVATE_10}/`,
      ]) {
        const response = await api.fetchFileRaw(user.username, {
          url,
          path: dir,
          filename: 'internal.txt',
        });
        await expectStatus(response, 422);
        const body = response.body as { problems?: { field?: string; code?: string }[] };
        expect(body.problems?.[0]?.field, url).toBe('url');
        expect(body.problems?.[0]?.code, url).toBe('host_refused');
      }
      expect((await api.fileExists(user.username, `${dir}/internal.txt`)).exists).toBe(false);
    } catch (error) {
      cleanup.bodyFailed(error);
      throw error;
    } finally {
      await cleanup.run(`remove ${dir}/internal.txt`, async () => {
        await removeFileIfPresent(api, user.username, `${dir}/internal.txt`);
      });
      await cleanup.finish();
    }
  });

  test('fetch refuses a redirect to an internal address', async ({ api, userFactory }) => {
    const redirects = await internalRedirects();
    test.skip(
      redirects.length === 0,
      'No public redirector this case knows answered with a redirect to an internal address.'
    );
    const user = await userFactory.createSimpleUser();
    const dir = getDomainBasePath(user.domain);

    const attempts: Awaited<ReturnType<typeof api.fetchFileRaw>>[] = [];
    for (const url of redirects) {
      attempts.push(
        await api.fetchFileRaw(user.username, { url, path: dir, filename: 'redirected.txt' })
      );
      if (!fetchCouldNotDownload(attempts[attempts.length - 1])) {
        break;
      }
    }
    const redirected = attempts[attempts.length - 1];
    test.skip(
      fetchCouldNotDownload(redirected),
      'The engine could not download from any public redirector this case knows.'
    );

    const cleanup = new CleanupSteps();
    try {
      await expectStatus(redirected, 422);
      const body = redirected.body as { problems?: { field?: string; code?: string }[] };
      expect(body.problems?.[0]?.field).toBe('url');
      expect(body.problems?.[0]?.code).toBe('host_refused');
      expect((await api.fileExists(user.username, `${dir}/redirected.txt`)).exists).toBe(false);
    } catch (error) {
      cleanup.bodyFailed(error);
      throw error;
    } finally {
      await cleanup.run(`remove ${dir}/redirected.txt`, async () => {
        await removeFileIfPresent(api, user.username, `${dir}/redirected.txt`);
      });
      await cleanup.finish();
    }
  });
});
