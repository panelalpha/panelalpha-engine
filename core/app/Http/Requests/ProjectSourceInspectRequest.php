<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Which directory of a project to inspect: `subdirectory`, as POST /source/inspect names it. `path`, this
 * endpoint's original spelling, is still accepted.
 */
class ProjectSourceInspectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Fold the deprecated spelling onto the canonical one before validation,
     * so everything downstream of here knows only `subdirectory`.
     */
    protected function prepareForValidation(): void
    {
        $subdirectory = $this->input('subdirectory');
        $legacy = $this->input('path');

        if (! is_string($subdirectory) && is_string($legacy)) {
            $this->merge(['subdirectory' => $legacy]);
        }
    }

    public function rules(): array
    {
        return [
            'subdirectory' => 'nullable|string|max:512',
            // Validated as well as merged: a caller sending only `path` must
            // still be told when it is the wrong shape rather than having it
            // silently dropped.
            'path' => 'nullable|string|max:512',
        ];
    }
}
