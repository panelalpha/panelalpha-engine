import { expect, test } from '@/fixtures/test-options';
import {
  VALID_SLUGS,
  getWebserverInfo,
  litespeedSerial,
  switchingDisabledReason,
} from '@/helpers/webserver-helpers';
import { expectStatus } from '@/helpers/expect-status';

test.describe('webserver information', () => {
  test('system info names the active webserver', async ({ api }) => {
    const { data } = await api.getSystemInfo();

    expect(data.version).toBeDefined();
    expect(data.webserver).toBeDefined();

    const label =
      typeof data.webserver === 'string'
        ? data.webserver
        : (data.webserver.name ?? data.webserver.type ?? data.webserver.slug);
    expect(label).toBeDefined();
  });

  test('the active webserver is one this suite knows', async ({ api }) => {
    const { slug } = await getWebserverInfo(api);

    expect(
      VALID_SLUGS.some((known) => slug === known || slug.includes(known)),
      `"${slug}" is not one of ${VALID_SLUGS.join(', ')}`
    ).toBe(true);
  });

  test('system info lists the webservers of the mode, each running, with its ports', async ({
    api,
  }) => {
    const { webserver } = (await api.getSystemInfo()).data;
    test.skip(
      typeof webserver === 'string' || webserver.servers === undefined,
      'This engine predates `servers`.'
    );
    if (typeof webserver === 'string' || webserver.servers === undefined) {
      return;
    }

    const configured = webserver.servers.filter((server) => server.configured);
    const roles = configured.map((server) => server.role);
    if (webserver.edge_mode) {
      expect(roles).toEqual(['edge', 'internal_proxy']);
    } else {
      expect(roles[0]).toBe('front');
      // A shared PHP server sits only behind nginx-proxy; a 1.x front not moved yet serves PHP itself.
      const shared =
        webserver.proxy_server === 'nginx-proxy' && webserver.php_webserver !== 'account';
      expect(roles.slice(1)).toEqual(shared ? ['php_webserver'] : []);
    }
    expect(configured[0].slug).toBe(webserver.proxy_server);
    for (const server of configured) {
      expect(server.state, `${server.service} (${server.slug})`).toBe('running');
      expect(server.started_at).not.toBeNull();
      expect(server.ports.length).toBeGreaterThan(0);
    }
    expect(configured[0].ports.map((port) => port.port)).toEqual(expect.arrayContaining([80, 443]));
  });

  test('at least one PHP version is offered', async ({ api }) => {
    const { data } = await api.getAvailablePhpVersions();

    expect(Array.isArray(data)).toBe(true);
    expect(data.length).toBeGreaterThan(0);
  });

  const infoFields = ['latest_webserver_change', 'latest_update', 'default_ipv4', 'default_ipv6'];

  for (const field of infoFields) {
    test(`system info carries ${field}`, async ({ api }) => {
      expect(field in (await api.getSystemInfo()).data).toBe(true);
    });
  }

  test('a reported default IPv4 is well formed', async ({ api }) => {
    const { default_ipv4: defaultIpv4 } = (await api.getSystemInfo()).data;
    test.skip(!defaultIpv4, 'This engine reports no default IPv4.');

    expect(defaultIpv4).toMatch(/^\d+\.\d+\.\d+\.\d+$/);
  });
});

