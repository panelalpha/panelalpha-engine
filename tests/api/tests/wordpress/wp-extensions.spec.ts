import { expect, test } from '@/fixtures/test-options';
import { expectOneOf } from '@/helpers/expect-one-of';
import { expectStatus } from '@/helpers/expect-status';
import { waitForPage } from '@/helpers/site-page';
import { testNetwork } from '@/helpers/test-network';
import { installWordPressSite } from '@/helpers/wordpress-site';

const PLUGIN = 'hello-dolly';
const THEME = 'twentytwentyone';
const PACKAGE_PLUGIN = 'classic-editor';
const pluginZip = (version: string) =>
  `https://downloads.wordpress.org/plugin/${PACKAGE_PLUGIN}.${version}.zip`;
const themeZip = (version: string) =>
  `https://downloads.wordpress.org/theme/${THEME}.${version}.zip`;

interface Extension {
  name: string;
  status: string;
}

interface Refusal {
  problems: { field: string; code: string }[];
}

interface PackageInstalled {
  action: 'installed' | 'updated';
  version_before: string | null;
  version_after: string | null;
  status_before: string | null;
  status_after: string | null;
}

/**
 * Plugins and themes through the typed endpoints, from the wordpress.org directory to
 * the site: what WordPress lists, and for a theme the stylesheet the served page loads.
 */
