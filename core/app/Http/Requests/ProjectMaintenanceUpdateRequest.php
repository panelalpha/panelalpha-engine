<?php

namespace App\Http\Requests;

use App\Rules\MaintenanceBypassIp;
use App\Rules\MaintenancePageHtml;
use App\System\Project\MaintenanceMode;
use Illuminate\Foundation\Http\FormRequest;

class ProjectMaintenanceUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'enabled' => ['sometimes', 'boolean'],
            'page_html' => ['nullable', 'string', new MaintenancePageHtml],
            'retry_after_seconds' => [
                'sometimes',
                'integer',
                'min:'.MaintenanceMode::MIN_RETRY_AFTER,
                'max:'.MaintenanceMode::MAX_RETRY_AFTER,
            ],
            'bypass_ips' => ['sometimes', 'array', 'max:'.MaintenanceMode::MAX_BYPASS_IPS],
            'bypass_ips.*' => ['required', 'string', new MaintenanceBypassIp],
            'ends_at' => ['nullable', 'date', 'after:now'],
            'rotate_bypass_token' => ['sometimes', 'boolean'],
        ];
    }
}
