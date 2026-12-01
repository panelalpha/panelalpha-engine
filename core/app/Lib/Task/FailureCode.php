<?php

namespace App\Lib\Task;

use App\Exceptions\ProblemException;
use Throwable;

/** The stable code of what failed a task, when the failure has one. */
final class FailureCode
{
    /** The first code among $e and what caused it: a {@see CodedFailure}'s, or a refusal's first problem. */
    public static function of(?Throwable $e): ?string
    {
        for ($failure = $e; $failure !== null; $failure = $failure->getPrevious()) {
            $code = self::own($failure);
            if ($code !== null) {
                return $code;
            }
        }

        return null;
    }

    private static function own(Throwable $e): ?string
    {
        if ($e instanceof CodedFailure) {
            return $e->errorCode;
        }
        $code = $e instanceof ProblemException ? ($e->problems[0]['code'] ?? null) : null;

        return is_string($code) && $code !== '' ? $code : null;
    }
}
