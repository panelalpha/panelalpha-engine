import { expect, test } from '@/fixtures/test-options';
import { expectStatus } from '@/helpers/expect-status';
import {
  McpSession,
  expectMcpToolError,
  mcpResultText,
  readMcpToolCatalogue,
} from '@/helpers/mcp-helpers';
import { uniqueId } from '@/helpers/random';
import { skipUnless } from '@/helpers/test-helpers';

/**
 * A destructive MCP tool runs only with `confirm: true`.
 *
 * `IsDestructive` and the server instructions only ask an assistant to check
 * with the operator; an assistant that did not still deleted the project. Every
 * DELETE tool (and `cdn_purge`) now takes a required `confirm`, and a call
 * without `confirm: true` is refused with 422 `confirm_required` before the
 * endpoint runs. The REST API is unchanged: the panel calls it directly.
 *
 * The positive path (a confirmed delete reaches the endpoint) is in
 * firewall-mcp.spec.ts and mcp-backup-key.spec.ts.
 */
const NON_DELETE_CONFIRM_TOOLS = ['cdn_purge'];

test.describe('MCP destructive tools need confirm', () => {
  test('every destructive tool advertises a required boolean confirm', async ({
    api,
    anonymousRequest,
    settings,
  }) => {
    const catalogue = readMcpToolCatalogue();
    skipUnless(catalogue, 'core/app/Mcp/tool-names.php is not readable from this checkout.');
    const destructive = catalogue
      .filter((entry) => entry.verb === 'DELETE' || NON_DELETE_CONFIRM_TOOLS.includes(entry.tool))
      .map((entry) => entry.tool);
    expect(destructive.length, 'the catalogue has delete tools').toBeGreaterThan(40);

    const created = await api.createMcpToken(uniqueId('mcp-confirm-schema-'));
    const token = created.data.plain_text_token;
    skipUnless(token, 'createMcpToken did not return a plaintext token.');

    try {
      const session = await McpSession.open(anonymousRequest, settings.apiBaseUrl, token);
      const missing: string[] = [];
      for (const name of destructive) {
        const tool = await session.describeTool(name);
        if (tool === undefined) {
          continue; // Narrowed by MCP_TOOLSETS / MCP_PERMISSION_MODE: not offered, nothing to confirm.
        }
        const schema = (tool.inputSchema ?? {}) as {
          properties?: Record<string, { type?: unknown }>;
          required?: unknown;
        };
        const required = Array.isArray(schema.required) ? schema.required : [];
        if (schema.properties?.confirm?.type !== 'boolean' || !required.includes('confirm')) {
          missing.push(name);
        }
      }
      expect(missing, 'destructive tools without a required boolean `confirm`').toEqual([]);
    } finally {
      await api.deleteMcpTokenSafe(created.data.id);
    }
  });

  test('project_delete without confirm: true is refused and deletes nothing', async ({
    api,
    anonymousRequest,
    settings,
    userFactory,
  }) => {
    const user = await userFactory.createSimpleUser();
    const created = await api.createMcpToken(uniqueId('mcp-confirm-'));
    const token = created.data.plain_text_token;
    skipUnless(token, 'createMcpToken did not return a plaintext token.');

    try {
      const session = await McpSession.open(anonymousRequest, settings.apiBaseUrl, token);
      skipUnless(
        await session.describeTool('project_delete'),
        'project_delete is not offered on this engine (MCP_PERMISSION_MODE / denied tools).'
      );

      for (const [label, args] of [
        ['no confirm', { name: user.username }],
        ['confirm: false', { name: user.username, confirm: false }],
        ['confirm: "true"', { name: user.username, confirm: 'true' }],
        ['confirm: 1', { name: user.username, confirm: 1 }],
      ] as const) {
        const refused = await session.call('project_delete', args);
        expectMcpToolError(refused, `project_delete (${label})`);
        const text = mcpResultText(refused);
        expect(text, `${label}: the refusal is a 422`).toContain('"status":422');
        expect(text, `${label}: the refusal names the code`).toContain('confirm_required');
      }

      await expectStatus(await api.getUserRaw(user.username), 200, 'the project was not deleted');
    } finally {
      await api.deleteMcpTokenSafe(created.data.id);
    }
  });
});
