<?php

namespace App\System\Project\Backup;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * A tar.gz from a store another engine writes, which root unpacks on this host keeping the modes it lists: only files,
 * folders and links pass, and no file may run as its owner or group, since an account could reach one before it is
 * handed the tree. The listing is read as it comes, so a large archive is never held whole.
 */
final class HostArchive
{
    /** The item types root unpacks on the host; volumes and dumps are loaded inside the account's own daemon or database. */
    public const array TYPES = ['files', 'config'];

    private const string MEMBER = '~\A([-dlh])([rwxsStT-]{9})\S*\s~';

    private const string SET_ID = '~\A..[sS]|\A.....[sS]~';

    private string $pending = '';

    private ?string $refusal = null;

    private function __construct(private readonly string $file) {}

    /** @throws InvalidArgumentException naming the archive and what it holds */
    public static function assertSafe(string $file, string $path, int $timeout): void
    {
        $archive = new self($file);
        $process = new Process(['tar', '--numeric-owner', '--quoting-style=escape', '-tvzf', $path]);
        $process->setTimeout($timeout);
        $process->run(function (string $type, string $output) use ($archive): void {
            if ($type === Process::OUT) {
                $archive->read($output);
            }
        });
        $archive->read("\n");
        if ($archive->refusal !== null) {
            throw new InvalidArgumentException($archive->refusal);
        }
        if (! $process->isSuccessful()) {
            throw new RuntimeException("{$file} could not be read as a tar.gz: ".trim($process->getErrorOutput()));
        }
    }

    /** @return string|null why a member is refused, null for one that may be unpacked */
    public static function refusalOf(string $file, string $line): ?string
    {
        if (preg_match(self::MEMBER, $line, $match) !== 1) {
            return "{$file} holds a member that is not a file, a folder or a link.";
        }
        if ($match[1] !== 'd' && preg_match(self::SET_ID, $match[2]) === 1) {
            return "{$file} holds a setuid or setgid file.";
        }

        return null;
    }

    private function read(string $output): void
    {
        $lines = explode("\n", $this->pending.$output);
        $this->pending = (string) array_pop($lines);
        foreach ($lines as $line) {
            if ($this->refusal === null && trim($line) !== '') {
                $this->refusal = self::refusalOf($this->file, $line);
            }
        }
    }
}
