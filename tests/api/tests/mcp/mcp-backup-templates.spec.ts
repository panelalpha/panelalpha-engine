import { expect, test } from '@/fixtures/test-options';
import {
  McpSession,
  expectMcpToolError,
  isMcpToolError,
  mcpResultText,
} from '@/helpers/mcp-helpers';
import { rand, uniqueId } from '@/helpers/random';
import { skipUnless } from '@/helpers/test-helpers';

const TEMPLATE_TOOLS = ['template_create', 'template_list', 'template_get', 'template_delete'];

/**
 * The template tools over MCP: an unscoped token lists and reads a store's templates, and a project-scoped token is
 * offered none of them and cannot make or fill a project from a template either.
 */
test.describe('MCP backup templates', () => {
  test("an unscoped token reads a store's templates", async ({
    api,
    anonymousRequest,
    settings,
  }) => {
    const storeName = `pa-api-${rand('mt')}`;
    const store = await api.createBackupContainer({
      name: storeName,
      driver: 'local',
      location: `/opt/panelalpha/backups/${storeName}`,
    });
    const created = await api.createMcpToken(uniqueId('mcp-tpl-'));
    const token = created.data.plain_text_token;
    skipUnless(token, 'createMcpToken did not return a plaintext token.');

    try {
      const session = await McpSession.open(anonymousRequest, settings.apiBaseUrl, token);
      for (const tool of TEMPLATE_TOOLS) {
        expect(await session.describeTool(tool), `${tool} is offered`).toBeDefined();
      }

      const listed = await session.call('template_list', { container: storeName });
      expect(isMcpToolError(listed), mcpResultText(listed)).toBe(false);
      expect(
        (JSON.parse(mcpResultText(listed)) as { data: { data: unknown[] } }).data.data
      ).toEqual([]);

      const missing = await session.call('template_get', {
        container: String(store.data.id),
        name: 'nothing-here',
      });
      expectMcpToolError(missing, 'template_get');
      expect(mcpResultText(missing)).toContain('template_not_found');

      const badName = await session.call('template_create', {
        name: 'nosuchproject999',
        container: storeName,
        template: 'Bad Name',
      });
      expectMcpToolError(badName, 'template_create');
    } finally {
      await api.deleteMcpTokenSafe(created.data.id);
      await api.deleteBackupContainerSafe(store.data.id);
    }
  });

  test('a project-scoped token reaches no template', async ({
    api,
    anonymousRequest,
    settings,
    userFactory,
  }) => {
    const alice = await userFactory.createSimpleUser();
    const created = await api.createMcpToken(uniqueId('mcp-tpl-scoped-'), [alice.username]);
    const token = created.data.plain_text_token;
    skipUnless(token, 'createMcpToken did not return a plaintext token.');

    try {
      const session = await McpSession.open(anonymousRequest, settings.apiBaseUrl, token);
      for (const tool of TEMPLATE_TOOLS) {
        expect(await session.describeTool(tool), `${tool} is not offered`).toBeUndefined();
      }
      expectMcpToolError(
        await session.call('template_create', {
          name: alice.username,
          container: '1',
          template: 'mine',
        }),
        'template_create'
      );
      expectMcpToolError(await session.call('template_list', { container: '1' }), 'template_list');

      const filled = await session.call('project_source_set', {
        name: alice.username,
        source: { type: 'template', container: '1', name: 'shop' },
      });
      expectMcpToolError(filled, 'project_source_set');
      expect(mcpResultText(filled), 'the refusal says why').toContain(
        'only an unscoped token may make a project from a template'
      );
    } finally {
      await api.deleteMcpTokenSafe(created.data.id);
    }
  });
});
