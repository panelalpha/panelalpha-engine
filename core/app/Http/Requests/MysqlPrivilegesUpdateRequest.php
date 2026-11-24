<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A comma-separated privilege list, spaced as SHOW GRANTS and MySQL's GRANT write it or not, in any case. */
class MysqlPrivilegesUpdateRequest extends FormRequest
{
    public const PRIVILEGES = [
        'ALL PRIVILEGES',
        'ALTER',
        'ALTER ROUTINE',
        'CREATE',
        'CREATE ROUTINE',
        'CREATE TEMPORARY TABLES',
        'CREATE VIEW',
        'DELETE',
        'DROP',
        'EVENT',
        'EXECUTE',
        'INDEX',
        'INSERT',
        'LOCK TABLES',
        'REFERENCES',
        'SELECT',
        'SHOW VIEW',
        'TRIGGER',
        'UPDATE',
    ];

    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $privileges = $this->input('privileges');
        if (is_string($privileges)) {
            $this->merge(['privileges' => self::normalised($privileges)]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules()
    {
        return [
            'privileges' => ['required', self::knownPrivileges()],
        ];
    }

    private static function knownPrivileges(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (! is_string($value)) {
                $fail('privileges must be a string: '.self::accepted());

                return;
            }
            foreach (explode(',', $value) as $privilege) {
                if (! in_array($privilege, self::PRIVILEGES, true)) {
                    $fail("'{$privilege}' is not a privilege that can be granted here: ".self::accepted());

                    return;
                }
            }
        };
    }

    private static function accepted(): string
    {
        return 'send a comma-separated list of '.implode(', ', self::PRIVILEGES).'.';
    }

    /** Each privilege trimmed, its inner spaces collapsed and upper-cased; empty entries dropped. */
    private static function normalised(string $privileges): string
    {
        $names = array_map(
            static fn (string $name): string => strtoupper((string) preg_replace('/\s+/', ' ', trim($name))),
            explode(',', $privileges),
        );

        return implode(',', array_values(array_filter($names, static fn (string $name): bool => $name !== '')));
    }
}
