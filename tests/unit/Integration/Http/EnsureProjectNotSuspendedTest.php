<?php

namespace Tests\Integration\Http;

use App\Auth\TokenAbilities;
use App\Http\Kernel;
use App\Http\Middleware\EnsureProjectNotSuspended;
use App\Mcp\Tools\Api\ApiTool;
use App\Models\Admin;
use App\Models\Domain;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A suspended project takes no writes from a token (files, cron, MySQL, FTP accounts, MCP file_write), refused in
 * front of the controller, so nothing runs.
 */
class EnsureProjectNotSuspendedTest extends TestCase
{
    use InMemoryDatabase;

    private bool $nextCalled = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);

        $alice = $this->makeUser('alice');
        $alice->status = 'suspended';
        $alice->save();
        $this->makeMainDomain($alice, 'alice.example.test');
        Domain::query()->create([
            'user_id' => $alice->id,
            'domain' => 'shop.alice.test',
            'type' => 'addon',
            'details' => ['document_root' => '/shop.alice.test/public_html', 'aliases' => ['www.shop.alice.test']],
        ]);
        $bob = $this->makeUser('bob');
        $this->makeMainDomain($bob, 'bob.example.test');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, string>, 3: array<string, string>}>
     */
    public static function refusedOperations(): array
    {
        return [
            'upload a file' => ['POST', 'api/projects/{username}/files/upload', ['username' => 'alice'], []],
            'write a file' => ['PUT', 'api/projects/{username}/files/put-contents', ['username' => 'alice'], ['path' => 'a.php']],
            'chmod' => ['PUT', 'api/projects/{username}/files/chmod', ['username' => 'alice'], ['mode' => '0777']],
            'delete a file' => ['DELETE', 'api/projects/{username}/files/remove', ['username' => 'alice'], []],
            'add a cron job' => ['POST', 'api/projects/{username}/cron-jobs', ['username' => 'alice'], []],
            'change a cron job' => ['PUT', 'api/projects/{username}/cron-jobs/{hash}', ['username' => 'alice', 'hash' => 'abc'], []],
            'create a database' => ['POST', 'api/projects/{username}/mysql/databases', ['username' => 'alice'], []],
            'create a database user' => ['POST', 'api/projects/{username}/mysql/users', ['username' => 'alice'], []],
            'add an FTP account' => ['POST', 'api/projects/{username}/ftp-accounts', ['username' => 'alice'], []],
            'add an SFTP account' => ['POST', 'api/projects/{username}/sftp-accounts', ['username' => 'alice'], []],
            'add a domain' => ['POST', 'api/projects/{username}/domains', ['username' => 'alice'], []],
            'rebuild' => ['POST', 'api/projects/{username}/rebuild', ['username' => 'alice'], []],
            'git pull' => ['POST', 'api/projects/{username}/git/pull', ['username' => 'alice'], []],
            'env vars' => ['PUT', 'api/projects/{username}/env-vars', ['username' => 'alice'], ['apply' => 'none']],
            'restore a backup' => ['POST', 'api/projects/{username}/backups/{id}/restore', ['username' => 'alice', 'id' => '7'], []],
            'start the containers' => ['POST', 'api/projects/{username}/containers/action', ['username' => 'alice'], ['action' => 'up']],
            'restart a service' => ['POST', 'api/projects/{username}/containers/{service}/action', ['username' => 'alice', 'service' => 'web'], ['action' => 'restart']],
            'run an ssh command' => ['POST', 'api/projects/{username}/ssh/command', ['username' => 'alice'], []],
            'install a plugin' => ['POST', 'api/projects/{username}/wp/plugins/install', ['username' => 'alice'], []],
            'push onto it' => ['POST', 'api/projects/{username}/push', ['username' => 'bob'], ['target' => 'alice']],
            'through the users alias' => ['POST', 'api/users/{username}/cron-jobs', ['username' => 'alice'], []],
            'change the PHP version of its domain' => ['PUT', 'api/domains/{domain}/php-version', ['domain' => 'alice.example.test'], ['version' => '8.3']],
            'change the PHP settings of its addon' => ['PUT', 'api/domains/{domain}/php-directives', ['domain' => 'shop.alice.test'], []],
            'name its domain in another case' => ['PUT', 'api/domains/{domain}/php-version', ['domain' => 'Alice.Example.Test'], ['version' => '8.3']],
        ];
    }

    /**
     * @param array<string, string> $params
     * @param array<string, string> $body
     */
    #[DataProvider('refusedOperations')]
    public function test_a_token_may_not_change_a_suspended_project(string $method, string $uri, array $params, array $body): void
    {
        $response = $this->dispatched($method, $uri, $params, $body);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(EnsureProjectNotSuspended::CODE, $response->getData(true)['code']);
        $this->assertStringContainsString('alice', $response->getData(true)['message']);
        $this->assertFalse($this->nextCalled, 'the middleware let the request through');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, string>, 3: array<string, string>}>
     */
    public static function allowedOperations(): array
    {
        return [
            'unsuspend' => ['PUT', 'api/projects/{username}/unsuspend', ['username' => 'alice'], []],
            'suspend again' => ['PUT', 'api/projects/{username}/suspend', ['username' => 'alice'], []],
            'turn its file logins off' => ['PUT', 'api/projects/{username}/file-logins/disable', ['username' => 'alice'], []],
            'turn its file logins on' => ['PUT', 'api/projects/{username}/file-logins/enable', ['username' => 'alice'], []],
            'delete it' => ['DELETE', 'api/projects/{username}', ['username' => 'alice'], []],
            'change its limits' => ['PUT', 'api/projects/{username}', ['username' => 'alice'], ['limits' => '1']],
            'change a setting' => ['PUT', 'api/projects/{username}/settings/{key}', ['username' => 'alice', 'key' => 'protected'], []],
            'back it up' => ['POST', 'api/projects/{username}/backups', ['username' => 'alice'], []],
            'delete a backup' => ['DELETE', 'api/projects/{username}/backups/{id}', ['username' => 'alice', 'id' => '7'], []],
            'write a template' => ['POST', 'api/projects/{username}/templates', ['username' => 'alice'], []],
            'clone it' => ['POST', 'api/projects/{username}/clone', ['username' => 'alice'], ['new_username' => 'carol']],
            'push onto another project' => ['POST', 'api/projects/{username}/push', ['username' => 'bob'], ['target' => 'dave']],
            'cancel its deploy' => ['POST', 'api/projects/{username}/deploy-cancel', ['username' => 'alice'], []],
            'stop the containers' => ['POST', 'api/projects/{username}/containers/action', ['username' => 'alice'], ['action' => 'stop']],
            'stop a service' => ['POST', 'api/projects/{username}/containers/{service}/action', ['username' => 'alice', 'service' => 'web'], ['action' => 'stop']],
            'end its SFTP sessions' => ['POST', 'api/projects/{username}/sftp-accounts/kill-sessions', ['username' => 'alice'], []],
            'read its files' => ['GET', 'api/projects/{username}/files/list', ['username' => 'alice'], []],
            'read its cron jobs' => ['GET', 'api/projects/{username}/cron-jobs', ['username' => 'alice'], []],
            'write to another project' => ['POST', 'api/projects/{username}/cron-jobs', ['username' => 'bob'], []],
            'write an ACME challenge for its domain, which renews its certificate' => ['POST', 'api/domains/{domain}/http-acme-challenges', ['domain' => 'alice.example.test'], ['token' => 't', 'content' => 'c']],
            'remove an ACME challenge of its domain' => ['DELETE', 'api/domains/{domain}/http-acme-challenges/{token}', ['domain' => 'alice.example.test', 'token' => 't'], []],
            'read the PHP version of its domain' => ['GET', 'api/domains/{domain}/php-version', ['domain' => 'alice.example.test'], []],
            'change the PHP version of another project\'s domain' => ['PUT', 'api/domains/{domain}/php-version', ['domain' => 'bob.example.test'], ['version' => '8.3']],
            'change the PHP version of a domain no project has' => ['PUT', 'api/domains/{domain}/php-version', ['domain' => 'nobody.example.test'], ['version' => '8.3']],
        ];
    }

    /**
     * @param array<string, string> $params
     * @param array<string, string> $body
     */
    #[DataProvider('allowedOperations')]
    public function test_the_operator_s_own_actions_and_reads_pass(string $method, string $uri, array $params, array $body): void
    {
        $this->assertSame(200, $this->dispatched($method, $uri, $params, $body)->getStatusCode());
        $this->assertTrue($this->nextCalled);
    }

    public function test_a_tool_call_is_refused_too(): void
    {
        $request = $this->request('PUT', 'api/projects/{username}/files/put-contents', ['username' => 'alice']);
        $request->attributes->set(ApiTool::VIA_ATTRIBUTE, true);

        $response = (new EnsureProjectNotSuspended())->handle($request, fn (): Response => new Response('ok', 200));

        $this->assertSame(409, $response->getStatusCode());
    }

    public function test_another_spelling_of_the_project_is_refused(): void
    {
        $this->assertSame(409, $this->dispatched('POST', 'api/projects/{username}/cron-jobs', ['username' => 'ALICE'])->getStatusCode());
    }

    public function test_a_caller_without_a_token_passes(): void
    {
        $response = (new EnsureProjectNotSuspended())->handle(
            $this->request('POST', 'api/projects/{username}/cron-jobs', ['username' => 'alice'], [], false),
            fn (): Response => new Response('ok', 200)
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_an_unsuspended_project_takes_writes_again(): void
    {
        $alice = User::findByUsername('alice');
        $alice->status = 'active';
        $alice->save();

        $this->assertSame(200, $this->dispatched('POST', 'api/projects/{username}/cron-jobs', ['username' => 'alice'])->getStatusCode());
    }

    public function test_the_api_group_runs_it(): void
    {
        $groups = (new \ReflectionClass(Kernel::class))->getProperty('middlewareGroups');
        $groups->setAccessible(true);

        $this->assertContains(EnsureProjectNotSuspended::class, $groups->getValue(app(Kernel::class))['api']);
    }

    /**
     * @param array<string, string> $params
     * @param array<string, string> $body
     */
    private function dispatched(string $method, string $uri, array $params = [], array $body = []): JsonResponse|Response
    {
        return (new EnsureProjectNotSuspended())->handle(
            $this->request($method, $uri, $params, $body),
            function (): Response {
                $this->nextCalled = true;

                return new Response('ok', 200);
            }
        );
    }

    /**
     * @param array<string, string> $params
     * @param array<string, string> $body
     */
    private function request(string $method, string $uri, array $params = [], array $body = [], bool $withToken = true): Request
    {
        $request = Request::create('/' . self::pathOf($uri, $params), $method);
        $request->merge($body);
        $request->setUserResolver(fn () => $withToken ? $this->adminWithToken() : new class extends \Illuminate\Foundation\Auth\User {
        });

        $request->setRouteResolver(function () use ($method, $uri, $request): Route {
            $matched = new Route([$method], $uri, []);
            $matched->bind($request);

            return $matched;
        });

        return $request;
    }

    private function adminWithToken(): Admin
    {
        $admin = new Admin(['name' => 'root']);
        $admin->withAccessToken(new PersonalAccessToken([
            'name' => 'test',
            'abilities' => TokenAbilities::build(api: true, mcp: true),
        ]));

        return $admin;
    }

    /** @param array<string, string> $params */
    private static function pathOf(string $uri, array $params): string
    {
        foreach ($params as $name => $value) {
            $uri = str_replace('{' . $name . '}', $value, $uri);
        }

        return $uri;
    }
}
