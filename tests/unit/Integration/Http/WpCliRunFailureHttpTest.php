<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\System;
use App\System\Services\Webserver;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/**
 * A WP-CLI run the system refuses to start answers on the request's field with what happened, and never with the
 * engine's command line (the root broker, the account's uid:gid, its memory limit), on the named routes and on
 * wp/command alike.
 */
class WpCliRunFailureHttpTest extends TestCase
{
    use InMemoryDatabase;

    private ScriptedBroker $broker;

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
                    throw new ProcessStartFailedException(new Process($cmd), 'posix_spawn() failed: Argument list too long');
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

    /** @return array<string, array{string, string, array<string, mixed>, string}> */
    public static function routes(): array
    {
        return [
            'option' => ['PUT', '/wp/options/blogname', ['value' => 'Shop'], 'option'],
            'application password' => ['POST', '/wp/users/admin/application-passwords', ['name' => 'ci'], 'application_password'],
            'command' => ['POST', '/wp/command', ['args' => ['option', 'get', 'blogname']], 'args'],
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('routes')]
    public function test_a_refused_start_answers_without_the_engines_command_line(string $method, string $uri, array $body, string $field): void
    {
        $response = $this->json($method, '/api/projects/shop'.$uri, $body);

        $response->assertStatus(422);
        $body = (string) $response->getContent();
        foreach (['pa-root', 'account-container.exec', '/opt/wp-cli.phar', '1001:1001', 'memory_limit'] as $internal) {
            $this->assertStringNotContainsString($internal, $body);
        }
        $this->assertStringContainsString('WP-CLI could not be started', implode(' ', (array) $response->json('errors.'.$field)));
    }
}
