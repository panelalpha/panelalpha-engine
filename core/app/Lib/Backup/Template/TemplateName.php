<?php

namespace App\Lib\Backup\Template;

use App\Exceptions\ProblemException;

/**
 * The name a client gives a template, which is its folder in the store. A name of digits only is refused: a project
 * named `templates` files its backups in the same folder, each under its numeric id.
 */
final class TemplateName
{
    public const string PATTERN = '/^[a-z0-9]([a-z0-9_-]{0,62}[a-z0-9])?$/D';

    public static function isValid(string $name): bool
    {
        return preg_match(self::PATTERN, $name) === 1 && ! ctype_digit($name);
    }

    /** @throws ProblemException 422 naming $field */
    public static function assertValid(string $name, string $field = 'name'): string
    {
        if (! self::isValid($name)) {
            throw ProblemException::one($field, 'template_name_invalid',
                'A template name is 1-64 lowercase letters, digits, - and _, starting and ending with a letter or a digit, '
                .'and not digits only.');
        }

        return $name;
    }
}
