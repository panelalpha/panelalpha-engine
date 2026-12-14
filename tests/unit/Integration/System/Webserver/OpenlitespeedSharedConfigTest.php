<?php

namespace Tests\Integration\System\Webserver;

use App\Exceptions\WebserverNotRunningException;
use App\Models\Domain;
use App\Models\Setting;
use App\System;
use App\System\Services\Webserver;
use App\System\Services\Webserver\NginxProxy;
use App\System\Services\Webserver\Openlitespeed;
use App\System\Services\Webserver\VhostLock;
use App\System\Services\Webserver\WebserverInterface;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * OpenLiteSpeed reads one shared config that names a vhost file per site. A name it lists without its file stops the
 * restart for every site on the host; one site's save writes that site, not the whole host; and a reload that leaves
 * litespeed down is noticed.
 */
class OpenlitespeedSharedConfigTest extends TestCase
{
    use InMemoryDatabase;

    private const CONFIG = '/opt/engine/webserver-config/openlitespeed/httpd_config.conf';

    private const VHOSTS = '/opt/engine/webserver-config/openlitespeed/vhosts';

    private const NOT_RUNNING = "[ERROR] litespeed is not running.\n";

    private WebserverHostDouble $host;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Setting::setRuntimeSettings(['default_ipv4' => TestNetwork::DOCUMENTATION_2]);
        config(['env.APP_LITE_PROXY_ENABLED' => false, 'webserver.litespeed_status_pause_ms' => 0]);
        $this->host = new WebserverHostDouble(dirname(base_path()).'/templates');
        $this->host->files[self::CONFIG] = "serverName engine\n\nvirtualhost old {\n  vhRoot /old\n}\n";
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_a_project_delete_takes_its_vhost_out_of_the_shared_config_before_its_file(): void
    {
        $this->sites('alice', 'bob');
        $this->host->journal = [];

        (new Openlitespeed($this->host))->deleteDomainsConfigs(['bob.test']);

        $config = $this->host->files[self::CONFIG];
        $this->assertStringNotContainsString('virtualhost bob.test', $config);
        $this->assertStringNotContainsString('map bob.test', $config);
        $this->assertStringContainsString('virtualhost alice.test {', $config);
        $this->assertStringContainsString('map alice.test alice.test', $config);
        $written = $this->journalIndex('put '.self::CONFIG);
        $removed = $this->journalIndex('removeStartingWith', self::VHOSTS.'/bob.test.conf');
        $this->assertNotNull($written, 'the shared config is written');
        $this->assertNotNull($removed, 'the vhost file is removed');
        $this->assertLessThan($removed, $written, 'the config stops naming the vhost before its file goes');
    }

    public function test_a_delete_of_a_name_the_config_does_not_list_leaves_the_config_alone(): void
    {
        $this->sites('alice');
        $before = $this->host->files[self::CONFIG];
        $this->host->journal = [];

        (new Openlitespeed($this->host))->deleteDomainsConfigs(['alice.test.example', 'nobody.test']);

        $this->assertSame($before, $this->host->files[self::CONFIG], 'a longer name with the same start is another vhost');
        $this->assertNull($this->journalIndex('put '.self::CONFIG));
    }

    public function test_a_delete_holds_the_vhost_lock(): void
    {
        $this->assertTakesTheVhostLock(fn () => (new Openlitespeed($this->host))->deleteDomainsConfigs(['bob.test']));
    }

    public function test_a_reload_leaves_out_a_vhost_whose_file_is_gone_before_it_restarts(): void
    {
        $this->sites('alice', 'bob');
        // The file gone while the shared config still names it.
        unset($this->host->files[self::VHOSTS.'/bob.test.conf']);
        $this->host->journal = [];

        (new Openlitespeed($this->host))->placeBehindFront()->reload();

        $config = $this->host->files[self::CONFIG];
        $this->assertStringNotContainsString('virtualhost bob.test', $config);
        $this->assertStringNotContainsString('map bob.test', $config);
        $this->assertStringContainsString('virtualhost alice.test {', $config);
        $this->assertStringContainsString('virtualhost fallback {', $config);
        $this->assertLessThan($this->journalIndex('condrestart'), $this->journalIndex('put '.self::CONFIG), 'taken out before the restart reads it');
    }

    public function test_a_reload_with_every_vhost_file_there_leaves_the_config_alone(): void
    {
        $this->sites('alice', 'bob');
        $before = $this->host->files[self::CONFIG];
        $this->host->journal = [];

        (new Openlitespeed($this->host))->placeBehindFront()->reload();

        $this->assertSame($before, $this->host->files[self::CONFIG]);
        $this->assertNull($this->journalIndex('put '.self::CONFIG));
    }

