<?php

namespace Tests\Integration\System\Webserver;

use App\Models\Domain;
use App\Models\Setting;
use App\System\Project as ProjectAggregate;
use App\System\Project\PhpHosting;
use App\System\Services\Webserver;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessing;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A queue worker outlives a `webserver.sh --php-webserver` switch run in another process. A PHP hosting project it
 * creates afterwards (POST /projects with no source, as the panel's empty project is) must reach the PHP webserver that
 * runs now: nginx-proxy reads the link afresh and already routes the site to loopback port 8098.
 */
class PhpServerSwitchInWorkerTest extends TestCase
{
    use InMemoryDatabase;

    private string $engine = '';

    private WebserverHostDouble $host;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Setting::setRuntimeSettings(['default_ipv4' => TestNetwork::DOCUMENTATION_2]);
        $this->engine = sys_get_temp_dir().'/worker-switch-'.bin2hex(random_bytes(4));
        mkdir($this->engine.'/webserver-config/nginx/vhosts', 0777, true);
        mkdir($this->engine.'/webserver-config/nginx-proxy/vhosts', 0777, true);
        file_put_contents("{$this->engine}/docker-compose.yml-webserver", "services:\n  sites-http:\n    labels:\n      - com.panelalpha.webserver=nginx-proxy\n");
        foreach (['account', 'nginx', 'openlitespeed'] as $server) {
            file_put_contents("{$this->engine}/docker-compose.yml-php-server-{$server}", "services:\n  sites-backend:\n    labels:\n      - com.panelalpha.php-server={$server}\n");
        }
        symlink("{$this->engine}/docker-compose.yml-php-server-account", "{$this->engine}/docker-compose.yml-php-server");
        $templates = dirname(base_path()).'/templates';
        $this->host = new WebserverHostDouble($templates, $this->engine);
        $this->host->files["{$this->engine}/templates/webserver-nginx.blade.php"] = (string) file_get_contents("{$templates}/webserver-nginx.blade.php");
        $this->host->webserver = new Webserver($this->host);
    }

    protected function tearDown(): void
    {
        Webserver::forgetDetected();
        Setting::clearRuntimeSettings();
        exec('rm -rf '.escapeshellarg($this->engine));
        parent::tearDown();
    }

    public function test_a_job_after_a_switch_renders_for_the_php_webserver_that_runs_now(): void
    {
        // The worker read `account` before the switch.
        $this->assertSame('account', $this->host->webserver->phpServer());
        $this->switchTo('nginx');

        event(new JobProcessing('database', $this->createStub(Job::class)));
        $domain = $this->phpSite('qaphp', 'php.test');
        $this->host->webserver->addDomain($domain);

        $this->assertSame('nginx', $this->host->webserver->phpServer());
        $this->assertArrayHasKey("{$this->engine}/webserver-config/nginx/vhosts/php.test.conf", $this->host->files);
    }

    public function test_without_a_new_job_the_process_keeps_what_it_read(): void
    {
        $this->assertSame('account', $this->host->webserver->phpServer());
        $this->switchTo('nginx');

        $this->assertSame('account', $this->host->webserver->phpServer(), 'only a job boundary or detectWebserver() reads it again');
    }

    public function test_a_job_after_a_proxy_server_switch_asks_again_whether_it_is_edge_mode(): void
    {
        $edge = new \ReflectionProperty(Webserver::class, 'edge');
        $edge->setValue(null, true);

        event(new JobProcessing('database', $this->createStub(Job::class)));

        $this->assertNull($edge->getValue(), 'read from the host-state links again');
        $this->assertFalse($this->host->webserver->isEdge(), 'nginx-proxy in front and no internal link: not edge mode');
    }

    /**
     * Push to live runs WP-CLI in a queue job, with the PHP binary of the webserver that serves PHP: /usr/bin/php8.2 in
     * the account containers, lsphp in the shared OpenLiteSpeed. A worker that kept the mode it read before a switch
     * ran the other mode's binary, which is not in the container, and the push failed in a second.
     */
    public function test_a_wp_cli_job_after_a_switch_runs_the_php_binary_of_the_mode_that_runs_now(): void
    {
        $domain = $this->phpSite('qawp', 'wp.test');
        $runtime = fn (): string => $this->phpRuntimeOf($domain)->phpBinaryPath();
        $this->assertSame('/usr/bin/php8.2', $runtime(), 'the worker reads account first');

        $this->switchTo('openlitespeed');
        event(new JobProcessing('database', $this->createStub(Job::class)));
        $this->assertSame('/usr/local/lsws/lsphp82/bin/php', $runtime());

        $this->switchTo('account');
        event(new JobProcessing('database', $this->createStub(Job::class)));
        $this->assertSame('/usr/bin/php8.2', $runtime());
    }

    private function phpRuntimeOf(Domain $domain): PhpHosting\PhpRuntime
    {
        $runtime = (new ProjectAggregate($this->host, $domain->getUser()))->runtime();
        $this->assertInstanceOf(PhpHosting::class, $runtime);

        return $runtime->phpRuntime();
    }

    private function switchTo(string $server): void
    {
        unlink("{$this->engine}/docker-compose.yml-php-server");
        symlink("{$this->engine}/docker-compose.yml-php-server-{$server}", "{$this->engine}/docker-compose.yml-php-server");
    }

    private function phpSite(string $username, string $name): Domain
    {
        $user = $this->makeUser($username, ['UID' => 1001, 'GID' => 1001], $name);
        $domain = $this->makeMainDomain($user, $name);
        $domain->setDetails(['php_version' => '8.2', 'ssl_disabled' => true]);
        $domain->save();

        return $domain;
    }
}
