<?php

namespace App\Lib\Findings\Hints\Actions;

use App\Http\Middleware\EnsurePgsqlEnabled;
use App\Lib\Findings\Hints\Hint;

/** The shared PostgreSQL server, which is off until an operator on the host turns it on. */
final class EnablePgsql extends Hint
{
    public function resolves(): array
    {
        return [EnsurePgsqlEnabled::CODE];
    }

    public function cli(): string
    {
        return 'pgsql:enable';
    }
}