    public function test_one_domain_save_writes_that_domains_vhost_file_and_no_other_site(): void
    {
        $this->sites('alice', 'bob', 'carol');
        $before = $this->host->files[self::CONFIG];
        $this->host->journal = [];

        (new Openlitespeed($this->host))->placeBehindFront()->rebuildDomainConfig($this->domain('alice.test'));

        $journal = implode("\n", $this->host->journal);
        $this->assertStringContainsString('put '.self::VHOSTS.'/alice.test.conf', $journal);
        $this->assertStringNotContainsString('bob.test', $journal);
        $this->assertStringNotContainsString('carol.test', $journal);
        $this->assertStringNotContainsString('fallback', $journal);
        $this->assertSame($before, $this->host->files[self::CONFIG], 'the vhost list did not change');
        $this->assertNull($this->journalIndex('put '.self::CONFIG), 'so the shared config is not written');
    }

    public function test_the_broker_calls_of_one_domain_save_do_not_grow_with_the_sites_on_the_host(): void
    {
        $this->sites('alice', 'bob');
        $this->host->journal = [];
        (new Openlitespeed($this->host))->placeBehindFront()->rebuildDomainConfig($this->domain('alice.test'));
        $withTwo = count($this->host->journal);

        $this->sites('carol', 'dave', 'erin', 'frank');
        $this->host->journal = [];
        (new Openlitespeed($this->host))->placeBehindFront()->rebuildDomainConfig($this->domain('alice.test'));

        $this->assertSame($withTwo, count($this->host->journal), 'six sites cost a save what two did');
    }

    public function test_an_alias_change_rewrites_the_shared_config_and_still_no_other_site(): void
    {
        $this->sites('alice', 'bob');
        $alice = $this->domain('alice.test');
        $alice->setDetails(['aliases' => ['www.alice.test']]);
        $alice->save();
        $this->host->journal = [];

        (new Openlitespeed($this->host))->placeBehindFront()->rebuildDomainConfig($alice);

        $this->assertStringContainsString('map alice.test alice.test, www.alice.test', $this->host->files[self::CONFIG]);
        $this->assertStringContainsString('map bob.test bob.test', $this->host->files[self::CONFIG]);
        $this->assertNull($this->journalIndex('put '.self::VHOSTS.'/bob.test.conf'), 'the other site\'s vhost file is not written');
    }

    public function test_a_save_writes_the_vhost_files_of_its_own_projects_other_domains(): void
    {
        $this->sites('alice', 'bob');
        $addon = $this->makeMainDomain(\App\Models\User::findByUsernameOrFail('alice'), 'shop.alice.test');
        $addon->type = 'addon';
        $addon->save();
        (new Openlitespeed($this->host))->placeBehindFront()->rebuildConfig();
        $this->host->journal = [];

        (new Openlitespeed($this->host))->placeBehindFront()->rebuildDomainConfig($this->domain('alice.test'));

        $this->assertNotNull($this->journalIndex('put '.self::VHOSTS.'/shop.alice.test.conf'), 'its vhost names the project\'s other names');
        $this->assertNull($this->journalIndex('put '.self::VHOSTS.'/bob.test.conf'));
    }

    public function test_a_site_whose_vhost_file_is_missing_is_written_with_the_change(): void
    {
        $this->sites('alice', 'bob');
        unset($this->host->files[self::VHOSTS.'/bob.test.conf'], $this->host->files[self::VHOSTS.'/fallback.conf']);

        (new Openlitespeed($this->host))->placeBehindFront()->rebuildDomainConfig($this->domain('alice.test'));

        $this->assertArrayHasKey(self::VHOSTS.'/bob.test.conf', $this->host->files, 'the config never names a file that is not there');
        $this->assertArrayHasKey(self::VHOSTS.'/fallback.conf', $this->host->files);
    }

    public function test_one_domain_save_renders_what_a_whole_render_does(): void
    {
        $this->sites('alice', 'bob');
        $alice = $this->domain('alice.test');
        $alice->setDetails(['aliases' => ['www.alice.test'], 'php_version' => '8.2']);
        $alice->save();

        (new Openlitespeed($this->host))->placeBehindFront()->rebuildDomainConfig($alice);
        $single = [$this->host->files[self::CONFIG], $this->host->files[self::VHOSTS.'/alice.test.conf']];
        (new Openlitespeed($this->host))->placeBehindFront()->rebuildConfig();

        $this->assertSame($single, [$this->host->files[self::CONFIG], $this->host->files[self::VHOSTS.'/alice.test.conf']]);
        $this->assertStringContainsString('extprocessor alice-alice.test', $single[1], 'the site keeps its own lsphp');
    }

    public function test_a_reload_that_leaves_litespeed_down_starts_it(): void
    {
        Log::spy();
        $this->host->litespeedStatuses = [...array_fill(0, 5, self::NOT_RUNNING), "litespeed is running with PID 42.\n"];

        (new Openlitespeed($this->host))->placeBehindFront()->reload();

        $this->assertSame(['condrestart', ...array_fill(0, 5, 'status'), 'restart', 'status'], $this->controls());
        Log::shouldHaveReceived('warning')->with('OpenLiteSpeed was not running after its reload; starting it.', ['status' => trim(self::NOT_RUNNING)])->once();
    }