test.describe('WordPress plugins and themes', () => {
  test('a plugin is found, installed, switched on and off, updated and deleted', async ({
    api,
    userFactory,
  }) => {
    test.setTimeout(300_000);
    const user = await userFactory.createUser();
    const name = user.username;
    await installWordPressSite(api, user);
    const statusOf = async (slug: string) =>
      (await api.wp<Extension[]>(name, 'GET', 'plugins')).find((entry) => entry.name === slug)
        ?.status;

    await test.step('the directory search finds it', async () => {
      const found = await api.wp<{ slug: string }[]>(
        name,
        'GET',
        `plugins/search?term=${PLUGIN}&per_page=5`
      );
      expect(found.map((entry) => entry.slug)).toContain(PLUGIN);
    });

    await test.step('install', async () => {
      expect(await api.wp(name, 'GET', `plugins/${PLUGIN}/installed`)).toEqual({
        plugin: PLUGIN,
        installed: false,
      });
      const installed = await api.wp<{ message: string }>(name, 'POST', 'plugins/install', {
        slug: PLUGIN,
      });
      expect(installed.message).toMatch(/Installed 1 of 1 plugins/);
      expect(await api.wp(name, 'GET', `plugins/${PLUGIN}/installed`)).toEqual({
        plugin: PLUGIN,
        installed: true,
      });
      expect(await api.wp(name, 'GET', `plugins/${PLUGIN}`)).toMatchObject({
        name: PLUGIN,
        title: 'Hello Dolly',
      });
      expect(await statusOf(PLUGIN)).toBe('inactive');
    });

    await test.step('activate and deactivate', async () => {
      await api.wp(name, 'POST', `plugins/${PLUGIN}/activate`);
      expect(await statusOf(PLUGIN)).toBe('active');
      expect(
        (await api.wp<Extension[]>(name, 'GET', 'plugins?status=active')).map((entry) => entry.name)
      ).toEqual([PLUGIN]);
      await api.wp(name, 'POST', `plugins/${PLUGIN}/deactivate`);
      expect(await statusOf(PLUGIN)).toBe('inactive');
    });

    await test.step('update answers that it is current', async () => {
      const updated = await api.wp<{ message: string }>(name, 'POST', `plugins/${PLUGIN}/update`);
      expect(updated.message).toMatch(/already updated|Updated 1 of 1/);
    });

    await test.step('delete removes it', async () => {
      await api.wp(name, 'DELETE', `plugins/${PLUGIN}`);
      expect(await statusOf(PLUGIN)).toBeUndefined();
      expect(await api.wp(name, 'GET', `plugins/${PLUGIN}/installed`)).toMatchObject({
        installed: false,
      });
    });

    await test.step('a plugin that is not in the directory is refused', async () => {
      expectOneOf(
        (await api.wpRaw(name, 'POST', 'plugins/install', { slug: 'pa-no-such-plugin-0000' }))
          .status,
        [404, 422]
      );
    });
  });

  test('a theme is installed, becomes the stylesheet of the site, and is deleted', async ({
    api,
    anonymousRequest,
    userFactory,
  }) => {
    test.setTimeout(300_000);
    const user = await userFactory.createUser();
    const name = user.username;
    await installWordPressSite(api, user);
    const home = `https://${user.domain}/`;
    const themes = async () => api.wp<Extension[]>(name, 'GET', 'themes');
    const active = async () => (await themes()).find((entry) => entry.status === 'active')?.name;
    const shipped = (await active())!;

    await test.step('search and install', async () => {
      const found = await api.wp<{ slug: string }[]>(name, 'GET', `themes/search?term=${THEME}`);
      expect(found.map((entry) => entry.slug)).toContain(THEME);
      await api.wp(name, 'POST', 'themes/install', { slug: THEME });
      expect(await api.wp(name, 'GET', `themes/${THEME}/installed`)).toEqual({
        theme: THEME,
        installed: true,
      });
      expect(await api.wp(name, 'GET', `themes/${THEME}`)).toMatchObject({
        title: 'Twenty Twenty-One',
        status: 'inactive',
      });
    });

    await test.step('activate it and the page loads its stylesheet', async () => {
      await api.wp(name, 'POST', `themes/${THEME}/activate`);
      expect(await active()).toBe(THEME);
      await waitForPage(
        anonymousRequest,
        home,
        (page) => page.body.includes(`/wp-content/themes/${THEME}/`),
        'the page never used the new theme'
      );
    });

    await test.step('update answers that it is current', async () => {
      const updated = await api.wp<{ message: string }>(name, 'POST', `themes/${THEME}/update`);
      expect(updated.message).toMatch(/already updated|Updated 1 of 1/);
    });

    await test.step('the active theme cannot be deleted', async () => {
      expectOneOf((await api.wpRaw(name, 'DELETE', `themes/${THEME}`)).status, [409, 422]);
      expect(await active()).toBe(THEME);
    });

    await test.step('switch back, delete it, and the page leaves it', async () => {
      await api.wp(name, 'POST', `themes/${shipped}/activate`);
      await api.wp(name, 'DELETE', `themes/${THEME}`);
      expect((await themes()).map((entry) => entry.name)).not.toContain(THEME);
      await waitForPage(
        anonymousRequest,
        home,
        (page) => page.status === 200 && !page.body.includes(`/wp-content/themes/${THEME}/`),
        'the page kept the deleted theme'
      );
    });
  });

  test('a plugin and a theme are force-updated from ZIPs that are not installed by slug', async ({
    api,
    userFactory,
  }) => {
    test.setTimeout(300_000);
    const user = await userFactory.createUser();
    const name = user.username;
    await installWordPressSite(api, user);

    await test.step('a plugin ZIP by URL is installed', async () => {
      const installed = await api.wp<PackageInstalled>(name, 'POST', 'plugins/install', {
        url: pluginZip('1.6.3'),
      });
      expect(installed).toMatchObject({
        plugin: PACKAGE_PLUGIN,
        action: 'installed',
        version_before: null,
        version_after: '1.6.3',
        status_after: 'inactive',
      });
    });

    await test.step('a newer ZIP with force replaces it and it stays active', async () => {
      await api.wp(name, 'POST', `plugins/${PACKAGE_PLUGIN}/activate`);
      const updated = await api.wp<PackageInstalled>(name, 'POST', 'plugins/install', {
        url: pluginZip('1.6.5'),
        force: true,
      });
      expect(updated).toMatchObject({
        plugin: PACKAGE_PLUGIN,
        action: 'updated',
        version_before: '1.6.3',
        version_after: '1.6.5',
        status_before: 'active',
        status_after: 'active',
      });
    });

    await test.step('a ZIP put in the project is installed from there and removed', async () => {
      const file = `${user.domain}/${PACKAGE_PLUGIN}.zip`;
      await expectStatus(
        await api.fetchFileRaw(name, {
          url: pluginZip('1.6.3'),
          path: user.domain,
          filename: `${PACKAGE_PLUGIN}.zip`,
        }),
        200
      );
      expect((await api.fileExists(name, file)).exists).toBe(true);
      const updated = await api.wp<PackageInstalled>(name, 'POST', 'plugins/install', {
        file,
        force: true,
      });
      expect(updated).toMatchObject({
        action: 'updated',
        version_before: '1.6.5',
        version_after: '1.6.3',
        status_after: 'active',
      });
      expect((await api.fileExists(name, file)).exists).toBe(false);
    });

    await test.step('a theme ZIP with force replaces the installed theme', async () => {
      await api.wp(name, 'POST', 'themes/install', { url: themeZip('2.0') });
      const updated = await api.wp<PackageInstalled>(name, 'POST', 'themes/install', {
        url: themeZip('2.1'),
        force: true,
      });
      expect(updated).toMatchObject({
        theme: THEME,
        action: 'updated',
        version_before: '2.0',
        version_after: '2.1',
      });
    });

    await test.step('a ZIP that is not a plugin and a URL the engine may not fetch are refused', async () => {
      const theme = await api.wpRaw(name, 'POST', 'plugins/install', { url: themeZip('2.1') });
      await expectStatus(theme, 422);
      expect((theme.body as Refusal).problems[0]).toMatchObject({
        field: 'url',
        code: 'url_not_a_package',
      });
      for (const url of [
        `https://${testNetwork.LOOPBACK}/plugin.zip`,
        `https://${testNetwork.METADATA}/plugin.zip`,
      ]) {
        const refused = await api.wpRaw(name, 'POST', 'plugins/install', { url });
        await expectStatus(refused, 422, url);
        expect((refused.body as Refusal).problems[0], url).toMatchObject({
          field: 'url',
          code: 'host_refused',
        });
      }
    });
  });
});
