<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RefusesUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * A field the restore does not have is refused rather than dropped: a `files: false` or a misspelt
 * `delete_existing_files` would restore the whole backup over the files added since.
 */
class BackupRestoreRequest extends FormRequest
{
    use RefusesUnknownFields;

    /** The parts of a backup an `only` or `exclude` filter names. */
    private const FILTER_KEYS = ['files', 'volumes', 'databases', 'pgsql_databases'];

    protected function prepareForValidation(): void
    {
        $this->refuseUnknownFields();
    }

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'confirm' => ['required', 'boolean', 'accepted'],
            'delete_existing_files' => ['sometimes', 'boolean'],
            'only' => ['sometimes', 'array'],
            'only.files' => ['sometimes', 'boolean'],
            'only.volumes' => ['sometimes', 'array'],
            'only.volumes.*' => ['string'],
            'only.databases' => ['sometimes', 'array'],
            'only.databases.*' => ['string'],
            'only.pgsql_databases' => ['sometimes', 'array'],
            'only.pgsql_databases.*' => ['string'],
            'exclude' => ['sometimes', 'array'],
            'exclude.files' => ['sometimes', 'boolean'],
            'exclude.volumes' => ['sometimes', 'array'],
            'exclude.volumes.*' => ['string'],
            'exclude.databases' => ['sometimes', 'array'],
            'exclude.databases.*' => ['string'],
            'exclude.pgsql_databases' => ['sometimes', 'array'],
            'exclude.pgsql_databases.*' => ['string'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->refuseUnknownFilterKeys($validator);
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $data = $validator->getData();
            $only = is_array($data['only'] ?? null) ? $data['only'] : [];
            $exclude = is_array($data['exclude'] ?? null) ? $data['exclude'] : [];

            if (
                $this->restoreFilterNonEmpty($this->normalizeRestoreFilter($only))
                && $this->restoreFilterNonEmpty($this->normalizeRestoreFilter($exclude))
            ) {
                $validator->errors()->add('only', 'Cannot combine include and exclude');
            }
        });
    }

    /**
     * A key a filter does not know, such as `database` for `databases`, is refused: dropped, it would turn the restore
     * into a different one than was asked for.
     */
    private function refuseUnknownFilterKeys(Validator $validator): void
    {
        $data = $validator->getData();
        foreach (['only', 'exclude'] as $filter) {
            if (! is_array($data[$filter] ?? null)) {
                continue;
            }
            foreach (array_keys($data[$filter]) as $key) {
                if (! in_array($key, self::FILTER_KEYS, true)) {
                    $validator->errors()->add(
                        "{$filter}.{$key}",
                        "{$filter}.{$key} is not a part of a backup. Name ".implode(', ', self::FILTER_KEYS).'.',
                    );
                }
            }
        }
    }

    public function deleteExistingFiles(): bool
    {
        return $this->boolean('delete_existing_files', true);
    }

    /**
     * @return array<string, mixed>
     */
    public function onlyFilter(): array
    {
        /** @var array<string, mixed> $only */
        $only = $this->validated('only') ?? [];

        return $this->normalizeRestoreFilter(is_array($only) ? $only : []);
    }

    /**
     * Whether the body names an `only` filter that selects no part of a backup, such as `{"files": false}` (an unknown
     * key is refused by validation before this): restoring "only nothing" is not a request to restore everything.
     */
    public function onlyNamesNothing(): bool
    {
        $only = $this->input('only');

        return is_array($only) && $only !== [] && ! $this->restoreFilterNonEmpty($this->onlyFilter());
    }

    /**
     * @return array<string, mixed>
     */
    public function excludeFilter(): array
    {
        /** @var array<string, mixed> $exclude */
        $exclude = $this->validated('exclude') ?? [];

        return $this->normalizeRestoreFilter(is_array($exclude) ? $exclude : []);
    }

    /**
     * @param  array<string, mixed>  $filter
     * @return array<string, mixed>
     */
    private function normalizeRestoreFilter(array $filter): array
    {
        return [
            'files' => filter_var($filter['files'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'volumes' => array_values(array_filter(
                is_array($filter['volumes'] ?? null) ? $filter['volumes'] : [],
                static fn ($value): bool => is_string($value) && $value !== '',
            )),
            'databases' => array_values(array_filter(
                is_array($filter['databases'] ?? null) ? $filter['databases'] : [],
                static fn ($value): bool => is_string($value) && $value !== '',
            )),
            'pgsql_databases' => array_values(array_filter(
                is_array($filter['pgsql_databases'] ?? null) ? $filter['pgsql_databases'] : [],
                static fn ($value): bool => is_string($value) && $value !== '',
            )),
        ];
    }

    /**
     * @param  array<string, mixed>  $filter
     */
    private function restoreFilterNonEmpty(array $filter): bool
    {
        if (($filter['files'] ?? false) === true) {
            return true;
        }

        if (($filter['volumes'] ?? []) !== []) {
            return true;
        }

        if (($filter['databases'] ?? []) !== [] || ($filter['pgsql_databases'] ?? []) !== []) {
            return true;
        }

        return false;
    }
}
