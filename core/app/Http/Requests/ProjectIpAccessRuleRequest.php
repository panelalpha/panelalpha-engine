<?php

namespace App\Http\Requests;

use App\System\Project\SiteIpAccess;
use Illuminate\Foundation\Http\FormRequest;

class ProjectIpAccessRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'action' => 'required|string|in:'.SiteIpAccess::ALLOW.','.SiteIpAccess::DENY,
            'address' => 'required|string|max:64',
            'note' => 'nullable|string|max:'.SiteIpAccess::NOTE_MAX_LENGTH,
        ];
    }
}
