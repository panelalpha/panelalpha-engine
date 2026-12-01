import { test } from '@playwright/test';
import type { EngineApi } from '@/clients/engine-api';

/** The problem code every pgsql route answers with while PostgreSQL is off. */
export const PGSQL_NOT_ENABLED = 'pgsql_not_enabled';

export const PGSQL_OFF_SKIP =
  'PostgreSQL is not enabled on this engine; an operator turns it on with `pae pgsql:enable`.';

export const PGSQL_ON_SKIP =
  'PostgreSQL is enabled on this engine; the pgsql_not_enabled refusal is only checked while it is off.';

/** True when a response body carries the `pgsql_not_enabled` problem. */
export function isPgsqlNotEnabled(body: unknown): boolean {
  const problems = (body as { problems?: { code?: unknown }[] } | null)?.problems;
  return Array.isArray(problems) && problems.some((problem) => problem.code === PGSQL_NOT_ENABLED);
}

let enabled: Promise<boolean> | undefined;

/**
 * Whether the engine serves PostgreSQL, read once per worker from server-info:
 * 200 is on, 409 `pgsql_not_enabled` is off, and anything else is a failure.
 */
export function pgsqlEnabled(api: EngineApi, username: string): Promise<boolean> {
  enabled ??= probe(api, username);
  return enabled;
}

async function probe(api: EngineApi, username: string): Promise<boolean> {
  const response = await api.get(`projects/${username}/pgsql/server-info`);
  if (response.status() === 200) {
    return true;
  }
  const body: unknown = await response.json().catch(() => null);
  if (response.status() === 409 && isPgsqlNotEnabled(body)) {
    return false;
  }
  throw new Error(
    `GET projects/${username}/pgsql/server-info answered ${response.status()}: ${JSON.stringify(body)}`
  );
}

/** Skips the calling test while PostgreSQL is off on the engine. */
export async function skipUnlessPgsqlEnabled(api: EngineApi, username: string): Promise<void> {
  test.skip(!(await pgsqlEnabled(api, username)), PGSQL_OFF_SKIP);
}
