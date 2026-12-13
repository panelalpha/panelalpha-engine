<?php

namespace App\Lib\Findings\Hints\Actions;

use App\Lib\Findings\Hints\Hint;
use App\Lib\Task\LogStreamLimiter;

/** A service's log read once, which holds no stream slot. */
final class ReadContainerLogs extends Hint
{
    public function resolves(): array
    {
        return [LogStreamLimiter::CONTAINER_CODE];
    }

    public function rest(): string
    {
        return 'GET /projects/{username}/containers/{service}/logs';
    }

    public function params(): array
    {
        return ['service' => '{service}'];
    }
}
