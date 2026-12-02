<?php

namespace App\Lib\Deploy\Registry;

/** A registry login: the user name and the token or password `docker login` would take. */
final class RegistryCredential
{
    public function __construct(
        public readonly string $username,
        #[\SensitiveParameter] public readonly string $token,
    ) {}

    public function basic(): string
    {
        return 'Basic '.base64_encode($this->username.':'.$this->token);
    }
}
