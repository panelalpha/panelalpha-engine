<?php

namespace App\Http\Requests\System;

use App\System;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class Ipv4NatMapUpsertRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'local_ip' => 'required|ip|ipv4',
            'public_ip' => 'required|ip|ipv4',
        ];
    }

    /** A map only means something for an address the host holds: one for any other would still turn NAT mode on. */
    public function after(): array
    {
        return [$this->checkLocalAddress(...)];
    }

    private function checkLocalAddress(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $local = (string) $this->input('local_ip');
        if ($local === (string) $this->input('public_ip')) {
            $validator->errors()->add('local_ip', 'Local IP and public IP must be different.');

            return;
        }

        $held = (new System)->network()->localIpv4Addresses();
        if (! in_array($local, $held, true)) {
            $validator->errors()->add('local_ip', "Local IP {$local} is not an address on this host's interfaces"
                .($held === [] ? '.' : ' ('.implode(', ', $held).').'));
        }
    }
}
