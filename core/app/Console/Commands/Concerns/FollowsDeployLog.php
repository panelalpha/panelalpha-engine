<?php

namespace App\Console\Commands\Concerns;

use App\Lib\Deploy\DeployLog\DeployLineFormat;
use App\Lib\Deploy\DeployLog\DeployLogger;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints the deploy log as the pipeline writes it, subscribed to the process-local DeployLogStream, so nothing
 * is polled or missed.
 *
 * `--quiet-deploy` turns it off; `--verbose` adds the subprocess output. Under `--json` the log goes to stderr,
 * so stdout carries only the JSON.
 */
trait FollowsDeployLog
{
    protected function followDeployLog(): void
    {
        if ($this->option('quiet-deploy')) {
            return;
        }

        $out = $this->deployOutput();
        $verbose = $this->output->isVerbose();
        $startedAt = 0;

        DeployLogger::streamTo(function (array $frame) use ($out, &$startedAt, $verbose): void {
            if (($frame['type'] ?? null) !== 'line') {
                return;
            }
            if ($startedAt === 0) {
                $startedAt = (int) ($frame['ts'] ?? time());
            }

            $line = DeployLineFormat::line($frame, $startedAt, $verbose);
            if ($line !== null) {
                $out->writeln($line);
            }
        });
    }

    protected function stopFollowingDeployLog(): void
    {
        DeployLogger::stopStreaming();
    }

    /** stderr under --json, so stdout carries the JSON and nothing else. */
    protected function deployOutput(): OutputInterface
    {
        $out = $this->output->getOutput();
        $json = (bool) $this->option('json');

        return $json && $out instanceof ConsoleOutputInterface ? $out->getErrorOutput() : $out;
    }
}
