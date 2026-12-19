<?php

namespace Tests\Integration\Cron;

use App\Exceptions\ProblemException;
use App\Http\Requests\CronJobStoreRequest;
use App\Http\Requests\CronJobUpdateRequest;
use App\Lib\Helpers\CronSchedule;
use App\Models\User;
use App\System;
use App\System\Filesystem;
use App\System\Privileged;
use App\System\Project\Cron;
use App\System\Project\CronRunner;
use App\System\Project\Dind\AccountCron;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * A cron job read back has to be the job that was created. The library parser
 * cut redirections and `#` out of the command, so the list showed a shorter
 * command under a different hash, and every write appended another `2>&1`.
 */
class CronRoundTripTest extends TestCase
{
    private string $root;

    /** @var list<array<int, string>> what the projects {@see cron()} made were asked to run */
    private array $calls = [];

    /** @var array<int, string>|null a command the broker refuses, as it refuses to follow a link */
    private ?array $refused = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/pa-cron-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/engine/users/alice/crontabs', 0777, true);
        file_put_contents($this->crontab(), '');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function commands(): array
    {
        return [
            'append with stderr' => ['echo mcp >> /tmp/x 2>&1'],
            'truncate' => ['echo mcp > /tmp/x'],
            'separate error log' => ['php artisan schedule:run >> /tmp/out.log 2>> /tmp/err.log'],
            'hash in a url' => ['curl -fsS https://example.test/#frag > /dev/null'],
            'repeated spaces' => ['echo  "a  b"'],
            'percent, which cron reads as a newline' => ['echo "$(date +%F) 100%" >> /tmp/day'],
        ];
    }

    #[DataProvider('commands')]
    public function test_a_created_job_lists_with_the_same_command_and_hash(string $command): void
    {
        $cron = $this->cron();
        $created = $cron->create($this->schedule($command));

        $this->assertSame([$created], $cron->list());
        $this->assertSame($command, $cron->list()[0]['command']);
        $this->assertTrue($cron->exists($created['hash']));
    }

    public function test_another_write_leaves_existing_lines_as_they_were(): void
    {
        $cron = $this->cron();
        $cron->create($this->schedule('echo a >> /tmp/a 2>&1'));
        $before = file_get_contents($this->crontab());

        $cron->create($this->schedule('echo b'));
        $cron->create($this->schedule('echo c'));

        $this->assertStringStartsWith(rtrim($before), file_get_contents($this->crontab()));
        $this->assertSame(3, substr_count(file_get_contents($this->crontab()), '*/5 * * * *'));
    }

    public function test_update_and_delete_find_the_job_by_the_hash_create_returned(): void
    {
        $cron = $this->cron();
        $created = $cron->create($this->schedule('echo a >> /tmp/a 2>&1'));

        $updated = $cron->update($created['hash'], $this->schedule('echo b >> /tmp/b 2>&1'));
        $this->assertSame('echo b >> /tmp/b 2>&1', $cron->list()[0]['command']);

        $cron->delete($updated['hash']);
        $this->assertSame([], $cron->list());
    }

    /**
     * The crontab keys its jobs by hash, so an update to another job's schedule and command removed one of the two
     * and answered success. It is refused, and both jobs stay as they were.
     */
    public function test_an_update_that_makes_a_job_identical_to_another_is_refused_and_both_stay(): void
    {
        $cron = $this->cron();
        $kept = $cron->create($this->schedule('echo c'));
        $other = $cron->create($this->schedule('echo d'));
        $before = file_get_contents($this->crontab());

        $this->assertDuplicateRefused(fn () => $cron->update($other['hash'], $this->schedule('echo c')), $kept['hash']);

        $this->assertSame([$kept, $other], $cron->list());
        $this->assertSame($before, file_get_contents($this->crontab()));
    }

