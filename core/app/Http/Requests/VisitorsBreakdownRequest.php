<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\MasksControlCharactersInDates;
use App\Rules\DateRangeSpan;
use Illuminate\Foundation\Http\FormRequest;

class VisitorsBreakdownRequest extends FormRequest
{
    use MasksControlCharactersInDates;

    public const DIMENSIONS = [
        'pages',
        'countries',
        'continents',
        'regions',
        'referrers',
        'os',
        'browsers',
        'status_codes',
    ];

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'dimension' => $this->route('dimension'),
        ]);
        $this->maskControlCharactersInDates();
    }

    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return [
            'start' => ['required', 'date_format:Y-m-d', new DateRangeSpan('end')],
            'end' => 'required|date_format:Y-m-d|after_or_equal:start',
            'dimension' => 'required|in:'.implode(',', self::DIMENSIONS),
        ];
    }
}
