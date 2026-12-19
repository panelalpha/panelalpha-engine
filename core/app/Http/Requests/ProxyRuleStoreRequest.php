<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\BlanksAsRestSendsThem;
use App\Rules\ListenIp;
use App\Rules\ProxyServerName;
use App\Rules\UpstreamHost;
use App\System\Services\Webserver\ProxyListenPort;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProxyRuleStoreRequest extends FormRequest
{
    use BlanksAsRestSendsThem;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * A blank server_name must be null, rendered `server_name _;`: as `""` it renders `server_name ;`, which nginx
     * refuses for every site on the host.
     */
    protected function prepareForValidation(): void
    {
        $this->blanksAsRestSendsThem('owner_scope', 'username', 'transport', 'listen_ip', 'server_name', 'upstream_host', 'upstream_protocol');
    }

    /**
     * The address and name fields are written into the shared nginx-proxy config verbatim.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'owner_scope' => ['nullable', Rule::in(['system', 'user'])],
            'username' => ['nullable', 'string', 'exists:users,username'],
            'transport' => ['required', Rule::in(['http', 'tcp', 'udp'])],
            'listen_ip' => ['nullable', 'string', new ListenIp],
            'listen_port' => ['required', 'integer', 'min:1', 'max:65535', $this->projectPort(...)],
            'server_name' => ['nullable', 'string', new ProxyServerName],
            'upstream_host' => ['required', 'string', new UpstreamHost],
            'upstream_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'upstream_protocol' => ['nullable', Rule::in(['http', 'https'])],
            'enabled' => ['boolean'],
            'metadata' => ['nullable', 'array'],
        ];
    }

    /**
     * A project's rule (owner_scope user, the default) stays off the privileged ports, enabled or not, and in every form
     * the integer rule accepts (1023.0, true, " 22"): a disabled one would take the port when switched on.
     *
     * @param  \Closure(string): void  $fail
     */
    private function projectPort(string $attribute, mixed $value, \Closure $fail): void
    {
        $ownerScope = $this->input('owner_scope');
        $transport = $this->input('transport');
        $port = filter_var($value, FILTER_VALIDATE_INT);
        if ($port === false) {
            return;
        }
        $refusal = ProxyListenPort::projectPortRefusal(
            is_string($ownerScope) ? $ownerScope : null,
            is_string($transport) ? $transport : '',
            $port,
        );
        if ($refusal !== null) {
            $fail($refusal);
        }
    }
}
