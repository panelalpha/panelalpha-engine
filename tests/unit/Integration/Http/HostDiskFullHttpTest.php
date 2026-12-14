<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\System\Services\Webserver;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/**
 * On a full host disk docker cannot start a process and the engine cannot write its own files: the client is told the
 * server has no free disk space, never runc's text with its host temp path, and never a 500.
 */
class HostDiskFullHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const RUNC_OUT_OF_SPACE = 'OCI runtime exec failed: write /tmp/runc-process1746112012: no space left on device: unknown';

    private const NO_FREE_SPACE = 'The server has no free disk space. Free disk space on the server and try again.';

    private ScriptedBroker $broker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->broker = new ScriptedBroker;
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->answer('compose.serviceContainers', json_encode(['Labels' => 'com.panelalpha.webserver=nginx-proxy']));
        $main = $this->makeMainDomain($this->makeUser('fullwp', ['template' => 'wordpress', 'UID' => 1001, 'GID' => 1001], 'fullwp.test'), 'fullwp.test');
        $main->setDetails(['php_version' => '8.3']);
        $main->save();
        $this->broker->answer('account-container.exec', '', 126, self::RUNC_OUT_OF_SPACE);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->uninstall();
        parent::tearDown();
    }

    public function test_the_plugin_list_on_a_full_host_disk_says_the_server_has_no_free_space(): void
    {
        $response = $this->getJson('/api/projects/fullwp/wp/plugins');

        $response->assertStatus(507)->assertExactJson(['message' => self::NO_FREE_SPACE]);
        $this->assertStringNotContainsString('/tmp/runc', (string) $response->getContent());
    }

    public function test_the_core_status_on_a_full_host_disk_says_the_server_has_no_free_space(): void
    {
        $response = $this->getJson('/api/projects/fullwp/wp/core?skip_plugins=1');

        $response->assertStatus(507)->assertExactJson(['message' => self::NO_FREE_SPACE]);
        $this->assertStringNotContainsString('OCI runtime', (string) $response->getContent());
    }

    public function test_an_engine_write_that_runs_out_of_host_disk_is_not_a_500(): void
    {
        $failure = new \RuntimeException('file_put_contents(/var/www/html/storage/framework/cache/data/ab/cd/x): Failed to open stream: write of 412 bytes failed with errno=28 No space left on device');

        $response = app(ExceptionHandler::class)->render(Request::create('/api/projects/fullwp/wp/core', 'GET', server: ['HTTP_ACCEPT' => 'application/json']), $failure);

        $this->assertSame(507, $response->getStatusCode());
        $this->assertSame(['message' => self::NO_FREE_SPACE], json_decode((string) $response->getContent(), true));
    }

    public function test_an_ordinary_failure_is_still_a_500(): void
    {
        $response = app(ExceptionHandler::class)->render(Request::create('/api/projects/fullwp/wp/core', 'GET', server: ['HTTP_ACCEPT' => 'application/json']), new \RuntimeException('Something else broke'));

        $this->assertSame(500, $response->getStatusCode());
    }
}
