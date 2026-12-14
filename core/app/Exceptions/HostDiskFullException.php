<?php

namespace App\Exceptions;

use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * The engine host's disk is full. Docker's and runc's own texts name host temp paths and say nothing a client can act
 * on, so they are answered with one sentence instead.
 */
final class HostDiskFullException extends \RuntimeException
{
    public const MESSAGE = 'The server has no free disk space. Free disk space on the server and try again.';

    public const STATUS = 507;

    /** runc or the daemon refusing a container process for want of space on the host, not a write of the application's. */
    private const RUNTIME_OUT_OF_SPACE = '/\b(?:OCI runtime \w+ failed|Error response from daemon)\b[^\n]*no space left on device/i';

    /** The engine's own files or database on the host; an account over its quota fails with EDQUOT instead. */
    private const ENGINE_OUT_OF_SPACE = '/no space left on device|errno=28\b|database or disk is full/i';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    public static function inDockerOutput(string $output): bool
    {
        return preg_match(self::RUNTIME_OUT_OF_SPACE, $output) === 1;
    }

    /** An otherwise unexplained failure that some write of the engine's ran out of host disk. */
    public static function causedBy(Throwable $e): bool
    {
        if ($e instanceof self) {
            return true;
        }
        if ($e instanceof HttpExceptionInterface || $e instanceof ValidationException) {
            return false;
        }
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if (preg_match(self::ENGINE_OUT_OF_SPACE, $cause->getMessage()) === 1) {
                return true;
            }
        }

        return false;
    }
}
