<?php

namespace App\Lib\Project\Create;

use App\Exceptions\ProblemException;
use App\Lib\Host\HostMemory;
use App\Lib\Project\NewProjectRules;

/**
 * The `limits` and `settings` of a project that another call creates, sent as the typed create's groups or as the
 * flat create's own fields, and checked by the create's own shape and rules.
 */
final class CreateLimits
{
    private const GROUPS = ['limits', 'settings'];

    /** @param array<string, mixed> $body */
    public static function isTyped(array $body): bool
    {
        foreach (self::GROUPS as $group) {
            if (array_key_exists($group, $body)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The flat fields $body sets. Groups are checked as POST /projects checks them, and a flat field sent beside them
     * is refused with `legacy_field`.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws ProblemException
     */
    public static function flat(array $body): array
    {
        $fields = array_flip(self::fields());
        if (! self::isTyped($body)) {
            return array_intersect_key($body, $fields);
        }

        $typed = CreateBody::forCreate(array_intersect_key($body, array_flip(self::GROUPS) + $fields));
        $typed->assertWellFormed();

        return array_intersect_key($typed->flat(), $fields);
    }

    /**
     * The create's rules for these fields, for a container project or a PHP hosting one.
     *
     * @return array<string, mixed>
     */
    public static function rules(HostMemory $memory, bool $container = true): array
    {
        return array_intersect_key(
            NewProjectRules::rules('username', null, $container, memory: $memory),
            array_flip(self::fields()),
        );
    }

    /**
     * Each flat field, and the name the typed body gives it.
     *
     * @return array<string, string>
     */
    public static function typedFields(): array
    {
        return array_intersect_key(CreateShape::LEGACY_FIELDS, array_flip(self::fields()));
    }

    /** `limits.disk` for `disk_space_limit`; a field of neither group as it is. */
    public static function typedField(string $field): string
    {
        return self::typedFields()[$field] ?? $field;
    }

    /**
     * The body keys that carry them: the two groups and each flat field.
     *
     * @return list<string>
     */
    public static function bodyFields(): array
    {
        return [...self::GROUPS, ...self::fields()];
    }

    /** @return list<string> */
    private static function fields(): array
    {
        $fields = [];
        foreach (self::GROUPS as $group) {
            array_push($fields, ...array_values(CreateShape::GROUPS[$group]));
        }

        return $fields;
    }
}
