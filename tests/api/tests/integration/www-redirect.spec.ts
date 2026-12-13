import { expect, test } from '@/fixtures/test-options';
import { wwwAliasWouldAnswer } from '@/config/site-domain';
import { waitForCondition } from '@/helpers/retry';
import { httpScheme } from '@/helpers/webserver-helpers';
import { expectStatus } from '@/helpers/expect-status';

/**
 * Serving a site at `www.`, and the redirect from the apex to it.
 *
 * The engine adds a www alias only when the name's zone would actually answer
 * for it — not under panelalpha.online. An alias is served by the domain's own
 * vhost, so a redirect from the apex to its www alias would redirect every www
 * request again; the engine refuses it.
 */
test.describe('www hostname', () => {
  test.beforeEach(({ setupUser }) => {
    test.skip(
      !wwwAliasWouldAnswer(setupUser.domain),
      'www is not registered under panelalpha.online; the proxy serves only the exact label.'
    );
  });

  test('the www alias exists for the main domain', async ({ api, setupUser }) => {
    const wwwDomain = `www.${setupUser.domain}`;

    let lastAliases = 'domain not listed yet';
    await waitForCondition(
      async () => {
        const domain = (await api.listUserDomains(setupUser.username)).data.find(
          (entry) => entry.domain === setupUser.domain
        );
        const aliases = domain?.details?.aliases ?? [];
        lastAliases = domain
          ? `aliases ${aliases.length > 0 ? aliases.join(', ') : '(none)'}`
          : `${setupUser.domain} not in the domain list`;
        // Engines that do not expose an aliases field cannot be checked here;
        // the domains suite covers the alias contract itself.
        return !domain?.details?.aliases || domain.details.aliases.includes(wwwDomain);
      },
      {
        timeout: 30_000,
        interval: 2_000,
        message: `${wwwDomain} never appeared as an alias of ${setupUser.domain}`,
        describeLast: () => lastAliases,
      }
    );
  });

  test('the www hostname serves the site', async ({ anonymousRequest, settings, setupUser }) => {
    const url = `${httpScheme(settings.apiBaseUrl)}://www.${setupUser.domain}/`;
    const response = await anonymousRequest.get(url, {
      ignoreHTTPSErrors: true,
      maxRedirects: 5,
    });
    const body = await response.text();

    if (response.status() !== 200) {
      await test.info().attach('www-response.html', { body, contentType: 'text/html' });
    }

    await expectStatus(response, 200, `${url} answered ${response.status()}`);
    expect(body.length, `${url} returned an empty body`).toBeGreaterThan(0);
  });
});

test.describe('apex to www redirect', () => {
  test('a redirect from the apex to its own www alias is refused, as it would loop', async ({
    api,
    authedRequest,
    settings,
    setupUser,
  }) => {
    test.skip(
      !wwwAliasWouldAnswer(setupUser.domain),
      'www is not registered under panelalpha.online, so it is not an alias of the domain.'
    );
    const wwwDomain = `www.${setupUser.domain}`;

    const response = await authedRequest.put(
      `projects/${setupUser.username}/domains/${setupUser.domain}`,
      {
        data: {
          document_root: `/${setupUser.domain}/public_html`,
          redirect_enabled: true,
          redirect_url: `${httpScheme(settings.apiBaseUrl)}://${wwwDomain}/`,
          force_https_redirect: false,
        },
      }
    );

    if (response.status() === 200) {
      await api.updateDomain(setupUser.username, setupUser.domain, {
        document_root: `/${setupUser.domain}/public_html`,
        redirect_enabled: false,
        force_https_redirect: false,
      });
    }

    await expectStatus(response, 422, `a redirect to ${wwwDomain} was accepted`);
    const body = (await response.json()) as {
      errors?: Record<string, string[]>;
      problems?: { field?: string; code?: string }[];
    };
    expect(body.errors, 'the refusal names redirect_url').toHaveProperty('redirect_url');
    expect(body.problems?.[0]?.code, 'the refusal has its stable code').toBe(
      'redirect_url_invalid'
    );
  });
});
