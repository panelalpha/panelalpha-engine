<?php

namespace App\Lib\Task;

use RuntimeException;
use Throwable;

/**
 * A failure a client can tell from others without reading its wording: the task that fails with it carries the code as
 * `details.error_code`, beside the sentence in `details.error`.
 */
class CodedFailure extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
