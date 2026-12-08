import type { EngineApi } from '@/clients/engine-api';
import type { DeployLogSnapshot } from '@/types';
import { Timeouts } from '@/config/timeouts';
import { waitForCondition } from './retry';

/** Small public repo used as the live-engine git-deploy fixture. */
export const DEFAULT_DEPLOY_GIT_REPO = 'https://github.com/octocat/Spoon-Knife.git';

/** `GIT_REPO` when set, otherwise the public Spoon-Knife fixture. */
export function configuredGitRepo(): string {
  const fromEnv = process.env.GIT_REPO?.trim();
  return fromEnv !== undefined && fromEnv.length > 0 ? fromEnv : DEFAULT_DEPLOY_GIT_REPO;
}

export const TERMINAL_DEPLOY_STATUSES = ['success', 'partial', 'failed', 'cancelled'] as const;

export type TerminalDeployStatus = (typeof TERMINAL_DEPLOY_STATUSES)[number];

export function isTerminalDeployStatus(status: string): status is TerminalDeployStatus {
  return (TERMINAL_DEPLOY_STATUSES as readonly string[]).includes(status);
}

export async function waitForDeploy(
  api: EngineApi,
  username: string,
  options: { timeout?: number; interval?: number } = {}
): Promise<DeployLogSnapshot> {
  const timeout = options.timeout ?? Timeouts.deploy;
  const interval = options.interval ?? 3_000;
  let latest: DeployLogSnapshot | undefined;

  await waitForCondition(
    async () => {
      const response = await api.getDeployLogRaw(username);
      if (response.status !== 200) {
        return false;
      }
      const body = response.body as { data?: DeployLogSnapshot };
      latest = body.data;
      return latest !== undefined && isTerminalDeployStatus(latest.status);
    },
    {
      timeout,
      interval,
      message: `Deploy for ${username} did not reach a terminal status`,
      describeLast: () =>
        latest ? `status=${latest.status} stage=${latest.stage ?? 'none'}` : 'no deploy log yet',
    }
  );

  if (!latest) {
    throw new Error(`Deploy for ${username} produced no log`);
  }
  return latest;
}

export function containerServiceName(container: unknown): string | undefined {
  if (container === null || typeof container !== 'object') {
    return undefined;
  }
  const { service } = container as { service?: unknown };
  return typeof service === 'string' && service.length > 0 ? service : undefined;
}

/** The Docker state of a listed container, e.g. `running` / `exited`. */
export function containerState(container: unknown): string | undefined {
  if (container === null || typeof container !== 'object') {
    return undefined;
  }
  const { status } = container as { status?: unknown };
  return typeof status === 'string' && status.length > 0 ? status : undefined;
}

export function containerIsRunning(container: unknown): boolean {
  return containerState(container) === 'running';
}
