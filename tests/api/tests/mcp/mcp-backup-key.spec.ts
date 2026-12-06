import { randomBytes } from 'node:crypto';
import { expect, test } from '@/fixtures/test-options';
import {
  McpSession,
  expectMcpToolError,
  isMcpToolError,
  mcpResultText,
} from '@/helpers/mcp-helpers';
import { uniqueId } from '@/helpers/random';
import { skipUnless } from '@/helpers/test-helpers';

const KEY_TOOLS = ['system_backup_key_get', 'system_backup_key_set', 'system_backup_key_delete'];

/**
 * The backup key tools over MCP: an unscoped token reads which key the engine holds and is refused what is not a key,
 * and a project-scoped token is offered none of the tools. No key is set or removed here.
 */
test.describe('MCP backup key', () => {
  test('an unscoped token reads the backup key by fingerprint and is refused what is not a key', async ({
    api,
    anonymousRequest,
    settings,
  }) => {
    const created = await api.createMcpToken(uniqueId('mcp-key-'));
    const token = created.data.plain_text_token;
    skipUnless(token, 'createMcpToken did not return a plaintext token.');
    const before = await api.getBackupKeyRaw();

    try {
      const session = await McpSession.open(anonymousRequest, settings.apiBaseUrl, token);
      for (const tool of KEY_TOOLS) {
        expect(await session.describeTool(tool), `${tool} is offered`).toBeDefined();
      }

      const shown = await session.call('system_backup_key_get');
      expect(isMcpToolError(shown), mcpResultText(shown)).toBe(false);
      expect((JSON.parse(mcpResultText(shown)) as { data: { data: unknown } }).data.data).toEqual(
        (before.body as { data: unknown }).data
      );

      const notAKey = randomBytes(31).toString('base64');
      const refused = await session.call('system_backup_key_set', { encryption_key: notAKey });
      expectMcpToolError(refused, 'system_backup_key_set');
      expect(mcpResultText(refused)).not.toContain(notAKey);
      const setTool = await session.describeTool('system_backup_key_set');
      expect(JSON.stringify(setTool), 'the reading-only option is offered').toContain('"current"');
      const notForReading = await session.call('system_backup_key_set', {
        encryption_key: notAKey,
        current: false,
      });
      expectMcpToolError(notForReading, 'system_backup_key_set');

      const missing = await session.call('system_backup_key_delete', {
        fingerprint: '0000000000000000',
        confirm: true,
      });
      expectMcpToolError(missing, 'system_backup_key_delete');
      expect(mcpResultText(missing)).toContain('backup_key_not_found');

      expect((await api.getBackupKeyRaw()).body, 'nothing was changed').toEqual(before.body);
    } finally {
      await api.deleteMcpTokenSafe(created.data.id);
    }
  });

  test('a project-scoped token reaches no backup key tool', async ({
    api,
    anonymousRequest,
    settings,
    userFactory,
  }) => {
    const alice = await userFactory.createSimpleUser();
    const created = await api.createMcpToken(uniqueId('mcp-key-scoped-'), [alice.username]);
    const token = created.data.plain_text_token;
    skipUnless(token, 'createMcpToken did not return a plaintext token.');

    try {
      const session = await McpSession.open(anonymousRequest, settings.apiBaseUrl, token);
      for (const tool of KEY_TOOLS) {
        expect(await session.describeTool(tool), `${tool} is not offered`).toBeUndefined();
      }
      expectMcpToolError(await session.call('system_backup_key_get'), 'system_backup_key_get');
      expectMcpToolError(
        await session.call('system_backup_key_set', {
          encryption_key: randomBytes(32).toString('base64'),
        }),
        'system_backup_key_set'
      );
      expectMcpToolError(
        await session.call('system_backup_key_delete', {
          fingerprint: '0000000000000000',
          confirm: true,
        }),
        'system_backup_key_delete'
      );
    } finally {
      await api.deleteMcpTokenSafe(created.data.id);
    }
  });
});
