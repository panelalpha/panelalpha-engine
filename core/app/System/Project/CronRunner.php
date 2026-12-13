<?php

namespace App\System\Project;

use App\Exceptions\ProblemException;
use App\System\Privileged;
use App\System\Project as UserProject;

/**
 * A classic account's cron has no mail transport it can reach: a job's line calls this script, which runs the command
 * and appends its output, with the time and the exit status, to the log a container project's cron writes too.
 */
final class CronRunner
{
    public const RUNNER_FILE = 'cron-run';

    public const RUNNER = '/entrypoint-init.d/'.self::RUNNER_FILE;

    /** The directory in the account user's home the runs are logged in, as a container project's cron logs them too. */
    public const LOG_DIR = '.panelalpha/cron';

    public const LOG = self::LOG_DIR.'/cron.log';

    /** The command, base64 on the line, has to fit cron's 1000-character command with the runner in front. */
    public const MAX_COMMAND_BYTES = 640;

    private const MAX_LOG_BYTES = 1048576;

    /**
     * $1 the command in base64 (out of reach of cron's `%`): one run at a time, the log rolled to cron.log.1 past
     * MAX_LOG_BYTES, every note naming the command since a project's jobs share one log. The runner's ini sends PHP
     * warnings to stderr so they reach the log. The command does not inherit the lock's descriptor, so a background
     * process it leaves cannot block later runs.
     */
    public const RUNNER_SCRIPT = <<<'SH'
        set -u
        encoded=$1
        command=$(printf '%s' "$encoded" | base64 -d 2>/dev/null) || exit 0
        log=__LOG__
        dir=${log%/*}
        mkdir -p "$dir" || exit 0
        note() { printf '%s %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$1" >> "$log"; }
        [ "$(stat -c %s "$log" 2>/dev/null || echo 0)" -lt __MAX_LOG_BYTES__ ] || mv -f "$log" "$log.1"
        exec 9> "$dir/$(printf '%s' "$encoded" | md5sum | cut -c1-32).lock"
        flock -n 9 || { note "skipped: the previous run has not finished: $command"; exit 0; }
        ini=$dir/php
        mkdir -p "$ini" && printf 'display_errors = stderr\n' > "$ini/panelalpha-cron.ini"
        __OUTPUT_OPEN__
        note "start: $command"
        PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-}:$ini" sh -c "$command" >&8 2>&1 8>&- 9>&-
        rc=$?
        __OUTPUT_CLOSE__
        note "exit $rc: $command"
        SH;

    /**
     * Caps the log while a run prints: the command writes into a FIFO and the copying cat may not grow the log past
     * OUTPUT_LIMIT_BLOCKS. The rest is read and discarded so the command is not killed, and the log says it was cut.
     * A background process may keep the FIFO open, so the runner waits for the copy only briefly and without the lock.
     * Where no FIFO can be made the run writes to the log directly.
     */
    public const OUTPUT_OPEN = <<<'SH'
        out=$dir/.output.$$
        rm -f "$out"
        if mkfifo "$out" 2>/dev/null; then
          { (ulimit -f __OUTPUT_LIMIT_BLOCKS__ 2>/dev/null; trap '' XFSZ; exec cat 2>/dev/null) >> "$log" || printf '\n[output cut: %s more bytes or so not logged, as the cron log is kept under %s bytes]\n' "$(wc -c | tr -d ' ')" __OUTPUT_LIMIT_BYTES__ >> "$log"; rm -f "$out"; } < "$out" 8>&- 9>&- &
          exec 8> "$out"
        else
          exec 8>> "$log"
        fi
        SH;

    /** MAX_LOG_BYTES, which rolls the log before a run, and room for the notes and the runs going at once, in ulimit -f's 512-byte blocks. */
    private const OUTPUT_LIMIT_BLOCKS = (self::MAX_LOG_BYTES + 65536) / 512;

    public const OUTPUT_CLOSE = <<<'SH'
        exec 8>&- 9>&-
        n=0; while [ -p "$out" ] && [ "$n" -lt 10 ]; do sleep 0.2 2>/dev/null; n=$((n+1)); done
        SH;

    public function __construct(
        private readonly UserProject $project,
    ) {}

    /** The crontab's command for a job that runs $command. */
    public static function command(string $command): string
    {
        return '/bin/sh '.self::RUNNER.' '.base64_encode($command);
    }

    /** The lock file in {@see LOG_DIR} the runner takes for $command, as its script names it. */
    public static function lockFile(string $command): string
    {
        return md5(base64_encode($command)).'.lock';
    }

    /** Whether cron reads the whole of {@see command()} for $command. */
    public static function fits(string $command): bool
    {
        return strlen($command) <= self::MAX_COMMAND_BYTES;
    }

    /** The command of a line {@see command()} wrote, or null for any other command. */
    public static function parse(string $stored): ?string
    {
        $pattern = '#^/bin/sh '.preg_quote(self::RUNNER, '#').' ([A-Za-z0-9+/]+={0,2})$#';
        if (preg_match($pattern, $stored, $match) !== 1) {
            return null;
        }
        $command = base64_decode($match[1], true);

        return $command === false ? null : $command;
    }

    public function runnerScript(): string
    {
        return strtr(self::withBoundedOutput(self::RUNNER_SCRIPT), [
            '__LOG__' => $this->logPath(),
            '__MAX_LOG_BYTES__' => (string) self::MAX_LOG_BYTES,
        ]);
    }

    /** $script with the {@see OUTPUT_OPEN} and {@see OUTPUT_CLOSE} it names put in, still to be given its log. */
    public static function withBoundedOutput(string $script): string
    {
        return strtr($script, [
            '__OUTPUT_OPEN__' => strtr(self::OUTPUT_OPEN, [
                '__OUTPUT_LIMIT_BLOCKS__' => (string) self::OUTPUT_LIMIT_BLOCKS,
                '__OUTPUT_LIMIT_BYTES__' => (string) (self::OUTPUT_LIMIT_BLOCKS * 512),
            ]),
            '__OUTPUT_CLOSE__' => self::OUTPUT_CLOSE,
        ]);
    }

    /** Puts the runner where the account's container mounts it and hands the log's directory to the account user. */
    public function install(): void
    {
        $this->project->system()->filesystem()->writeFileReplacingPath(
            $this->project->projectDirPath().'/entrypoint-init.d/'.self::RUNNER_FILE,
            $this->runnerScript(),
            null,
            '644',
        );
        $this->handLogDirectoryToTheAccount();
    }

    public function logPath(): string
    {
        return $this->project->homeDirPath().'/'.self::LOG;
    }

    public const LOG_DIR_REFUSED = 'cron_log_directory_refused';

    /** How the root broker words a request it will not run (exit 77), before the reason. */
    private const BROKER_REFUSED = '/:\s*refused:\s*(.+)$/s';

    /** The home is root's, so the account cannot make the directory its log goes in; the runner makes the log inside it. */
    private function handLogDirectoryToTheAccount(): void
    {
        $system = $this->project->system();
        $dir = dirname($this->logPath());
        try {
            $system->exec(Privileged::files()->makeDirectories($dir));
            $owner = $this->project->userModel()->getChownString();
            if ($owner !== null) {
                $system->exec(Privileged::files()->changeOwner($owner, $dir));
            }
            $system->exec(Privileged::files()->changeMode('755', $dir));
        } catch (\Exception $e) {
            throw self::refusalByTheAccount($e) ?? $e;
        }
    }

    /**
     * The account can leave a link where the log's directory goes, and the broker refuses to follow it. That is the
     * account's own doing, so it is a 409 with the reason rather than a bare 502.
     */
    private static function refusalByTheAccount(\Exception $e): ?ProblemException
    {
        if (preg_match(self::BROKER_REFUSED, trim($e->getMessage()), $match) !== 1) {
            return null;
        }

        return ProblemException::conflict(
            'cron',
            self::LOG_DIR_REFUSED,
            'The cron log directory ~/'.self::LOG_DIR.' cannot be used: '.trim($match[1]).'. Remove it from the home, '
                .'or make it a plain directory, and try again.',
        );
    }
}
