<?php

namespace Tests\Integration\Http;

use App\Auth\TokenAbilities;
use App\Exceptions\ProjectBusyException;
use App\Http\Middleware\EnsureProjectNotSuspended;
use App\Http\Middleware\HoldProjectFileWrite;
use App\Lib\Project\ProjectFileWrites;
use App\Lib\Project\ProjectSuspension;
use App\Models\Admin;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A file manager write that runs while the project is suspended: the suspend saves the status only once no write runs,
 * or answers busy, and a write that starts while it waits, or after the save but behind the status the request read
 * first, is refused. The status was read once when a write started, and an unzip kept writing after the save.
 */
class FileWriteDuringSuspendTest extends TestCase
{
    use InMemoryDatabase;

    private User $alice;

    private bool $nextCalled = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32)), 'projects.file_writes_wait_seconds' => 0.3]);
        $this->alice = $this->makeUser('alice');
        $this->alice->status = 'active';
        $this->alice->save();
    }

    public function test_a_suspend_while_a_write_runs_is_refused_busy_and_saves_nothing(): void
    {
        $entry = ProjectFileWrites::begin($this->alice);
        $this->assertNotNull($entry);

        try {
            app(ProjectSuspension::class)->change($this->alice, 'suspended');
            $this->fail('The project was suspended while a write ran');
        } catch (ProjectBusyException $e) {
            $this->assertSame(409, $e->getCode());
        } finally {
            ProjectFileWrites::end($this->alice, $entry);
        }
        $this->assertSame('active', User::query()->whereKey($this->alice->id)->value('status'));
    }

    public function test_a_suspend_after_the_write_ended_saves_at_once(): void
    {
        $entry = (string) ProjectFileWrites::begin($this->alice);
        ProjectFileWrites::end($this->alice, $entry);

        $this->assertSame('saved', ProjectFileWrites::afterRunningOnes($this->alice, fn (): string => 'saved'));
    }

    public function test_a_write_that_starts_while_a_suspend_waits_is_refused(): void
    {
        $response = ProjectFileWrites::afterRunningOnes($this->alice, fn () => $this->handled($this->alice->username));

        $this->assertRefused($response);
        $after = ProjectFileWrites::begin($this->alice);
        $this->assertNotNull($after, 'the suspend left its mark behind');
        ProjectFileWrites::end($this->alice, $after);
    }

    public function test_a_write_behind_a_suspend_saved_since_the_status_was_read_is_refused(): void
    {
        User::query()->whereKey($this->alice->id)->update(['status' => 'suspended']);

        $this->assertRefused($this->handled($this->alice->username));
    }

    public function test_a_write_to_an_active_project_runs_and_ends_its_entry(): void
    {
        $response = $this->handled($this->alice->username);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($this->nextCalled);
        $this->assertSame('saved', ProjectFileWrites::afterRunningOnes($this->alice, fn (): string => 'saved'));
    }

    public function test_the_operator_s_own_write_passes(): void
    {
        User::query()->whereKey($this->alice->id)->update(['status' => 'suspended']);

        $this->assertSame(200, $this->handled($this->alice->username, false)->getStatusCode());
    }

    /** @return iterable<string, array{string, string}> */
    public static function fileWrites(): iterable
    {
        foreach (['upload' => 'POST', 'remove' => 'DELETE', 'mkdir' => 'POST', 'zip' => 'POST', 'unzip' => 'POST',
            'move-contents' => 'POST', 'fetch' => 'POST', 'chmod' => 'PUT', 'mv' => 'PUT', 'cp' => 'PUT',
            'put-contents' => 'PUT'] as $name => $method) {
            yield $name => [$method, "api/projects/{username}/files/{$name}"];
        }
    }

    #[DataProvider('fileWrites')]
    public function test_every_file_write_route_holds_the_write(string $method, string $uri): void
    {
        $route = Router::getRoutes()->match(Request::create('/' . str_replace('{username}', 'alice', $uri), $method));

        $this->assertContains(HoldProjectFileWrite::class, $route->gatherMiddleware());
    }

    private function assertRefused(JsonResponse|Response $response): void
    {
        $this->assertSame(409, $response->getStatusCode());
        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(EnsureProjectNotSuspended::CODE, $response->getData(true)['code']);
        $this->assertFalse($this->nextCalled, 'the write ran');
    }

    private function handled(string $username, bool $withToken = true): JsonResponse|Response
    {
        $request = Request::create("/api/projects/{$username}/files/put-contents", 'PUT');
        $request->setUserResolver(fn () => $withToken ? $this->adminWithToken() : new class extends \Illuminate\Foundation\Auth\User {
        });
        $request->setRouteResolver(function () use ($request): Route {
            $matched = new Route(['PUT'], 'api/projects/{username}/files/put-contents', []);
            $matched->bind($request);

            return $matched;
        });

        return (new HoldProjectFileWrite())->handle($request, function (): Response {
            $this->nextCalled = true;

            return new Response('ok', 200);
        });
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
}
