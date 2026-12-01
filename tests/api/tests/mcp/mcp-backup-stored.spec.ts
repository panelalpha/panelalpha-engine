import { expect, test } from '@/fixtures/test-options';
import {
  McpSession,
  expectMcpToolError,
  isMcpToolError,
  mcpResultText,
} from '@/helpers/mcp-helpers';
import { rand, uniqueId } from '@/helpers/random';
import { skipUnless } from '@/helpers/test-helpers';

const STORED_TOOLS = ['stored_backup_list', 'stored_backup_get'];

/**
 * The stored-backup tools over MCP: an unscoped token lists and reads the project backups a store holds, and a
 * project-scoped token is offered neither tool and cannot make or fill a project from one either.
 */
test.describe('MCP project backups in a backup store', () => {
  test("an unscoped token reads a store's project backups", async ({
    api,
    anonymousRequest,
    settings,
  }) => {
    const storeName = `pa-api-${rand('ms')}`;
    const store = await api.createBackupContainer({
      name: storeName,
      driver: 'local',
      location: `/opt/panelalpha/backups/${storeName}`,
    });
    const created = await api.createMcpToken(uniqueId('mcp-stored-'));
    const token = created.data.plain_text_token;
    skipUnless(token, 'createMcpToken did not return a plaintext token.');

    try {
      const session = await McpSession.open(anonymousRequest, settings.apiBaseUrl, token);
      for (const tool of STORED_TOOLS) {
        expect(await session.describeTool(tool), `${tool} is offered`).toBeDefined();
      }

      const listed = await session.call('stored_backup_list', { container: storeName });
      expect(isMcpToolError(listed), mcpResultText(listed)).toBe(false);
      expect(
        (JSON.parse(mcpResultText(listed)) as { data: { data: unknown[] } }).data.data
      ).toEqual([]);

      const narrowed = await session.call('stored_backup_list', {
        container: String(store.data.id),
        project: 'nosuchproject999',
      });
      expect(isMcpToolError(narrowed), mcpResultText(narrowed)).toBe(false);

      const missing = await session.call('stored_backup_get', {
        container: String(store.data.id),
        project: 'nosuchproject999',
        backup: '1',
      });
      expectMcpToolError(missing, 'stored_backup_get');
      expect(mcpResultText(missing)).toContain('stored_backup_not_found');

      const unknown = await session.call('project_create', {
        name: `sb${rand()}`.slice(0, 12),
        source: { type: 'backup', container: storeName, project: 'nosuchproject999', backup: '1' },
      });
      expectMcpToolError(unknown, 'project_create');
      expect(mcpResultText(unknown)).toContain('stored_backup_not_found');
    } finally {
      await api.deleteMcpTokenSafe(created.data.id);
      await api.deleteBackupContainerSafe(store.data.id);
    }
  });

  test('a project-scoped token reaches no backup in a store', async ({
    api,
    anonymousRequest,
    settings,
    userFactory,
  }) => {
    const alice = await userFactory.createSimpleUser();
    const created = await api.createMcpToken(uniqueId('mcp-stored-scoped-'), [alice.username]);
    const token = created.data.plain_text_token;
    skipUnless(token, 'createMcpToken did not return a plaintext token.');

    try {
      const session = await McpSession.open(anonymousRequest, settings.apiBaseUrl, token);
      for (const tool of STORED_TOOLS) {
        expect(await session.describeTool(tool), `${tool} is not offered`).toBeUndefined();
      }
      expectMcpToolError(
        await session.call('stored_backup_list', { container: '1' }),
        'stored_backup_list'
      );
      expectMcpToolError(
        await session.call('stored_backup_get', {
          container: '1',
          project: alice.username,
          backup: '1',
        }),
        'stored_backup_get'
      );

      const filled = await session.call('project_source_set', {
        name: alice.username,
        source: { type: 'backup', container: '1', project: alice.username, backup: '1' },
      });
      expectMcpToolError(filled, 'project_source_set');
      expect(mcpResultText(filled), 'the refusal says why').toContain(
        'only an unscoped token may make a project from a backup in a backup store'
      );
    } finally {
      await api.deleteMcpTokenSafe(created.data.id);
    }
  });
});
