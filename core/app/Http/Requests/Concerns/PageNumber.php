<?php

namespace App\Http\Requests\Concerns;

/**
 * The `page` of a paged list. Laravel's paginator reads it as an integer and skips (page - 1) * per_page rows; at
 * PHP_INT_MAX that offset overflows, the database got offset 0, and the answer was the first page under the huge page
 * number. A page past this one is refused with 422: 200 rows a page past it still fits an integer offset.
 */
final class PageNumber
{
    public const MAX = 1_000_000_000;

    /**
     * @return list<string>
     */
    public static function rules(): array
    {
        return ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.self::MAX];
    }
}
