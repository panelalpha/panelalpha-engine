<?php

namespace App\Mcp\ToolSearch;

use Closure;

/**
 * Hears of each catalogue call execute_tools runs as soon as that call returns. The batch's answer is only sent once
 * every call has run, and a client that drops the stream ends the request before it is: the calls that already ran
 * must be on record by then.
 */
final class CatalogueCallLog
{
    private bool $heardAny = false;

    /**
     * @param  Closure(string, array<string, mixed>, array<string, mixed>): void  $record
     */
    public function __construct(private readonly Closure $record) {}

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $result  the call's own result, with isError and content
     */
    public function ran(string $name, array $arguments, array $result): void
    {
        $this->heardAny = true;
        ($this->record)($name, $arguments, $result);
    }

    public function heardAny(): bool
    {
        return $this->heardAny;
    }

    /** The log of the request being served, when it keeps one. */
    public static function current(): ?self
    {
        return app()->bound(self::class) ? app(self::class) : null;
    }

    public function listen(): void
    {
        app()->instance(self::class, $this);
    }

    public function stop(): void
    {
        if (self::current() === $this) {
            app()->forgetInstance(self::class);
        }
    }
}
