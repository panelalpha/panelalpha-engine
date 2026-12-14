<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\User;
use App\System;
use App\System\Privileged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Tests\Support\AccountFileOwner;
use Tests\Support\LocalRoot;
use Tests\TestCase;

class PhpErrorLogHttpTest extends TestCase
{
    use AccountFileOwner;

    private string $root;

    /** @var list<list<string>> */
    public array $commands = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::setDefaultConnection('sqlite');
        (require base_path('database/migrations/2014_10_12_000000_create_users_table.php'))->up();
        (require base_path('database/migrations/2022_09_06_160855_create_domains_table.php'))->up();

        $this->root = sys_get_temp_dir() . '/pa-php-error-log-http-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/engine/users/alice/log/php', 0777, true);

        $test = $this;
        $this->app->instance(System::class, new class ($this->root, $test) extends System {
            public function __construct(private string $root, private PhpErrorLogHttpTest $test)
            {
            }

            public function engineDirPath(): string
            {
                return $this->root . '/engine';
            }

            public function homesDirPath(): string
            {
                return $this->root . '/home';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->test->commands[] = (array) $cmd;
                $output = '';
                if (is_array($cmd) && LocalRoot::action($cmd) === 'account.lastLinesOfLog') {
                    [, , $path, $lines] = LocalRoot::values($cmd);
                    $content = file($path, FILE_IGNORE_NEW_LINES);
                    $output = implode("\n", array_slice($content === false ? [] : $content, -(int) $lines));
                }

                return new class ($output) extends Process {
                    public function __construct(private string $output)
                    {
                        parent::__construct(['true']);
                    }

                    public function getExitCode(): ?int
                    {
                        return 0;
                    }

                    public function getOutput(): string
                    {
                        return $this->output;
                    }

                    public function getErrorOutput(): string
                    {
                        return '';
                    }
                };
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->test->commands[] = (array) $cmd;
                if (is_array($cmd) && in_array('logs', LocalRoot::composeCommand($cmd), true)) {
                    return "app-1  | [11-Oct-2026 10:00:01 UTC] PHP Warning:  from the app\n";
                }

                return '';
            }
        });

        $this->withoutMiddleware(Authenticate::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        exec('rm -rf ' . escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_the_whole_log_is_returned_oldest_first(): void
    {
        $this->account();
        $this->writeLog("first\nsecond\nthird\n");

        $response = $this->getJson('/api/projects/alice/php/error-log');

        $response->assertOk()->assertExactJson([
            'data' => [
                'lines' => ['first', 'second', 'third'],
                'file' => 'php_error.log',
                'size' => filesize($this->logPath()),
                'mtime' => filemtime($this->logPath()),
                'truncated' => false,
                'rotated' => [],
            ],
        ]);
        $this->assertSame(1, count($this->commands));
        $this->assertAccountTail(0, $this->logPath(), '201');
    }

    public function test_a_line_with_bytes_that_are_not_utf8_is_returned_instead_of_a_500(): void
    {
        $this->account();
        $this->writeLog("caf\xE9 raw \x80\xFF end\nnext\n");

        $response = $this->getJson('/api/projects/alice/php/error-log');

        $response->assertOk();
        $lines = $response->json('data.lines');
        $this->assertCount(2, $lines);
        $this->assertStringStartsWith('caf', $lines[0]);
        $this->assertStringEndsWith(' end', $lines[0]);
        $this->assertSame('next', $lines[1]);
    }

    public function test_lines_returns_only_the_last_ones_and_reports_truncation(): void
    {
        $this->account();
        $this->writeLog("first\nsecond\nthird\n");

        $response = $this->getJson('/api/projects/alice/php/error-log?lines=1');

        $response->assertOk();
        $response->assertJsonPath('data.lines', ['third']);
        $response->assertJsonPath('data.truncated', true);
        $this->assertSame(1, count($this->commands));
        $this->assertAccountTail(0, $this->logPath(), '2');
    }

    public function test_since_drops_lines_older_than_it_but_keeps_a_stack_frame(): void
    {
        $this->account();
        $this->writeLog(
            "[11-Oct-2026 10:00:01 UTC] PHP Warning:  old\n"
            . "[11-Oct-2026 12:00:01 UTC] PHP Warning:  new\n"
            . "#0 /app/index.php(1): foo()\n"
        );

        $response = $this->getJson('/api/projects/alice/php/error-log?since=2026-10-11T11:00:00Z');

        $response->assertOk();
        $response->assertJsonPath('data.lines', [
            '[11-Oct-2026 12:00:01 UTC] PHP Warning:  new',
            '#0 /app/index.php(1): foo()',
        ]);
    }

    /** The same `since` as container_service_logs: a duration counts back from now. */
    public function test_since_takes_a_duration_back_from_now(): void
    {
        Carbon::setTestNow('2026-10-11T12:30:00Z');
        $this->account();
        $this->writeLog(
            "[11-Oct-2026 10:00:01 UTC] PHP Warning:  old\n"
            . "[11-Oct-2026 12:00:01 UTC] PHP Warning:  new\n"
        );

        $this->getJson('/api/projects/alice/php/error-log?since=1h')
            ->assertOk()
            ->assertJsonPath('data.lines', ['[11-Oct-2026 12:00:01 UTC] PHP Warning:  new']);
    }

    public function test_a_container_project_passes_a_duration_on_as_the_time_it_names(): void
    {
        Carbon::setTestNow('2026-10-11T12:30:00Z');
        $this->account('dind');
        $this->dindCompose("services:\n  app:\n    image: test\n");

        $this->getJson('/api/projects/alice/php/error-log?since=1h30m')->assertOk();

        $this->assertStringContainsString("'--since=2026-10-11T11:00:00+00:00'", $this->lastClientLine());
    }

    public function test_a_since_that_is_neither_a_date_nor_a_duration_says_what_is_taken(): void
    {
        $this->account();

        $this->getJson('/api/projects/alice/php/error-log?since=yesterday')
            ->assertStatus(422)
            ->assertJsonPath('errors.since.0', 'The since must be an RFC 3339 time (2026-10-03T12:00:00Z) or a duration back from now (10m, 2h, 1h30m).');
    }

    public function test_a_project_without_a_log_file_answers_the_empty_shape(): void
    {
        $this->account();

        $this->getJson('/api/projects/alice/php/error-log')
            ->assertOk()
            ->assertExactJson([
                'data' => ['lines' => [], 'file' => null, 'size' => 0, 'mtime' => null, 'truncated' => false, 'rotated' => []],
            ]);
        $this->assertSame([], $this->commands);
    }

    public function test_a_symlinked_log_is_never_read(): void
    {
        $this->account();
        $outside = $this->root . '/outside-secret.txt';
        file_put_contents($outside, "root secret\n");
        symlink($outside, $this->logPath());

        $this->getJson('/api/projects/alice/php/error-log')
            ->assertOk()
            ->assertExactJson([
                'data' => ['lines' => [], 'file' => null, 'size' => 0, 'mtime' => null, 'truncated' => false, 'rotated' => []],
            ]);
        $this->assertSame([], $this->commands);
    }

    public function test_a_hard_linked_log_is_never_read(): void
    {
        $this->account();
        $this->writeLog("secret elsewhere\n");
        link($this->logPath(), $this->root . '/engine/users/alice/other.log');

        $this->getJson('/api/projects/alice/php/error-log')
            ->assertOk()
            ->assertJsonPath('data.file', null);
        $this->assertSame([], $this->commands);
    }

    public function test_a_log_owned_by_another_user_is_never_read(): void
    {
        $this->account(uid: self::accountUid() + 1);
        $this->writeLog("someone else's\n");

        $this->getJson('/api/projects/alice/php/error-log')
            ->assertOk()
            ->assertJsonPath('data.file', null);
        $this->assertSame([], $this->commands);
    }

    /**
     * logrotate copies the log away at 10 MB and truncates it: the endpoint read only php_error.log, so after a
     * rotation the whole history was out of reach and the answer looked like a project without errors.
     */
    public function test_a_rotated_log_names_the_rotations_that_hold_its_older_lines(): void
    {
        $this->account();
        $this->writeLog('');
        $first = $this->writeRotation('php_error.log.1.gz', gzencode("[10-Oct-2026 10:00:00 UTC] PHP Warning:  older\n"), 1760090400);
        $second = $this->writeRotation('php_error.log.2.gz', gzencode("[09-Oct-2026 10:00:00 UTC] PHP Warning:  oldest\n"), 1760004000);

        $response = $this->getJson('/api/projects/alice/php/error-log');

        $response->assertOk();
        $response->assertJsonPath('data.lines', []);
        $response->assertJsonPath('data.file', 'php_error.log');
        $response->assertJsonPath('data.rotated', [
            ['file' => 'php_error.log.1.gz', 'size' => filesize($first), 'mtime' => 1760090400],
            ['file' => 'php_error.log.2.gz', 'size' => filesize($second), 'mtime' => 1760004000],
        ]);
    }

    /** The rotations are named even when the live log is missing, as it is until PHP writes again. */
    public function test_the_rotations_are_named_when_the_live_log_is_missing(): void
    {
        $this->account();
        $first = $this->writeRotation('php_error.log.1', "[10-Oct-2026 10:00:00 UTC] PHP Warning:  older\n", 1760090400);

        $this->getJson('/api/projects/alice/php/error-log')
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'lines' => [],
                    'file' => null,
                    'size' => 0,
                    'mtime' => null,
                    'truncated' => false,
                    'rotated' => [['file' => 'php_error.log.1', 'size' => filesize($first), 'mtime' => 1760090400]],
                ],
            ]);
        $this->assertSame([], $this->commands);
    }

    /** A rotation the account planted as a link, or one it does not own, is not named. */
    public function test_a_rotation_that_is_a_link_or_another_user_s_file_is_not_named(): void
    {
        $this->account();
        $this->writeLog("now\n");
        file_put_contents($this->root . '/outside-secret.txt', "root secret\n");
        symlink($this->root . '/outside-secret.txt', dirname($this->logPath()) . '/php_error.log.1.gz');
        $this->writeRotation('php_error.log.2.gz', gzencode("x\n"), 1760004000);
        if (posix_getuid() === 0) {
            chown(dirname($this->logPath()) . '/php_error.log.2.gz', self::accountUid() + 1);
        }

        $rotated = $this->getJson('/api/projects/alice/php/error-log')->assertOk()->json('data.rotated');

        $this->assertNotContains('php_error.log.1.gz', array_column($rotated ?? [], 'file'));
        if (posix_getuid() === 0) {
            $this->assertNotContains('php_error.log.2.gz', array_column($rotated ?? [], 'file'));
        }
    }

    public function test_a_line_count_outside_the_window_is_refused_before_anything_runs(): void
    {
        $this->account();

        foreach (['0', '-1', '5001', 'ten'] as $lines) {
            $this->getJson('/api/projects/alice/php/error-log?lines=' . urlencode($lines))
                ->assertStatus(422)
                ->assertJsonValidationErrors('lines');
        }
        $this->getJson('/api/projects/alice/php/error-log?since=yesterday')
            ->assertStatus(422)
            ->assertJsonValidationErrors('since');

        $this->assertSame([], $this->commands);
    }

    public function test_a_domain_must_belong_to_the_project(): void
    {
        $this->account();
        $this->writeLog("first\n");
        $this->domain('a.example');

        $this->getJson('/api/projects/alice/php/error-log?domain=a.example')
            ->assertOk()
            ->assertJsonPath('data.lines', ['first']);
        $this->getJson('/api/projects/alice/php/error-log?domain=missing.example')
            ->assertNotFound()
            ->assertJsonPath('message', 'Domain not found');
    }

    /** A client asking with the hostname it serves, www. of the main domain, was told the domain does not exist. */
    public function test_an_alias_of_a_project_domain_names_the_log(): void
    {
        $this->account();
        $this->writeLog("first\n");
        $this->domain('a.example', ['www.a.example', 'shop.a.example']);

        foreach (['www.a.example', 'shop.a.example'] as $alias) {
            $this->getJson('/api/projects/alice/php/error-log?domain='.$alias)
                ->assertOk()
                ->assertJsonPath('data.lines', ['first']);
        }
    }

    public function test_an_alias_of_another_projects_domain_is_not_found(): void
    {
        $this->account();
        $this->writeLog("first\n");
        $this->domain('a.example');
        $other = User::make(['username' => 'bob', 'domain' => 'bob.test', 'details' => ['template' => 'default']]);
        $other->save();
        $model = new \App\Models\Domain();
        $model->user_id = $other->id;
        $model->domain = 'b.example';
        $model->type = 'main';
        $model->setDetails(['document_root' => '/b.example/public_html', 'aliases' => ['www.b.example']]);
        $model->save();

        $this->getJson('/api/projects/alice/php/error-log?domain=www.b.example')
            ->assertNotFound()
            ->assertJsonPath('message', 'Domain not found');
    }

    public function test_a_container_project_proxies_the_application_service_logs(): void
    {
        $this->account('dind');
        $this->dindCompose("services:\n  app:\n    image: test\n");

        $response = $this->getJson('/api/projects/alice/php/error-log?lines=50');

        $response->assertOk();
        $response->assertJsonPath('data.file', null);
        $response->assertJsonPath('data.mtime', null);
        $response->assertJsonPath('data.truncated', false);
        $response->assertJsonPath('data.lines', ['app-1  | [11-Oct-2026 10:00:01 UTC] PHP Warning:  from the app']);
        $this->assertStringContainsString("'logs' '--tail=50'", $this->lastClientLine());
    }

    public function test_the_dind_logs_come_from_the_service_publishing_the_app_port(): void
    {
        $this->account('dind');
        $user = User::findByUsername('alice');
        $user->setAppPort(8080);
        $user->save();
        $this->dindCompose("services:\n  web:\n    image: test\n    ports:\n      - \"8080:80\"\n  app:\n    image: test\n");

        $this->getJson('/api/projects/alice/php/error-log?lines=5')->assertOk();

        $this->assertStringContainsString("'logs' '--tail=5' '--no-color' '--' 'web'", $this->lastClientLine());
    }

    public function test_a_dind_project_without_a_recorded_port_falls_back_to_the_first_service(): void
    {
        $this->account('dind');
        $this->dindCompose("services:\n  web:\n    image: test\n  db:\n    image: test\n");

        $this->getJson('/api/projects/alice/php/error-log?lines=5')->assertOk();

        $this->assertStringContainsString("'logs' '--tail=5' '--no-color' '--' 'web'", $this->lastClientLine());
    }

    /** The last docker client line run for the account, quoted as a shell reads it. */
    private function lastClientLine(): string
    {
        return LocalRoot::composeLine(end($this->commands));
    }

    private function dindCompose(string $yaml): void
    {
        mkdir($this->root . '/home/alice/project', 0777, true);
        file_put_contents($this->root . '/home/alice/project/docker-compose.panelalpha.yml', $yaml);
    }

    private function account(string $template = 'default', ?int $uid = null): User
    {
        /** @var User $user */
        $user = User::make([
            'username' => 'alice',
            'domain' => 'alice.test',
            'details' => ['template' => $template, 'UID' => $uid ?? self::accountUid(), 'GID' => self::accountGid()],
        ]);
        $user->save();

        return $user;
    }

    /** @param list<string> $aliases */
    private function domain(string $domain, array $aliases = []): void
    {
        $user = User::findByUsername('alice');
        $model = new \App\Models\Domain();
        $model->user_id = $user->id;
        $model->domain = $domain;
        $model->type = 'main';
        $model->setDetails(['document_root' => "/{$domain}/public_html"] + ($aliases === [] ? [] : ['aliases' => $aliases]));
        $model->save();
    }

    private function logPath(): string
    {
        return $this->root . '/engine/users/alice/log/php/php_error.log';
    }

    private function writeLog(string $contents): void
    {
        file_put_contents($this->logPath(), $contents);
        self::ownByAccount($this->logPath());
    }

    private function writeRotation(string $name, string $contents, int $mtime): string
    {
        $path = dirname($this->logPath()) . '/' . $name;
        file_put_contents($path, $contents);
        touch($path, $mtime);
        self::ownByAccount($path);

        return $path;
    }

    /** The account-read request: the log's last lines, read as the account. */
    private function assertAccountTail(int $index, string $path, string $lines): void
    {
        $this->assertSame(Privileged::account()->lastLinesOfLog(self::accountUid(), self::accountGid(), $path, (int) $lines), $this->commands[$index]);
    }
}
