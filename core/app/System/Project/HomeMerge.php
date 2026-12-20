<?php

namespace App\System\Project;

use App\System as EngineSystem;
use App\System\Privileged;
use App\System\Privileged\AccountFiles;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * A classic restore that keeps the home's other files, merged by the account itself, as a directory it swaps for a
 * symlink would carry a root write anywhere; root only renames entries into the root-owned top level, never via a link.
 */
final class HomeMerge
{
    private const string EXTRACT_FROM_STDIN = 'exec "${@:2}" < "$1"';

    /** How the broker's merge names a directory it left out, relative to the home. */
    private const string SKIPPED = 'skipped, owned by another user: ';

    /** How much of a failed step's output its error keeps. */
    private const int OUTPUT_LINES = 5;

    private const int OUTPUT_CHARS = 1000;

    /** @var list<string> */
    private array $skipped = [];

    public function __construct(
        private readonly EngineSystem $system,
        private readonly string $home,
        private readonly string $uid,
        private readonly string $gid,
        private readonly int $timeout,
    ) {}

    /**
     * @return list<string> the directories already in the home that were left as they were, as the account does not own
     *                      them (a webserver's cache, a root-owned folder); each is logged
     */
    public function merge(string $archivePath, string $incomingDir): array
    {
        $this->skipped = [];
        $this->createIncoming($incomingDir);
        $this->extractAsAccount($archivePath, $incomingDir);

        $merged = [];
        foreach ($this->list($incomingDir) as $entry) {
            if ($entry === basename($incomingDir)) {
                continue;
            }
            if ($this->bothDirectories($incomingDir.'/'.$entry, $this->home.'/'.$entry)) {
                if ($this->ownedByAnotherUser($this->home.'/'.$entry)) {
                    $this->skip($this->home.'/'.$entry);
                } else {
                    $merged[] = $entry;
                }

                continue;
            }
            $this->replace($incomingDir, $entry);
        }

        if ($merged !== []) {
            $this->mergeAsAccount($incomingDir, $merged);
        }

        return $this->skipped;
    }

    private function skip(string $path): void
    {
        $this->skipped[] = $path;
        Log::warning("Restore left {$path} as it was: the account does not own it, so its files were not restored.");
    }

    private function createIncoming(string $incomingDir): void
    {
        $this->run(Privileged::files()->makeDirectory($incomingDir), 'Failed to create '.basename($incomingDir).' directory');
        $this->run(
            Privileged::files()->changeOwner("{$this->uid}:{$this->gid}", $incomingDir),
            'Failed to hand '.basename($incomingDir).' to the account',
        );
    }

    /** The engine reads the archive and the account's tar writes it, so the account never needs to reach the staged file. */
    private function extractAsAccount(string $archivePath, string $incomingDir): void
    {
        $this->run([
            'bash', '-c', self::EXTRACT_FROM_STDIN, 'bash', $archivePath,
            ...Privileged::account()->extractTarFromStdin((int) $this->uid, (int) $this->gid, $incomingDir),
        ], 'Failed to extract the backup as the account');
    }

    /**
     * A top-level entry that is not a directory on both sides is renamed into place; a link or file
     * already there is removed first, so the rename replaces it rather than following it.
     */
    private function replace(string $incomingDir, string $entry): void
    {
        $target = $this->home.'/'.$entry;
        if (! $this->isDirectory($target)) {
            $this->run(Privileged::files()->removeIfExists($target), "Failed to remove '{$entry}' before restoring it");
        }
        $this->run(
            Privileged::files()->rename($incomingDir.'/'.$entry, $target),
            "Failed to move restored '{$entry}' into the home",
        );
    }

    /**
     * Existing directories keep their own owner and mode, so one the account does not own is only written into.
     *
     * @param  list<string>  $entries
     */
    private function mergeAsAccount(string $incomingDir, array $entries): void
    {
        $process = $this->run(
            Privileged::account()->mergeTree((int) $this->uid, (int) $this->gid, $incomingDir, $this->home, $entries),
            'Failed to merge the restored files into the home',
        );
        foreach (preg_split('/\R/', $process->getErrorOutput()) ?: [] as $line) {
            if (str_starts_with($line, self::SKIPPED)) {
                $this->skip($this->home.'/'.substr($line, strlen(self::SKIPPED)));
            }
        }
    }

    /** As the account, which owns the restore dir and can read the 0755 home. */
    private function accountFiles(): AccountFiles
    {
        return Privileged::accountFiles((int) $this->uid, (int) $this->gid);
    }

    private function bothDirectories(string $incoming, string $target): bool
    {
        return $this->isDirectory($incoming) && $this->isDirectory($target);
    }

    /**
     * A directory the account does not own is left as it is: the account cannot write into it, and its tar would fail
     * the whole merge setting the directory's mode. One the engine cannot see is merged.
     */
    private function ownedByAnotherUser(string $path): bool
    {
        $info = @lstat($path);

        return $info !== false && $info['uid'] !== (int) $this->uid;
    }

    /** A real directory: a symlink to one is not. */
    private function isDirectory(string $path): bool
    {
        return $this->system
            ->runProcess($this->accountFiles()->isRealDirectory($path), [], $this->timeout)
            ->isSuccessful();
    }

    /**
     * @param  list<string>  $argv
     */
    private function run(array $argv, string $context): Process
    {
        $process = $this->system->runProcess($argv, [], $this->timeout);
        if ($process->isSuccessful()) {
            return $process;
        }

        $output = trim($process->getErrorOutput()."\n".$process->getOutput());
        if (stripos($output, 'Disk quota exceeded') !== false) {
            throw new RuntimeException("{$context}: they do not fit the project's disk space or inode limit. Free some space or raise the project's limits, then restore again.");
        }

        throw new RuntimeException($output !== '' ? "{$context}: ".self::firstLines($output) : $context);
    }

    /** tar repeats its error for every file it could not write: over 1 MB on one line ended up in the task and the backup. */
    private static function firstLines(string $output): string
    {
        $lines = preg_split('/\R/', $output) ?: [];
        $shown = implode(' ', array_slice($lines, 0, self::OUTPUT_LINES));
        $more = count($lines) > self::OUTPUT_LINES ? ' ...and '.(count($lines) - self::OUTPUT_LINES).' more line(s).' : '';

        return mb_strimwidth($shown, 0, self::OUTPUT_CHARS, '...').$more;
    }

    /**
     * @return list<string>
     */
    private function list(string $dir): array
    {
        $process = $this->system->runProcess($this->accountFiles()->listAllNames($dir), [], $this->timeout);
        if (! $process->isSuccessful()) {
            throw new RuntimeException('Failed to list '.basename($dir).' directory before merge.');
        }

        $entries = [];
        foreach (preg_split('/\R/', trim($process->getOutput())) ?: [] as $entry) {
            $entry = trim($entry);
            if ($entry !== '') {
                $entries[] = $entry;
            }
        }

        return $entries;
    }
}
