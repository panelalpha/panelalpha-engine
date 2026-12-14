<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RefusesUnknownFields;
use App\Lib\Overlay\Overlay;
use App\Lib\Overlay\OverlayPosition;
use App\Rules\MaxBytes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The body replaces the overlay settings, so a field it has no rule for (a typo of `html`) is refused rather than
 * dropped, which would leave a body without `html` and remove the project's overlay.
 */
class ProjectOverlaySetRequest extends FormRequest
{
    use RefusesUnknownFields;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->refuseUnknownFields();
    }

    public function rules(): array
    {
        return [
            'html' => ['nullable', 'string', 'max:'.Overlay::MAX_HTML_BYTES, new MaxBytes(Overlay::MAX_HTML_BYTES), 'not_regex:/\x00/'],
            'position' => ['nullable', Rule::in(OverlayPosition::values())],
            'show_global' => ['sometimes', 'nullable', 'boolean'],
        ];
    }

    public function overlay(): ?Overlay
    {
        $html = $this->validated('html');
        if (! is_string($html) || trim($html) === '') {
            return null;
        }

        return new Overlay(
            $html,
            OverlayPosition::tryFrom((string) $this->validated('position')) ?? OverlayPosition::BodyEnd,
        );
    }

    /** Shown unless the body says false; null, as the API schema allows, is the default. */
    public function showGlobal(): bool
    {
        return $this->input('show_global') === null || $this->boolean('show_global');
    }
}
