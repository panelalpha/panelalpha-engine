<?php

namespace App\System\Project;

use App\Exceptions\DockerErrorException;
use App\Exceptions\ProblemException;
use App\System\Privileged;
use App\System\Project as UserProject;
use App\System\Project\Dind\AccountCron;
use Dsc\Cron\Crontab;
use Dsc\Cron\Job;
use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class Cron
{
    /** cron answers a job's output to the account's bare name, which the MTA refuses: the mail is off and the log has it. */
    private const MAIL_OFF = 'MAILTO=""';

    /**
     * A suspended project's jobs stay in its crontab behind this, which cron reads as a comment: suspending only
     * switched the sites to the suspended page, and cron kept running every job. The list still shows them, and
     * unsuspend writes them back as they were.
     */
    private const SUSPENDED = '#suspended# ';

    public function __construct(
        private readonly UserProject $project,
    ) {}

    public function crontabPath(): string
    {
        return $this->project->projectDirPath().'/crontabs/www-data';
    }

    /**
     * @throws DockerErrorException
     */
    public function ensureCrontabFile(?string $chown = null): void
    {
        $file = $this->crontabPath();
        $system = $this->project->system();
        if (! is_file($file)) {
            $system->exec(Privileged::files()->touch($file));
        }
        $chown = $chown ?? '33:33';
        $system->exec(Privileged::files()->changeOwner($chown, $file));
        $system->exec(Privileged::files()->changeMode('600', $file));
    }

    /**
     * @return array<array{
     *   hash: string,
     *   command: string,
     *   service: ?string,
     *   minute: string,
     *   hour: string,
     *   day_of_month: string,
     *   month: string,
     *   day_of_week: string
     * }>
     */
    public function list(): array
    {
        if (! $this->hasCrontab()) {
            return [];
        }
        $crontab = $this->loadCrontab();

        $jobs = [];
        foreach ($crontab->getJobs() as $job) {
            $jobs[] = $this->jobToArray($job);
        }

        return $jobs;
    }

    /** The crontab as written, empty before the deploy that creates it. */
    public function contents(): string
    {
        return $this->hasCrontab() ? $this->project->system()->filesystem()->fileGetContents($this->crontabPath()) : '';
    }

    public function exists(string $hash): bool
    {
        foreach ($this->list() as $job) {
            if ($job['hash'] === $hash) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{
     *   command: string,
     *   service?: string,
     *   minute: string,
     *   hour: string,
     *   day_of_month: string,
     *   month: string,
     *   day_of_week: string
     * } $params
     * @return array{
     *   hash: string,
     *   command: string,
     *   service: ?string,
     *   minute: string,
     *   hour: string,
     *   day_of_month: string,
     *   month: string,
     *   day_of_week: string
     * }
     */
    public function create(array $params): array
    {
        $this->ensureWritableCrontab();
        $this->assertServiceExists($params);
        $crontab = $this->loadCrontab();

        $job = new Job;
        $job->setCommand($this->commandLine($params));
        self::schedule($job, $params);
        $job->setActive();

        self::assertNotDuplicate($crontab, $job, null);
        $crontab->addJob($job);

        $this->persistCrontab($crontab);

        return $this->jobToArray($job);
    }

    /**
     * @return array{
     *   hash: string,
     *   command: string,
     *   service: ?string,
     *   minute: string,
     *   hour: string,
     *   day_of_month: string,
     *   month: string,
     *   day_of_week: string
     * }
     *
     * @throws Exception
     */
    public function delete(string $hash): array
    {
        $crontab = $this->loadCrontab();

        /** @var Job $job */
        $job = $crontab->getJobByHash($hash);
        $crontab->removeJob($job);

        $this->persistCrontab($crontab);
        $this->forgetLock($job->getCommand(), $crontab);

        return $this->jobToArray($job);
    }

    /**
     * @param array{
     *   command: string,
     *   service?: string,
     *   minute: string,
     *   hour: string,
     *   day_of_month: string,
     *   month: string,
     *   day_of_week: string
     * } $params
     * @return array{
     *   hash: string,
     *   command: string,
     *   service: ?string,
     *   minute: string,
     *   hour: string,
     *   day_of_month: string,
     *   month: string,
     *   day_of_week: string
     * }
     *
     * @throws Exception
     */
    public function update(string $hash, array $params): array
    {
        $crontab = $this->loadCrontab();

        $this->assertServiceExists($params);

        /** @var Job $job */
        $job = $crontab->getJobByHash($hash);
        $previous = $job->getCommand();

        $job->setCommand($this->commandLine($params));
        self::schedule($job, $params);
        $job->setActive();

        // The crontab keys its jobs by hash, so a job identical to another would replace it: refused, as on create.
        self::assertNotDuplicate($crontab, $job, $hash);
        $crontab->removeJobByHash($hash);
        $crontab->addJob($job);

        $this->persistCrontab($crontab);
        if ($previous !== $job->getCommand()) {
            $this->forgetLock($previous, $crontab);
        }

        return $this->jobToArray($job);
    }

    /**
     * The runner keeps a lock file per command in the log's directory, and every job deleted or given another command
     * left its lock there for good. It goes once no job left takes the same lock; the job is gone either way, so a lock
     * that cannot be removed is only logged.
     */
    private function forgetLock(string $stored, Crontab $remaining): void
    {
        $lock = self::lockFile($stored);
        if ($lock === null) {
            return;
        }
        foreach ($remaining->getJobs() as $job) {
            if (self::lockFile($job->getCommand()) === $lock) {
                return;
            }
        }
        try {
            [$uid, $gid] = $this->project->userModel()->linuxIds();
            $this->project->system()->exec(
                Privileged::account()->removeFileBelow($uid, $gid, $this->project->homeDirPath(), CronRunner::LOG_DIR, $lock)
            );
        } catch (\Throwable $e) {
            Log::warning("{$this->project->username()}: could not remove the cron lock ~/".CronRunner::LOG_DIR."/{$lock}: ".$e->getMessage());
        }
    }

    /** The lock the runner takes for the job $stored is the line of, or null for a line no runner runs. */
    private static function lockFile(string $stored): ?string
    {
        $inService = AccountCron::parse($stored);
        if ($inService !== null) {
            return AccountCron::lockFile($inService['service'], $inService['command']);
        }
        $command = CronRunner::parse($stored);

        return $command === null ? null : CronRunner::lockFile($command);
    }

    /**
     * The crontab keys its jobs by hash, which is the schedule and the command: a second job with both the same
     * replaced the first one and answered success, so one line disappeared. `$own` is the job being updated, which
     * may keep its own schedule and command.
     *
     * @throws ProblemException
     */
    private static function assertNotDuplicate(Crontab $crontab, Job $job, ?string $own): void
    {
        // Job::getHash() is documented as returning a Job; it returns the hash string.
        /** @var string $hash */
        $hash = $job->getHash();
        if ($hash !== $own && array_key_exists($hash, $crontab->getJobs())) {
            throw ProblemException::one(
                'command',
                'duplicate_cron_job',
                'A cron job with this schedule and command already exists.',
                ['hash' => $hash],
            );
        }
    }

    /**
     * @param  array{minute: string, hour: string, day_of_month: string, month: string, day_of_week: string}  $params
     */
    private static function schedule(Job $job, array $params): void
    {
        $job->setMinute($params['minute']);
        $job->setHour($params['hour']);
        $job->setDayOfMonth($params['day_of_month']);
        $job->setMonth(self::writableNames($params['month']));
        $job->setDayOfWeek(self::writableNames($params['day_of_week']));
    }

    /**
     * cron reads month and weekday names in any case and the API takes `jan` and `mon`, but the job writer wants at
     * least one digit, `*`, `,`, `/`, `-` or capital in the field and throws on a bare lower-case name. That field is
     * written in capitals; any other keeps the case it was sent in, and so its hash.
     */
    private static function writableNames(string $field): string
    {
        return preg_match('/[\*,\/\-0-9A-Z]/', $field) === 1 ? $field : strtoupper($field);
    }

    /**
     * A job in a service names it on the line with the command in base64; a classic account's job calls the runner that
     * logs it the same way, and any other command is written as cron reads it.
     *
     * @param  array{command: string, service?: string}  $params
     */
    private function commandLine(array $params): string
    {
        if (isset($params['service'])) {
            return AccountCron::command($params['service'], $params['command']);
        }

        return $this->logsToFile()
            ? CronRunner::command($params['command'])
            : self::storedCommand($params['command']);
    }

    /** cron ends a command at its first unescaped `%`, so every one is escaped on the way in. */
    private static function storedCommand(string $command): string
    {
        return str_replace('%', '\\%', $command);
    }

    private static function listedCommand(string $stored): string
    {
        return str_replace('\\%', '%', $stored);
    }

    /**
     * @param  array{service?: string}  $params
     *
     * @throws ProblemException
     */
    private function assertServiceExists(array $params): void
    {
        $runtime = $this->project->runtime();
        if (isset($params['service']) && $runtime instanceof Dind) {
            $runtime->assertServiceExists($params['service']);
        }
    }

    /** The deploy that renders the account writes the crontab, so none before it means no jobs. */
    private function hasCrontab(): bool
    {
        return is_file($this->crontabPath());
    }

    /**
     * Before the first deploy there is no account to load a job into, and that
     * deploy creates the crontab; after it, a lost crontab is created as setup does.
     *
     * @throws ProblemException
     * @throws DockerErrorException
     */
    private function ensureWritableCrontab(): void
    {
        if ($this->hasCrontab()) {
            return;
        }
        if (! $this->project->exists()) {
            throw ProblemException::conflict(
                'project',
                'project_not_deployed',
                "Project '{$this->project->username()}' has not been deployed yet, and its first deploy creates the crontab. "
                    .'Add the cron job once that deploy has finished.',
            );
        }
        $this->ensureCrontabFile($this->project->model()->getChownString());
    }

    private function loadCrontab(): Crontab
    {
        $crontab = new Crontab;
        $contents = $this->project->system()->filesystem()->fileGetContents($this->crontabPath());
        foreach (explode("\n", $contents) as $line) {
            $line = trim($line);
            if (str_starts_with($line, self::SUSPENDED)) {
                $line = trim(substr($line, strlen(self::SUSPENDED)));
            }
            if ($line === '' || str_starts_with($line, '#') || self::isSetting($line)) {
                continue;
            }
            $crontab->addJob(self::parseLine($line));
        }

        return $crontab;
    }

    /**
     * The crontab with every job behind `# `, for a copy that must not run its source's jobs beside it, and those jobs.
     *
     * @return array{crontab: string, jobs: list<string>}
     */
    public static function disabled(string $contents): array
    {
        $lines = [];
        $jobs = [];
        foreach (explode("\n", $contents) as $line) {
            $job = self::jobOn($line);
            $lines[] = $job === null ? $line : '# '.$job;
            if ($job !== null) {
                $jobs[] = self::described($job);
            }
        }

        return ['crontab' => implode("\n", $lines), 'jobs' => $jobs];
    }

    /** The job a crontab line holds, suspended or not; null for a blank line, a comment or a setting. */
    private static function jobOn(string $line): ?string
    {
        $line = trim($line);
        if (str_starts_with($line, self::SUSPENDED)) {
            $line = trim(substr($line, strlen(self::SUSPENDED)));
        }

        return $line === '' || str_starts_with($line, '#') || self::isSetting($line) ? null : $line;
    }

    /** A job line as its schedule and the command the API lists, with its service; the line itself when it does not parse. */
    private static function described(string $line): string
    {
        try {
            $job = self::parseLine($line);
        } catch (\Throwable) {
            return $line;
        }
        $stored = $job->getCommand();
        $inService = AccountCron::parse($stored);
        $command = $inService !== null ? $inService['command'] : (CronRunner::parse($stored) ?? self::listedCommand($stored));
        $schedule = implode(' ', [$job->getMinute(), $job->getHour(), $job->getDayOfMonth(), $job->getMonth(), $job->getDayOfWeek()]);

        return "{$schedule} {$command}".($inService !== null ? " (service {$inService['service']})" : '');
    }

    /** `MAILTO=""` and the like are the crontab's settings, not one of its jobs. */
    private static function isSetting(string $line): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*\s*=/', $line) === 1;
    }

    /**
     * Five schedule fields, then the command as written: Job::parse() cuts `>>`, `2>>` and `#` out, so a job read back
     * differed (shorter, new hash, `2>&1` re-added per write); `@daily` and the like, never API-written, are left to it.
     */
    private static function parseLine(string $line): Job
    {
        $parts = preg_split('/\s+/', trim($line), 6);
        if ($parts === false || count($parts) < 6 || str_starts_with($parts[0], '@')) {
            return Job::parse($line);
        }

        $job = new Job;
        $job->setMinute($parts[0]);
        $job->setHour($parts[1]);
        $job->setDayOfMonth($parts[2]);
        $job->setMonth(self::writableNames($parts[3]));
        $job->setDayOfWeek(self::writableNames($parts[4]));
        $job->setCommand($parts[5]);
        $job->setActive();

        return $job;
    }

    /**
     * Writes the crontab again in the current format. It reads and writes back the whole crontab, so it holds
     * {@see CrontabLock} like a create does.
     *
     * @throws ProblemException 409 `crontab_busy` when another change does not finish in time
     */
    public function rewrite(): void
    {
        CrontabLock::hold($this->project->username(), function (): void {
            if (! $this->hasCrontab()) {
                return;
            }
            $this->persistCrontab($this->loadCrontab());
        });
    }

    private function persistCrontab(Crontab $crontab): void
    {
        $this->project->system()->filesystem()->filePutContents(
            $this->crontabPath(),
            $this->rendered($crontab),
        );
    }

    /** A classic account's jobs go through the runner that logs them, under the line that keeps cron from mailing them. */
    private function rendered(Crontab $crontab): string
    {
        if (! $this->logsToFile()) {
            return $this->jobLines($crontab).PHP_EOL;
        }

        $this->installRunner();
        foreach ($crontab->getJobs() as $job) {
            if (AccountCron::parse($job->getCommand()) === null) {
                $this->logThroughTheRunner($job);
            }
        }

        return self::MAIL_OFF.PHP_EOL.$this->jobLines($crontab).PHP_EOL;
    }

    /**
     * A suspended project's jobs are written as comments, which need no runner: the account can make the runner's log
     * directory unusable, and that must not keep its jobs running through a suspension.
     */
    private function installRunner(): void
    {
        try {
            (new CronRunner($this->project))->install();
        } catch (Exception $e) {
            if (! $this->project->model()->isSuspended()) {
                throw $e;
            }
            Log::warning("{$this->project->username()}: the cron runner could not be installed, the suspended jobs are written as comments anyway: ".$e->getMessage());
        }
    }

    /** The jobs as cron reads them, each behind {@see SUSPENDED} while the project is suspended. */
    private function jobLines(Crontab $crontab): string
    {
        $lines = $crontab->render();
        if ($lines === '' || ! $this->project->model()->isSuspended()) {
            return $lines;
        }

        return implode(PHP_EOL, array_map(static fn (string $line): string => self::SUSPENDED.$line, explode(PHP_EOL, $lines)));
    }

    /**
     * A job written before this engine version gets the runner form too, unless its command is too long for cron to
     * read it in base64: that one keeps the line it ran on, unlogged, and the write says so.
     */
    private function logThroughTheRunner(Job $job): void
    {
        $stored = $job->getCommand();
        $command = CronRunner::parse($stored) ?? self::listedCommand($stored);
        if (CronRunner::fits($command)) {
            $job->setCommand(CronRunner::command($command));

            return;
        }
        Log::warning(
            "{$this->project->username()}: a cron job longer than ".CronRunner::MAX_COMMAND_BYTES
                .' bytes keeps its own line and its runs are not logged: '.Str::limit($command, 80)
        );
    }

    /** A classic account's cron has no mail transport its jobs could reach, so their output goes to the runner's log. */
    private function logsToFile(): bool
    {
        return ! $this->project->runsInDind();
    }

    /**
     * @return array{
     *   hash: string,
     *   command: string,
     *   service: ?string,
     *   minute: string,
     *   hour: string,
     *   day_of_month: string,
     *   month: string,
     *   day_of_week: string
     * }
     */
    private function jobToArray(Job $job): array
    {
        $stored = $job->getCommand();
        $inService = AccountCron::parse($stored);
        $logged = $inService === null ? CronRunner::parse($stored) : null;

        return [
            'hash' => $job->getHash(),
            'command' => $inService['command'] ?? $logged ?? self::listedCommand($stored),
            'service' => $inService['service'] ?? null,
            'minute' => $job->getMinute(),
            'hour' => $job->getHour(),
            'day_of_month' => $job->getDayOfMonth(),
            'month' => $job->getMonth(),
            'day_of_week' => $job->getDayOfWeek(),
        ];
    }
}
