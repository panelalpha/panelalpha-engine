<?php

namespace App\Lib\Task;

use RuntimeException;
use Throwable;

/**
 * A failure a client can tell from others without reading its wording: the task that fails with it carries the code as
 * `details.error_code`, beside the sentence in `details.error`, and each of its facts as a field of `details`.
 */
class CodedFailure extends RuntimeException
{
    /** @param  array<string, scalar|null>  $facts  what a client needs beside the code, as the fingerprint of a key it has to set */
    public function __construct(public readonly string $errorCode, string $message, ?Throwable $previous = null, public readonly array $facts = [])
    {
        parent::__construct($message, 0, $previous);
    }
}
