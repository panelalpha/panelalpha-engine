<?php

namespace App\Http\Resources;

use App\Lib\Backup\ManifestKey\ManifestEncryption;
use App\Lib\Backup\ManifestKey\ManifestKeyring;
use Illuminate\Http\Resources\Json\JsonResource;

/** The backup keys an engine holds, by fingerprint; never a key. */
class BackupKeyResource extends JsonResource
{
    public function toArray($request)
    {
        $keys = $this->resource;
        assert($keys instanceof ManifestKeyring);
        $held = $keys->describe();

        return [
            'set' => $held['fingerprint'] !== null,
            'fingerprint' => $held['fingerprint'],
            'set_at' => $held['set_at'],
            'cipher' => ManifestEncryption::CIPHER,
            'earlier' => $held['earlier'],
            'unreadable' => $held['unreadable'],
        ];
    }
}
