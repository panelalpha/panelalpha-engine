<?php

namespace App\System\Project\Git;

/**
 * One git command of a work tree, as the argv the project's own container runs.
 */
final class GitCommand
{
    /**
     * @param  list<string>  $words  everything after `git` but the options that steer its connection
     */
    private function __construct(
        private readonly array $words,
        private readonly bool $overHttp11 = false,
        private readonly bool $withoutRedirects = false,
    ) {}

    /** @param  list<string>  $words */
    public static function of(array $words): self
    {
        return new self($words);
    }

    /** @return list<string> */
    public function argv(): array
    {
        return ['git', ...$this->connectionOptions(), ...$this->words];
    }

    public function overHttp11(): self
    {
        return new self($this->words, true, $this->withoutRedirects);
    }

    /** A remote that answers 3xx is refused rather than followed to another host. */
    public function withoutRedirects(): self
    {
        return new self($this->words, $this->overHttp11, true);
    }

    /** @return list<string> */
    private function connectionOptions(): array
    {
        $options = [];
        if ($this->withoutRedirects) {
            array_push($options, '-c', 'http.followRedirects=false');
        }
        if ($this->overHttp11) {
            array_push($options, '-c', 'http.version=HTTP/1.1');
        }

        return $options;
    }
}
