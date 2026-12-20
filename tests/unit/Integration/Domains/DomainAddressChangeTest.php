<?php

namespace Tests\Integration\Domains;

use App\Exceptions\ProblemException;
use App\Exceptions\ProjectBusyException;
use App\Lib\Domains\DomainAddressChange;
use App\Lib\Domains\HttpsPorts;
use App\Lib\Domains\HttpsPortsChange;
use App\Lib\Domains\MainDomainSwitch;
use App\Lib\Project\ProjectRebuild;
use App\Lib\Project\PublicRouting\PublicRoutingGrants;
use App\Models\Domain;
use App\Models\SecretVaultEntry;
use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Services\Webserver;
use App\System\Services\Webserver\PanelHostNames;
use Mockery;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * Moving a project to another of its domains or ports: the old one is kept until it is deleted, and the project is
 * redeployed only when the address its app is told changes.
 */
class DomainAddressChangeTest extends TestCase
{
    use InMemoryDatabase;

    private int $redeploys = 0;

    /** @var list<?string> the panel's URL, as the catch-all's redirect reads it, at each render of the webserver */
    private array $renders = [];

    /** @var list<array{string, list<int>, int}> */
    private array $portChanges = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        // The stored env vars are encrypted.
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        Setting::setRuntimeSettings([PublicRoutingGrants::SETTING => null, 'cert_domain' => 'host.example.test']);
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_an_addon_becomes_the_main_domain_and_the_old_one_stays_an_addon(): void
    {
        $user = $this->project('shop', deployed: true);
        $addon = $this->addon($user, 'shop.example.com');

        $task = $this->change()->apply($user, $addon, ['main' => true]);

        $user = User::findByUsernameOrFail('shop');
        $this->assertSame('shop.example.com', $user->domain);
        $this->assertSame('shop.example.com', $user->getMainDomain()?->domain);
        $this->assertSame(['shop.example.com' => 'main', 'shop.example.test' => 'addon'], Domain::query()->orderBy('domain')->pluck('type', 'domain')->all());
        $this->assertSame('requested', $user->getDetails()['domain']['source']);
        $this->assertInstanceOf(Task::class, $task);
        $this->assertSame(1, $this->redeploys);
    }

    public function test_a_project_never_deployed_is_not_redeployed(): void
    {
        $user = $this->project('shop', deployed: false);

        $this->assertNull($this->change()->apply($user, $this->addon($user, 'shop.example.com'), ['main' => true]));
        $this->assertSame('shop.example.com', User::findByUsernameOrFail('shop')->domain);
        $this->assertSame(0, $this->redeploys);
    }

    public function test_an_addon_of_a_php_hosting_project_becomes_main_without_a_redeploy(): void
    {
        $user = $this->project('blog', deployed: false, template: 'wordpress');
        $addon = $this->addon($user, 'blog.example.com');

        $this->assertNull($this->change()->apply($user, $addon, ['main' => true]));

        $user = User::findByUsernameOrFail('blog');
        $this->assertSame('blog.example.com', $user->domain);
        $this->assertSame(['blog.example.com' => 'main', 'blog.example.test' => 'addon'], Domain::query()->orderBy('domain')->pluck('type', 'domain')->all());
        $this->assertSame(
            ['blog.example.com' => '/blog.example.com/public_html', 'blog.example.test' => '/blog.example.test/public_html'],
            Domain::query()->orderBy('domain')->get()->mapWithKeys(static fn (Domain $domain): array => [$domain->domain => $domain->getDocumentRoot()])->all(),
        );
        $this->assertSame(0, $this->redeploys);

        $this->change()->apply($user, Domain::findByNameOrFail('blog.example.test'), ['main' => true]);
        $this->assertSame(['blog.example.com' => 'addon', 'blog.example.test' => 'main'], Domain::query()->orderBy('domain')->pluck('type', 'domain')->all());
        $this->assertSame('blog.example.test', User::findByUsernameOrFail('blog')->domain);
    }