test.describe('change-webserver validation', () => {
  test('an unknown webserver name is refused', async ({ authedRequest }) => {
    const response = await authedRequest.put('system/change-webserver', {
      data: { new_webserver: 'invalid-webserver' },
    });
    await expectStatus(response, 422);
  });

  // Some engine builds refuse every switch up front -- nginx-proxy is required
  // for DinD projects -- and answer 422 on `new_webserver` before they ever look
  // at the rest of the payload. The tests below would pass on that 422 without
  // the engine having validated anything, so they recognise the refusal
  // (switchingDisabledReason) and skip rather than report a pass they did not earn.

  /** The serial only means something for LiteSpeed Enterprise. */
  const nonLicensedTargets = ['nginx', 'openlitespeed'] as const;

  for (const target of nonLicensedTargets) {
    test(`a serial number is refused when changing to ${target}`, async ({ api }) => {
      const { status, body } = await api.changeWebserverRaw({
        new_webserver: target,
        serial_number: 'TEST-SERIAL',
      });
      expect(status).toBe(422);

      const disabled = switchingDisabledReason(body);
      test.skip(disabled !== null, disabled ?? '');

      // With switching available, the 422 has to be about the serial.
      expect(
        /serial/i.test(JSON.stringify(body)),
        `${target} was refused for something other than the serial: ${JSON.stringify(body).slice(0, 400)}`
      ).toBe(true);
    });
  }

  test('a malformed LiteSpeed serial is refused, and the refusal names the serial', async ({
    api,
  }) => {
    const { status, body } = await api.changeWebserverRaw({
      new_webserver: 'litespeed',
      serial_number: 'invalid-serial-number',
    });

    expect(status).toBe(422);

    const disabled = switchingDisabledReason(body);
    test.skip(disabled !== null, disabled ?? '');

    // A 422 that does not say which field was wrong leaves the caller guessing.
    // Laravel's `errors.serial_number` is the usual shape, but any refusal that
    // names the serial is a usable answer — what must not happen is a bare 422.
    // The body goes in the message so a mismatch says what it got, rather than
    // "undefined" as this assertion used to.
    const serialised = JSON.stringify(body);
    const fieldError = (body as { errors?: { serial_number?: string[] } }).errors?.serial_number;
    expect(
      fieldError !== undefined || /serial/i.test(serialised),
      `the engine refused the serial without saying so: ${serialised.slice(0, 400)}`
    ).toBe(true);
  });

  test('changing to the webserver already in use is handled', async ({ api, authedRequest }) => {
    const { slug } = await getWebserverInfo(api);
    // Longest match wins, and the fallback is the reported slug rather than a
    // guess. VALID_SLUGS lists 'nginx' before 'nginx-proxy', so a plain find()
    // resolves 'nginx-proxy' to 'nginx' - which makes this "no-op" test
    // silently migrate the whole engine to a different webserver, rewriting
    // every vhost and swapping the image every user container runs.
    const current =
      [...VALID_SLUGS]
        .filter((candidate) => slug.includes(candidate))
        .sort((a, b) => b.length - a.length)[0] ?? slug;

    const response = await authedRequest.put('system/change-webserver', {
      data: { new_webserver: current },
    });

    if (current !== 'nginx-proxy') {
      // SystemController::changeWebserver :441-446 refuses everything but nginx-proxy.
      await expectStatus(response, 422);
      expect(
        switchingDisabledReason(await response.json()),
        'the refusal did not say that switching is disabled'
      ).not.toBeNull();
      return;
    }

    // SystemController::changeWebserver :448-476: nginx-proxy passes the checks and
    // runs the change script, answering 200 with the latest change info. The only
    // other answer is 409 when a change script is already running.
    if (response.status() === 409) {
      expect(JSON.stringify(await response.json())).toContain(
        'Change webserver script is already running'
      );
      return;
    }
    await expectStatus(response, 200);
  });

  test('LiteSpeed accepts a change with no serial when already on LiteSpeed', async ({
    api,
    authedRequest,
  }) => {
    const { slug } = await getWebserverInfo(api);
    test.skip(slug !== 'litespeed', 'This test only applies on LiteSpeed Enterprise.');

    const response = await authedRequest.put('system/change-webserver', {
      data: { new_webserver: 'litespeed' },
    });
    // Even already on LiteSpeed, a switch to anything but nginx-proxy is refused
    // up front (SystemController::changeWebserver :441-446).
    await expectStatus(response, 422);
    expect(
      switchingDisabledReason(await response.json()),
      'the refusal did not say that switching is disabled'
    ).not.toBeNull();
  });
});

test.describe('webserver configuration', () => {
  test('an empty config update is refused', async ({ authedRequest }) => {
    const response = await authedRequest.put('system/webserver-config', { data: {} });
    await expectStatus(response, 422);
  });

  test('the panel password reset endpoint answers deterministically', async ({
    api,
    authedRequest,
  }) => {
    const { slug } = await getWebserverInfo(api);
    const response = await authedRequest.put('system/reset-webserver-panel-password');
    // SystemController::resetWebserverPanelPassword: LiteSpeedTrait (Litespeed,
    // Openlitespeed) returns 200 with the new password; every other driver
    // inherits AbstractWebserver::resetWebPanelPassword, which throws, mapped
    // to 422. A docker failure (502) or any other status is a real fault.
    await expectStatus(response, slug.includes('litespeed') ? 200 : 422);
  });

  test('resetting the panel password returns a new one on LiteSpeed', async ({ api }) => {
    const { slug } = await getWebserverInfo(api);
    test.skip(!slug.includes('litespeed'), 'Only LiteSpeed-family stacks have a control panel.');

    const { data } = await api.resetWebserverPanelPassword();
    expect(data.new_password?.length ?? 0).toBeGreaterThan(0);
  });

  test('the serial number can be applied on LiteSpeed Enterprise', async ({ api }) => {
    const { slug } = await getWebserverInfo(api);
    test.skip(
      slug !== 'litespeed',
      'A serial number only applies to LiteSpeed Enterprise, not OpenLiteSpeed.'
    );

    const { data: info } = await api.getSystemInfo();
    const serial = litespeedSerial(info.webserver, process.env);
    test.skip(!serial, 'No LiteSpeed serial available — set LITESPEED_SERIAL_NUMBER.');

    expect((await api.updateWebserverConfig({ serial_number: serial! })).data).toBeDefined();
  });
});
