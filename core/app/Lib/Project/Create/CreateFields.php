<?php

namespace App\Lib\Project\Create;

use App\Exceptions\ProblemException;
use Illuminate\Validation\ValidationException;

/**
 * Problems about a typed create, renamed from the flat field the create checked to the field the caller sent.
 */
final class CreateFields
{
    /** Flat fields the typed body spells differently, besides {@see CreateShape::LEGACY_FIELDS}. */
    private const RENAMED = [
        'domain' => 'domain.name',
        'git_deploy_key' => 'source.auth.key',
        'zip_path' => 'source.path',
        'new_username' => 'name',
    ];

    /** Flat fields whose sub-keys keep their names under a typed parent. */
    private const PREFIXES = [
        'env_vars.' => 'build.env_vars.',
        'stages.' => 'build.stages.',
    ];

    public static function typed(string $field): string
    {
        $exact = self::RENAMED[$field] ?? CreateShape::LEGACY_FIELDS[$field] ?? null;
        if ($exact !== null) {
            return $exact;
        }
        foreach (self::PREFIXES as $flat => $typed) {
            if (str_starts_with($field, $flat)) {
                return $typed.substr($field, strlen($flat));
            }
        }

        return $field;
    }

    /**
     * The same refusal with every field renamed, and the same status.
     *
     * @param  ?callable(string): string  $typed  how a field is renamed; {@see typed()} when null
     */
    public static function renamed(ValidationException $e, ?callable $typed = null): ValidationException
    {
        $typed ??= self::typed(...);
        $renamed = $e instanceof ProblemException
            ? ProblemException::of(array_map(static fn (array $problem): array => self::renamedProblem($problem, $typed), $e->problems))
            : ValidationException::withMessages(self::renamedErrors($e->errors(), $typed));
        $renamed->status = $e->status;

        return $renamed;
    }

    /**
     * Run $work, answering its refusals with typed field names.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @param  ?callable(string): string  $typed  how a field is renamed; {@see typed()} when null
     * @return T
     *
     * @throws ValidationException
     */
    public static function answering(callable $work, ?callable $typed = null): mixed
    {
        try {
            return $work();
        } catch (ValidationException $e) {
            throw self::renamed($e, $typed);
        }
    }

    /**
     * @param  array<string, mixed>  $problem
     * @param  callable(string): string  $typed
     * @return array{field: string, code: string, message: string}
     */
    private static function renamedProblem(array $problem, callable $typed): array
    {
        $flat = (string) ($problem['field'] ?? '');
        $problem['field'] = $typed($flat);
        if ($flat !== '' && $problem['field'] !== $flat && is_string($problem['message'] ?? null)) {
            $problem['message'] = self::namingTypedField($problem['message'], $flat, $problem['field']);
        }

        return $problem;
    }

    /** A hint like "omit `git_branch`" would otherwise name a field the typed body refuses. */
    private static function namingTypedField(string $message, string $flat, string $typed): string
    {
        return str_replace('`'.$flat.'`', '`'.$typed.'`', $message);
    }

    /**
     * @param  array<string, list<string>>  $errors
     * @param  callable(string): string  $typed
     * @return array<string, list<string>>
     */
    private static function renamedErrors(array $errors, callable $typed): array
    {
        $renamed = [];
        foreach ($errors as $field => $messages) {
            $renamed[$typed((string) $field)] = $messages;
        }

        return $renamed;
    }
}