    public function test_of_switches_made_at_once_only_the_first_goes_through(): void
    {
        foreach (['shop' => 'dind', 'blog' => 'wordpress'] as $name => $template) {
            $this->project($name, deployed: false, template: $template);
            $addons = [];
            $requests = [];
            foreach (range(1, 5) as $i) {
                $addons[] = $this->addon(User::findByUsernameOrFail($name), "a{$i}.{$name}.example.com");
            }
            // Five requests that all read the project before any of them changed it.
            foreach ($addons as $addon) {
                $requests[] = [User::findByUsernameOrFail($name), Domain::findByNameOrFail((string) $addon->domain)];
            }

            $busy = 0;
            foreach ($requests as [$user, $addon]) {
                try {
                    $this->change()->apply($user, $addon, ['main' => true]);
                } catch (ProjectBusyException $e) {
                    $this->assertSame(409, $e->getCode());
                    $busy++;
                }
            }

            $this->assertSame(4, $busy, $name);
            $mains = Domain::query()->where('user_id', User::findByUsernameOrFail($name)->id)->where('type', 'main')->pluck('domain')->all();
            $this->assertSame(["a1.{$name}.example.com"], $mains, $name);
            $this->assertSame("a1.{$name}.example.com", User::findByUsernameOrFail($name)->domain, $name);
        }
    }

    public function test_a_lost_race_leaves_the_ports_asked_with_it_alone(): void
    {
        $user = $this->project('shop', deployed: false);
        $first = $this->addon($user, 'one.example.com');
        $second = $this->addon($user, 'two.example.com');
        $stale = User::findByUsernameOrFail('shop');

        $this->change()->apply($user, $first, ['main' => true]);
        $this->expectException(ProjectBusyException::class);
        try {
            $this->change()->apply($stale, $second, ['main' => true, 'https_ports' => [443, 8443]]);
        } finally {
            $this->assertSame([], $this->portChanges);
            $this->assertSame('addon', $second->fresh()?->type);
        }
    }

    public function test_a_switch_leaves_one_main_domain_where_a_race_left_two(): void
    {
        $user = $this->project('shop', deployed: false);
        $this->addon($user, 'stray.example.com', 'main');
        $addon = $this->addon($user, 'shop.example.com');

        $this->change()->apply($user, $addon, ['main' => true]);

        $this->assertSame(
            ['shop.example.com' => 'main', 'shop.example.test' => 'addon', 'stray.example.com' => 'addon'],
            Domain::query()->orderBy('domain')->pluck('type', 'domain')->all(),
        );
    }

    public function test_only_an_addon_becomes_main(): void
    {
        foreach (['shop' => 'dind', 'blog' => 'wordpress'] as $name => $template) {
            $user = $this->project($name, deployed: true, template: $template);
            $sub = $this->addon($user, "api.{$name}.example.test", 'sub');
            $this->assertRefused('main', MainDomainSwitch::NOT_ADDON, fn () => $this->change()->apply($user, $sub, ['main' => true]));
            $this->assertSame("{$name}.example.test", User::findByUsernameOrFail($name)->domain);
        }
    }

    public function test_a_php_hosting_project_takes_the_servers_own_name_only_with_the_operators_permission(): void
    {
        $user = $this->project('blog', deployed: false, template: 'wordpress');

        $this->assertRefused('main', 'host_domain_not_allowed', fn () => $this->change()->apply($user, $this->addon($user, 'host.example.test'), ['main' => true]));
        $this->assertSame('blog.example.test', User::findByUsernameOrFail('blog')->domain);
    }

    public function test_the_servers_own_name_becomes_main_only_with_the_operators_permission(): void
    {
        $user = $this->project('panel', deployed: true);
        $host = $this->addon($user, 'host.example.test');

        $this->assertRefused('main', 'host_domain_not_allowed', fn () => $this->change()->apply($user, $host, ['main' => true]));

        (new PublicRoutingGrants)->allow('panel', [PublicRoutingGrants::HOST_DOMAIN]);
        $this->change()->apply($user, $host, ['main' => true]);
        $this->assertSame('host.example.test', User::findByUsernameOrFail('panel')->domain);
    }

    public function test_moving_the_main_domains_url_to_another_port_redeploys(): void
    {
        $user = $this->project('shop', deployed: true);
        $main = $user->getMainDomain();

        $this->assertNull($this->change()->apply($user, $main, ['https_ports' => [443, 8443]]), 'adding a port leaves the URL alone');
        $this->assertNotNull($this->change()->apply($user, $main->refresh(), ['https_port' => 8443]));
        $this->assertNull($this->change()->apply($user, $main->refresh(), ['https_ports' => [8443]]), 'dropping 443 once 8443 is main');

        $this->assertSame([['shop.example.test', [443, 8443], 443], ['shop.example.test', [443, 8443], 8443], ['shop.example.test', [8443], 8443]], $this->portChanges);
        $this->assertSame(1, $this->redeploys);
    }

