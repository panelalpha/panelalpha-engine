import { expect, test } from '@/fixtures/test-options';
import { Timeouts } from '@/config/timeouts';
import { requireServing } from '@/helpers/app-health';
import { expectStatus } from '@/helpers/expect-status';
import { randomUsername } from '@/helpers/random';
import { type EngineApi } from '@/clients/engine-api';

/** POST /projects and PUT /projects/{name}/source with an `image` source: a published image run as it is. */

type Fields = Record<string, unknown>;

interface Raw {
  status: number;
  body: unknown;
}

interface Refusal {
  problems: { field: string; code: string }[];
}

function problemsOf(raw: Raw): [string, string][] {
  return (raw.body as Refusal).problems.map((p) => [p.field, p.code]);
}

async function followCreate(api: EngineApi, created: Raw, what: string): Promise<Fields> {
  await expectStatus(created, 202, JSON.stringify(created.body));
  const task = await api.followDeployTask(created.body, what);

  return (task.details ?? {}) as Fields;
}

async function assertServes(api: EngineApi, name: string): Promise<void> {
  const health = await api.getAppHealthRaw(name);
  await expectStatus(health, 200, JSON.stringify(health.body));
  expect(requireServing(health.body).serving, `${name} serves its app`).toBe('ok');
}

async function sourceOf(api: EngineApi, name: string): Promise<Fields> {
  const shown = await api.getUserRaw(name);
  await expectStatus(shown, 200, JSON.stringify(shown.body));

  return (shown.body as { data: { source: Fields } }).data.source;
}

async function assertNotCreated(api: EngineApi, name: string): Promise<void> {
  await expectStatus(await api.getUserRaw(name), 404, `${name} must not exist`);
}

test.describe('image project source', () => {
  test('an image the registry does not have is refused and creates nothing', async ({ api }) => {
    const name = randomUsername();
    const refused = await api.createTypedProjectRaw({
      name,
      source: { type: 'image', image: 'nginx:no-such-tag-panelalpha-test' },
    });

    await expectStatus(refused, 422, JSON.stringify(refused.body));
    expect(problemsOf(refused)[0]).toEqual(['source.image', 'source_image_not_found']);
    await assertNotCreated(api, name);
  });

  test('a ghcr.io image that does not exist reads as private or missing', async ({ api }) => {
    const name = randomUsername();
    const refused = await api.createTypedProjectRaw({
      name,
      source: { type: 'image', image: 'ghcr.io/panelalpha/no-such-image-panelalpha-test:1' },
    });

    await expectStatus(refused, 422, JSON.stringify(refused.body));
    expect(problemsOf(refused)[0]).toEqual(['source.image', 'source_image_denied']);
    await assertNotCreated(api, name);
  });

  test('a malformed image source is refused naming each field', async ({ api }) => {
    const name = randomUsername();
    const refused = await api.createTypedProjectRaw({
      name,
      source: { type: 'image', image: 'Not An Image', port: 0, volumes: ['/data'] },
      build: { recipe: 'php' },
    });

    await expectStatus(refused, 422, JSON.stringify(refused.body));
    expect(problemsOf(refused)).toEqual(
      expect.arrayContaining([
        ['source.image', 'source_image_invalid'],
        ['source.port', 'source_port_invalid'],
        ['source.volumes', 'source_volumes_must_be_object'],
        ['build.recipe', 'field_not_allowed'],
      ])
    );
    await assertNotCreated(api, name);
  });

  test(
    'a ghcr.io image exposing several ports deploys on the one named',
    { tag: ['@slow'] },
    async ({ api }) => {
      test.setTimeout(Timeouts.deploy * 2);
      const name = randomUsername();
      const image = 'ghcr.io/stefanprodan/podinfo:6.7.1';
      try {
        const unnamed = await api.createTypedProjectRaw({ name, source: { type: 'image', image } });
        await expectStatus(unnamed, 422, JSON.stringify(unnamed.body));
        expect(problemsOf(unnamed)[0]).toEqual(['source.port', 'source_port_required']);
        await assertNotCreated(api, name);

        const details = await followCreate(
          api,
          await api.createTypedProjectRaw({
            name,
            domain: { tunnel: 'none' },
            source: { type: 'image', image, port: 9898 },
          }),
          'typed create, ghcr image'
        );
        expect(details).toMatchObject({ source_type: 'image', image });
        expect(await sourceOf(api, name)).toEqual({ type: 'image', image, port: 9898 });
        await assertServes(api, name);
      } finally {
        await api.deleteUserSafe(name);
      }
    }
  );

  test(
    'a Docker Hub image moves to another tag and keeps its volume',
    { tag: ['@slow'] },
    async ({ api }) => {
      test.setTimeout(Timeouts.deploy * 3);
      const name = randomUsername();
      const volumes = { data: '/data' };
      try {
        await followCreate(
          api,
          await api.createTypedProjectRaw({
            name,
            domain: { tunnel: 'none' },
            source: { type: 'image', image: 'traefik/whoami:v1.10.3', volumes },
            build: { env_vars: { IMAGE_SOURCE_TEST: 'yes' } },
          }),
          'typed create, Docker Hub image'
        );
        expect(await sourceOf(api, name)).toEqual({
          type: 'image',
          image: 'traefik/whoami:v1.10.3',
          port: 80,
          volumes,
        });
        await assertServes(api, name);

        const set = await api.setProjectSourceRaw(name, {
          source: { type: 'image', image: 'traefik/whoami:v1.11.0', volumes },
        });
        await expectStatus(set, 202, JSON.stringify(set.body));
        expect((set.body as { data: { details: Fields } }).data.details).toMatchObject({
          action: 'deploy_archive',
          source_type: 'image',
          image: 'traefik/whoami:v1.11.0',
        });
        await api.followDeployTask(set.body, 'PUT /projects/{username}/source, image');

        expect((await sourceOf(api, name)).image).toBe('traefik/whoami:v1.11.0');
        await assertServes(api, name);
      } finally {
        await api.deleteUserSafe(name);
      }
    }
  );
});
