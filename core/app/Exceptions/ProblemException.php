<?php

namespace App\Exceptions;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * A 422 that a program can act on, not only display. Keeps Laravel's `errors` (`field => [sentence]`) as it is
 * and adds `problems`: one entry per issue with its field, a stable `code`, the sentence, and what the caller
 * needs to act (the deploy `stage`, the `deploy_log_offset`). Extends ValidationException so `catch
 * (ValidationException)` upstream still applies.
 */
class ProblemException extends ValidationException
{
    /** The HTTP status a refusal about the project's state answers with. */
    public const STATUS_CONFLICT = 409;

    /**
     * The problems, in the order they were reported.
     *
     * @var list<array<string, mixed>>
     */
    public array $problems = [];

    /**
     * @param  list<array{field: string, code: string, message: string, ...}>  $problems
     */
    public static function of(array $problems): self
    {
        $validator = Validator::make([], []);
        foreach ($problems as $problem) {
            $validator->errors()->add($problem['field'], $problem['message']);
        }

        $e = new self($validator);
        $e->problems = array_values($problems);

        return $e;
    }

    /**
     * One problem, for the many callers that only ever have one.
     *
     * @param  array<string, mixed>  $extra
     */
    public static function one(string $field, string $code, string $message, array $extra = []): self
    {
        return self::of([['field' => $field, 'code' => $code, 'message' => $message] + $extra]);
    }

    /**
     * One problem the caller cannot fix by sending different fields: the
     * project's state is what refuses, so it answers 409 with the same
     * problems[] shape.
     */
    public static function conflict(string $field, string $code, string $message): self
    {
        $e = self::one($field, $code, $message);
        $e->status = self::STATUS_CONFLICT;

        return $e;
    }

    /**
     * A failed deploy: the stage it died in, and where to start reading its
     * log for the rest of the story.
     */
    public static function deploy(string $code, string $message, ?string $stage): self
    {
        return self::one('deploy', $code, $message, array_filter([
            'stage' => $stage,
            'deploy_log_offset' => 0,
        ], static fn (mixed $v): bool => $v !== null));
    }
}