    /** A create identical to a job that is there answered success and left one line. */
    public function test_a_create_identical_to_a_job_that_is_there_is_refused(): void
    {
        $cron = $this->cron();
        $first = $cron->create($this->schedule('echo c >> /tmp/c 2>&1'));
        $before = file_get_contents($this->crontab());

        $this->assertDuplicateRefused(fn () => $cron->create($this->schedule('echo c >> /tmp/c 2>&1')), $first['hash']);

        $this->assertSame([$first], $cron->list());
        $this->assertSame($before, file_get_contents($this->crontab()));
    }

    /** Saving a job unchanged is not a duplicate of itself. */
    public function test_an_update_that_keeps_the_jobs_own_schedule_and_command_still_saves(): void
    {
        $cron = $this->cron();
        $job = $cron->create($this->schedule('echo c'));
        $cron->create($this->schedule('echo d'));

        $updated = $cron->update($job['hash'], $this->schedule('echo c'));

        $this->assertSame($job, $updated);
        $this->assertCount(2, $cron->list());
    }

    public function test_a_job_in_a_service_lists_with_its_service_command_and_hash(): void
    {
        $cron = $this->cron();
        $command = 'php artisan schedule:run >> /app/storage/logs/cron.log 2>&1 # 100%';

        $created = $cron->create(['service' => 'app'] + $this->schedule($command));

        $this->assertSame(['app', $command], [$created['service'], $created['command']]);
        $this->assertSame([$created], $cron->list());
        $this->assertSame(
            'MAILTO=""'."\n".'*/5 * * * * ' . AccountCron::command('app', $command) . "\n",
            file_get_contents($this->crontab())
        );

        $updated = $cron->update($created['hash'], ['service' => 'worker'] + $this->schedule($command));
        $this->assertSame([$updated], $cron->list());
        $this->assertSame('worker', $updated['service']);
        $this->assertNotSame($created['hash'], $updated['hash']);
    }

    public function test_a_job_without_a_service_lists_a_null_service(): void
    {
        $created = $this->cron()->create($this->schedule('echo a'));

        $this->assertNull($created['service']);
    }

    /**
     * An MCP tool dispatches to the router without TrimStrings, so padded
     * fields reach the request as sent. Trimmed there, the job is written as
     * one clean line and lists back under the hash create returned.
     */
    public function test_a_padded_job_is_trimmed_and_lists_back_with_the_same_hash(): void
    {
        $params = $this->validated(CronJobStoreRequest::class, [
            'command' => " echo a >> /tmp/a 2>&1\n",
            'minute' => ' */5 ',
            'hour' => "9,17\n",
            'day_of_month' => "\t*",
            'month' => '*',
            'day_of_week' => ' mon-fri',
        ]);
        $this->assertSame([], CronSchedule::errors($params));

        $cron = $this->cron();
        $created = $cron->create($params);

        $this->assertSame(
            'MAILTO=""'."\n".'*/5 9,17 * * mon-fri '.CronRunner::command('echo a >> /tmp/a 2>&1')."\n",
            file_get_contents($this->crontab())
        );
        $this->assertSame([$created], $cron->list());
        $this->assertTrue($cron->exists($created['hash']));

        $updated = $cron->update($created['hash'], $this->validated(CronJobUpdateRequest::class, [
            'command' => 'echo b ',
            'minute' => '0 ',
            'hour' => ' 1,2',
            'day_of_month' => '*',
            'month' => '*',
            'day_of_week' => '*',
        ]));
        $this->assertSame([$updated], $cron->list());
    }

    /** cron ends a command at its first unescaped `%`, so the job ran cut off while the API listed it whole. */
    public function test_a_percent_is_written_out_of_crons_reach(): void
    {
        $created = $this->cron()->create($this->schedule('date +%F > /tmp/day'));

        $this->assertStringNotContainsString('%', file_get_contents($this->crontab()));
        $this->assertSame('date +%F > /tmp/day', $created['command']);
    }

