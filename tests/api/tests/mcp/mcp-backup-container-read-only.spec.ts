import { expect, test } from '@/fixtures/test-options';
import { McpSession, isMcpToolError, mcpResultText } from '@/helpers/mcp-helpers';
import { rand, uniqueId } from '@/helpers/random';
import { skipUnless } from '@/helpers/test-helpers';

function storeIn(payload: Parameters<typeof mcpResultText>[0]): { id: number; read_only: boolean } {
  return (
    JSON.parse(mcpResultText(payload)) as { data: { data: { id: number; read_only: boolean } } }
  ).data.data;
}

/**
 * A read-only backup store over MCP: backup_container_create and backup_container_update take `read_only`, the store
 * reads back with it, and making it the default answers `backup_container_read_only`.
 */
test.describe('MCP read-only backup store', () => {
  test('the container tools set and show read_only, and it is never the default', async ({
    api,
    anonymousRequest,
    settings,
  }) => {
    const name = `pa-api-${rand('mr')}`;
    const created = await api.createMcpToken(uniqueId('mcp-ro-'));
    const token = created.data.plain_text_token;
    skipUnless(token, 'createMcpToken did not return a plaintext token.');
    let storeId: number | undefined;

    try {
      const session = await McpSession.open(anonymousRequest, settings.apiBaseUrl, token);
      for (const tool of ['backup_container_create', 'backup_container_update']) {
        const described = await session.describeTool(tool);
        expect(JSON.stringify(described?.inputSchema), `${tool} takes read_only`).toContain(
          'read_only'
        );
      }

      const made = await session.call('backup_container_create', {
        name,
        driver: 'local',
        location: `/opt/panelalpha/backups/${name}`,
        read_only: true,
      });
      expect(isMcpToolError(made), mcpResultText(made)).toBe(false);
      const store = storeIn(made);
      storeId = store.id;
      expect(store.read_only, 'created read-only').toBe(true);

      const shown = await session.call('backup_container_get', { id: store.id });
      expect(storeIn(shown).read_only, 'read back read-only').toBe(true);

      const asDefault = await session.call('backup_container_update', {
        id: store.id,
        default: true,
      });
      expect(isMcpToolError(asDefault), mcpResultText(asDefault)).toBe(true);
      expect(mcpResultText(asDefault)).toContain('backup_container_read_only');

      const writable = await session.call('backup_container_update', {
        id: store.id,
        read_only: false,
      });
      expect(isMcpToolError(writable), mcpResultText(writable)).toBe(false);
      expect(storeIn(writable).read_only, 'writable again').toBe(false);
    } finally {
      await api.deleteMcpTokenSafe(created.data.id);
      if (storeId !== undefined) {
        await api.deleteBackupContainerSafe(storeId);
      }
    }
  });
});
