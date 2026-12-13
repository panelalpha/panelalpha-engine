<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;

/**
 * A JSON answer that may carry a file path. A Linux file name is any bytes, so a path, or a message naming one, need
 * not be UTF-8: those bytes read as U+FFFD instead of failing the encoding with a 500.
 */
class PathSafeJsonResponse extends JsonResponse
{
    /**
     * @param  mixed  $data
     * @param  int  $status
     * @param  array<string, string>  $headers
     * @param  int  $options
     * @param  bool  $json
     */
    public function __construct($data = null, $status = 200, $headers = [], $options = 0, $json = false)
    {
        parent::__construct($data, $status, $headers, $options | JSON_INVALID_UTF8_SUBSTITUTE, $json);
    }
}