    public function test_an_escaped_percent_written_by_hand_lists_as_a_percent(): void
    {
        file_put_contents($this->crontab(), "0 1 * * * date +\\%F > /tmp/day\n");

        $this->assertSame('date +%F > /tmp/day', $this->cron()->list()[0]['command']);
    }

    public function test_a_backslash_before_a_percent_is_refused_under_the_command(): void
    {
        try {
            $this->validated(CronJobStoreRequest::class, $this->schedule('printf "\\%s"'));
            $this->fail('expected the request to refuse the command');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('command', $e->errors());
        }
    }

    public function test_whitespace_inside_a_field_is_refused_rather_than_written(): void
    {
        // Trimming takes the ends; the spaces inside are refused under the field.
        try {
            $this->validated(CronJobStoreRequest::class, ['hour' => ' 9 , 17 '] + $this->schedule('echo a'));
            $this->fail('expected the request to refuse the schedule');
        } catch (ValidationException $e) {
            $this->assertSame(['hour' => ['Whitespace is not allowed inside a field']], $e->errors());
        }
    }

    /**
     * cron answers a failing job's output to the bare account name, which the mail server refuses: the crontab turns
     * that mail off and calls the runner, which writes the run to the account's cron log.
     */
    public function test_the_crontab_turns_mail_off_and_writes_every_job_through_the_runner(): void
    {
        $this->cron()->create($this->schedule('date +%F > /tmp/day'));

        $this->assertSame(
            'MAILTO=""'."\n".'*/5 * * * * '.CronRunner::command('date +%F > /tmp/day')."\n",
            file_get_contents($this->crontab())
        );
        $script = file_get_contents($this->root . '/engine/users/alice/entrypoint-init.d/' . CronRunner::RUNNER_FILE);
        $this->assertStringContainsString('log=' . $this->root . '/home/alice/.panelalpha/cron/cron.log', $script);
        $this->assertStringNotContainsString('__LOG__', $script);
    }

    /** A job written before the runner existed is rewritten through it, and still lists as the command it was. */
    public function test_a_job_written_before_the_runner_is_rewritten_through_it(): void
    {
        file_put_contents($this->crontab(), "*/5 * * * * date +\\%F > /tmp/day\n");

        $cron = $this->cron();
        $this->assertSame('date +%F > /tmp/day', $cron->list()[0]['command']);

        $cron->create($this->schedule('echo new'));

        $contents = file_get_contents($this->crontab());
        $this->assertStringContainsString('*/5 * * * * '.CronRunner::command('date +%F > /tmp/day'), $contents);
        $this->assertStringContainsString('*/5 * * * * '.CronRunner::command('echo new'), $contents);
        $this->assertSame(['date +%F > /tmp/day', 'echo new'], array_column($cron->list(), 'command'));
    }

