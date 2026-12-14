<?php

namespace App\System\Privileged;

/** The broker's `account` actions. The broker checks the account against the host's passwd and becomes it. */
final class AccountCommands
{
    private const CERTIFICATE_SUBJECT = '~\A/[^\x00-\x1f\x7f]*\z~';

    /** @return list<string> */
    public function listZipNames(string $archive): array
    {
        return $this->asRoot(__FUNCTION__, [Arguments::path($archive)]);
    }

    /** @return list<string> */
    public function listZipEntries(string $archive): array
    {
        return $this->asRoot(__FUNCTION__, [Arguments::path($archive)]);
    }

    /** @return list<string> */
    public function readZipMember(string $archive, string $name): array
    {
        return $this->asRoot(__FUNCTION__, [Arguments::path($archive), Arguments::operand($name)]);
    }

    /**
     * Refused when a directory on the way is a link or leads out of the home.
     *
     * @return list<string>
     */
    public function renameInHome(string $homesDir, string $staged, string $target): array
    {
        return $this->asRoot(__FUNCTION__, Arguments::paths([$homesDir, $staged, $target]));
    }

    /** @return list<string> */
    public function readInHome(string $home, string $path): array
    {
        return $this->asRoot(__FUNCTION__, Arguments::paths([$home, $path]));
    }

    /**
     * The caller appends the mode, the path and the confining root.
     *
     * @return list<string>
     */
    public function fileStream(int $uid, int $gid): array
    {
        return $this->onAccount(__FUNCTION__, $uid, $gid, []);
    }

    /**
     * Whether $checkout is in a work tree. Each checkout read runs with the config settings a read could use to run a
     * program overridden.
     *
     * @return list<string>
     */
    public function checkoutIsWorkTree(int $uid, int $gid, string $checkout): array
    {
        return $this->onAccount(__FUNCTION__, $uid, $gid, [Arguments::path($checkout)]);
    }

    /** @return list<string> */
    public function checkoutRemoteUrl(int $uid, int $gid, string $checkout): array
    {
        return $this->onAccount(__FUNCTION__, $uid, $gid, [Arguments::path($checkout)]);
    }

    /**
     * HEAD's commit and the second it was committed, on one line.
     *
     * @return list<string>
     */
    public function checkoutHeadCommit(int $uid, int $gid, string $checkout): array
    {
        return $this->onAccount(__FUNCTION__, $uid, $gid, [Arguments::path($checkout)]);
    }

    /** @return list<string> */
    public function checkoutBranch(int $uid, int $gid, string $checkout): array
    {
        return $this->onAccount(__FUNCTION__, $uid, $gid, [Arguments::path($checkout)]);
    }

    /** @return list<string> */
    public function checkoutIsShallow(int $uid, int $gid, string $checkout): array
    {
        return $this->onAccount(__FUNCTION__, $uid, $gid, [Arguments::path($checkout)]);
    }

    /**
     * Copies as the account, a link as a link.
     *
     * @return list<string>
     */
    public function copyReplacingAsAccount(int $uid, int $gid, string $from, string $to): array
    {
        return $this->onAccount(__FUNCTION__, $uid, $gid, Arguments::paths([$from, $to]));
    }

    /** @return list<string> */
    public function extractZip(int $uid, int $gid, string $staged, string $into): array
    {
        return $this->onAccount(__FUNCTION__, $uid, $gid, Arguments::paths([$staged, $into]));
    }

    /** @return list<string> */
    public function extractTar(int $uid, int $gid, string $staged, string $into): array
    {
        return $this->onAccount(__FUNCTION__, $uid, $gid, Arguments::paths([$staged, $into]));
    }

    /** @return list<string> */
    public function normaliseModes(int $uid, int $gid, string $dir): array
    {
        return $this->onAccount(__FUNCTION__, $uid, $gid, [Arguments::path($dir)]);
    }

    /**
     * A FIFO or a device is refused.
     *
     * @return list<string>
     */
    public function readRegularFile(int $uid, int $gid, string $path): array
    {
        return $this->onAccount(__FUNCTION__, $uid, $gid, [Arguments::path($path)]);
    }

    /**
     * A gzipped tar from stdin, restoring no owner.
     *
     * @return list<string>
     */
    public function extractTarFromStdin(int $uid, int $gid, string $dir): array
    {
        return $this->onAccount(__FUNCTION__, $uid, $gid, [Arguments::path($dir)]);
    }

