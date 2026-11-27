<?php

namespace App\System\Privileged;

/** An account's compose stack as the broker runs compose on it: the project directory, the env files and the compose files. */
final class ComposeStack
{
    /**
     * @param  list<string>  $envFiles
     * @param  list<string>  $files
     */
    public function __construct(
        public readonly string $directory,
        public readonly array $envFiles,
        public readonly array $files,
    ) {}

    /**
     * The stack's values in the order the broker reads them.
     *
     * @return list<string>
     */
    public function values(): array
    {
        if ($this->files === []) {
            throw InvalidArgument::of('compose files', '');
        }
        $envFiles = Arguments::paths($this->envFiles);
        $files = Arguments::paths($this->files);

        return [
            Arguments::path($this->directory),
            (string) count($envFiles), ...$envFiles,
            (string) count($files), ...$files,
        ];
    }
}