    /** Debian cron reads 999 characters of a command, so a long job in base64 behind the runner would be cut and dropped. */
    public function test_a_job_too_long_for_the_runner_keeps_the_line_it_ran_on_and_says_so(): void
    {
        $long = 'php /home/alice/run.php --date=$(date +\\%F)'.str_repeat(' --flag', 100);
        file_put_contents($this->crontab(), "0 1 * * * {$long}\n");
        Log::spy();

        $cron = $this->cron();
        $cron->create($this->schedule('echo new'));

        $contents = file_get_contents($this->crontab());
        $this->assertStringContainsString("\n0 1 * * * {$long}\n", $contents);
        $this->assertStringNotContainsString(base64_encode(str_replace('\\%', '%', $long)), $contents);
        $this->assertStringContainsString('*/5 * * * * '.CronRunner::command('echo new'), $contents);
        $this->assertSame([str_replace('\\%', '%', $long), 'echo new'], array_column($cron->list(), 'command'));
        Log::shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message): bool => str_starts_with($message, 'alice: a cron job longer than 640 bytes keeps its own line')
        );
    }

    /**
     * A suspended project's crontab holds its jobs as comments cron skips, still listed as they were; unsuspended,
     * they are written back as cron reads them.
     */
    public function test_a_suspended_projects_jobs_stay_listed_but_cron_reads_them_as_comments(): void
    {
        $created = [$this->cron()->create($this->schedule('echo a')), $this->cron()->create($this->schedule('echo b'))];
        $running = file_get_contents($this->crontab());

        $this->cron('suspended')->rewrite();

        $suspended = file_get_contents($this->crontab());
        $jobLines = array_values(array_filter(explode("\n", $suspended), static fn (string $line): bool => str_contains($line, CronRunner::RUNNER)));
        $this->assertCount(2, $jobLines);
        foreach ($jobLines as $line) {
            $this->assertStringStartsWith('#', $line, 'cron would run a suspended project\'s job');
        }
        $this->assertSame($created, $this->cron('suspended')->list());
        $this->assertSame($created, $this->cron()->list());

        $this->cron()->rewrite();

        $this->assertSame($running, file_get_contents($this->crontab()));
    }

    /**
     * The account can make its cron log directory a link, which the broker refuses to follow. A suspend wrote nothing
     * then and its jobs kept running; the jobs are commented out all the same, since a suspended job needs no runner.
     */
    public function test_a_suspend_comments_the_jobs_out_even_when_the_log_directory_is_refused(): void
    {
        $this->cron()->create($this->schedule('echo a'));
        $this->cron()->create($this->schedule('echo b'));
        $this->refused = Privileged::files()->changeOwner('1500:1501', $this->logDir());

        $this->cron('suspended')->rewrite();

        $jobLines = array_values(array_filter(
            explode("\n", (string) file_get_contents($this->crontab())),
            static fn (string $line): bool => str_contains($line, 'echo') || str_contains($line, CronRunner::RUNNER),
        ));
        $this->assertCount(2, $jobLines);
        foreach ($jobLines as $line) {
            $this->assertStringStartsWith('#', $line, 'cron would run a suspended project\'s job');
        }
    }

    /** Not suspended, a refused log directory still refuses the write and leaves the crontab as it was. */
    public function test_an_active_projects_rewrite_still_refuses_a_log_directory_the_broker_refuses(): void
    {
        $this->cron()->create($this->schedule('echo a'));
        $before = file_get_contents($this->crontab());
        $this->refused = Privileged::files()->changeOwner('1500:1501', $this->logDir());

        try {
            $this->cron()->rewrite();
            $this->fail('A refused log directory was taken.');
        } catch (ProblemException $e) {
            $this->assertSame(CronRunner::LOG_DIR_REFUSED, $e->problems[0]['code']);
        }
        $this->assertSame($before, file_get_contents($this->crontab()));
    }

    private function logDir(): string
    {
        return dirname($this->root . '/home/alice/' . CronRunner::LOG);
    }

    /** The runner's lock file per command in ~/.panelalpha/cron is removed with the last job that runs that command. */
    public function test_a_lock_goes_with_the_last_job_that_takes_it(): void
    {
        $cron = $this->cron();
        $a = $cron->create($this->schedule('echo a'));
        $b = $cron->create($this->schedule('echo b'));
        $hourly = $cron->create(['minute' => '0'] + $this->schedule('echo b'));
        $this->calls = [];

        $moved = $cron->update($a['hash'], ['minute' => '1'] + $this->schedule('echo a'));
        $this->assertSame([], $this->lockRemovals(), 'a new schedule keeps the command, and so its lock');

        $cron->update($moved['hash'], $this->schedule('echo c'));
        $cron->delete($b['hash']);
        $this->assertSame([CronRunner::lockFile('echo a')], $this->lockRemovals(), 'another job still runs echo b');

        $cron->delete($hourly['hash']);
        $this->assertSame([CronRunner::lockFile('echo a'), CronRunner::lockFile('echo b')], $this->lockRemovals());
        $this->assertSame(
            ['1500', '1501', $this->root . '/home/alice', CronRunner::LOG_DIR, CronRunner::lockFile('echo b')],
            array_slice($this->calls[array_key_last($this->calls)], -5),
        );
    }

    /** @return list<string> the lock files the broker was asked to remove */
    private function lockRemovals(): array
    {
        return array_values(array_map(
            static fn (array $call): string => (string) end($call),
            array_filter($this->calls, static fn (array $call): bool => in_array('account.removeFileBelow', $call, true)),
        ));
    }

    public function test_hand_written_lines_still_parse(): void
    {
        file_put_contents($this->crontab(), "# a comment\n\n*/5\t* * * *   echo tab\n@daily echo daily\n");

        $jobs = $this->cron()->list();

        $this->assertSame(['*/5', 'echo tab'], [$jobs[0]['minute'], $jobs[0]['command']]);
        $this->assertSame(['0', '0', 'echo daily'], [$jobs[1]['minute'], $jobs[1]['hour'], $jobs[1]['command']]);
    }

    private function assertDuplicateRefused(callable $write, string $existing): void
    {
        try {
            $write();
            $this->fail('expected the duplicate job to be refused');
        } catch (ProblemException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('duplicate_cron_job', $e->problems[0]['code']);
            $this->assertSame('command', $e->problems[0]['field']);
            $this->assertSame($existing, $e->problems[0]['hash']);
        }
    }

    /** @return array{command: string, minute: string, hour: string, day_of_month: string, month: string, day_of_week: string} */
    private function schedule(string $command): array
    {
        return [
            'command' => $command,
            'minute' => '*/5',
            'hour' => '*',
            'day_of_month' => '*',
            'month' => '*',
            'day_of_week' => '*',
        ];
    }

    /**
     * The request as the router resolves it, without the HTTP middleware.
     *
     * @param class-string<FormRequest> $class
     * @param array<string, string> $payload
     * @return array{command: string, minute: string, hour: string, day_of_month: string, month: string, day_of_week: string}
     */
    private function validated(string $class, array $payload): array
    {
        $request = $class::create('/', 'POST', $payload);
        $request->setContainer($this->app)->setRedirector($this->app->make('redirect'));
        $request->validateResolved();

        /** @var array{command: string, minute: string, hour: string, day_of_month: string, month: string, day_of_week: string} */
        return $request->validated();
    }

    private function crontab(): string
    {
        return $this->root . '/engine/users/alice/crontabs/www-data';
    }

    private function cron(string $status = 'active'): Cron
    {
        $user = new User();
        $user->username = 'alice';
        $user->status = $status;
        $user->setDetails(['template' => 'default', 'UID' => 1500, 'GID' => 1501]);
        $record = function (array $cmd): void {
            $this->calls[] = $cmd;
            if ($cmd === $this->refused) {
                throw new \RuntimeException("pa-root: refused: '{$this->logDir()}' is a symlink");
            }
        };

        $system = new class ($this->root, $record) extends System {
            public function __construct(private string $root, private \Closure $record)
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

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                ($this->record)((array) $cmd);

                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                ($this->record)((array) $cmd);

                return new Process(['true']);
            }

            public function filesystem(): Filesystem
            {
                return new class ($this) extends Filesystem {
                    public function fileGetContents(string $path): string
                    {
                        return (string) file_get_contents($path);
                    }

                    public function filePutContents(string $path, string $contents, ?string $chown = null, ?string $chmod = null): void
                    {
                        file_put_contents($path, $contents);
                    }

                    public function writeFileReplacingPath(string $path, string $contents, ?string $chown = null, ?string $chmod = null): void
                    {
                        @mkdir(dirname($path), 0777, true);
                        file_put_contents($path, $contents);
                    }
                };
            }
        };

        return $system->project($user)->cron();
    }
}
