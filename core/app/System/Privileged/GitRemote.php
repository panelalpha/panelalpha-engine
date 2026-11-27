<?php

namespace App\System\Privileged;

/**
 * How one git command reaches the remote: the credential files installed for it (paths, never their contents), the
 * addresses its hosts are pinned to, as they go on the command line, and whether it asks for HTTP/1.1.
 */
final readonly class GitRemote
{
    /** @param  list<string>  $pins  curl `--resolve` entries */
    public function __construct(
        public ?string $askPass = null,
        public ?string $sshKey = null,
        public ?string $knownHosts = null,
        public bool $overHttp11 = false,
        public array $pins = [],
    ) {}

    /** No credential, no pin: what every command that stays in the checkout runs with. */
    public function isNone(): bool
    {
        return $this->askPass === null && $this->sshKey === null && $this->knownHosts === null && ! $this->overHttp11 && $this->pins === [];
    }
}
