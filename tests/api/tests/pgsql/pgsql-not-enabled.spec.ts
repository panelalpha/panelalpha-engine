import { expect, test, type APIRequestContext, type APIResponse } from '@/fixtures/test-options';
import { expectStatus } from '@/helpers/expect-status';
import { PGSQL_NOT_ENABLED, PGSQL_ON_SKIP, pgsqlEnabled } from '@/helpers/pgsql-helpers';

interface PgsqlRoute {
  label: string;
  method: 'get' | 'post' | 'put' | 'delete';
  path: string;
  data?: Record<string, string>;
}

/** Every pgsql route, relative to `<prefix>/<username>/pgsql/`. */
const ROUTES: readonly PgsqlRoute[] = [
  { label: 'list databases', method: 'get', path: 'databases' },
  { label: 'create a database', method: 'post', path: 'databases', data: { name: 'offdb' } },
  { label: 'read a database', method: 'get', path: 'databases/offdb' },
  { label: 'delete a database', method: 'delete', path: 'databases/offdb' },
  {
    label: 'rename a database',
    method: 'put',
    path: 'databases/offdb/rename',
    data: { name: 'offdb2' },
  },
  { label: 'list users', method: 'get', path: 'users' },
  {
    label: 'create a user',
    method: 'post',
    path: 'users',
    data: { name: 'offuser', password: 'OffPass123!' },
  },
  { label: 'read a user', method: 'get', path: 'users/offuser' },
  { label: 'delete a user', method: 'delete', path: 'users/offuser' },
  { label: 'rename a user', method: 'put', path: 'users/offuser/rename', data: { name: 'offu2' } },
  {
    label: 'change a user password',
    method: 'put',
    path: 'users/offuser/change-password',
    data: { password: 'OffPass456!' },
  },
  { label: 'read privileges', method: 'get', path: 'privileges/offuser/offdb' },
  {
    label: 'set privileges',
    method: 'put',
    path: 'privileges/offuser/offdb',
    data: { privileges: 'SELECT' },
  },
  { label: 'revoke privileges', method: 'delete', path: 'privileges/offuser/offdb' },
  { label: 'read server info', method: 'get', path: 'server-info' },
];

const UNKNOWN_PROJECT = 'pgsqlnoproject';

async function send(
  request: APIRequestContext,
  route: PgsqlRoute,
  base: string
): Promise<APIResponse> {
  const url = `${base}/pgsql/${route.path}`;
  return route.data === undefined
    ? request[route.method](url)
    : request[route.method](url, { data: route.data });
}

test.beforeEach(async ({ api, setupUser }) => {
  test.skip(await pgsqlEnabled(api, setupUser.username), PGSQL_ON_SKIP);
});

/**
 * While PostgreSQL is off, every pgsql route refuses with 409
 * `pgsql_not_enabled` before it looks the project up, and tells the caller how
 * an operator turns PostgreSQL on.
 */
test.describe('PostgreSQL routes while PostgreSQL is off', () => {
  const targets = [
    ['an existing project', (username: string) => `projects/${username}`],
    ['an unknown project', () => `projects/${UNKNOWN_PROJECT}`],
    ['the /users alias', (username: string) => `users/${username}`],
  ] as const;

  for (const [target, base] of targets) {
    for (const route of ROUTES) {
      test(`${route.label} on ${target} answers 409 pgsql_not_enabled`, async ({
        authedRequest,
        setupUser,
      }) => {
        const response = await send(authedRequest, route, base(setupUser.username));
        await expectStatus(response, 409);
        const body = (await response.json()) as {
          problems?: {
            field?: string;
            code?: string;
            hints?: { type?: string; action?: string; command?: string }[];
          }[];
        };
        expect(body.problems).toContainEqual(
          expect.objectContaining({ field: 'pgsql', code: PGSQL_NOT_ENABLED })
        );
        expect(body.problems?.[0]?.hints).toContainEqual(
          expect.objectContaining({
            type: 'cli',
            action: 'enable_pgsql',
            command: 'pae pgsql:enable',
          })
        );
      });
    }
  }
});
