<?php

namespace App\System\Project;

use App\Exceptions\DockerErrorException;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * The total a `du -s` run as the account printed.
 *
 * `du` counts what the account can read. A folder in the tree it cannot read (a cache store another user owns, the
 * engine's root-only ~/.panelalpha) makes it exit 1, but it still prints the total of everything else: that is the
 * figure a usage count is for, so it is taken. Anything else `du` complains about is still a failure.
 */
final class DiskUsage
{
    private const int SOME_FILES_UNREADABLE = 1;

    /** du's own words for a folder or file it was not allowed to read. */
    private const string UNREADABLE = '/^du: cannot (read directory|open directory|access) .+: Permission denied$/';

    /**
     * @return string the first column of du's output, its total
     *
     * @throws DockerErrorException|\Exception when du did not finish its count
     */
    public static function total(Process $process): string
    {
        $total = trim(Str::before($process->getOutput(), "\t"));
        if ($process->isSuccessful() || self::countedAllItCouldRead($process, $total)) {
            return $total;
        }

        throw DockerErrorException::orPlainFailure($process->getErrorOutput() ?: $process->getOutput());
    }

    private static function countedAllItCouldRead(Process $process, string $total): bool
    {
        if ($process->getExitCode() !== self::SOME_FILES_UNREADABLE || ! ctype_digit($total)) {
            return false;
        }

        $complaints = array_values(array_filter(
            array_map(trim(...), explode("\n", $process->getErrorOutput())),
            static fn (string $line): bool => $line !== ''
        ));
        foreach ($complaints as $line) {
            if (preg_match(self::UNREADABLE, $line) !== 1) {
                return false;
            }
        }

        return $complaints !== [];
    }
}
