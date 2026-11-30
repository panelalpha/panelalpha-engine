<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\ResourceCollection;

class KeptBackupCollection extends ResourceCollection
{
    public $collects = KeptBackupResource::class;
}
