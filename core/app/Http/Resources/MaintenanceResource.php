<?php

namespace App\Http\Resources;

use App\Models\User;
use App\System\Project\MaintenanceMode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MaintenanceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $this->resource;
        assert($user instanceof User);

        return MaintenanceMode::config($user);
    }
}
