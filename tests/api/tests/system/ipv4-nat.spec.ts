import { expect, test } from '@/fixtures/test-options';
import { CleanupSteps } from '@/helpers/cleanup-step';
import { expectOneOf } from '@/helpers/expect-one-of';
import { randomIpv4 } from '@/helpers/random';
import { skipUnless } from '@/helpers/test-helpers';
import { testNetwork } from '@/helpers/test-network';

/**
 * NAT mode lets the engine serve sites on a public address that the host itself
 * does not hold, by mapping that public address to a local one.
 *
 * `default_ipv4` is engine-wide state: leaving it pointed at a test address
 * would break provisioning for every spec that follows, so each test restores
 * what it found in a finally block.
 */

/** TEST-NET-3 (RFC 5737) — routable nowhere, so it is genuinely "non-local". */
const NON_LOCAL_IPV4 = testNetwork.public(50);

test.describe('IPv4 NAT maps', () => {
  /** The engine refuses a map for a local address the host does not hold, so it maps the sites' own. */
  test('a map is created, listed and deleted', async ({ api }) => {
    const localIp = (await api.getSystemInfo()).data.default_ipv4 ?? '';
    skipUnless(localIp, 'The engine has no default_ipv4, the address its sites are bound to.');
    test.skip(
      (await api.getIpv4NatMaps()).data.some((map) => map.local_ip === localIp),
      `${localIp} is already NAT-mapped; the upsert would replace that map and the test would delete it.`
    );
    const publicIp = randomIpv4();

    const created = await api.upsertIpv4NatMap({ local_ip: localIp, public_ip: publicIp });
    const id = created.data.id;
    expect(id, 'the engine returned no id for the new NAT map').toBeDefined();

    const cleanup = new CleanupSteps();
    let deleted = false;
    try {
      const listed = (await api.getIpv4NatMaps()).data;
      expect(
        listed.some((map) => map.local_ip === localIp && map.public_ip === publicIp),
        `${localIp} -> ${publicIp} is missing from the NAT map listing`
      ).toBe(true);

      await api.deleteIpv4NatMap(id!);
      deleted = true;

      expect((await api.getIpv4NatMaps()).data.some((map) => map.id === id)).toBe(false);
    } catch (error) {
      cleanup.bodyFailed(error);
      throw error;
    } finally {
      if (!deleted) {
        await cleanup.run('delete the NAT map the test created', () => api.deleteIpv4NatMap(id!));
      }
      await cleanup.finish();
    }
  });

  /**
   * Auto-discovery is a host-wide write, not a read.
   *
   * It inspects the host's addressing, writes what it concludes into the NAT
   * map table, and rebuilds every vhost from it. On 2026-09-17 it ran here
   * against an engine that holds its public address directly, decided the box
   * was behind NAT, wrote `<Docker gateway> -> <its public address>`, rebound every vhost
   * to the Docker gateway and took the public address off the air — for the
   * live sites too, not just the suite's. It then answered 500.
   *
   * So it is gated like its sibling below, and for the same reason: the
   * default run must not reconfigure the host's networking. The engine bug it
   * uncovered is a separate matter; this gate is about blast radius.
   */
  test('auto-discovery returns a list of maps', async ({ api }) => {
    test.skip(
      process.env.ALLOW_NETWORK_MUTATION !== '1',
      'Set ALLOW_NETWORK_MUTATION=1 to run NAT auto-discovery. It rewrites the NAT map table and rebinds every vhost.'
    );

    const before = (await api.getIpv4NatMaps()).data;

    let response;
    try {
      response = await api.rebuildIpv4NatMaps();
    } catch (error) {
      // Engines without auto-discovery answer 404 or 422 for this route.
      expect(String(error)).toMatch(/unprocessable|422|not found|404/i);
      test.skip(true, 'This engine has no NAT auto-discovery endpoint.');
      return;
    }

    const maps = Array.isArray(response.data) ? response.data : response.data.maps;
    expect(Array.isArray(maps)).toBe(true);

    // Whatever it discovered, it must not have invented a mapping for an
    // address the host already holds: that is the shape that takes the public
    // address off the air.
    const after = (await api.getIpv4NatMaps()).data;
    const invented = after.filter((map) => !before.some((existing) => existing.id === map.id));
    expect(
      invented.map((map) => `${map.local_ip} -> ${map.public_ip}`),
      'auto-discovery added NAT maps that were not there before'
    ).toEqual([]);
  });
});

test.describe('provisioning behind NAT', () => {
  test.beforeEach(() => {
    test.skip(
      process.env.ALLOW_NETWORK_MUTATION !== '1',
      'Set ALLOW_NETWORK_MUTATION=1 to mutate default_ipv4. This describe points it at TEST-NET and rebuilds vhosts.'
    );
  });

  const provisioningCases = [
    ['without a NAT map', false],
    ['with a NAT map for the public address', true],
  ] as const;

  for (const [label, withNatMap] of provisioningCases) {
    test(`a shared-IP user can be created ${label}`, async ({ api, settings }) => {
      const original = (await api.getSystemInfo()).data.default_ipv4 ?? '';
      const username = `nattest${Date.now().toString().slice(-6)}`;
      let natMapId: number | undefined;

      const cleanup = new CleanupSteps();
      try {
        await api.updateSystemNetworkConfig({ default_ipv4: NON_LOCAL_IPV4 });

        if (withNatMap) {
          // The map has to translate the machine's real address to the
          // non-local one. Mapping the non-local address to itself would flip
          // NAT mode on without exercising public-to-local resolution at all.
          const localIp = original || randomIpv4();
          natMapId = (await api.upsertIpv4NatMap({ local_ip: localIp, public_ip: NON_LOCAL_IPV4 }))
            .data.id;
        }

        const created = await api.createUserRaw({
          username,
          domain: `${username}.${settings.requireDomain()}`,
          dedicated_ipv4: false,
        });

        expectOneOf(
          created.status,
          [200, 201, 202],
          `provisioning ${label} failed while default_ipv4 was non-local`
        );
      } catch (error) {
        cleanup.bodyFailed(error);
        throw error;
      } finally {
        await cleanup.run('delete the user the test created', () => api.deleteUserSafe(username));
        if (natMapId !== undefined) {
          await cleanup.run('delete the NAT map the test created', () =>
            api.deleteIpv4NatMap(natMapId!)
          );
        }
        // Engine-wide state: restoring this matters more than the assertions above.
        await cleanup.run(
          'restore the default IPv4 address',
          () => api.updateSystemNetworkConfig({ default_ipv4: original }),
          {
            verify: async () => ((await api.getSystemInfo()).data.default_ipv4 ?? '') === original,
            describe: () => `default_ipv4 is not back to "${original}"`,
          }
        );
        await cleanup.finish();
      }
    });
  }
});
