<?php

namespace Tests\Integration\System;

use App\Models\Domain;
use App\Models\User;
use App\System\Project;
use App\System\Project\FileManager;
use App\System\Project\PhpHosting\WordPress\Exception as WordPressException;
use App\System\Project\PhpHosting\WordPress\Users;
use App\System\Project\PhpHosting\WordPress\WpCli;
use Mockery;
use Tests\TestCase;

/**
 * Two deletes or demotions of a site's two administrators sent together both read two administrators and both went
 * ahead, leaving the site with none. The second one now starts only after the first has changed the user, and one
 * that cannot get its turn is refused.
 *
 * The fake WordPress below sends the second request from inside the first one's `user delete`/`user update`: the
 * moment the first has passed its check and not yet changed the user.
 */
class WordPressLastAdministratorRaceTest extends TestCase
{
    /** @var array<string, string> user ID => role */
    private array $roles = ['1' => 'administrator', '2' => 'administrator'];

    /** @var (callable(): void)|null */
    private $whileChanging = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['wordpress.users_lock_wait_seconds' => 0]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_a_delete_sent_while_another_administrator_is_being_deleted_is_refused(): void
    {
        $users = $this->users();
        $second = null;
        $this->whileChanging = function () use ($users, &$second): void {
            $second = $this->refusal(fn () => $users->delete('2'));
        };

        $users->delete('1');

        $this->assertInstanceOf(WordPressException::class, $second);
        $this->assertSame(409, $second->httpStatus);
        $this->assertSame(['2' => 'administrator'], $this->roles);
    }

    public function test_a_demotion_sent_while_another_administrator_is_being_demoted_is_refused(): void
    {
        $users = $this->users();
        $second = null;
        $this->whileChanging = function () use ($users, &$second): void {
            $second = $this->refusal(fn () => $users->update('2', ['role' => 'editor']));
        };

        $users->update('1', ['role' => 'editor']);

        $this->assertInstanceOf(WordPressException::class, $second);
        $this->assertSame(409, $second->httpStatus);
        $this->assertSame(['1' => 'editor', '2' => 'administrator'], $this->roles);
    }

    public function test_the_second_change_after_the_first_finished_meets_the_last_administrator_guard(): void
    {
        $users = $this->users();

        $users->delete('1');

        $refused = $this->refusal(fn () => $users->delete('2'));
        $this->assertInstanceOf(WordPressException::class, $refused);
        $this->assertSame(409, $refused->httpStatus);
        $this->assertStringContainsString('last administrator', $refused->getMessage());
        $this->assertSame(['2' => 'administrator'], $this->roles);
    }

    public function test_a_profile_update_does_not_wait_for_the_administrators_lock(): void
    {
        $users = $this->users();
        $second = 'not run';
        $this->whileChanging = function () use ($users, &$second): void {
            $this->whileChanging = null;
            $second = $this->refusal(fn () => $users->update('2', ['display_name' => 'Two']));
        };

        $users->delete('1');

        $this->assertNull($second);
    }

    private function refusal(callable $call): ?WordPressException
    {
        try {
            $call();
        } catch (WordPressException $e) {
            return $e;
        }

        return null;
    }

    private function users(): Users
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'alice';
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn('/home/alice');
        $project->shouldReceive('resolvePath')
            ->andReturnUsing(fn (string $path): string => (new FileManager($project))->resolvePath($path));
        $project->shouldReceive('runWpCli')->andReturnUsing(fn (array $args): array => $this->wordpress($args));
        $user->shouldReceive('project')->andReturn($project);
        $domain = Mockery::mock(Domain::class);
        $domain->shouldReceive('getDocumentRoot')->andReturn('/example.test/public_html');
        $user->shouldReceive('getMainDomain')->andReturn($domain);

        return new Users(WpCli::for($user), 'alice');
    }

    /**
     * @param  list<string>  $args
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    private function wordpress(array $args): array
    {
        $ok = static fn (string $stdout = ''): array => ['exit_code' => 0, 'stdout' => $stdout, 'stderr' => ''];

        switch ($args[0].' '.$args[1]) {
            case 'user get':
                return isset($this->roles[$args[2]])
                    ? $ok($args[2]."\n")
                    : ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: Invalid user ID, email or login: '{$args[2]}'\n"];
            case 'role exists':
                return $ok("Success: Role with ID '{$args[2]}' exists.\n");
            case 'user list':
                $rows = [];
                foreach ($this->roles as $id => $role) {
                    if ($role === 'administrator') {
                        $rows[] = ['ID' => (string) $id, 'roles' => $role];
                    }
                }

                return $ok((string) json_encode($rows));
            case 'user delete':
                $this->changing();
                unset($this->roles[$args[2]]);

                return $ok("Success: Removed user {$args[2]}.\n");
            case 'user update':
                $this->changing();
                foreach ($args as $arg) {
                    if (str_starts_with($arg, '--role=')) {
                        $this->roles[$args[2]] = substr($arg, strlen('--role='));
                    }
                }

                return $ok("Success: Updated user {$args[2]}.\n");
        }

        return $ok();
    }

    private function changing(): void
    {
        $parallel = $this->whileChanging;
        $this->whileChanging = null;
        if ($parallel !== null) {
            $parallel();
        }
    }
}
