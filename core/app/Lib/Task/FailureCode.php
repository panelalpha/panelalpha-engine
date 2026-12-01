<?php

namespace App\Lib\Task;

use App\Exceptions\ProblemException;
use Throwable;

/** The stable code of what failed a task, when the failure has one, and the facts that failure names beside it. */
final class FailureCode
{
    /** The fields of a refusal's problem a failed task carries; a {@see CodedFailure} names its own. */
    public const array PROBLEM_FACTS = ['key_fingerprint'];

    /** What a failure can never set on a task: the fields the task itself writes. */
    private const array RESERVED = ['error', 'error_code'];

    /** The first code among $e and what caused it: a {@see CodedFailure}'s, or a refusal's first problem. */
    public static function of(?Throwable $e): ?string
    {
        $coded = self::coded($e);

        return $coded === null ? null : self::own($coded);
    }

    /**
     * What the failure {@see of()} took its code from says beside it, each a field of the task's `details`.
     *
     * @return array<string, scalar|null>
     */
    public static function facts(?Throwable $e): array
    {
        $coded = self::coded($e);
        $facts = match (true) {
            $coded instanceof CodedFailure => $coded->facts,
            $coded instanceof ProblemException => array_intersect_key($coded->problems[0], array_flip(self::PROBLEM_FACTS)),
            default => [],
        };

        return array_filter(
            array_diff_key($facts, array_flip(self::RESERVED)),
            static fn (mixed $fact): bool => $fact === null || is_scalar($fact),
        );
    }

    /** The first failure among $e and what caused it that has a code. */
    private static function coded(?Throwable $e): ?Throwable
    {
        for ($failure = $e; $failure !== null; $failure = $failure->getPrevious()) {
            if (self::own($failure) !== null) {
                return $failure;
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
