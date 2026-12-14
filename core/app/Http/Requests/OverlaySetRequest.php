<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RefusesUnknownFields;
use App\Lib\Overlay\Overlay;
use App\Lib\Overlay\OverlayPosition;
use App\Rules\MaxBytes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A field the body has no rule for (a typo of `position`) is refused rather than dropped without a word. */
class OverlaySetRequest extends FormRequest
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
            'html' => ['required', 'string', 'max:'.Overlay::MAX_HTML_BYTES, new MaxBytes(Overlay::MAX_HTML_BYTES), 'not_regex:/\x00/'],
            'position' => ['nullable', Rule::in(OverlayPosition::values())],
        ];
    }

    public function overlay(): Overlay
    {
        return new Overlay(
            (string) $this->validated('html'),
            OverlayPosition::tryFrom((string) $this->validated('position')) ?? OverlayPosition::BodyEnd,
        );
    }
}
