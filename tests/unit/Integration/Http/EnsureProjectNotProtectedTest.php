<?php

namespace Tests\Integration\Http;

use App\Auth\TokenAbilities;
use App\Http\Middleware\EnsureProjectNotProtected;
use App\Lib\Deploy\Platform\Strategies;
use App\Lib\Project\ApiAccess;
use App\Models\Admin;
use App\Models\Domain;
use App\Models\PersonalAccessToken;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A protected project refuses every delete, stop and redeploy that arrives with
 * a token, in front of the controller, so nothing runs and nothing is queued.
 */
class EnsureProjectNotProtectedTest extends TestCase
{
    use InMemoryDatabase;

    private const DOMAIN_URI = 'api/projects/{username}/domains/{domain}';

    private bool $nextCalled = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);

        $this->makeUser('alice', ['template' => 'dind', 'protected' => 'on']);
        $this->makeUser('bob', ['template' => 'dind']);
        $this->makeMainDomain(User::findByUsername('alice'), 'alice.example.test');
        $this->addonDomain(User::findByUsername('alice'), 'addon.alice.example.test');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, string>, 3: array<string, string>}>
     */
    public static function refusedOperations(): array
    {
        return [
            'delete the project' => ['DELETE', 'api/projects/{username}', ['username' => 'alice'], []],
            'change the main domain' => ['PUT', 'api/projects/{username}', ['username' => 'alice'], ['domain' => 'new.example.test']],
            'suspend' => ['PUT', 'api/projects/{username}/suspend', ['username' => 'alice'], []],
            'rebuild' => ['POST', 'api/projects/{username}/rebuild', ['username' => 'alice'], []],
            'deploy an archive' => ['POST', 'api/projects/{username}/deploy-archive', ['username' => 'alice'], []],
            'attach a source' => ['POST', 'api/projects/{username}/source', ['username' => 'alice'], []],
            'git pull' => ['POST', 'api/projects/{username}/git/pull', ['username' => 'alice'], []],
            'change branch' => ['PUT', 'api/projects/{username}/git/change-branch', ['username' => 'alice'], []],
            'git revert' => ['POST', 'api/projects/{username}/git/revert', ['username' => 'alice'], []],
            'git push, which an existing deploy hook brings back' => ['POST', 'api/projects/{username}/git/push', ['username' => 'alice'], []],
            'env vars, apply defaults to recreate' => ['PUT', 'api/projects/{username}/env-vars', ['username' => 'alice'], []],
            'env vars, apply recreate' => ['PUT', 'api/projects/{username}/env-vars', ['username' => 'alice'], ['apply' => 'recreate']],
            'stop the containers' => ['POST', 'api/projects/{username}/containers/action', ['username' => 'alice'], ['action' => 'stop']],
            'bring the containers down' => ['POST', 'api/projects/{username}/containers/action', ['username' => 'alice'], ['action' => 'down']],
            'restart the containers' => ['POST', 'api/projects/{username}/containers/action', ['username' => 'alice'], ['action' => 'restart']],
            'pull new images' => ['POST', 'api/projects/{username}/containers/action', ['username' => 'alice'], ['action' => 'pull']],
            'stop a service' => ['POST', 'api/projects/{username}/containers/{service}/action', ['username' => 'alice', 'service' => 'web'], ['action' => 'stop']],
            'restart a service' => ['POST', 'api/projects/{username}/containers/{service}/action', ['username' => 'alice', 'service' => 'web'], ['action' => 'restart']],
            'delete the main domain' => ['DELETE', 'api/projects/{username}/domains/{domain}', ['username' => 'alice', 'domain' => 'alice.example.test'], []],
            'make an addon domain the main one' => ['PUT', 'api/projects/{username}/domains/{domain}', ['username' => 'alice', 'domain' => 'addon.alice.example.test'], ['main' => '1']],
            'change the main domain\'s HTTPS port' => ['PUT', 'api/projects/{username}/domains/{domain}', ['username' => 'alice', 'domain' => 'alice.example.test'], ['https_port' => '8443']],
            'make a deploy hook' => ['POST', 'api/projects/{username}/git/deploy-hook', ['username' => 'alice'], []],
            'rotate the deploy hook secret' => ['POST', 'api/projects/{username}/git/deploy-hook/rotate', ['username' => 'alice'], []],
            'change the main domain\'s HTTPS port, spelled with a trailing dot' => ['PUT', 'api/projects/{username}/domains/{domain}', ['username' => 'alice', 'domain' => 'alice.example.test.'], ['https_port' => '8443']],
            'change the main domain\'s HTTPS ports while sending main' => ['PUT', 'api/projects/{username}/domains/{domain}', ['username' => 'alice', 'domain' => 'alice.example.test'], ['main' => '1', 'https_ports' => ['443', '8443'], 'https_port' => '8443']],
            'delete the main domain, spelled with a trailing dot' => ['DELETE', 'api/projects/{username}/domains/{domain}', ['username' => 'alice', 'domain' => 'ALICE.example.test.'], []],
            'delete the deploy hook' => ['DELETE', 'api/projects/{username}/git/deploy-hook', ['username' => 'alice'], []],
            'connect another repository or branch' => ['POST', 'api/projects/{username}/git/connect', ['username' => 'alice'], ['repo_url' => 'https://example.test/x.git', 'branch' => 'other']],
            'disconnect the repository' => ['POST', 'api/projects/{username}/git/disconnect', ['username' => 'alice'], []],
            'change the git credentials' => ['PUT', 'api/projects/{username}/git/update-credentials', ['username' => 'alice'], ['token' => '']],
            'make a deploy key' => ['POST', 'api/projects/{username}/git/deploy-key', ['username' => 'alice'], []],
            'delete the deploy key' => ['DELETE', 'api/projects/{username}/git/deploy-key', ['username' => 'alice'], []],
            'restore a backup' => ['POST', 'api/projects/{username}/backups/{id}/restore', ['username' => 'alice', 'id' => '7'], ['confirm' => 'true']],
            'push onto a protected target' => ['POST', 'api/projects/{username}/push', ['username' => 'bob'], ['target' => 'alice']],
        ];
    }

    /**
     * @param array<string, string> $params
     * @param array<string, string> $body
     */
    #[DataProvider('refusedOperations')]
    public function test_a_token_is_refused_a_refused_operation_on_a_protected_project(
        string $method,
        string $uri,
        array $params,
        array $body
    ): void {
        $response = $this->dispatched($method, $uri, $params, $body);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(EnsureProjectNotProtected::CODE, $response->getData(true)['code']);
        $this->assertStringContainsString('alice', $response->getData(true)['message']);
        $this->assertFalse($this->nextCalled, 'the middleware let the request through');
    }

    /** The username column is case-insensitive: another spelling names the same project and its main domain. */
    public function test_the_main_domain_is_refused_under_another_spelling_of_the_project(): void
    {
        $response = $this->dispatched('DELETE', 'api/projects/{username}/domains/{domain}', ['username' => 'ALICE', 'domain' => 'alice.example.test']);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertFalse($this->nextCalled, 'the middleware let the request through');
    }

    public function test_a_tool_call_is_refused_too(): void
    {
        $request = $this->request('DELETE', 'api/projects/{username}', ['username' => 'alice']);
        $request->attributes->set(\App\Mcp\Tools\Api\ApiTool::VIA_ATTRIBUTE, true);

        $response = (new EnsureProjectNotProtected())->handle($request, fn (): Response => new Response('ok', 200));

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(EnsureProjectNotProtected::CODE, $response->getData(true)['code']);
    }

    public function test_a_caller_without_a_token_passes(): void
    {
        $this->assertSame(200, $this->statusOf($this->request('DELETE', 'api/projects/{username}', ['username' => 'alice'], [], false)));
    }

    public function test_another_project_is_unaffected(): void
    {
        $this->assertSame(200, $this->statusOf($this->request('DELETE', 'api/projects/{username}', ['username' => 'bob'])));
    }

    public function test_a_read_on_a_protected_project_passes(): void
    {
        $this->assertSame(200, $this->statusOf($this->request('GET', 'api/projects/{username}', ['username' => 'alice'])));
    }

    public function test_a_container_up_is_allowed(): void
    {
        $this->assertSame(200, $this->statusOf($this->request(
            'POST',
            'api/projects/{username}/containers/action',
            ['username' => 'alice'],
            ['action' => 'up']
        )));
    }

    public function test_a_container_up_on_a_compose_project_is_refused(): void
    {
        $this->makeUser('carol', [
            'template' => 'dind',
            'protected' => 'on',
            'deploy_strategy' => Strategies::COMPOSE,
        ]);

        $response = $this->dispatched(
            'POST',
            'api/projects/{username}/containers/action',
            ['username' => 'carol'],
            ['action' => 'up']
        );

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(EnsureProjectNotProtected::CODE, $response->getData(true)['code']);
        $this->assertFalse($this->nextCalled, 'the middleware let the request through');
    }

    public function test_a_container_up_on_a_recipe_project_is_allowed(): void
    {
        $this->makeUser('dave', [
            'template' => 'dind',
            'protected' => 'on',
            'deploy_strategy' => Strategies::LARAVEL,
        ]);

        $this->assertSame(200, $this->statusOf($this->request(
            'POST',
            'api/projects/{username}/containers/action',
            ['username' => 'dave'],
            ['action' => 'up']
        )));
    }

    public function test_a_container_up_on_an_unprotected_compose_project_is_allowed(): void
    {
        $this->makeUser('erin', ['template' => 'dind', 'deploy_strategy' => Strategies::COMPOSE]);

        $this->assertSame(200, $this->statusOf($this->request(
            'POST',
            'api/projects/{username}/containers/action',
            ['username' => 'erin'],
            ['action' => 'up']
        )));
    }

    public function test_a_service_start_is_allowed(): void
    {
        $this->assertSame(200, $this->statusOf($this->request(
            'POST',
            'api/projects/{username}/containers/{service}/action',
            ['username' => 'alice', 'service' => 'web'],
            ['action' => 'start']
        )));
    }

    public function test_env_vars_with_apply_none_are_allowed(): void
    {
        $this->assertSame(200, $this->statusOf($this->request(
            'PUT',
            'api/projects/{username}/env-vars',
            ['username' => 'alice'],
            ['apply' => 'none']
        )));
    }

    public function test_a_project_update_without_a_domain_is_allowed(): void
    {
        $this->assertSame(200, $this->statusOf($this->request(
            'PUT',
            'api/projects/{username}',
            ['username' => 'alice'],
            ['email' => 'alice@example.test']
        )));
    }

    public function test_deleting_another_domain_is_allowed(): void
    {
        $this->assertSame(200, $this->statusOf($this->request(
            'DELETE',
            'api/projects/{username}/domains/{domain}',
            ['username' => 'alice', 'domain' => 'addon.alice.example.test']
        )));
    }

    public function test_an_addon_domain_port_change_is_allowed(): void
    {
        $this->assertSame(200, $this->statusOf($this->request(
            'PUT',
            'api/projects/{username}/domains/{domain}',
            ['username' => 'alice', 'domain' => 'addon.alice.example.test'],
            ['https_port' => '8443']
        )));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function mainDomainSentBackAsItIs(): array
    {
        return [
            'main again' => [['main' => true]],
            'the HTTPS port it has' => [['https_port' => 443]],
            'the HTTPS ports it has' => [['https_ports' => [443], 'https_port' => 443]],
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('mainDomainSentBackAsItIs')]
    public function test_the_main_domain_sent_back_as_it_is_is_allowed(array $body): void
    {
        $this->assertSame(200, $this->statusOf($this->request(
            'PUT',
            'api/projects/{username}/domains/{domain}',
            ['username' => 'alice', 'domain' => 'alice.example.test'],
            $body
        )));
    }

    public function test_more_https_ports_on_the_main_domain_are_refused(): void
    {
        $this->assertSame(409, $this->statusOf($this->request(
            'PUT',
            'api/projects/{username}/domains/{domain}',
            ['username' => 'alice', 'domain' => 'alice.example.test'],
            ['https_ports' => [443, 8443]]
        )));
    }

    public function test_a_push_onto_an_unprotected_target_is_allowed(): void
    {
        $this->assertSame(200, $this->statusOf($this->request(
            'POST',
            'api/projects/{username}/push',
            ['username' => 'alice'],
            ['target' => 'bob']
        )));
    }

    /**
     * @param array<string, string> $params
     * @param array<string, string> $body
     */
    private function dispatched(string $method, string $uri, array $params = [], array $body = []): JsonResponse|Response
    {
        return (new EnsureProjectNotProtected())->handle(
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
    private function statusOf(Request $request): int
    {
        return (new EnsureProjectNotProtected())->handle($request, fn (): Response => new Response('ok', 200))->getStatusCode();
    }

    /**
     * @param array<string, string> $params
     * @param array<string, string> $body
     */
    private function request(
        string $method,
        string $uri,
        array $params = [],
        array $body = [],
        bool $withToken = true
    ): Request {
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

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public static function moves(): array
    {
        return [
            'another domain made the main one' => ['addon.panel.example.test', ['main' => true]],
            'another domain made the main one, on a port' => ['addon.panel.example.test', ['main' => true, 'https_ports' => [8443], 'https_port' => 8443]],
            'the main domain on another port' => ['panel.example.test', ['https_ports' => [8443], 'https_port' => 8443]],
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('moves')]
    public function test_a_system_project_moves_its_own_address_with_its_own_token(string $domain, array $body): void
    {
        $this->projectWithToken('panel', ['system' => 'on'], 41);

        $this->assertSame(200, $this->statusAs(41, 'PUT', self::DOMAIN_URI, ['username' => 'panel', 'domain' => $domain], $body));
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('moves')]
    public function test_no_other_token_moves_a_system_projects_address(string $domain, array $body): void
    {
        $this->projectWithToken('panel', ['system' => 'on'], 41);
        $params = ['username' => 'panel', 'domain' => $domain];

        $this->assertSame(409, $this->statusAs(42, 'PUT', self::DOMAIN_URI, $params, $body));
        $this->assertSame(409, $this->dispatched('PUT', self::DOMAIN_URI, $params, $body)->getStatusCode());
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('moves')]
    public function test_a_protected_project_that_is_no_system_project_is_refused_its_own_token(string $domain, array $body): void
    {
        $this->projectWithToken('panel', ['protected' => 'on'], 41);

        $this->assertSame(409, $this->statusAs(41, 'PUT', self::DOMAIN_URI, ['username' => 'panel', 'domain' => $domain], $body));
    }

    public function test_a_system_projects_own_token_moves_no_other_protected_project_and_gets_no_other_operation(): void
    {
        $this->projectWithToken('panel', ['system' => 'on'], 41);

        $this->assertSame(409, $this->statusAs(41, 'PUT', self::DOMAIN_URI, ['username' => 'alice', 'domain' => 'addon.alice.example.test'], ['main' => true]));
        $this->assertSame(409, $this->statusAs(41, 'DELETE', self::DOMAIN_URI, ['username' => 'panel', 'domain' => 'panel.example.test'], []));
        $this->assertSame(409, $this->statusAs(41, 'PUT', 'api/projects/{username}', ['username' => 'panel'], ['domain' => 'new.example.test']));
        $this->assertSame(409, $this->statusAs(41, 'POST', 'api/projects/{username}/rebuild', ['username' => 'panel'], []));
        $this->assertSame(200, $this->statusAs(41, 'DELETE', self::DOMAIN_URI, ['username' => 'panel', 'domain' => 'addon.panel.example.test'], []));
    }

    /** @param array<string, string> $details */
    private function projectWithToken(string $username, array $details, int $tokenId): void
    {
        $user = $this->makeUser($username, ['template' => 'dind'] + $details);
        $this->makeMainDomain($user, "{$username}.example.test");
        $this->addonDomain($user, "addon.{$username}.example.test");
        Setting::set(ApiAccess::SETTING, (string) json_encode([['project' => $username, 'token_id' => $tokenId, 'scope' => 'all']]));
    }

    /**
     * @param array<string, string> $params
     * @param array<string, mixed> $body
     */
    private function statusAs(int $tokenId, string $method, string $uri, array $params, array $body): int
    {
        $admin = $this->adminWithToken();
        $token = $admin->currentAccessToken();
        $this->assertInstanceOf(PersonalAccessToken::class, $token);
        $token->id = $tokenId;
        $request = $this->request($method, $uri, $params, $body);
        $request->setUserResolver(fn (): Admin => $admin);

        return $this->statusOf($request);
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

    private function addonDomain(User $user, string $domain): void
    {
        Domain::make([
            'user_id' => $user->id,
            'domain' => $domain,
            'type' => 'addon',
            'details' => [],
        ])->save();
    }
}
