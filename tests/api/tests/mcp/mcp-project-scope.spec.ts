import { expect, test } from '@/fixtures/test-options';
import { Timeouts } from '@/config/timeouts';
import {
  McpSession,
  expectMcpToolError,
  mcpResultText,
  type McpPayload,
} from '@/helpers/mcp-helpers';
import { uniqueId } from '@/helpers/random';
import { skipUnless } from '@/helpers/test-helpers';

interface ProjectListItem {
  username: string;
}

interface TaskListItem {
  id: number;
  username: string | null;
}

interface ScopedSystemInfo {
  host: unknown;
  unreadable_secrets: { projects: string[] };
  orphan_account_containers: { containers: { project: string }[] };
}

/** The API body a successful tool wraps under `data`. */
function toolData(payload: McpPayload): unknown {
  const parsed: unknown = JSON.parse(mcpResultText(payload));
  if (parsed !== null && typeof parsed === 'object' && 'data' in parsed) {
    return parsed.data;
  }
  return parsed;
}

/**
 * A token created with `projects` reaches those projects and nothing else,
 * over both MCP and REST, and the scope can be moved under it.
 */
test.describe('MCP project scope', () => {
  test('a project-scoped token reaches only its project', async ({
    api,
    anonymousRequest,
    settings,
    userFactory,
  }) => {
    // Two real projects, their deploy tasks, and a scoped session.
    test.setTimeout(Timeouts.deploy * 2);

    const alice = await userFactory.createSimpleUser();
    const bob = await userFactory.createSimpleUser();

    const created = await api.createMcpToken(uniqueId('mcp-scope-'), [alice.username]);
    const token = created.data.plain_text_token;
    skipUnless(token, 'createMcpToken did not return a plaintext token.');

    try {
      const session = await McpSession.open(anonymousRequest, settings.apiBaseUrl, token);

      await session.callOk('project_get', { name: alice.username });
      expectMcpToolError(await session.call('project_get', { name: bob.username }), 'project_get');

      const projects = toolData(await session.callOk('project_list')) as {
        data: ProjectListItem[];
      };
      expect(projects.data.map((project) => project.username)).toEqual([alice.username]);

      const version = (await api.getDomainPhpVersion(alice.domain)).data;
      await session.callOk('domain_php_version_set', { domain: alice.domain, version });
      expectMcpToolError(
        await session.call('domain_php_version_set', { domain: bob.domain, version }),
        'domain_php_version_set'
      );

      expect(await session.describeTool('firewall_status')).toBeUndefined();
      expectMcpToolError(await session.call('firewall_status'), 'firewall_status');
      const info = toolData(await session.callOk('system_info')) as { data: ScopedSystemInfo };
      expect(info.data.host, "the host block is the operator's").toBeNull();
      expect(
        info.data.unreadable_secrets.projects.every((name) => name === alice.username),
        'unreadable_secrets named another project'
      ).toBe(true);
      expect(
        info.data.orphan_account_containers.containers.every(
          (container) => container.project === alice.username
        ),
        'orphan_account_containers named another project'
      ).toBe(true);

      // The scoped token reads by id exactly what task_list shows it: the tasks it started and the
      // engine's own. The operator's deploy of Alice's project is another token's task, so it is refused.
      const listed = toolData(await session.callOk('task_list')) as { data: TaskListItem[] };
      expect(
        listed.data.every((task) => task.username === alice.username),
        'the task list leaked another project'
      ).toBe(true);
      for (const task of listed.data.slice(0, 3)) {
        await session.callOk('task_get', { id: task.id });
      }

      const listedIds = new Set(listed.data.map((task) => task.id));
      const aliceTasks = await api.listTasks({ username: alice.username });
      const operatorTask = aliceTasks.data.find((task) => !listedIds.has(task.id));
      if (operatorTask !== undefined) {
        expectMcpToolError(await session.call('task_get', { id: operatorTask.id }), 'task_get');
      }

      const bobTasks = await api.listTasks({ username: bob.username });
      skipUnless(bobTasks.data[0], 'the Bob project has no task to refuse.');
      expectMcpToolError(await session.call('task_get', { id: bobTasks.data[0].id }), 'task_get');

      const logs = await api.listMcpActivityLogs({ project: alice.username });
      expect(logs.data.length, 'no activity log entry carries the project').toBeGreaterThan(0);
      expect(
        logs.data.every((row) => row.project === alice.username),
        'the activity log filter returned another project'
      ).toBe(true);

      await api.updateMcpTokenProjects(created.data.id, [bob.username]);
      expectMcpToolError(
        await session.call('project_get', { name: alice.username }),
        'project_get'
      );
      await session.callOk('project_get', { name: bob.username });
    } finally {
      await api.deleteMcpTokenSafe(created.data.id);
    }
  });
});
