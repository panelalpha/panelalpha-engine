<?php

namespace Tests\Integration\Http;

use App\Exceptions\DeployAlreadyRunningException;
use App\Exceptions\ProjectBusyException;
use App\Exceptions\DeployBusyException;
use App\Http\Middleware\Authenticate;
use App\Jobs\DeployProject;
use App\Jobs\RebuildProject;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\DeployLogPaths;
use App\Lib\Deploy\Platform\DeployPlanContext;
use App\Lib\Deploy\Platform\RecipeChoiceContext;
use App\Lib\Project\ApiAccess;
use App\Lib\Project\ProjectRebuild;
use App\Mcp\Tools\Api\Projects\ProjectRebuildTool;
use App\Models\SecretVaultEntry;
use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Privileged;
use App\System\Project as ProjectAggregate;
use App\System\Project\FileManager;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Request as McpRequest;
use Symfony\Component\Process\Process;
use Tests\Support\BrokerScripts;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * POST /projects/{username}/rebuild and /deploy-archive answer at once with a
 * task, and a second call while a deploy runs names that task instead of
 * starting another. The NDJSON stream still runs the deploy in the request.
 */
class ProjectRebuildHttpTest extends TestCase
{
    use InMemoryDatabase;

    private string $home;

    /** @var list<list<string>> */
    private array $accountCommands = [];

    /** @var list<string> paths the account sees and this process cannot */
    private array $accountOnly = [];

    /** @var list<string> */
    private array $usernames = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        Setting::clearRuntimeSettings();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();

