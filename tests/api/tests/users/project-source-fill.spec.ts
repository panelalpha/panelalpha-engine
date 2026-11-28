import { expect, test } from '@/fixtures/test-options';
import { Timeouts } from '@/config/timeouts';
import { expectStatus } from '@/helpers/expect-status';
import { randomUsername } from '@/helpers/random';
import { type EngineApi } from '@/clients/engine-api';

/** PUT /projects/{username}/source with a `project` source: an empty project filled with a copy of a template. */

interface Raw {
  status: number;
  body: unknown;
}

interface Refusal {
  problems: { field: string; code: string }[];
}

function firstProblem(raw: Raw): [string, string] {
  const problem = (raw.body as Refusal).problems[0];

  return [problem.field, problem.code];
}

async function created(api: EngineApi, raw: Raw, what: string): Promise<void> {
  await expectStatus(raw, 202, JSON.stringify(raw.body));
  await api.followDeployTask(raw.body, what);
}

async function bodyOf(api: EngineApi, path: string): Promise<string> {
  const response = await api.get(path);
  await expectStatus(response, 200, path);

  return JSON.stringify(await response.json());
}

test.describe('fill an empty project with a copy', () => {
  test('the engine says it fills from a project', async ({ api }) => {
    expect(await bodyOf(api, 'system/info')).toContain('project_source_attach_copy');
  });

  test(
    'an empty php_hosting project takes a suspended WordPress template',
    { tag: ['@slow'] },
    async ({ api }) => {
      test.setTimeout(Timeouts.deploy * 4);
      const template = randomUsername();
      const shop = randomUsername();
      const container = randomUsername();
      try {
        await created(
          api,
          await api.createTypedProjectRaw({
            name: template,
            domain: { tunnel: 'none' },
            source: {
              type: 'wordpress',
              title: 'Template site',
              admin: {
                user: 'tpladmin',
                email: 'tpl@example.com',
                password: 'fill-template-pass-1',
              },
            },
          }),
          'template'
        );
        await expectStatus(
          await api.put(`projects/${template}/suspend`),
          200,
          'suspend the template'
        );
        await created(
          api,
          await api.createTypedProjectRaw({
            name: shop,
            runtime: 'php_hosting',
            domain: { tunnel: 'none' },
          }),
          'empty php_hosting project'
        );
        const shopDomain = (await api.getUser(shop)).data.domain;

        const fill = await api.setProjectSourceRaw(shop, {
          source: { type: 'project', from: template },
        });
        await expectStatus(fill, 202, JSON.stringify(fill.body));
        expect(
          (fill.body as { data: { details: Record<string, unknown> } }).data.details
        ).toMatchObject({
          action: 'attach_copy',
          source_type: 'project',
          from: template,
          copy_databases: true,
        });
        await api.followDeployTask(fill.body, 'fill');

        expect(await bodyOf(api, `projects/${shop}/wp/core`)).toContain('"installed":true');
        expect(await bodyOf(api, `projects/${shop}/wp/options/siteurl`)).toContain(shopDomain);
        expect(await bodyOf(api, `projects/${shop}/wp/config/DB_NAME`)).toContain(`${shop}_`);
        expect(await bodyOf(api, `projects/${shop}/mysql/databases`)).toContain(`${shop}_`);
        expect((await api.getUser(template)).data.status, 'the template stays suspended').toBe(
          'suspended'
        );

        const again = await api.setProjectSourceRaw(shop, {
          source: { type: 'project', from: template },
        });
        await expectStatus(again, 409, JSON.stringify(again.body));
        expect(firstProblem(again)).toEqual(['source.type', 'project_not_empty']);

        await created(
          api,
          await api.createTypedProjectRaw({ name: container, domain: { tunnel: 'none' } }),
          'empty container'
        );
        const mismatch = await api.setProjectSourceRaw(container, {
          source: { type: 'project', from: template },
        });
        await expectStatus(mismatch, 422, JSON.stringify(mismatch.body));
        expect(firstProblem(mismatch)).toEqual(['source.from', 'source_kind_mismatch']);
      } finally {
        await api.deleteUserSafe(container);
        await api.deleteUserSafe(shop);
        await api.deleteUserSafe(template);
      }
    }
  );

  test(
    'an empty container project takes a copy of a deployed one',
    { tag: ['@slow'] },
    async ({ api }) => {
      test.setTimeout(Timeouts.deploy * 3);
      const template = randomUsername();
      const app = randomUsername();
      try {
        await created(
          api,
          await api.createTypedProjectRaw({
            name: template,
            domain: { tunnel: 'none' },
            source: {
              type: 'archive',
              url: 'https://github.com/octocat/Spoon-Knife/archive/refs/heads/main.zip',
            },
          }),
          'container template'
        );
        await created(
          api,
          await api.createTypedProjectRaw({ name: app, domain: { tunnel: 'none' } }),
          'empty container'
        );

        const fill = await api.setProjectSourceRaw(app, {
          source: { type: 'project', from: template },
        });
        await expectStatus(fill, 202, JSON.stringify(fill.body));
        await api.followDeployTask(fill.body, 'container fill');

        const health = await api.getAppHealthRaw(app);
        await expectStatus(health, 200, JSON.stringify(health.body));
      } finally {
        await api.deleteUserSafe(app);
        await api.deleteUserSafe(template);
      }
    }
  );
});
