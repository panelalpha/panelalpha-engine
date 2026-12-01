<?php

namespace App\Http\Requests\Concerns;

/**
 * The `name` of a PostgreSQL database or user: the grammar MySQL names follow,
 * so both kinds of database copy, back up and restore the same way.
 */
trait ValidatesPgsqlName
{
    use ValidatesMysqlName;

    /**
     * @return array<string, string>
     */
    private function pgsqlNameMessages(string $label, int $maxLength): array
    {
        return [
            ...$this->mysqlNameMessages($label, $maxLength),
            'name.max' => "{$label} cannot exceed {$maxLength} characters (PostgreSQL limit).",
        ];
    }
}
