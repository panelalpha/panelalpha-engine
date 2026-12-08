<?php

namespace App\Support;

/**
 * How long each part of a response took, as an HTTP Server-Timing header (`host;dur=812.4, orphans;dur=96.1`): a
 * browser's network panel and `curl -D-` show which part of a slow endpoint is slow.
 */
final class ServerTiming
{
    /** @var array<string, float> milliseconds by part */
    private array $parts = [];

    /**
     * @template T
     *
     * @param  callable(): T  $part
     * @return T
     */
    public function measure(string $name, callable $part): mixed
    {
        $started = hrtime(true);
        try {
            return $part();
        } finally {
            $this->parts[$name] = ($this->parts[$name] ?? 0.0) + (hrtime(true) - $started) / 1e6;
        }
    }

    /** @return array<string, float> */
    public function parts(): array
    {
        return $this->parts;
    }

    public function header(): string
    {
        $entries = [];
        foreach ($this->parts as $name => $ms) {
            $entries[] = sprintf('%s;dur=%.1f', $name, $ms);
        }

        return implode(', ', $entries);
    }
}