    public function test_env_overrides_that_named_the_old_url_follow_the_new_main_domain(): void
    {
        $user = $this->project('panel', deployed: true);
        $user->setEnvVars([
            'APP_URL' => 'https://panel.example.test',
            'ADMIN_AREA_URL' => 'https://panel.example.test:8443',
            'CDN_URL' => 'https://cdn.example.org',
            'MIRROR_URL' => 'https://panel.example.test',
        ], ['MIRROR_URL' => SecretVaultEntry::PREFIX.'mirror']);
        $user->save();

        $this->change()->apply($user, $this->addon($user, 'panel2.example.com'), ['main' => true]);

        $this->assertSame([
            'APP_URL' => 'https://panel2.example.com',
            'ADMIN_AREA_URL' => 'https://panel2.example.com:8443',
            'CDN_URL' => 'https://cdn.example.org',
            'MIRROR_URL' => 'https://panel.example.test',
        ], User::findByUsernameOrFail('panel')->getEnvVars());
        $this->assertSame(1, $this->redeploys);
    }

    public function test_the_panels_new_main_domain_reaches_the_engines_redirect_at_once(): void
    {
        config(['env.APP_LITE_PROXY_ENABLED' => true, 'env.APP_LITE_PROXY_CA_HOST' => 'panel']);
        $panel = $this->project('panel', deployed: true);
        $shop = $this->project('shop', deployed: true);

        $this->change()->apply($panel, $this->addon($panel, 'panel2.example.com'), ['main' => true]);
        $this->assertSame(['https://panel2.example.com'], $this->renders, 'rendered once, with the new main domain already the panel\'s URL');

        $this->change()->apply($shop, $this->addon($shop, 'shop.example.com'), ['main' => true]);
        $this->change()->apply($panel, User::findByUsernameOrFail('panel')->getMainDomain(), ['main' => true]);
        $this->assertCount(1, $this->renders, 'another project, or the main domain again, leaves the webserver alone');
    }

    public function test_env_overrides_follow_the_main_domain_to_another_port(): void
    {
        $user = $this->project('shop', deployed: true);
        $user->setEnvVars(['APP_URL' => 'https://shop.example.test/'], null);
        $user->save();
        $main = $user->getMainDomain();

        $this->change()->apply($user, $main, ['https_ports' => [443, 8444]]);
        $this->assertSame('https://shop.example.test/', User::findByUsernameOrFail('shop')->getEnvVars()['APP_URL'], 'the URL did not change');

        $this->change()->apply($user, $main->refresh(), ['https_port' => 8444]);
        $this->assertSame('https://shop.example.test:8444/', User::findByUsernameOrFail('shop')->getEnvVars()['APP_URL']);
    }

    public function test_an_addons_ports_never_redeploy(): void
    {
        $user = $this->project('shop', deployed: true);

        $this->change()->apply($user, $this->addon($user, 'shop.example.com'), ['https_ports' => [8443], 'https_port' => 8443]);

        $this->assertSame(0, $this->redeploys);
    }

    public function test_the_main_port_is_not_removed_until_another_is_main(): void
    {
        $user = $this->project('shop', deployed: true);

        $this->assertRefused(HttpsPorts::PORTS_KEY, DomainAddressChange::MAIN_PORT_REMOVED, fn () => $this->change()->apply($user, $user->getMainDomain(), ['https_ports' => [8443]]));
        $this->assertSame([], $this->portChanges);
    }

    /** The integer rule takes "443"; compared as sent it was not the main port, and the list was refused as removing it. */
    public function test_ports_sent_as_numeric_strings_count_as_the_numbers(): void
    {
        $user = $this->project('blog', deployed: true, template: 'wordpress');
        $main = $user->getMainDomain();
        $change = $this->change(new HttpsPortsChange(Mockery::mock(System::class), new PublicRoutingGrants));

        $this->assertNull($change->apply($user, $main, ['https_ports' => ['443']]));
        $this->assertRefused(HttpsPorts::PORTS_KEY, 'https_ports_container_only', fn () => $change->apply($user, $main, ['https_ports' => ['443', '43000']]));
    }