    public function test_a_reload_with_litespeed_running_asks_once_and_starts_nothing(): void
    {
        (new Openlitespeed($this->host))->placeBehindFront()->reload();

        $this->assertSame(['condrestart', 'status'], $this->controls());
    }

    public function test_a_litespeed_that_stays_down_fails_the_reload_and_is_logged_as_an_error(): void
    {
        Log::spy();
        $this->host->litespeedStatuses = array_fill(0, 10, self::NOT_RUNNING);

        try {
            (new Openlitespeed($this->host))->reload();
            $this->fail('A reload that left litespeed down was taken for a done one.');
        } catch (WebserverNotRunningException $e) {
            $this->assertStringContainsString('OpenLiteSpeed is not running after its reload', $e->getMessage());
            $this->assertStringContainsString('litespeed is not running', $e->getMessage());
        }
        $this->assertSame(['condrestart', ...array_fill(0, 5, 'status'), 'restart', ...array_fill(0, 5, 'status')], $this->controls());
        Log::shouldHaveReceived('error')->once();
    }

    public function test_a_reload_holds_the_vhost_lock(): void
    {
        $this->assertTakesTheVhostLock(fn () => (new Openlitespeed($this->host))->placeBehindFront()->reload());
    }

    public function test_a_php_server_the_reload_left_down_fails_the_facade_reload(): void
    {
        $this->expectException(WebserverNotRunningException::class);

        $this->facade(new WebserverNotRunningException('OpenLiteSpeed', trim(self::NOT_RUNNING)))->reload();
    }

    public function test_any_other_php_server_reload_failure_is_still_only_logged(): void
    {
        Log::spy();

        $this->facade(new \RuntimeException('service "sites-backend" is not running'))->reload();

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_a_webserver_left_down_answers_503_with_its_code(): void
    {
        $request = Request::create('/api/projects/alice/domains/alice.test', 'PUT', server: ['HTTP_ACCEPT' => 'application/json']);

        $response = $this->app->make(ExceptionHandler::class)->render($request, new WebserverNotRunningException('OpenLiteSpeed', trim(self::NOT_RUNNING)));

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('webserver_not_running', $response->getData(true)['code']);
    }

    /** Each user with one PHP site `<name>.test`, rendered with every other site there. */
    private function sites(string ...$names): void
    {
        foreach ($names as $name) {
            $this->makeMainDomain($this->makeUser($name, [], "{$name}.test"), "{$name}.test");
        }
        (new Openlitespeed($this->host))->placeBehindFront()->rebuildConfig();
    }

    private function domain(string $name): Domain
    {
        /** @var Domain */
        return Domain::query()->where('domain', $name)->firstOrFail();
    }

    /** The index of the first journal entry that has every one of $needles, or null. */
    private function journalIndex(string ...$needles): ?int
    {
        foreach ($this->host->journal as $index => $entry) {
            if (array_filter($needles, static fn (string $needle): bool => ! str_contains($entry, $needle)) === []) {
                return $index;
            }
        }

        return null;
    }

    /** @return list<string> the lswsctrl verbs run, in order */
    private function controls(): array
    {
        $verbs = [];
        foreach ($this->host->journal as $entry) {
            if (preg_match('/itespeedControl","--","[^"]+","([a-z]+)"\]$/', $entry, $verb) === 1) {
                $verbs[] = $verb[1];
            }
        }

        return $verbs;
    }

    /** $change, run while another change holds the vhost lock, waits for it (here: gives up at once and says so). */
    private function assertTakesTheVhostLock(callable $change): void
    {
        config(['webserver.vhost_lock_wait_seconds' => 0]);
        $held = Cache::lock(VhostLock::KEY, 30);
        $this->assertTrue($held->get());
        Log::spy();
        try {
            $change();
        } finally {
            $held->release();
        }
        Log::shouldHaveReceived('warning')->with('Changing the vhosts without their lock: another change still held it after the wait.')->once();
    }

    /** The facade with a front that reloads and a shared PHP server whose reload throws $failure. */
    private function facade(\Throwable $failure): Webserver
    {
        $front = $this->createStub(WebserverInterface::class);
        $backend = $this->createStub(WebserverInterface::class);
        $backend->method('reload')->willThrowException($failure);

        return new class($this->host, $front, $backend) extends Webserver
        {
            public function __construct(System $system, private WebserverInterface $front, private WebserverInterface $backend)
            {
                parent::__construct($system);
            }

            public function driver(?string $slug = null): WebserverInterface
            {
                return $this->front;
            }

            public function phpServerDriver(): ?WebserverInterface
            {
                return $this->backend;
            }

            public function internalProxyDriver(): ?NginxProxy
            {
                return null;
            }
        };
    }
}
