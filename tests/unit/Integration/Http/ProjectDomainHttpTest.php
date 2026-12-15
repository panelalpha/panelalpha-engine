<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Limits\ResourceLimit;
use App\Lib\Ssl\SslCheck;
use App\Lib\Ssl\TlsHandshake;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\Tunnel;
use App\Models\User;
use App\System\Services\Webserver;
use App\System\Services\Webserver\VhostLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\Integration\Ssl\TestCertificates;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/** /projects/{project}/domains: reading a project's domains, and every refusal made before the host is touched. */
class ProjectDomainHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const HOME_AS_ROOT = 'The project home itself cannot be the document root: it holds every domain\'s folder and '
        .'the engine\'s own .panelalpha. Give a folder inside it, such as /example.com/public_html.';

    private const ENGINE_FOLDER_AS_ROOT = 'The .panelalpha folder is the engine\'s own and cannot be a document root.';

    private ScriptedBroker $broker;

    private User $alice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        $this->broker = new ScriptedBroker();
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->answer('compose.serviceContainers', json_encode(['Labels' => 'com.panelalpha.webserver=nginx-proxy']));
        $this->alice = $this->makeUser('alice', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001], 'shop.test');
        $this->makeMainDomain($this->alice, 'shop.test');
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->uninstall();
        parent::tearDown();
    }

    public function test_the_domains_of_a_project_are_listed_and_shown(): void
    {
        $this->getJson('/api/projects/alice/domains')
            ->assertOk()
            ->assertJsonPath('data.0.domain', 'shop.test')
            ->assertJsonPath('data.0.type', 'main');

        $this->getJson('/api/projects/alice/domains/shop.test')
            ->assertOk()
            ->assertJsonPath('data.domain', 'shop.test')
            ->assertJsonPath('data.details.document_root', '/shop.test/public_html');

        $this->getJson('/api/projects/alice/domains/other.test')->assertNotFound()->assertJsonPath('message', 'Domain not found');
        $this->getJson('/api/projects/nobody/domains')->assertNotFound();
    }

    public function test_a_domain_added_without_ssl_says_so_and_takes_no_certificate(): void
    {
        $this->domain('plain.test', 'addon', ['ssl_disabled' => true]);
        $cert = TestCertificates::selfSigned(['plain.test']);

        $this->getJson('/api/projects/alice/domains/plain.test')
            ->assertOk()
            ->assertJsonPath('data.details.ssl_disabled', true)
            ->assertJsonPath('data.details.https_ports', [])
            ->assertJsonPath('data.details.https_port', null);
        $this->getJson('/api/projects/alice/domains/shop.test')
            ->assertJsonPath('data.details.ssl_disabled', false)
            ->assertJsonPath('data.details.https_ports', [443]);

        $this->putJson('/api/projects/alice/domains/plain.test/install-ssl-cert', ['cert' => $cert['cert'], 'key' => $cert['key']])
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.code', 'ssl_disabled');
        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'));

        $this->postJson('/api/projects/alice/domains/plain.test/request-ssl-cert', ['dry_run' => true])
            ->assertOk()
            ->assertJsonPath('data.ineligible_reason', 'plain.test has SSL turned off, so a certificate for it would never be served.')
            ->assertJsonPath('data.issuable', false);
        $this->postJson('/api/projects/alice/domains/plain.test/request-ssl-cert', ['staging' => true])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Could not obtain a certificate for plain.test: plain.test has SSL turned off, so a certificate for it would never be served.');
    }

    public function test_a_domain_without_a_certificate_lists_none_and_has_none_to_show(): void
    {
        $this->getJson('/api/projects/alice/domains/installed-ssl-certs')->assertOk()->assertExactJson(['data' => []]);

        $this->getJson('/api/projects/alice/domains/shop.test/installed-ssl-cert')
            ->assertNotFound()
            ->assertExactJson(['message' => 'SSL certificate not found']);
    }

    public function test_an_ssl_check_of_a_name_that_does_not_resolve_says_so(): void
    {
        $this->getJson('/api/projects/alice/domains/shop.test/ssl-check')
            ->assertOk()
            ->assertJsonPath('data.domain', 'shop.test')
            ->assertJsonPath('data.status', 'not_resolving');
    }

    public function test_an_ssl_check_shakes_hands_on_the_port_the_domain_answers_https_on(): void
    {
        Setting::setRuntimeSettings(['default_ipv4' => TestNetwork::public(10)]);
        $domain = $this->domain('alt.test', 'addon', ['https_ports' => [8443, 10443], 'https_port' => 10443]);
        $handshake = new class () extends TlsHandshake {
            /** @var list<int> */
            public array $ports = [];

            public function presented(string $address, string $serverName, int $port = 443): array
            {
                $this->ports[] = $port;

                return ['leaf' => null, 'intermediates' => [], 'error' => 'Connection refused'];
            }
        };

        try {
            (new SslCheck($handshake))->forDomain($domain);
        } finally {
            Setting::clearRuntimeSettings();
        }

        $this->assertSame([10443], $handshake->ports);
    }

    public function test_mail_dns_names_the_records_and_lowercases_the_selector(): void
    {
        $response = $this->getJson('/api/projects/alice/domains/shop.test/mail-dns?dkim_selector=Mail2026');

        $response->assertOk()
            ->assertJsonPath('data.domain', 'shop.test')
            ->assertJsonPath('data.relay', 'direct')
            ->assertJsonPath('data.checked', false);
        $this->assertSame(['spf', 'dkim', 'dmarc'], array_slice(array_column($response->json('data.records'), 'type'), 0, 3));

        $this->getJson('/api/projects/alice/domains/shop.test/mail-dns?dkim_selector=-bad-')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('dkim_selector');
    }

    public function test_an_addon_over_the_limit_is_refused(): void
    {
        $this->alice->setLimit(ResourceLimit::byKey('addon_domains_limit'), 0);
        $this->alice->save();

        $this->postJson('/api/projects/alice/domains', ['domain' => 'blog.test', 'type' => 'addon'])
            ->assertUnprocessable()
            ->assertJsonPath('error_type', 'addon_domains_limit_reached');

        $this->assertSame(1, Domain::query()->count());
    }

    public function test_a_subdomain_over_the_limit_is_refused(): void
    {
        $this->alice->setLimit(ResourceLimit::byKey('subdomains_limit'), 0);
        $this->alice->save();

        $this->postJson('/api/projects/alice/domains', ['domain' => 'www2.shop.test', 'type' => 'sub', 'parent_domain' => 'shop.test'])
            ->assertUnprocessable()
            ->assertJsonPath('error_type', 'subdomains_limit_reached');
    }

    public function test_a_name_the_project_already_has_is_refused(): void
    {
        $this->postJson('/api/projects/alice/domains', ['domain' => 'shop.test', 'type' => 'addon'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.domain.0', 'Domain already exists.');

        $this->postJson('/api/projects/alice/domains', ['domain' => 'blog.test', 'type' => 'addon', 'aliases' => ['shop.test']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.aliases.0', 'Domain already exists.');

        $this->postJson('/api/projects/alice/domains', ['domain' => 'blog.test', 'type' => 'addon', 'aliases' => ['not a name']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.aliases.0', 'Invalid alias domain name.');
    }

    public function test_a_subdomain_needs_a_parent_the_project_holds_and_ends_with(): void
    {
        $this->postJson('/api/projects/alice/domains', ['domain' => 'www2.shop.test', 'type' => 'sub'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.parent_domain.0', 'Invalid value.');

        $this->postJson('/api/projects/alice/domains', ['domain' => 'www2.other.test', 'type' => 'sub', 'parent_domain' => 'other.test'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.parent_domain.0', 'Invalid value.');

        $this->postJson('/api/projects/alice/domains', ['domain' => 'www2.blog.test', 'type' => 'sub', 'parent_domain' => 'shop.test'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.domain.0', 'Invalid value.');

        // Ends with the parent's name, but is a sibling, not a name below it.
        $this->postJson('/api/projects/alice/domains', ['domain' => 'evil-shop.test', 'type' => 'sub', 'parent_domain' => 'shop.test'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.domain.0', 'Invalid value.');

        $this->assertSame(['shop.test'], Domain::query()->pluck('domain')->all());
    }

    public function test_a_redirect_without_a_url_is_refused(): void
    {
        $this->putJson('/api/projects/alice/domains/shop.test', ['redirect_enabled' => true])
            ->assertUnprocessable()
            ->assertJsonPath('errors.redirect_url.0', 'Enter the URL to redirect the domain to.');
    }

    /** The webserver puts /home/alice in front of the root, so a root that repeats it points nowhere. */
    public function test_a_document_root_that_repeats_the_project_home_is_refused(): void
    {
        $this->putJson('/api/projects/alice/domains/shop.test', ['document_root' => '/home/alice/shop.test/public_html'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.document_root.0', "The document root is relative to the project's home directory (/home/alice): send /shop.test/public_html, not /home/alice/shop.test/public_html.");
        $this->putJson('/api/projects/alice/domains/shop.test', ['document_root' => '/home/alice'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.document_root.0', self::HOME_AS_ROOT);

        $this->assertSame('/shop.test/public_html', Domain::query()->where('domain', 'shop.test')->firstOrFail()->getDocumentRoot());
    }

    /** `/ ` arrived as `/` once trimmed, and the site served the whole home, `.panelalpha` and every domain's folder. */
    public function test_the_project_home_or_its_engine_folder_is_refused_as_document_root(): void
    {
        foreach (['/ ' => self::HOME_AS_ROOT, '/' => self::HOME_AS_ROOT, '/.' => self::HOME_AS_ROOT,
            '/.panelalpha' => self::ENGINE_FOLDER_AS_ROOT, '/./.panelalpha/logs' => self::ENGINE_FOLDER_AS_ROOT] as $root => $refusal) {
            $this->putJson('/api/projects/alice/domains/shop.test', ['document_root' => $root])
                ->assertUnprocessable()
                ->assertJsonPath('errors.document_root.0', $refusal);
        }

        $this->assertSame('/shop.test/public_html', Domain::query()->where('domain', 'shop.test')->firstOrFail()->getDocumentRoot());
    }

    /** The webserver serves the root as given, so it must be a directory. */
    public function test_a_document_root_that_is_not_a_directory_is_refused(): void
    {
        $this->broker->answer('files.isDirectory', exit: 1);

        $this->putJson('/api/projects/alice/domains/shop.test', ['document_root' => '/no-such-dir'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.document_root.0', "/no-such-dir is not a directory in the project's home: create it first, then point the domain at it.");

        $this->assertSame('/shop.test/public_html', Domain::query()->where('domain', 'shop.test')->firstOrFail()->getDocumentRoot());
        $this->assertStringEndsWith('/no-such-dir', implode(' ', array_merge(...$this->broker->valuesOf('files.isDirectory'))));
    }

    /** An alias added on the redirect's target would redirect the domain to itself. */
    public function test_an_alias_the_redirect_points_to_is_refused(): void
    {
        $shop = Domain::query()->where('domain', 'shop.test')->firstOrFail();
        $shop->setRedirectUrl('https://loop.test/');
        $shop->save();

        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => ['loop.test']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.aliases.0', 'shop.test redirects to loop.test: as its alias, every request would be redirected to itself again. Change or turn off the redirect first.');

        $this->assertSame([], $shop->fresh()?->getAliases());
    }

    /** Each domain's own check passed, and two domains sent to each other redirected forever. */
    public function test_two_domains_redirecting_to_each_other_are_refused(): void
    {
        $this->domain('blog.test', 'addon', ['redirect_enabled' => true, 'redirect_url' => 'https://shop.test/']);

        $this->putJson('/api/projects/alice/domains/shop.test', ['redirect_enabled' => true, 'redirect_url' => 'https://blog.test/'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.redirect_url.0', 'shop.test redirects to blog.test, which redirects back to shop.test: every request would be redirected in a circle.');

        $this->assertFalse((bool) Domain::query()->where('domain', 'shop.test')->firstOrFail()->redirectEnabled());
    }

    /** A tunnel hostname is served by the domain it is attached to, so a redirect through it can come back. */
    public function test_a_redirect_loop_through_a_tunnel_hostname_is_refused(): void
    {
        $blog = $this->domain('blog.test', 'addon', ['redirect_enabled' => true, 'redirect_url' => 'https://shop.test/']);
        $this->tunnel($blog, 'blogtun.panelalpha.test');

        $this->putJson('/api/projects/alice/domains/shop.test', ['redirect_enabled' => true, 'redirect_url' => 'https://blogtun.panelalpha.test/'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.redirect_url.0', 'shop.test redirects to blogtun.panelalpha.test, which redirects back to shop.test: every request would be redirected in a circle.');

        $shop = Domain::query()->where('domain', 'shop.test')->firstOrFail();
        $shop->setDetails(['aliases' => ['www.shop.test']]);
        $shop->save();
        $blog->setRedirectUrl('https://www.shop.test/');
        $blog->save();

        $this->putJson('/api/projects/alice/domains/shop.test', ['redirect_enabled' => true, 'redirect_url' => 'https://blogtun.panelalpha.test/'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.redirect_url.0', 'shop.test redirects to blogtun.panelalpha.test, which redirects back to www.shop.test: every request would be redirected in a circle.');

        $this->assertFalse((bool) Domain::query()->where('domain', 'shop.test')->firstOrFail()->redirectEnabled());
    }

    public function test_a_redirect_to_the_domains_own_tunnel_hostname_is_refused(): void
    {
        $this->tunnel(Domain::query()->where('domain', 'shop.test')->firstOrFail(), 'shoptun.panelalpha.test');

        $this->putJson('/api/projects/alice/domains/shop.test', ['redirect_enabled' => true, 'redirect_url' => 'https://shoptun.panelalpha.test/'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.redirect_url.0', 'shoptun.panelalpha.test is a tunnel hostname of shop.test and reaches the same site, so every request would be redirected again.');

        $this->assertFalse((bool) Domain::query()->where('domain', 'shop.test')->firstOrFail()->redirectEnabled());
    }

    public function test_an_alias_that_is_not_a_hostname_is_refused(): void
    {
        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => ['under_score!.test']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.aliases.0', 'Invalid alias domain name.');
    }

    public function test_the_domains_own_name_is_refused_as_its_alias(): void
    {
        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => ['shop.test']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.aliases.0', 'shop.test is the domain itself, not an alias of it.');

        $this->assertNotContains('shop.test', Domain::query()->where('domain', 'shop.test')->firstOrFail()->getAliases());
    }

    public function test_force_https_is_refused_on_a_domain_with_ssl_turned_off(): void
    {
        $this->domain('plain.test', 'addon', ['ssl_disabled' => true]);

        $this->putJson('/api/projects/alice/domains/plain.test', ['force_https_redirect' => true])
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.field', 'force_https_redirect')
            ->assertJsonPath('problems.0.code', 'ssl_disabled');

        $this->assertArrayNotHasKey('force_https_redirect', Domain::query()->where('domain', 'plain.test')->firstOrFail()->getDetails());
    }

    public function test_the_main_domain_and_a_parent_of_subdomains_are_not_deleted(): void
    {
        $this->deleteJson('/api/projects/alice/domains/shop.test')->assertUnprocessable()->assertJsonValidationErrors('domain');

        $this->domain('blog.test', 'addon');
        $this->domain('www.blog.test', 'sub', ['parent_domain' => 'blog.test']);

        $this->deleteJson('/api/projects/alice/domains/blog.test')
            ->assertUnprocessable()
            ->assertJsonPath('errors.domain.0', 'Cannot delete domain with existing subdomains');
    }

    public function test_an_addon_domain_is_deleted_with_its_vhost(): void
    {
        $this->domain('blog.test', 'addon');

        $this->deleteJson('/api/projects/alice/domains/blog.test')
            ->assertOk()
            ->assertJsonPath('data.domain', 'blog.test')
            ->assertJsonStructure(['files_kept']);

        $this->assertSame(['shop.test'], Domain::query()->pluck('domain')->all());
        $this->assertStringContainsString('vhosts/blog.test.conf', implode(' ', array_merge(...$this->broker->valuesOf('files.removeIfExists'))));
    }

    public function test_a_certificate_request_plans_refuses_and_finds_no_domain(): void
    {
        $this->postJson('/api/projects/alice/domains/shop.test/request-ssl-cert', ['dry_run' => true, 'staging' => true])
            ->assertOk()
            ->assertJsonPath('data.domain', 'shop.test')
            ->assertJsonPath('data.challenge', 'http-01');

        $this->postJson('/api/projects/alice/domains/shop.test/request-ssl-cert')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Could not obtain a certificate for shop.test: shop.test is not a public hostname a certificate authority will issue for');

        $this->postJson('/api/projects/alice/domains/other.test/request-ssl-cert')
            ->assertNotFound()
            ->assertExactJson(['message' => 'Domain not found']);
    }

    /** `provider` and `cert` are refused, not dropped into a Let's Encrypt order the caller never asked for. */
    public function test_a_certificate_request_refuses_a_key_it_does_not_take(): void
    {
        $this->postJson('/api/projects/alice/domains/shop.test/request-ssl-cert', ['staging' => true, 'provider' => 'letsencrypt', 'cert' => 'x'])
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.field', 'provider')
            ->assertJsonPath('problems.0.code', 'unknown_field')
            ->assertJsonPath('problems.1.field', 'cert')
            ->assertJsonPath('problems.1.code', 'unknown_field');
    }

    /** The panel can ask before it offers Let's Encrypt for an auto domain the engine refuses as a shared zone. */
    public function test_a_dry_run_says_whether_the_name_is_issuable(): void
    {
        $this->domain('alice-1-2-3-4.panelalpha.direct', 'addon');
        $this->domain('shop.example.com', 'addon');

        $this->postJson('/api/projects/alice/domains/alice-1-2-3-4.panelalpha.direct/request-ssl-cert', ['dry_run' => true])
            ->assertOk()
            ->assertJsonPath('data.issuable', false)
            ->assertJsonPath('data.ineligible_reason', fn (string $reason): bool => str_contains($reason, 'ssl_shared_zone_issuance'));
        $this->postJson('/api/projects/alice/domains/shop.example.com/request-ssl-cert', ['dry_run' => true])
            ->assertOk()
            ->assertJsonPath('data.issuable', true)
            ->assertJsonPath('data.ineligible_reason', null);

        Setting::set('ssl_shared_zone_issuance', '1');
        $this->postJson('/api/projects/alice/domains/alice-1-2-3-4.panelalpha.direct/request-ssl-cert', ['dry_run' => true])
            ->assertJsonPath('data.issuable', true);
    }

    public function test_a_certificate_whose_key_is_not_its_pair_is_refused(): void
    {
        $cert = TestCertificates::selfSigned(['shop.test']);
        $other = TestCertificates::selfSigned(['shop.test']);

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $cert['cert'], 'key' => $other['key']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.cert.0', 'Invalid certificate/key');

        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'));
    }

    /**
     * An install sent while the PHP webserver is being switched waits for the switch before anything is written,
     * rather than serve a certificate the API reported as not installed.
     */
    public function test_a_certificate_install_while_the_php_webserver_is_switched_is_a_409_and_writes_nothing(): void
    {
        $cert = TestCertificates::selfSigned(['shop.test']);
        $this->broker->answer('files.read', '4242', match: 'change-webserver/latest/pid');

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $cert['cert'], 'key' => $cert['key']])
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'webserver_switching');

        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'));
        $this->assertSame([], $this->broker->valuesOf('files.copy'));
    }

    /**
     * A domain written while the PHP webserver was being switched had its vhost rendered for the server the switch was
     * moving to, before that server ran: the site answered 502/503 until the switch ended.
     */
    public function test_a_domain_added_while_the_php_webserver_is_switched_is_a_409_and_stores_nothing(): void
    {
        $this->broker->answer('files.read', '4242', match: 'change-webserver/latest/pid');

        $this->postJson('/api/projects/alice/domains', ['domain' => 'blog.test', 'type' => 'addon'])
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'webserver_switching');

        $this->assertSame(['shop.test'], Domain::query()->pluck('domain')->all());
        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'));
    }

    public function test_an_alias_set_while_the_php_webserver_is_switched_is_a_409_and_changes_nothing(): void
    {
        $this->broker->answer('files.read', '4242', match: 'change-webserver/latest/pid');

        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => ['alt.shop.test']])
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'webserver_switching');

        $this->assertSame([], Domain::query()->where('domain', 'shop.test')->firstOrFail()->getAliases());
        $this->assertSame([], $this->broker->valuesOf('files.put'));
    }

    public function test_a_domain_deleted_while_the_php_webserver_is_switched_is_a_409_and_kept(): void
    {
        $this->domain('blog.test', 'addon');
        $this->broker->answer('files.read', '4242', match: 'change-webserver/latest/pid');

        $this->deleteJson('/api/projects/alice/domains/blog.test')
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'webserver_switching');

        $this->assertSame(['blog.test', 'shop.test'], Domain::query()->orderBy('domain')->pluck('domain')->all());
        $this->assertSame([], $this->broker->valuesOf('files.removeIfExists'));
    }

    public function test_a_certificate_that_does_not_cover_the_domain_is_refused_before_anything_is_written(): void
    {
        $cert = TestCertificates::selfSigned(['example.com']);

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $cert['cert'], 'key' => $cert['key']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.cert.0', 'The certificate is for example.com, which does not cover shop.test');

        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'));
    }

    public function test_an_expired_certificate_is_refused_with_its_dates_before_anything_is_written(): void
    {
        $cert = TestCertificates::selfSigned(['shop.test'], 1);
        [$from, $to] = $this->validity($cert['cert']);
        $this->travel(2)->days();

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $cert['cert'], 'key' => $cert['key']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.cert', ["The certificate is valid from {$from} to {$to}, so it expired on {$to}"]);

        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'));
    }

    public function test_a_certificate_not_valid_yet_is_refused_with_its_dates(): void
    {
        $cert = TestCertificates::selfSigned(['shop.test']);
        [$from, $to] = $this->validity($cert['cert']);
        $this->travel(-1)->days();

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $cert['cert'], 'key' => $cert['key']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.cert', ["The certificate is valid from {$from} to {$to}, so it is not valid until {$from}"]);

        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'));
    }

    public function test_an_expired_certificate_for_another_name_is_refused_for_both(): void
    {
        $cert = TestCertificates::selfSigned(['example.com'], 1);
        [$from, $to] = $this->validity($cert['cert']);
        $this->travel(2)->days();

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $cert['cert'], 'key' => $cert['key']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.cert', [
                "The certificate is valid from {$from} to {$to}, so it expired on {$to}",
                'The certificate is for example.com, which does not cover shop.test',
            ]);
    }

    public function test_a_ca_bundle_that_is_not_certificates_is_refused(): void
    {
        $cert = TestCertificates::selfSigned(['shop.test']);
        $broken = "-----BEGIN CERTIFICATE-----\nnot base64\n-----END CERTIFICATE-----\n";

        foreach (['garbage', $broken] as $ca) {
            $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $cert['cert'], 'key' => $cert['key'], 'ca' => $ca])
                ->assertUnprocessable()
                ->assertJsonPath('errors.ca.0', 'The CA bundle is not a list of readable PEM certificates');
        }

        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'));
    }

    /**
     * Only the first block was checked; the webserver loads them all, so an unreadable one after it stopped the shared
     * proxy loading its configuration. A second, readable certificate (a chain) stays accepted.
     */
    public function test_a_certificate_with_a_block_that_is_not_a_readable_certificate_is_refused(): void
    {
        $cert = TestCertificates::selfSigned(['shop.test']);
        $root = TestCertificates::authority();
        $junk = "-----BEGIN CERTIFICATE-----\ndGhpcyBpcyBub3QgYSBjZXJ0aWZpY2F0ZSBhdCBhbGw=\n-----END CERTIFICATE-----\n";

        foreach ([
            $cert['cert']."\n".$junk,
            $cert['cert']."-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n",
            $cert['cert']."-----BEGIN CERTIFICATE-----\n",
            $cert['cert'].$cert['key'],
        ] as $given) {
            $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $given, 'key' => $cert['key']])
                ->assertUnprocessable()
                ->assertJsonPath('errors.cert', ['The certificate holds a PEM block that is not a readable certificate']);
            $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $cert['cert'], 'key' => $cert['key'], 'ca' => $root['cert'].substr($given, strlen($cert['cert']))])
                ->assertUnprocessable()
                ->assertJsonPath('errors.ca.0', 'The CA bundle is not a list of readable PEM certificates');
        }
        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'));

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $cert['cert'].$root['cert'], 'key' => $cert['key']])
            ->assertOk();
    }

    public function test_a_ca_bundle_without_the_issuer_is_refused(): void
    {
        $root = TestCertificates::authority();
        $leaf = TestCertificates::signedPairBy(['shop.test'], TestCertificates::intermediate($root, 'Issuing Test CA'));

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $leaf['cert'], 'key' => $leaf['key'], 'ca' => $root['cert']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.ca.0', 'The CA bundle does not hold Issuing Test CA, which signed this certificate');

        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'));
    }

    public function test_a_ca_bundle_with_the_issuer_is_accepted_with_comment_lines_between_its_certificates(): void
    {
        $root = TestCertificates::authority();
        $intermediate = TestCertificates::intermediate($root);
        $leaf = TestCertificates::signedPairBy(['shop.test'], $intermediate);
        $bundle = "# Issuing CA\n".$intermediate['cert']."subject=Throwaway Test Root\n".$root['cert'];

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $leaf['cert'], 'key' => $leaf['key'], 'ca' => $bundle])
            ->assertOk();
    }

    /** TLS clients fail the handshake on a chain that long (a 240 KB bundle) with "excessive message size". */
    public function test_a_ca_bundle_that_makes_the_chain_longer_than_a_tls_client_accepts_is_refused(): void
    {
        $root = TestCertificates::authority();
        $intermediate = TestCertificates::intermediate($root);
        $leaf = TestCertificates::signedPairBy(['shop.test'], $intermediate);
        $bundle = str_repeat($intermediate['cert'], 30).$root['cert'];

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $leaf['cert'], 'key' => $leaf['key'], 'ca' => $bundle])
            ->assertUnprocessable()
            ->assertJsonPath('errors.ca.0', fn (string $message): bool => str_contains($message, '(32 certificates); the limit is 16384')
                && str_contains($message, 'Send only the intermediates that sign this certificate.'));

        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'));
    }

    public function test_a_ca_bundle_of_ten_certificates_still_fits(): void
    {
        $root = TestCertificates::authority();
        $intermediate = TestCertificates::intermediate($root);
        $leaf = TestCertificates::signedPairBy(['shop.test'], $intermediate);

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $leaf['cert'], 'key' => $leaf['key'], 'ca' => str_repeat($intermediate['cert'], 9).$root['cert']])
            ->assertOk();
    }

    public function test_a_chain_sent_in_the_certificate_field_is_held_to_the_same_limit(): void
    {
        $root = TestCertificates::authority();
        $intermediate = TestCertificates::intermediate($root);
        $leaf = TestCertificates::signedPairBy(['shop.test'], $intermediate);

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $leaf['cert'].str_repeat($intermediate['cert'], 30).$root['cert'], 'key' => $leaf['key'], 'ca' => ''])
            ->assertUnprocessable()
            ->assertJsonPath('errors.cert.0', fn (string $message): bool => str_contains($message, '(32 certificates); the limit is 16384'));

        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'));
    }

    /** Text around the PEM blocks is stored and read back as sent, so the field itself is capped. */
    public function test_a_certificate_field_longer_than_any_real_chain_is_refused(): void
    {
        $cert = TestCertificates::selfSigned(['shop.test']);

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => str_repeat('X', 200000)."\n".$cert['cert'], 'key' => $cert['key']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cert']);

        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'));
    }

    public function test_a_certificate_whose_key_the_webserver_refuses_is_refused_before_anything_is_written(): void
    {
        $cert = TestCertificates::pairWith(['shop.test'], 1024);

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $cert['cert'], 'key' => $cert['key']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.cert.0', 'The certificate has a 1024-bit RSA key; the webserver refuses keys under 2048 bits');

        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'));
    }

    public function test_a_certificate_signed_with_sha1_is_refused(): void
    {
        $cert = TestCertificates::pairWith(['shop.test'], 2048, 'sha1', TestCertificates::authority());

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $cert['cert'], 'key' => $cert['key']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.cert.0', 'The certificate is signed with SHA-1; the webserver refuses MD5 and SHA-1 signatures');
    }

    public function test_a_ca_bundle_certificate_with_a_weak_key_is_refused(): void
    {
        $root = TestCertificates::pairWith(['Weak Root'], 1024);
        $leaf = TestCertificates::signedPairBy(['shop.test'], ['cert' => $root['cert'], 'key' => openssl_pkey_get_private($root['key'])]);

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $leaf['cert'], 'key' => $leaf['key'], 'ca' => $root['cert']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.ca.0', "The CA bundle's certificate Weak Root has a 1024-bit RSA key; the webserver refuses keys under 2048 bits");
    }

    public function test_a_certificate_the_webserver_refuses_to_load_is_taken_back_off_the_disk(): void
    {
        $cert = TestCertificates::selfSigned(['shop.test']);
        $this->broker->answer('compose.nginxConfigTest', exit: 1, stderr: 'nginx: [emerg] SSL_CTX_use_certificate("/etc/nginx/ssl/x.pem") failed'
            ."\nnginx: configuration file /etc/nginx/nginx.conf test failed");

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $cert['cert'], 'key' => $cert['key']])
            ->assertStatus(409);

        // None of the files was there before, so none is left: the vhost renders without them again.
        $removed = array_map(static fn (array $values): string => basename(end($values) ?: ''), $this->broker->valuesOf('files.removeIfExists'));
        foreach (['shop.test.crt', 'shop.test.key', 'shop.test.ca', 'shop.test.pem'] as $file) {
            $this->assertContains($file, $removed);
        }
        $this->assertNotContains('compose.nginxReload', $this->broker->actions());
    }

    public function test_a_wildcard_certificate_covers_the_domain(): void
    {
        $cert = TestCertificates::selfSigned(['*.test']);

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $cert['cert'], 'key' => $cert['key']])
            ->assertOk();
    }

    public function test_a_certificate_is_installed_on_the_domain_named_with_a_trailing_dot(): void
    {
        $cert = TestCertificates::selfSigned(['shop.test']);

        $this->putJson('/api/projects/alice/domains/shop.test./install-ssl-cert', ['cert' => $cert['cert'], 'key' => $cert['key']])
            ->assertOk()
            ->assertJsonPath('data.domain', 'shop.test');

        $this->assertContains('compose.nginxReload', $this->broker->actions());
    }

    public function test_a_matching_certificate_is_installed_and_the_webserver_reloaded(): void
    {
        $cert = TestCertificates::selfSigned(['shop.test']);

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $cert['cert'], 'key' => $cert['key']])
            ->assertOk()
            ->assertJsonPath('data.domain', 'shop.test');

        $this->assertStringContainsString('/users/alice/ssl-certs', implode(' ', $this->broker->valuesOf('files.makeDirectories')[0]));
        $this->assertContains('compose.nginxReload', $this->broker->actions());
    }

    /**
     * A certificate installed while its domain was still being added had its files replaced by the add's own certificate
     * step (an engine 500 on chmod, the installed certificate lost): the install waits for the vhost lock the add holds.
     */
    public function test_a_certificate_install_waits_for_a_domain_change_holding_the_vhost_lock(): void
    {
        config(['webserver.vhost_lock_wait_seconds' => 1]);
        Log::spy();
        $add = Cache::lock(VhostLock::KEY, 10);
        $this->assertTrue($add->get());
        $cert = TestCertificates::selfSigned(['shop.test']);

        try {
            $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $cert['cert'], 'key' => $cert['key']])
                ->assertOk();
        } finally {
            $add->release();
        }

        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message): bool => str_contains($message, 'without their lock'))->once();
    }

    /** @return array{string, string} the certificate's notBefore and notAfter, as the refusal words them */
    private function validity(string $cert): array
    {
        $parsed = openssl_x509_parse($cert);
        $this->assertIsArray($parsed);

        return [
            gmdate('Y-m-d H:i:s', $parsed['validFrom_time_t']).' UTC',
            gmdate('Y-m-d H:i:s', $parsed['validTo_time_t']).' UTC',
        ];
    }

    private function tunnel(Domain $domain, string $hostname): void
    {
        Tunnel::create([
            'domain_id' => $domain->id,
            'user_id' => $domain->user_id,
            'provider' => Tunnel::PROVIDER_PANELALPHA,
            'hostname' => $hostname,
        ]);
    }

    /** @param array<string, mixed> $details */
    private function domain(string $name, string $type, array $details = []): Domain
    {
        /** @var Domain $domain */
        $domain = Domain::make([
            'user_id' => $this->alice->id,
            'domain' => $name,
            'type' => $type,
            'details' => ['document_root' => "/{$name}/public_html"] + $details,
        ]);
        $domain->save();

        return $domain;
    }
}