        $this->home = sys_get_temp_dir() . '/pa-rebuild-http-' . bin2hex(random_bytes(4));
        mkdir($this->home . '/project', 0777, true);
        file_put_contents($this->home . '/project/app.zip', 'PK');
        $files = fn (User $user): FileManager => $this->accountFiles($user);
        $this->app->instance(ProjectRebuild::class, new class ($files) extends ProjectRebuild {
            public function __construct(private \Closure $files)
            {
            }

            protected function accountFiles(User $user): FileManager
            {
                return ($this->files)($user);
            }
        });
    }

    /**
     * The account's files in the test home: its commands run as ourselves, as the broker
     * would run them for the account, except for a path only the account can see.
     */
    private function accountFiles(User $user): FileManager
    {
        $commands = &$this->accountCommands;
        $accountOnly = &$this->accountOnly;

        return new FileManager(new ProjectAggregate(new class ($this->home, $commands, $accountOnly) extends System {
            /**
             * @param list<list<string>> $commands
             * @param list<string> $accountOnly
             */
            public function __construct(private string $home, private array &$commands, private array &$accountOnly)
            {
            }

            public function projectHomeDirPath(string $username): string
            {
                return $this->home;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->commands[] = (array) $cmd;
                $argv = LocalRoot::plain((array) $cmd);
                if (in_array(end($argv), $this->accountOnly, true)) {
                    $argv = ['printf', '%s\n', end($argv)];
                }
                $process = new Process($argv);
                $process->run();

                return $process;
            }
        }, $user));
    }

    protected function tearDown(): void
    {
        DeployLogger::stopStreaming();
        foreach ($this->usernames as $username) {
            DeployLogger::deleteUserLogs($username);
        }
        exec('rm -rf ' . escapeshellarg($this->home));
        Setting::clearRuntimeSettings();
        app(DeployPlanContext::class)->clear();
        app(RecipeChoiceContext::class)->clear();
        parent::tearDown();
    }

    private function dindUser(): User
    {
        $username = 'rb' . bin2hex(random_bytes(4));
        $this->usernames[] = $username;

        return $this->makeUser($username, ['template' => 'dind', 'UID' => 1001, 'GID' => 1001, 'env_vars' => ['KEEP' => 'yes']]);
    }

    public function test_a_rebuild_answers_202_with_a_task_and_queues_the_deploy(): void
    {
        $user = $this->dindUser();

        $response = $this->postJson("/api/projects/{$user->username}/rebuild", [
            'env_vars' => ['ADDED' => 'one'],
            'recipe' => 'php',
        ]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('data.job_type', RebuildProject::class);
        $response->assertJsonPath('data.status', Task::STATUS_QUEUED);
        $response->assertJsonPath('data.username', $user->username);
        $response->assertJsonPath('data.details.action', 'rebuild');
        $response->assertJsonMissingPath('data.details.mode');
        $taskId = $response->json('data.id');
        Queue::assertPushed(RebuildProject::class, static fn (RebuildProject $job): bool => $job->taskId === $taskId
            && $job->username === $user->username
            && $job->action === ProjectRebuild::REBUILD
            && $job->zipPath === null
            && $job->archiveMode === null
            && $job->recipe === 'php');
        // Applied before the 202, so a bad value is still a 422 and a good one is there for the job.
        $this->assertEquals(['KEEP' => 'yes', 'ADDED' => 'one'], $user->refresh()->getEnvVars());
    }

    /**
     * PUT /env-vars refused a list and a name the engine sets itself; a redeploy carrying the same env_vars queued a
     * deploy and stored PATH, or dropped the list without a word.
     */
    public function test_a_redeploy_refuses_the_env_vars_put_env_vars_refuses_and_queues_nothing(): void
    {
        $user = $this->dindUser();
        $refusals = [
            ['rebuild', ['env_vars' => ['BAD=1']], 'env_vars was sent as a list of 1 entry'],
            ['rebuild', ['env_vars' => ['PATH' => '/nonexistent']], 'PATH'],
            ['rebuild', ['env_vars' => [ApiAccess::ENV_KEYS[0] => 'x']], ApiAccess::ENV_KEYS[0]],
            ['deploy-archive', ['zip_path' => '/project/app.zip', 'env_vars' => ['PATH' => '/nonexistent']], 'PATH'],
            ['deploy-archive', ['zip_path' => '/project/app.zip', 'env_vars' => ['BAD=1']], 'env_vars was sent as a list of 1 entry'],
        ];

        foreach ($refusals as [$route, $body, $named]) {
            $response = $this->postJson("/api/projects/{$user->username}/{$route}", $body)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['env_vars']);
            $this->assertStringContainsString($named, (string) $response->json('errors.env_vars.0'), $route);
        }

        Queue::assertNothingPushed();
        $this->assertEquals(['KEEP' => 'yes'], $user->refresh()->getEnvVars());
    }

    /** env_vars ["A=1", "SECRET=hunter2"] is refused as a list, its index not read as a name. */
    public function test_an_env_vars_list_sent_over_mcp_is_refused_as_a_list_without_echoing_its_entries(): void
    {
        $user = $this->dindUser();

        $response = app(ProjectRebuildTool::class)->handle(new McpRequest([
            'name' => $user->username,
            'env_vars' => ['A=1', 'SECRET=hunter2'],
        ]));

        $this->assertTrue($response->isError());
        $payload = json_decode((string) $response->content(), true);
        $this->assertIsArray($payload, (string) $response->content());
        $this->assertSame(422, $payload['status']);
        $problem = $payload['data']['problems'][0];
        $this->assertSame('env_vars', $problem['field']);
        $this->assertSame(
            'env_vars was sent as a list of 2 entries, but it must be an object that maps each name to its value, such as {"APP_ENV": "production"}.',
            $problem['message'],
        );
        $this->assertStringNotContainsString("'0'", (string) $response->content());
        $this->assertStringNotContainsString('hunter2', (string) $response->content());

        Queue::assertNothingPushed();
        $this->assertEquals(['KEEP' => 'yes'], $user->refresh()->getEnvVars());
    }

    public function test_an_archive_deploy_answers_202_with_a_task(): void
    {
        $user = $this->dindUser();

        $response = $this->postJson("/api/projects/{$user->username}/deploy-archive", ['zip_path' => '/project/app.zip']);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('data.details.action', 'deploy_archive');
        $response->assertJsonPath('data.details.zip_path', '/project/app.zip');
        $response->assertJsonPath('data.details.mode', 'replace');
        Queue::assertPushed(RebuildProject::class, static fn (RebuildProject $job): bool => $job->action === ProjectRebuild::DEPLOY_ARCHIVE
            && $job->zipPath === '/project/app.zip'
            && $job->archiveMode === 'replace');
        // The archive stays where the client put it, for the worker to read.
        $this->assertFileExists($this->home . '/project/app.zip');
    }

    public function test_an_archive_deploy_and_a_rebuild_with_an_archive_queue_the_mode_asked_for(): void
    {
        $user = $this->dindUser();

        $response = $this->postJson("/api/projects/{$user->username}/deploy-archive", ['zip_path' => '/project/app.zip', 'mode' => 'overwrite']);
        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('data.details.mode', 'overwrite');
        Queue::assertPushed(RebuildProject::class, static fn (RebuildProject $job): bool => $job->action === ProjectRebuild::DEPLOY_ARCHIVE
            && $job->archiveMode === 'overwrite');
        Task::query()->update(['status' => Task::STATUS_COMPLETED]);

        $response = $this->postJson("/api/projects/{$user->username}/rebuild", ['zip_path' => '/project/app.zip', 'mode' => 'overwrite']);
        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('data.details.mode', 'overwrite');
        Queue::assertPushed(RebuildProject::class, static fn (RebuildProject $job): bool => $job->action === ProjectRebuild::REBUILD
            && $job->zipPath === '/project/app.zip'
            && $job->archiveMode === 'overwrite');
    }

    public function test_an_unknown_mode_and_a_mode_with_no_archive_are_a_422_and_queue_nothing(): void
    {
        $user = $this->dindUser();

        $response = $this->postJson("/api/projects/{$user->username}/deploy-archive", ['zip_path' => '/project/app.zip', 'mode' => 'merge']);
        $this->assertSame(422, $response->getStatusCode());
        $response->assertJsonValidationErrors('mode');
        $response = $this->postJson("/api/projects/{$user->username}/rebuild", ['mode' => 'overwrite']);
        $this->assertSame(422, $response->getStatusCode());
        $response->assertJsonValidationErrors('mode');

        Queue::assertNothingPushed();
        $this->assertSame(0, Task::query()->count());
    }

    /**
     * The archive deploy resolves a `vault:<key>` env value the way a rebuild
     * does, storing the secret rather than the reference.
     */
    public function test_an_archive_deploy_resolves_a_vault_env_var(): void
    {
        $user = $this->dindUser();
        /** @var SecretVaultEntry $entry */
        $entry = SecretVaultEntry::create([
            'ref_hash' => SecretVaultEntry::hashRef('ref' . bin2hex(random_bytes(6))),
            'type' => SecretVaultEntry::TYPE_ENV_VARS,
            'scope' => SecretVaultEntry::SCOPE_PROJECT,
            'project' => $user->username,
        ]);
        $entry->setSecret('s3cret');
        $entry->save();

        $response = $this->postJson("/api/projects/{$user->username}/deploy-archive", [
            'zip_path' => '/project/app.zip',
            'env_vars' => ['TOKEN' => $entry->reference()],
        ]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(['KEEP' => 'yes', 'TOKEN' => 's3cret'], $user->refresh()->getEnvVars());
        $this->assertSame(['TOKEN'], $user->getVaultEnvKeys(), 'and remembers the vault set it, so it is never revealed');
    }

    /**
     * A vault secret with a NUL is the same 422 a literal one is, and nothing is queued or stored: it used to pass, go
     * into `.env`, and fail the deploy at running ("invalid environment variable ...: contains nul byte").
     */
    public function test_an_archive_deploy_refuses_a_vault_env_var_whose_secret_holds_a_nul_byte(): void
    {
        $user = $this->dindUser();
        /** @var SecretVaultEntry $entry */
        $entry = SecretVaultEntry::create([
            'ref_hash' => SecretVaultEntry::hashRef('ref' . bin2hex(random_bytes(6))),
            'type' => SecretVaultEntry::TYPE_ENV_VARS,
            'scope' => SecretVaultEntry::SCOPE_PROJECT,
            'project' => $user->username,
        ]);
        $entry->setSecret("abc\0def");
        $entry->save();

        foreach (['deploy-archive' => ['zip_path' => '/project/app.zip'], 'rebuild' => []] as $route => $body) {
            $response = $this->postJson("/api/projects/{$user->username}/{$route}", $body + [
                'env_vars' => ['NULSEC' => $entry->reference()],
            ]);

            $this->assertSame(422, $response->getStatusCode(), $route.': '.(string) $response->getContent());
            $response->assertJsonPath('problems.0.field', 'env_vars.NULSEC');
            $response->assertJsonPath('problems.0.code', 'env_vars_nul_byte');
        }
        Queue::assertNothingPushed();
        $this->assertSame(['KEEP' => 'yes'], $user->refresh()->getEnvVars());
    }

    /**
     * ~/.panelalpha is the account's alone (0700), so the engine's PHP sees nothing there:
     * the archive is looked up as the account, as the import that reads it does.
     */
    public function test_an_archive_only_the_account_can_see_is_deployed(): void
    {
        $user = $this->dindUser();
        $this->accountOnly[] = $this->home . '/.panelalpha/archives/app.zip';

        $response = $this->postJson("/api/projects/{$user->username}/deploy-archive", ['zip_path' => '/.panelalpha/archives/app.zip']);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        Queue::assertPushed(RebuildProject::class, static fn (RebuildProject $job): bool => $job->zipPath === '/.panelalpha/archives/app.zip');
        $this->assertSame(
            [Privileged::accountFileManager(1001, 1001)->resolvedFile($this->home . '/.panelalpha/archives/app.zip')],
            $this->accountCommands
        );
        $this->assertSame(
            ['sh', '-c', BrokerScripts::resolvedFile(), 'sh', $this->home . '/.panelalpha/archives/app.zip'],
            LocalRoot::plain($this->accountCommands[0])
        );
    }

    public function test_an_archive_that_is_not_there_is_a_422_and_queues_nothing(): void
    {
        $user = $this->dindUser();

        foreach (['/project/none.zip', '/project/app.rar'] as $zipPath) {
            $response = $this->postJson("/api/projects/{$user->username}/deploy-archive", ['zip_path' => $zipPath]);
            $this->assertSame(422, $response->getStatusCode(), $zipPath);
            $response->assertJsonPath('problems.0.field', 'zip_path');
        }
        $response = $this->postJson("/api/projects/{$user->username}/rebuild", ['zip_path' => '/project/none.zip']);
        $this->assertSame(422, $response->getStatusCode());

        Queue::assertNothingPushed();
        $this->assertSame(0, Task::query()->count());
    }

    public function test_a_bad_plan_is_a_422_and_queues_nothing(): void
    {
        $user = $this->dindUser();

        $response = $this->postJson("/api/projects/{$user->username}/rebuild", ['recipe' => 'Not A Recipe']);

        $this->assertSame(422, $response->getStatusCode());
        $response->assertJsonValidationErrors('recipe');
        Queue::assertNothingPushed();
    }

    /**
     * Refused only by the deploy, the project would be marked failed while its old app keeps serving, until another
     * rebuild clears it.
     */
    public function test_a_recipe_neither_the_engine_nor_the_project_has_is_a_422_and_leaves_the_project_as_it_was(): void
    {
        $user = $this->dindUser();

        foreach (['rebuild' => [], 'deploy-archive' => ['zip_path' => '/project/app.zip']] as $endpoint => $body) {
            $response = $this->postJson(
                "/api/projects/{$user->username}/{$endpoint}",
                $body + ['recipe' => 'nosuchrecipe', 'env_vars' => ['ADDED' => 'one']],
            );

            $this->assertSame(422, $response->getStatusCode(), $endpoint . ': ' . $response->getContent());
            $response->assertJsonPath('problems.0.field', 'recipe');
            $response->assertJsonPath('problems.0.code', 'recipe_unknown');
            $response->assertJsonPath('problems.0.recipe', 'nosuchrecipe');
        }

        Queue::assertNothingPushed();
        $this->assertSame(0, Task::query()->count());
        $this->assertEquals(['KEEP' => 'yes'], $user->refresh()->getEnvVars());
    }

    /** A project's own `.panelalpha` recipe may carry an id no shipped recipe has, and pinning it must still deploy. */
    public function test_a_recipe_the_project_describes_for_itself_or_railpack_is_still_queued(): void
    {
        mkdir($this->home . '/project/.panelalpha', 0777, true);
        file_put_contents($this->home . '/project/.panelalpha/panelalpha.yaml', "id: myshop\nextends: php\n");

        foreach (['myshop', 'railpack'] as $recipe) {
            $username = 'rb' . bin2hex(random_bytes(4));
            $this->usernames[] = $username;
            $user = $this->makeUser($username, ['template' => 'dind', 'UID' => 1001, 'GID' => 1001, 'home_dir' => $this->home]);

            $response = $this->postJson("/api/projects/{$user->username}/rebuild", ['recipe' => $recipe]);

            $this->assertSame(202, $response->getStatusCode(), $recipe . ': ' . $response->getContent());
        }
        Queue::assertPushed(RebuildProject::class, 2);
    }

    public function test_a_second_call_while_the_first_is_queued_gets_409_with_its_task(): void
    {
        $user = $this->dindUser();
        $first = $this->postJson("/api/projects/{$user->username}/rebuild");
        $this->assertSame(202, $first->getStatusCode());
        $taskId = $first->json('data.id');

        foreach (['rebuild', 'deploy-archive'] as $endpoint) {
            $again = $this->postJson("/api/projects/{$user->username}/{$endpoint}", [
                'zip_path' => '/project/app.zip',
                'env_vars' => ['ADDED' => 'two'],
            ]);
            $this->assertSame(409, $again->getStatusCode(), $endpoint);
            $again->assertJsonPath('task_id', $taskId);
            $again->assertJsonPath('code', DeployBusyException::TASK);
            // A task whose job was lost would block for good: the answer says how to clear it.
            $this->assertSame(
                ['follow_task', 'cancel_task'],
                array_values(array_unique(array_column($again->json('problems.0.hints'), 'action'))),
            );
        }

        Queue::assertPushedTimes(RebuildProject::class, 1);
        $this->assertSame(['KEEP' => 'yes'], $user->refresh()->getEnvVars(), 'a refused call changes nothing');
    }

    public function test_a_create_still_deploying_blocks_a_rebuild(): void
    {
        $user = $this->dindUser();
        $create = Task::start(jobType: DeployProject::class, queue: 'default', username: $user->username);
        $create->markRunning('job-1');

        $response = $this->postJson("/api/projects/{$user->username}/rebuild");

        $this->assertSame(409, $response->getStatusCode());
        $response->assertJsonPath('task_id', $create->id);
        Queue::assertNothingPushed();
    }

    /** A push swaps the target's tree and restarts both apps: a rebuild beside it fails on the half-swapped tree. */
    public function test_a_push_into_or_out_of_the_project_blocks_a_rebuild(): void
    {
        $live = $this->dindUser();
        $staging = $this->dindUser();
        $staging->staging = $live->id;
        $staging->save();
        $live->mergeAsyncStatus(['push' => 'running', 'source' => 'api']);
        $live->save();

        foreach ([$live, $staging] as $side) {
            $response = $this->postJson("/api/projects/{$side->username}/rebuild");

            $this->assertSame(409, $response->getStatusCode(), $side->username);
            $this->assertSame("Project '{$side->username}' is busy: a push is running. Wait for it to finish.", $response->json('message'));
        }
        Queue::assertNothingPushed();
    }

    public function test_a_finished_task_does_not_block(): void
    {
        $user = $this->dindUser();
        Task::start(jobType: RebuildProject::class, queue: 'default', username: $user->username)->markFailed('earlier');

        $this->assertSame(202, $this->postJson("/api/projects/{$user->username}/rebuild")->getStatusCode());
    }

    /** A deploy started without a task -- the CLI, a push, POST /users -- holds only the lock. */
    public function test_a_deploy_holding_the_lock_gets_409_without_a_task(): void
    {
        $user = $this->dindUser();
        $running = DeployLogger::start($user->username);

        try {
            $response = $this->postJson("/api/projects/{$user->username}/rebuild");
        } finally {
            $running->finish(DeployLogger::STATUS_SUCCESS);
        }

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('A deploy of this project is already running; its deploy log follows it.', $response->json('message'));
        $this->assertNull($response->json('task_id'));
        $this->assertSame(DeployBusyException::CODE, $response->json('code'));
        Queue::assertNothingPushed();
    }

    /** A CLI backup queued no task, so the 409 has only the lock's holder to say what is running. */
    public function test_a_cli_backup_holding_the_lock_gets_409_named(): void
    {
        $user = $this->dindUser();
        $lock = DeployLock::acquireFor($user->username, DeployLock::HOLDER_BACKUP);

        try {
            $response = $this->postJson("/api/projects/{$user->username}/rebuild");
        } finally {
            $lock->release();
        }

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame("Project '{$user->username}' is busy: a backup is running.", $response->json('message'));
        $this->assertNull($response->json('task_id'));
        $this->assertSame([ProjectBusyException::CODE, []], [$response->json('code'), $response->json('problems.0.hints')]);
        Queue::assertNothingPushed();
    }

    public function test_the_ndjson_stream_still_runs_the_deploy_in_the_request(): void
    {
        $user = $this->dindUser();
        $ran = new \ArrayObject();
        $this->app->instance(ProjectRebuild::class, new class ($ran) extends ProjectRebuild {
            public function __construct(private \ArrayObject $ran)
            {
            }

            public function run(User $user, string $action, ?DeployLogger $logger, ?string $zipPath, array $git = [], ?\App\Lib\Upload\ArchiveSource $archive = null, \App\Lib\Deploy\Source\ArchiveImportMode $mode = \App\Lib\Deploy\Source\ArchiveImportMode::Replace): array
            {
                $this->ran[] = [$action, $zipPath, $logger !== null];
                $logger?->info('built in the request');
                $logger?->finish(DeployLogger::STATUS_SUCCESS);

                return [];
            }
        });

        $response = $this->postJson("/api/projects/{$user->username}/rebuild", [], ['X-Deploy-Stream' => 'ndjson']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/x-ndjson', $response->headers->get('Content-Type'));
        $frames = array_map(
            static fn (string $line): array => json_decode($line, true),
            array_values(array_filter(explode("\n", $response->streamedContent())))
        );
        $this->assertSame('start', $frames[0]['type']);
        $this->assertContains('built in the request', array_column($frames, 'msg'));
        $finish = $frames[array_key_last($frames)];
        $this->assertSame('finish', $finish['type']);
        $this->assertSame(DeployLogger::STATUS_SUCCESS, $finish['status']);
        $this->assertSame(['username' => $user->username, 'domain' => $user->domain], $finish['user']);
        $this->assertSame([[ProjectRebuild::REBUILD, null, true]], $ran->getArrayCopy());
        Queue::assertNothingPushed();
        $this->assertSame(0, Task::query()->count());
    }

    /** The stream was asked for: without a log to stream from, say so rather than answer with a task. */
    public function test_a_stream_with_no_deploy_log_is_an_error_not_a_task(): void
    {
        $user = $this->dindUser();
        $this->app->instance(ProjectRebuild::class, new class extends ProjectRebuild {
            public function openLog(User $user, string $action): ?DeployLogger
            {
                return null;
            }
        });

        $response = $this->postJson("/api/projects/{$user->username}/rebuild", ['env_vars' => ['ADDED' => 'x']], ['X-Deploy-Stream' => 'ndjson']);

        $this->assertSame(503, $response->getStatusCode());
        $this->assertStringContainsString('leave out X-Deploy-Stream', (string) $response->json('message'));
        Queue::assertNothingPushed();
        $this->assertSame(0, Task::query()->count());
        $this->assertSame(['KEEP' => 'yes'], $user->refresh()->getEnvVars(), 'nothing was started, nothing changed');
    }

    /** The check and the queueing are one step: another request cannot look in between. */
    public function test_the_check_and_the_queueing_hold_the_project_exclusively(): void
    {
        $user = $this->dindUser();
        $lock = DeployLogPaths::userDir($user->username) . '/.queue.lock';
        $heldElsewhere = null;

        $task = app(ProjectRebuild::class)->whileIdle($user, function () use ($user, $lock, &$heldElsewhere) {
            $other = fopen($lock, 'c');
            $heldElsewhere = !flock($other, LOCK_EX | LOCK_NB);
            fclose($other);

            return app(ProjectRebuild::class)->queue($user, ProjectRebuild::REBUILD, null, null, null);
        });

        $this->assertTrue($heldElsewhere, 'a second request would wait for this one');
        $this->assertSame(Task::STATUS_QUEUED, $task->status);
        $free = fopen($lock, 'c');
        $this->assertTrue(flock($free, LOCK_EX | LOCK_NB), 'released afterwards');
        fclose($free);
        $this->assertSame(409, $this->postJson("/api/projects/{$user->username}/rebuild")->getStatusCode());
    }

    /** A deploy with no task took the lock between the check and the stream: the same 409 as the check's. */
    public function test_a_stream_that_loses_the_lock_race_answers_like_the_check(): void
    {
        $user = $this->dindUser();
        $this->app->instance(ProjectRebuild::class, new class extends ProjectRebuild {
            public function openLog(User $user, string $action): ?DeployLogger
            {
                throw new DeployAlreadyRunningException('A deployment is already running for this user.');
            }
        });

        $response = $this->postJson("/api/projects/{$user->username}/rebuild", [], ['X-Deploy-Stream' => 'ndjson']);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('A deploy of this project is already running; its deploy log follows it.', $response->json('message'));
        $this->assertNull($response->json('task_id'));
        $this->assertSame(DeployBusyException::CODE, $response->json('code'));
    }

    /** Without the project's lock the check could race another request: refuse rather than go on. */
    public function test_a_lock_that_cannot_be_taken_is_a_503_and_queues_nothing(): void
    {
        $user = $this->dindUser();
        $this->app->instance(ProjectRebuild::class, new class extends ProjectRebuild {
            protected function lockQueue(DeployLogPaths $paths)
            {
                return null;
            }
        });

        $response = $this->postJson("/api/projects/{$user->username}/rebuild", ['env_vars' => ['ADDED' => 'x']]);

        $this->assertSame(503, $response->getStatusCode());
        Queue::assertNothingPushed();
        $this->assertSame(['KEEP' => 'yes'], $user->refresh()->getEnvVars());
    }

    /** The 409 is an answer, not a fault: it is not reported with a stack trace. */
    public function test_the_busy_answer_is_not_reported(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);

        $this->assertFalse($handler->shouldReport(new DeployBusyException('shop', null)));
        $this->assertTrue($handler->shouldReport(new \RuntimeException('a real fault')));
    }

    public function test_an_unknown_stream_value_is_refused_before_anything_starts(): void
    {
        $user = $this->dindUser();

        $response = $this->postJson("/api/projects/{$user->username}/deploy-archive", ['zip_path' => '/project/app.zip'], ['X-Deploy-Stream' => 'sse']);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertNull(DeployLogger::readLatestFor($user->username), 'no deploy log was opened');
        Queue::assertNothingPushed();
    }
}
