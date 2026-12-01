<?php

namespace App\Lib\Backup\ManifestKey;

/** Where manifest.json holds a value that grants access; everything else stays readable. */
final class SecretFields
{
    /** What stands for a plain secret value where a manifest is shown. */
    public const array HIDDEN = ['hidden' => true];

    private const string EACH = '*';

    /** @var list<list<string>> */
    private const array FIELDS = [
        ['environment', 'env_vars', self::EACH],
        ['environment', 'app_credentials'],
        ['environment', 'app_database_password'],
        ['domains', self::EACH, 'certificate', 'files', self::EACH],
        ['access', 'site_password', 'hash'],
        ['mysql', 'users', self::EACH, 'sign_in', 'authentication_string'],
        ['ftp_accounts', self::EACH, 'password_hash'],
        ['sftp_accounts', self::EACH, 'password_hash'],
    ];

    /**
     * @param  array<array-key, mixed>  $document
     * @return list<list<int|string>> the path of every secret value $document holds
     */
    public static function in(array $document): array
    {
        $paths = [];
        foreach (self::FIELDS as $field) {
            array_push($paths, ...self::matching($document, $field, []));
        }

        return $paths;
    }

    /**
     * @param  array<string, mixed>  $document  a manifest with plain secret values
     * @return array<string, mixed> the manifest with {@see HIDDEN} where each secret value is; a null stays null
     */
    public static function hidden(array $document): array
    {
        foreach (self::in($document) as $path) {
            if (self::valueAt($document, $path) !== null) {
                $document = self::withValueAt($document, $path, self::HIDDEN);
            }
        }

        return $document;
    }

    /**
     * @param  array<array-key, mixed>  $document
     * @param  list<int|string>  $path
     */
    public static function valueAt(array $document, array $path): mixed
    {
        $value = $document;
        foreach ($path as $segment) {
            $value = is_array($value) ? ($value[$segment] ?? null) : null;
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $document
     * @param  list<int|string>  $path
     * @return array<array-key, mixed>
     */
    public static function withValueAt(array $document, array $path, mixed $value): array
    {
        $segment = array_shift($path);
        $document[$segment] = $path === []
            ? $value
            : self::withValueAt(is_array($document[$segment] ?? null) ? $document[$segment] : [], $path, $value);

        return $document;
    }

    /**
     * How a message names $path, as `mysql.users.0.sign_in.authentication_string`.
     *
     * @param  list<int|string>  $path
     */
    public static function label(array $path): string
    {
        return implode('.', $path);
    }

    /**
     * @param  list<string>  $field
     * @param  list<int|string>  $path
     * @return list<list<int|string>>
     */
    private static function matching(mixed $node, array $field, array $path): array
    {
        if ($field === []) {
            return [$path];
        }
        if (! is_array($node)) {
            return [];
        }
        $segment = array_shift($field);
        $paths = [];
        foreach ($segment === self::EACH ? array_keys($node) : (array_key_exists($segment, $node) ? [$segment] : []) as $key) {
            array_push($paths, ...self::matching($node[$key], $field, [...$path, $key]));
        }

        return $paths;
    }
}