    /**
     * A directory already in $into keeps its owner and mode.
     *
     * @param  array<int, string>  $entries  names directly in $from
     * @return list<string>
     */
    public function mergeTree(int $uid, int $gid, string $from, string $into, array $entries): array
    {
        return $this->onAccount(__FUNCTION__, $uid, $gid, [
            Arguments::path($from), Arguments::path($into), ...array_map(self::entryName(...), array_values($entries)),
        ]);
    }

    /**
     * Writes stdin to $home/$directory/$name mode 0644, refusing links and creating missing directories with $mode.
     *
     * @return list<string>
     */
    public function placeFile(int $uid, int $gid, string $home, string $directory, string $mode, string $name): array
    {
        return $this->onAccount(__FUNCTION__, $uid, $gid, [Arguments::path($home), self::relative($directory), self::octalMode($mode), self::entryName($name)]);
    }

    /**
     * Follows no link. A missing directory is not an error.
     *
     * @return list<string>
     */
    public function removeFileBelow(int $uid, int $gid, string $home, string $directory, string $name): array
    {
        return $this->onAccount(__FUNCTION__, $uid, $gid, [Arguments::path($home), self::relative($directory), self::entryName($name)]);
    }

    /** @return list<string> */
    public function ensureDirectoryBelow(int $uid, int $gid, string $home, string $directory, string $mode): array
    {
        return $this->onAccount(__FUNCTION__, $uid, $gid, [Arguments::path($home), self::relative($directory), self::octalMode($mode)]);
    }

    /**
     * Only while $path is a regular file with one link.
     *
     * @return list<string>
     */
    public function lastLinesOfLog(int $uid, int $gid, string $path, int $lines): array
    {
        return $this->onAccount(__FUNCTION__, $uid, $gid, [Arguments::path($path), HostValues::count($lines, 'line count')]);
    }

    /**
     * Unlinks a link and replaces a file someone else owns with an account-owned copy.
     * A non-regular file is left alone.
     *
     * @return list<string>
     */
    public function ensureLogFile(int $uid, int $gid, string $path, string $owner): array
    {
        return $this->onAccount(__FUNCTION__, $uid, $gid, [Arguments::path($path), Arguments::owner($owner)]);
    }

    /**
     * @param  string  ...$aliases  further names in subjectAltName after $domain
     * @return list<string>
     */
    public function selfSignedCertificate(string $keyFile, string $certFile, string $subject, string $domain, string ...$aliases): array
    {
        return $this->asRoot(__FUNCTION__, [
            Arguments::path($keyFile),
            Arguments::path($certFile),
            $this->certificateSubject($subject),
            Arguments::hostname($domain, wildcard: true),
            ...array_map(static fn (string $alias): string => Arguments::hostname($alias, wildcard: true), array_values($aliases)),
        ]);
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function onAccount(string $action, int $uid, int $gid, array $values): array
    {
        return Root::action('account', $action, [$this->id($uid), $this->id($gid), ...$values]);
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function asRoot(string $action, array $values): array
    {
        return Root::action('account', $action, $values);
    }

    private function id(int $id): string
    {
        if ($id < 0) {
            throw InvalidArgument::of('uid or gid', (string) $id);
        }

        return (string) $id;
    }

    private function certificateSubject(string $subject): string
    {
        if (preg_match(self::CERTIFICATE_SUBJECT, $subject) !== 1) {
            throw InvalidArgument::of('certificate subject', $subject);
        }

        return $subject;
    }

    private static function relative(string $path): string
    {
        if ($path === '' || str_starts_with($path, '/') || preg_match('~[\x00\n\r]~', $path) === 1 || in_array('..', explode('/', $path), true)) {
            throw InvalidArgument::of('relative path', $path);
        }

        return $path;
    }

    private static function entryName(string $name): string
    {
        if (in_array($name, ['', '.', '..'], true) || str_contains($name, '/') || preg_match('~[\x00\n\r]~', $name) === 1) {
            throw InvalidArgument::of('name', $name);
        }

        return $name;
    }

    private static function octalMode(string $mode): string
    {
        if (preg_match('/\A[0-7]{3,4}\z/', $mode) !== 1) {
            throw InvalidArgument::of('mode', $mode);
        }

        return $mode;
    }
}
