<?php

namespace Tests\Integration\System;

use App\Models\Domain;
use App\Models\ProxyRule;
use App\Models\Setting;
use App\Models\User;
use App\System\Services\Webserver;
use App\System\Services\Webserver\NginxProxy;
use App\System\Services\Webserver\ProxyRulePorts;
use Tests\Integration\System\Webserver\WebserverHostDouble;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A PHP version change or a main-domain rename renders a vhost from the project it loaded when it started. Racing a
 * suspend, it wrote the vhost back without the suspension blocks, so the suspended site kept serving; racing an
 * unsuspend, it left the active site on the suspended page. The vhost carries the status as stored when it is written.
 */
class SuspendedVhostFromStaleProjectTest extends TestCase
{
    use InMemoryDatabase;

    private const VHOST = '/opt/engine/webserver-config/nginx-proxy/vhosts/shop.example.test.conf';

    private const SUSPENDED_PAGE = 'error_page 503 /account-suspended.html;';

    private WebserverHostDouble $host;

    private string $templates;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Setting::setRuntimeSettings(['default_ipv4' => TestNetwork::DOCUMENTATION_2]);
        config(['env.APP_LITE_PROXY_ENABLED' => false]);
        $this->templates = sys_get_temp_dir().'/stale-vhost-'.bin2hex(random_bytes(4));
        mkdir($this->templates.'/dind', 0777, true);
        file_put_contents(
            $this->templates.'/dind/virtualHost-nginx-proxy.blade.php',
            (string) file_get_contents(dirname(base_path()).'/templates/dind/virtualHost-nginx-proxy.blade.php'),
        );
        $this->host = new WebserverHostDouble($this->templates);
        $this->host->webserver = new class($this->host) extends Webserver
        {
            public function nginxConfigRefusal(string $service = 'sites-http'): ?string
            {
                return null;
            }
        };
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, 'nginx-proxy');
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        Setting::clearRuntimeSettings();
        @unlink($this->templates.'/dind/virtualHost-nginx-proxy.blade.php');
        @rmdir($this->templates.'/dind');
        @rmdir($this->templates);
        parent::tearDown();
    }

    public function test_a_render_from_a_project_loaded_before_its_suspend_writes_the_suspended_page(): void
    {
        $stale = $this->loadedDomain('active');
        $this->storeStatus($stale, 'suspended');

        $this->proxy()->rebuildDomainConfig($stale);

        $this->assertStringContainsString(self::SUSPENDED_PAGE, $this->host->files[self::VHOST]);
    }

    public function test_a_render_from_a_project_loaded_before_its_unsuspend_serves_the_site(): void
    {
        $stale = $this->loadedDomain('suspended');
        $this->storeStatus($stale, 'active');

        $this->proxy()->rebuildDomainConfig($stale);

        $this->assertStringNotContainsString(self::SUSPENDED_PAGE, $this->host->files[self::VHOST]);
    }

    /** A status set on the model and not saved yet is the one the caller means to render. */
    public function test_a_status_changed_on_the_model_and_not_saved_yet_is_rendered(): void
    {
        $domain = $this->loadedDomain('active');
        $domain->getUser()->status = 'suspended';

        $this->proxy()->rebuildDomainConfig($domain);

        $this->assertStringContainsString(self::SUSPENDED_PAGE, $this->host->files[self::VHOST]);
    }

    /** The domain as a PHP version change or a rename holds it: its project read once, with the status it had then. */
    private function loadedDomain(string $status): Domain
    {
        $user = $this->makeUser('shop', ['template' => 'dind', 'app_port' => 3000], 'shop.example.test');
        $user->status = $status;
        $user->save();
        $this->makeMainDomain($user, 'shop.example.test');
        ProxyRule::query()->create([
            'owner_scope' => 'user', 'username' => 'shop', 'enabled' => true, 'transport' => 'http',
            'listen_ip' => '*', 'listen_port' => 80, 'server_name' => 'shop.example.test',
            'upstream_host' => 'shop', 'upstream_port' => 3000, 'upstream_protocol' => 'http', 'is_generated' => true,
        ]);
        $domain = Domain::findByName('shop.example.test');
        $this->assertSame($status, $domain->getUser()->status);

        return $domain;
    }

    /** What a suspend or unsuspend on another worker saves meanwhile. */
    private function storeStatus(Domain $domain, string $status): void
    {
        User::query()->whereKey($domain->user_id)->update(['status' => $status]);
    }

    private function proxy(): NginxProxy
    {
        return new class($this->host) extends NginxProxy
        {
            protected function proxyRulePorts(): ProxyRulePorts
            {
                return new class extends ProxyRulePorts
                {
                    public function sync(array $rules): bool
                    {
                        return true;
                    }
                };
            }

            protected function pauseBeforeRecheck(): void {}

            public function listenersMatchConfig(): bool
            {
                return true;
            }
        };
    }
}
