<?php

namespace App\Lib\Project;

use App\Exceptions\NotFoundException;
use App\Lib\Deploy\Compose\ComposeYaml;
use App\Lib\Deploy\Compose\GeneratedCompose;
use App\Models\Domain;
use App\Models\User;
use App\System;
use App\System\Privileged;
use App\System\Project\Dind;
use App\System\Project\Dind\AppPortServices;
use App\System\Project\PhpHosting;
use Illuminate\Database\Eloquent\Builder;

/**
 * A project's PHP errors: classic hosting writes them to a file in the project's own log directory, outside the account's
 * home; a dind app writes them to its service's container output.
 */
final class PhpErrorLog
{
    public const FILE_NAME = 'php_error.log';

    /** What templates/config/logrotate/php.conf keeps: three rotations, compressed at once, so .1.gz is the newest. */
    public const ROTATIONS = 3;

    private const TAIL_TIMEOUT = 60;

    private function __construct(
        private readonly User $user,
        private readonly System $system,
    ) {}

    public static function for(User $user, System $system): self
    {
        return new self($user, $system);
    }

    /** The log or one of its rotations, which the download opens confined to the account as it opens the log. */
    public static function isFileName(string $name): bool
    {
        return $name === self::FILE_NAME
            || preg_match('/\A'.preg_quote(self::FILE_NAME, '/').'\.[1-9]\d*(?:\.gz)?\z/', $name) === 1;
    }

    /**
     * The log and the rotations logrotate keeps beside it, each only when the account owns it alone: the log first,
     * then the newest rotation. Listed by name rather than by reading the directory, so nothing else in it is offered.
     *
     * @return list<array{file: string, path: string, mtime: int, size: int}>
     */
    public static function files(string $dir, ?int $uid): array
    {
        $names = [self::FILE_NAME];
        for ($rotation = 1; $rotation <= self::ROTATIONS; $rotation++) {
            $names[] = self::FILE_NAME.'.'.$rotation;
            $names[] = self::FILE_NAME.'.'.$rotation.'.gz';
        }

        $files = [];
        foreach ($names as $name) {
            $path = $dir.'/'.$name;
            $stat = AccountFile::ownedRegular($path, $uid);
            if ($stat !== null) {
                $files[] = ['file' => $name, 'path' => $path, 'mtime' => (int) $stat['mtime'], 'size' => (int) $stat['size']];
            }
        }

        return $files;
    }

    /**
     * @return array{lines: list<string>, file: ?string, size: int, mtime: ?int, truncated: bool, rotated: list<array{file: string, size: int, mtime: int}>}
     */
    public function read(int $lines, ?string $since, ?string $domain): array
    {
        $runtime = $this->user->project($this->system)->runtime();
        if ($runtime instanceof Dind) {
            return $this->readDind($runtime, $lines, $since);
        }

        return $runtime instanceof PhpHosting ? $this->readFile($lines, $since, $domain) : self::nothing();
    }

    /**
     * A dind app has no engine-written error log: its PHP errors are lines of
     * the application service's container output.
     *
     * @return array{lines: list<string>, file: null, size: int, mtime: null, truncated: false, rotated: list<array{file: string, size: int, mtime: int}>}
     */
    private function readDind(Dind $project, int $lines, ?string $since): array
    {
        $service = $this->appService($project);
        if ($service === null) {
            return self::nothing();
        }

        $logs = $project->getServiceLogs(
            $service,
            $lines,
            $since === null ? null : LogTime::instant($since)->toRfc3339String(),
        );

        return ['lines' => $this->split($logs), 'file' => null, 'size' => strlen($logs), 'mtime' => null, 'truncated' => false, 'rotated' => []];
    }

    /**
     * The service publishing the recorded app port, as the health sweep names the application; the generated `app`, or
     * the first service, when no port is recorded.
     */
    private function appService(Dind $project): ?string
    {
        $publishing = AppPortServices::names($project) ?? [];
        if ($publishing !== []) {
            return in_array(GeneratedCompose::APP_SERVICE, $publishing, true)
                ? GeneratedCompose::APP_SERVICE
                : (string) $publishing[0];
        }

        $compose = ComposeYaml::parseFile($project->userAppComposeFileToRun());
        $services = is_array($compose['services'] ?? null) ? array_keys($compose['services']) : [];

        return match (true) {
            $services === [] => null,
            in_array(GeneratedCompose::APP_SERVICE, $services, true) => GeneratedCompose::APP_SERVICE,
            default => (string) $services[0],
        };
    }

