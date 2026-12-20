<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\System;
use App\System\Project\FileManager;
use App\System\Services\Webserver;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/**
 * A WordPress route the project's disk or inode limit stops answers the file manager's `disk_quota_exceeded` on its
 * own field, not mysqldump's errno, sed's or WP-CLI's words, on the REST route and so on the MCP tool built on it.
 */
class WordPressDiskLimitHttpTest extends TestCase
{
    use InMemoryDatabase;

    private ScriptedBroker $broker;

    private static string $wpCliError = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->broker = new ScriptedBroker;
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->answer('compose.serviceContainers', json_encode(['Labels' => 'com.panelalpha.webserver=nginx-proxy']));
        $main = $this->makeMainDomain($this->makeUser('shop', ['template' => 'wordpress', 'UID' => 1001, 'GID' => 1001], 'shop.test'), 'shop.test');
        $main->setDetails(['php_version' => '8.3']);
        $main->save();

        $this->app->instance(System::class, new class extends System
        {
            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                if (is_array($cmd) && in_array('/opt/wp-cli.phar', $cmd, true)) {
                    return FakeProcess::of(1, '', WordPressDiskLimitHttpTest::wpCliError());
                }

                return parent::runProcess($cmd, $env, $timeout);
            }
        });
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->uninstall();
        parent::tearDown();
    }

    public static function wpCliError(): string
    {
        return self::$wpCliError;
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, string, string}> */
    public static function routes(): iterable
    {
        yield 'database export' => ['POST', '/wp/database/export', ['file' => 'shop.test/export.sql'], 'database', "mysqldump: Got errno 122 on write\n"];
        yield 'database import whose DEFINER clauses cannot be copied out' => [
            'POST', '/wp/database/import', ['file' => 'shop.test/dump.sql'], 'database',
            "Error: Could not remove the DEFINER clauses from /home/shop/shop.test/dump.sql, so it was not imported: sed: couldn't write 201035 items to stdout: Disk quota exceeded\n",
        ];
        yield 'theme install' => ['POST', '/wp/themes/install', ['slug' => 'twentytwenty'], 'theme', "Warning: mkdir(): Disk quota exceeded\nError: No themes installed.\n"];
    }

    /** @param  array<string, mixed>  $body */
    #[DataProvider('routes')]
    public function test_the_limit_is_answered_as_disk_quota_exceeded_on_the_routes_field(string $method, string $uri, array $body, string $field, string $output): void
    {
        self::$wpCliError = $output;

        $response = $this->json($method, '/api/projects/shop'.$uri, $body);

        $response->assertStatus(422);
        $this->assertSame(FileManager::QUOTA_EXCEEDED, $response->json('problems.0.code'));
        $this->assertSame($field, $response->json('problems.0.field'));
        $content = (string) $response->getContent();
        foreach (['errno', 'sed:', 'mkdir()', 'Disk quota exceeded'] as $raw) {
            $this->assertStringNotContainsString($raw, $content);
        }
    }

    public function test_a_failure_that_is_not_the_limit_keeps_its_own_words(): void
    {
        self::$wpCliError = "mysqldump: Got error: 1045: Access denied for user 'shop_wp'@'%'\n";

        $response = $this->json('POST', '/api/projects/shop/wp/database/export', ['file' => 'shop.test/export.sql']);

        $response->assertStatus(422);
        $this->assertStringContainsString('Access denied for user', (string) $response->getContent());
        $this->assertNotSame(FileManager::QUOTA_EXCEEDED, $response->json('problems.0.code'));
    }
}
