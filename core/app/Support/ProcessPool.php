<?php

namespace App\Support;

use Symfony\Component\Process\Process;

/**
 * Runs commands at most $concurrency at a time and hands each one back as it finishes, its output whole, so the
 * lines of commands running side by side never interleave.
 */
class ProcessPool
{
    /** How often a running command is looked at. */
    private const POLL_MICROSECONDS = 100_000;

    /**
     * @param  array<string, list<string>>  $commands  argv by a key the caller knows it by
     * @param  callable(string, int, string, float): void  $finished  key, exit code, output (stdout then stderr), seconds
     */
    public function run(array $commands, int $concurrency, callable $finished): void
    {
        $concurrency = max(1, $concurrency);
        $waiting = $commands;
        /** @var array<string, array{Process, float}> $running */
        $running = [];

        while ($waiting !== [] || $running !== []) {
            while ($waiting !== [] && count($running) < $concurrency) {
                $key = (string) array_key_first($waiting);
                $process = $this->process($waiting[$key]);
                unset($waiting[$key]);
                $process->start();
                $running[$key] = [$process, microtime(true)];
            }

            foreach ($running as $key => [$process, $started]) {
                if ($process->isRunning()) {
                    continue;
                }
                unset($running[$key]);
                $finished(
                    (string) $key,
                    $process->getExitCode() ?? 1,
                    $process->getOutput().$process->getErrorOutput(),
                    microtime(true) - $started,
                );
            }

            if ($running !== []) {
                usleep(self::POLL_MICROSECONDS);
            }
        }
    }

    /** @param  list<string>  $argv */
    protected function process(array $argv): Process
    {
        $process = new Process($argv);
        $process->setTimeout(null);

        return $process;
    }
}
