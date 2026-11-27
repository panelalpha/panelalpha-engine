<?php

namespace App\System\Project\Git;

use App\System\Privileged\AccountGit;
use App\System\Privileged\GitRemote;

/**
 * One git command of a work tree: its argv for the shell in a DinD account, and the broker action that runs the same
 * command on the host. A command with no host form is one only a DinD account runs.
 */
final class GitCommand
{
    /**
     * @param  list<string>  $words  everything after `git` but the options that steer its connection
     * @param  (\Closure(AccountGit, GitRemote): list<string>)|null  $onHost
     * @param  list<string>  $pins  curl `--resolve` entries, as they go on the command line
     */
    private function __construct(
        private readonly array $words,
        private readonly ?\Closure $onHost,
        private readonly bool $reachesRemote,
        private readonly bool $overHttp11 = false,
        private readonly bool $withoutRedirects = false,
        private readonly array $pins = [],
    ) {}

    /**
     * @param  list<string>  $words
     * @param  \Closure(AccountGit): list<string>  $onHost
     */
    public static function local(array $words, \Closure $onHost): self
    {
        return new self($words, static fn (AccountGit $git, GitRemote $remote): array => $onHost($git), false);
    }

    /**
     * @param  list<string>  $words
     * @param  \Closure(AccountGit, GitRemote): list<string>  $onHost
     */
    public static function remote(array $words, \Closure $onHost): self
    {
        return new self($words, $onHost, true);
    }

    /** @param  list<string>  $words */
    public static function shellOnly(array $words): self
    {
        return new self($words, null, false);
    }

    /** @return list<string> */
    public function argv(): array
    {
        return ['git', ...$this->connectionOptions(), ...$this->words];
    }

    public function overHttp11(): self
    {
        return new self($this->words, $this->onHost, $this->reachesRemote, true, $this->withoutRedirects, $this->pins);
    }

    /** A remote that answers 3xx is refused rather than followed to another host. */
    public function withoutRedirects(): self
    {
        return new self($this->words, $this->onHost, $this->reachesRemote, $this->overHttp11, true, $this->pins);
    }

    /** Pinned to a checked address, ahead of every pin before it, as `git -c` puts the last one first. */
    public function pinnedTo(?string $pin): self
    {
        if ($pin === null || $pin === '') {
            return $this;
        }

        return new self($this->words, $this->onHost, $this->reachesRemote, $this->overHttp11, $this->withoutRedirects, [$pin, ...$this->pins]);
    }

    /**
     * The broker request that runs this command on the host with the credential files installed for it.
     *
     * @param  array{0: string, 1: string}|array{}  $sshFiles  key path, known_hosts path
     * @return list<string>
     *
     * @throws \LogicException for a command only a DinD account runs, or credentials on one that never reaches the remote
     */
    public function onHost(AccountGit $git, ?string $askPass, array $sshFiles): array
    {
        if ($this->onHost === null) {
            throw new \LogicException('git '.implode(' ', $this->words).' runs only in a DinD account.');
        }
        $remote = new GitRemote($askPass, $sshFiles[0] ?? null, $sshFiles[1] ?? null, $this->overHttp11, $this->pins);
        if (! $this->reachesRemote && ! $remote->isNone()) {
            throw new \LogicException('A command that stays in the checkout takes no credentials.');
        }

        return ($this->onHost)($git, $remote);
    }

    /** @return list<string> */
    private function connectionOptions(): array
    {
        $options = [];
        foreach ($this->pins as $pin) {
            array_push($options, '-c', 'http.curloptResolve='.$pin);
        }
        if ($this->withoutRedirects) {
            array_push($options, '-c', 'http.followRedirects=false');
        }
        if ($this->overHttp11) {
            array_push($options, '-c', 'http.version=HTTP/1.1');
        }

        return $options;
    }
}
