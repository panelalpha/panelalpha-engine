<?php

namespace Tests\Integration\Http;

use App\Auth\TokenAbilities;
use App\Http\Middleware\EnsureTokenMayUseApi;
use App\Models\Admin;
use App\Models\PersonalAccessToken;
use App\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * The project half of the token boundary: a token scoped to some projects may
 * only reach those, where the request names a project by username, domain or
 * task. The username and global cases are in EnsureTokenMayUseApiTest; these
 * three need the database to resolve a domain or a task to its project.
 */
class EnsureTokenProjectScopeTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_a_scoped_token_may_set_the_php_version_of_its_own_domain(): void
    {
        $this->makeMainDomain($this->makeUser('alice'), 'alice.example.test');

        $this->assertSame(200, $this->through(
            TokenAbilities::build(api: true, mcp: false, projects: ['alice']),
            'api/domains/{domain}/php-version',
            ['domain' => 'alice.example.test'],
        ));
    }

    public function test_a_scoped_token_is_refused_another_projects_domain(): void
    {
        $this->makeUser('alice');
        $this->makeMainDomain($this->makeUser('bob'), 'bob.example.test');

        $this->assertSame(403, $this->through(
            TokenAbilities::build(api: true, mcp: false, projects: ['alice']),
            'api/domains/{domain}/php-version',
            ['domain' => 'bob.example.test'],
        ));
    }

    /** The controllers find a domain by alias too; the scope check found main names only and refused the project's own alias. */
    public function test_a_scoped_token_may_use_an_alias_of_its_own_domain(): void
    {
        $main = $this->makeMainDomain($this->makeUser('alice'), 'alice.example.test');
        $main->setDetails(['aliases' => ['al.example.test']]);
        $main->save();
        $this->makeMainDomain($this->makeUser('bob'), 'bob.example.test');
        $abilities = TokenAbilities::build(api: true, mcp: false, projects: ['alice']);

        $this->assertSame(200, $this->through($abilities, 'api/domains/{domain}', ['domain' => 'al.example.test']));
        $this->assertSame(200, $this->through($abilities, 'api/domains/{domain}/http-acme-challenges', ['domain' => 'al.example.test']));
        $this->assertSame(403, $this->through(TokenAbilities::build(api: true, mcp: false, projects: ['bob']), 'api/domains/{domain}', ['domain' => 'al.example.test']));
    }

    public function test_a_scoped_token_is_refused_a_domain_no_project_owns(): void
    {
        $this->makeUser('alice');

        $this->assertSame(403, $this->through(
            TokenAbilities::build(api: true, mcp: false, projects: ['alice']),
            'api/domains/{domain}',
            ['domain' => 'nobody.example.test'],
        ));
    }

    public function test_a_scoped_token_may_read_its_own_task(): void
    {
        $task = $this->task('alice');

        $this->assertSame(200, $this->through(
            TokenAbilities::build(api: true, mcp: false, projects: ['alice']),
            'api/tasks/{id}',
            ['id' => (string) $task->id],
        ));
    }

    public function test_a_scoped_token_is_refused_another_projects_task(): void
    {
        $task = $this->task('bob');

        $this->assertSame(403, $this->through(
            TokenAbilities::build(api: true, mcp: false, projects: ['alice']),
            'api/tasks/{id}/cancel',
            ['id' => (string) $task->id],
        ));
    }

    public function test_a_scoped_token_is_refused_an_engine_task(): void
    {
        $task = $this->task(null);

        $this->assertSame(403, $this->through(
            TokenAbilities::build(api: true, mcp: false, projects: ['alice']),
            'api/tasks/{id}',
            ['id' => (string) $task->id],
        ));
    }

    /** A project name resolves in any letter case (users.username is NOCASE), so the scope check compares the same way. */
    public function test_a_scoped_token_reaches_its_own_project_spelled_in_another_case(): void
    {
        $this->makeUser('alice');
        $this->makeMainDomain($this->makeUser('bob'), 'bob.example.test');
        $abilities = TokenAbilities::build(api: true, mcp: false, projects: ['alice']);

        $this->assertSame(200, $this->through($abilities, 'api/projects/{username}', ['username' => 'ALICE']));
        $this->assertSame(200, $this->through($abilities, 'api/projects/{username}/domains', ['username' => 'Alice']));
        $this->assertSame(200, $this->through($abilities, 'api/tasks/{id}', ['id' => (string) $this->task('ALICE')->id]));
        $this->assertSame(403, $this->through($abilities, 'api/projects/{username}', ['username' => 'BOB']));
        $this->assertSame(403, $this->through($abilities, 'api/projects/{username}', ['username' => 'alice2']));
        $this->assertTrue(TokenAbilities::of(new PersonalAccessToken(['abilities' => $abilities]))->mayReachProject('ALICE'));
        $this->assertFalse(TokenAbilities::of(new PersonalAccessToken(['abilities' => $abilities]))->mayReachProject('bob'));
    }

    private function task(?string $username): Task
    {
        return Task::start(
            jobType: 'App\\Jobs\\DeployProject',
            queue: 'default',
            username: $username,
        );
    }

    /**
     * @param array<int, string>               $abilities
     * @param array<string, string>            $params
     */
    private function through(array $abilities, string $uri, array $params): int
    {
        $admin = (new Admin(['name' => 'root']))
            ->withAccessToken(new PersonalAccessToken(['name' => 'test', 'abilities' => $abilities]));

        $path = $uri;
        foreach ($params as $name => $value) {
            $path = str_replace('{' . $name . '}', $value, $path);
        }

        $request = Request::create('/' . $path, 'GET');
        $request->setUserResolver(fn () => $admin);

        $route = new Route(['GET'], $uri, []);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);

        return (new EnsureTokenMayUseApi())
            ->handle($request, fn (): Response => new Response('ok', 200))
            ->getStatusCode();
    }
}