    /**
     * Lines come from the live log only; once logrotate has moved them on, `rotated` says which files hold them, so an
     * empty log after a rotation does not read as a project without errors.
     *
     * @return array{lines: list<string>, file: ?string, size: int, mtime: ?int, truncated: bool, rotated: list<array{file: string, size: int, mtime: int}>}
     */
    private function readFile(int $lines, ?string $since, ?string $domain): array
    {
        if ($domain !== null) {
            $this->assertDomain($domain);
        }

        $dir = $this->system->projectDirPath($this->user->username).'/log/php';
        $rotated = $this->rotated($dir);
        $path = $dir.'/'.self::FILE_NAME;
        $stat = AccountFile::ownedRegular($path, $this->user->getUid());
        if ($stat === null) {
            return self::nothing($rotated);
        }

        $output = $this->tailAsAccount($path, $lines + 1);
        if ($output === null) {
            return self::nothing($rotated);
        }

        return $this->tailed($output, $lines, $since, $stat) + ['rotated' => $rotated];
    }

    /**
     * @return list<array{file: string, size: int, mtime: int}>
     */
    private function rotated(string $dir): array
    {
        $rotated = [];
        foreach (self::files($dir, $this->user->getUid()) as $file) {
            if ($file['file'] !== self::FILE_NAME) {
                $rotated[] = ['file' => $file['file'], 'size' => $file['size'], 'mtime' => $file['mtime']];
            }
        }

        return $rotated;
    }

    /**
     * @param  array<int|string, int>  $stat
     * @return array{lines: list<string>, file: string, size: int, mtime: int, truncated: bool}
     */
    private function tailed(string $output, int $lines, ?string $since, array $stat): array
    {
        $found = $this->split($output);
        $truncated = count($found) > $lines;
        if ($truncated) {
            $found = array_slice($found, -$lines);
        }

        return [
            'lines' => $this->since($found, $since),
            'file' => self::FILE_NAME,
            'size' => (int) $stat['size'],
            'mtime' => (int) $stat['mtime'],
            'truncated' => $truncated,
        ];
    }

    /**
     * Reads as the account, so a link it planted is not followed with root's privileges. The guard is repeated on the
     * account's side because the file can be swapped between the lstat above and this open.
     */
    private function tailAsAccount(string $path, int $lines): ?string
    {
        try {
            [$uid, $gid] = $this->user->project($this->system)->fileManager()->accountIds();
            $command = Privileged::account()->lastLinesOfLog($uid, $gid, $path, $lines);
            $process = $this->system->runProcess($command, [], self::TAIL_TIMEOUT);
        } catch (\Throwable) {
            return null;
        }

        return $process->isSuccessful() ? $process->getOutput() : null;
    }

    /** The log is the project's, so any name the project serves, an alias included, names it. */
    private function assertDomain(string $domain): void
    {
        $exists = $this->user->domains()->getQuery()
            ->where(static fn (Builder $q) => $q->where('domain', $domain)->orWhereJsonContains('details->aliases', $domain))
            ->exists();
        if (! $exists) {
            throw new NotFoundException("Domain '{$domain}' not found for project '{$this->user->username}'.", Domain::class);
        }
    }

    /**
     * A line PHP wrote has no timestamp of its own when it is a stack frame;
     * it stays, because nothing says when it was written.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function since(array $lines, ?string $since): array
    {
        if ($since === null) {
            return $lines;
        }

        $threshold = LogTime::instant($since)->getTimestamp();
        $kept = [];
        foreach ($lines as $line) {
            $stamp = self::timestampOf($line);
            if ($stamp === null || $stamp >= $threshold) {
                $kept[] = $line;
            }
        }

        return $kept;
    }

    private static function timestampOf(string $line): ?int
    {
        if (preg_match('/^\[(\d{1,2})-([A-Za-z]{3})-(\d{4}) (\d{1,2}):(\d{2}):(\d{2})/', $line, $m) !== 1) {
            return null;
        }

        $stamp = \DateTimeImmutable::createFromFormat(
            '!d-M-Y H:i:s',
            "{$m[1]}-{$m[2]}-{$m[3]} {$m[4]}:{$m[5]}:{$m[6]}",
            new \DateTimeZone('UTC'),
        );

        return $stamp === false ? null : $stamp->getTimestamp();
    }

    /**
     * @return list<string>
     */
    private function split(?string $output): array
    {
        if ($output === null) {
            return [];
        }

        $trimmed = rtrim($output, "\n");

        return $trimmed === '' ? [] : explode("\n", $trimmed);
    }

    /**
     * @param  list<array{file: string, size: int, mtime: int}>  $rotated
     * @return array{lines: list<string>, file: null, size: 0, mtime: null, truncated: false, rotated: list<array{file: string, size: int, mtime: int}>}
     */
    private static function nothing(array $rotated = []): array
    {
        return ['lines' => [], 'file' => null, 'size' => 0, 'mtime' => null, 'truncated' => false, 'rotated' => $rotated];
    }
}
