<?php

namespace App\Http\Requests\Wp;

use App\Exceptions\ProblemException;
use App\Http\Requests\Concerns\ReportsProblems;
use App\Rules\WpCliArgument;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * At least one of core, plugins, themes, plugin_items and theme_items; the ones left out are not changed. A type is
 * set either as a whole or item by item, never both in one request.
 *
 * @method array{core?: string, plugins?: string, themes?: string, plugin_items?: array<string, string>, theme_items?: array<string, string>, path?: string|null} validated($key = null, $default = null)
 */
class WpAutoUpdateSetRequest extends FormRequest
{
    use ReportsProblems;

    /** The most slugs one map may name. */
    public const MAX_ITEMS = 100;

    public const ITEM_STATES = ['on', 'off'];

    public function authorize(): bool
    {
        return true;
    }

    /** The maps' keys are checked here, as sent: the validator rewrites a key's `.` and `*` before any rule sees it. */
    protected function prepareForValidation(): void
    {
        self::refuseBadItems($this->all());
    }

    public function rules(): array
    {
        return [
            'core' => ['required_without_all:plugins,themes,plugin_items,theme_items', 'string', Rule::in(['off', 'on', 'minor'])],
            'plugins' => ['required_without_all:core,themes,plugin_items,theme_items', 'string', Rule::in(['off', 'on'])],
            'themes' => ['required_without_all:core,plugins,plugin_items,theme_items', 'string', Rule::in(['off', 'on'])],
            'plugin_items' => ['sometimes', 'array', 'max:'.self::MAX_ITEMS, 'prohibits:plugins'],
            'theme_items' => ['sometimes', 'array', 'max:'.self::MAX_ITEMS, 'prohibits:themes'],
            'path' => 'sometimes|nullable|string',
            'service' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/'],
            'skip_plugins' => 'sometimes|boolean',
        ];
    }

    /**
     * @return array<string, array{expected: string, examples?: list<string>}>
     */
    protected function expectations(): array
    {
        $items = 'an object of slug: "on" or "off", at most '.self::MAX_ITEMS.' entries, not sent together with';

        return [
            'plugin_items' => ['expected' => $items.' plugins', 'examples' => ['{"akismet": "on"}']],
            'theme_items' => ['expected' => $items.' themes', 'examples' => ['{"twentytwentyfive": "off"}']],
        ];
    }

    /**
     * The same checks for a caller that is not an HTTP request.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function check(array $fields): array
    {
        self::refuseBadItems($fields);

        return Validator::make($fields, (new self)->rules())->validate();
    }

    /**
     * Every key of plugin_items and theme_items a slug WP-CLI cannot read as an option, every value on or off.
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws ProblemException
     */
    private static function refuseBadItems(array $fields): void
    {
        $problems = [];
        foreach (['plugin_items', 'theme_items'] as $field) {
            $items = $fields[$field] ?? null;
            if (! is_array($items)) {
                continue;
            }

            foreach ($items as $slug => $state) {
                $slug = (string) $slug;
                if (preg_match('~^'.WpCliArgument::SLUG.'$~D', $slug) !== 1) {
                    $problems[] = [
                        'field' => $field,
                        'code' => $field.(str_starts_with($slug, '-') ? '_option_like' : '_invalid_slug'),
                        'message' => "'{$slug}' in {$field} is not a slug: letters, digits, `_`, `.` and `-`, not starting with `-` or `.`.",
                        'expected' => 'a plugin or theme slug as WP-CLI lists it',
                        'examples' => ['akismet', 'twentytwentyfive'],
                    ];
                } elseif (! in_array($state, self::ITEM_STATES, true)) {
                    $problems[] = [
                        'field' => $field.'.'.$slug,
                        'code' => $field.'_invalid_state',
                        'message' => "The {$field}.{$slug} must be on or off.",
                        'expected' => 'one of: '.implode(', ', self::ITEM_STATES),
                        'examples' => self::ITEM_STATES,
                    ];
                }
            }
        }

        if ($problems !== []) {
            throw ProblemException::of($problems);
        }
    }
}