    public function test_the_ports_a_domain_already_has_sent_back_change_nothing_on_any_project(): void
    {
        $user = $this->project('blog', deployed: true, template: 'wordpress');
        $main = $user->getMainDomain();
        $change = $this->change(new HttpsPortsChange(Mockery::mock(System::class), new PublicRoutingGrants));

        foreach ([['https_ports' => [443]], ['https_port' => 443], ['https_ports' => [443], 'https_port' => 443]] as $params) {
            $this->assertNull($change->apply($user, $main, $params), json_encode($params));
        }
        $this->assertSame(0, $this->redeploys);
        $this->assertRefused(HttpsPorts::PORTS_KEY, 'https_ports_container_only', fn () => $change->apply($user, $main, ['https_ports' => [443, 8443]]));
    }

    public function test_main_false_changes_nothing_on_an_addon_and_never_unsets_the_main_domain(): void
    {
        $user = $this->project('shop', deployed: true);
        $addon = $this->addon($user, 'shop.example.com');

        $this->assertNull($this->change()->apply($user, $addon, ['main' => false]));
        $this->assertSame(['shop.example.com' => 'addon', 'shop.example.test' => 'main'], Domain::query()->orderBy('domain')->pluck('type', 'domain')->all());

        $this->assertRefused('main', DomainAddressChange::MAIN_REQUIRED, fn () => $this->change()->apply($user, $user->getMainDomain(), ['main' => false]));
        $this->assertSame('shop.example.test', User::findByUsernameOrFail('shop')->domain);
        $this->assertSame(0, $this->redeploys);
    }

    private function change(?HttpsPortsChange $ports = null): DomainAddressChange
    {
        $ports ??= new class (Mockery::mock(System::class), new PublicRoutingGrants, $this) extends HttpsPortsChange {
            public function __construct(System $system, PublicRoutingGrants $grants, private DomainAddressChangeTest $test)
            {
                parent::__construct($system, $grants);
            }

            public function refusal(Domain $domain, array $ports, int $main): ?array
            {
                return null;
            }

            public function apply(Domain $domain, array $ports, int $main): void
            {
                $this->test->recordPorts($domain, $ports, $main);
            }
        };
        $rebuild = Mockery::mock(ProjectRebuild::class);
        $rebuild->allows('whileIdle')->andReturnUsing(static fn (User $user, callable $start): mixed => $start());
        $rebuild->allows('queue')->andReturnUsing(function (): Task {
            $this->redeploys++;

            return new Task;
        });

        $webserver = Mockery::mock(Webserver::class);
        $webserver->allows('rebuildDomains')->andReturnUsing(function (): void {
            $this->renders[] = PanelHostNames::panelUrl();
        });
        $system = Mockery::mock(System::class);
        $system->allows('webserver')->andReturn($webserver);

        return new DomainAddressChange($ports, $rebuild, $system);
    }

    /** @param list<int> $ports */
    public function recordPorts(Domain $domain, array $ports, int $main): void
    {
        $this->portChanges[] = [(string) $domain->domain, $ports, $main];
        $domain->setDetails([HttpsPorts::PORTS_KEY => $ports, HttpsPorts::MAIN_KEY => $main]);
        $domain->save();
    }

    private function project(string $username, bool $deployed, string $template = 'dind'): User
    {
        $user = $this->makeUser($username, ['template' => $template] + ($deployed ? ['app_port' => 8000] : []), "{$username}.example.test");
        $this->makeMainDomain($user, "{$username}.example.test");

        return $user;
    }

    private function addon(User $user, string $name, string $type = 'addon'): Domain
    {
        /** @var Domain */
        return Domain::query()->create(['user_id' => $user->id, 'domain' => $name, 'type' => $type, 'details' => ['document_root' => "/{$name}/public_html"]]);
    }

    private function assertRefused(string $field, string $code, callable $call): void
    {
        try {
            $call();
            $this->fail("Expected {$code}");
        } catch (ProblemException $e) {
            $this->assertSame([$field, $code], [$e->problems[0]['field'], $e->problems[0]['code']]);
        }
    }
}
