<?php

namespace App\Http\Requests\Concerns;

use App\Lib\Mail\EximConfigSecrets;
use App\Lib\Mail\MailDnsRecords;
use App\Lib\Vault\RequestVault;
use App\Models\Setting;
use App\Rules\EximSecret;
use App\Rules\EximUsername;
use App\Rules\RelayHost;
use App\Rules\UpstreamHost;
use App\System\Services\Exim;
use App\System\Services\Webserver\ProxyListenPort;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The Exim config, saved by PUT /system/exim-config and by a test email's `config`.
 */
trait ValidatesEximConfig
{
    /**
     * The mail passwords and API tokens, which may be a `vault:<key>`. The
     * usernames are not secrets: a reference sent for one is refused ({@see EximUsername}).
     *
     * @var list<string>
     */
    private const EXIM_SECRET_FIELDS = [
        'sendgrid_api_token',
        'mailchannels_password',
        'amazon_ses_smtp_password',
        'smtp_password',
    ];

    /**
     * `digits_between` refuses " 587" and "587\n", which `integer` alone takes and MCP passes
     * through untrimmed; `integer` stays so `between` compares the number.
     */
    private const EXIM_PORT_RULE = 'string|nullable|digits_between:1,5|integer|between:1,65535';

    /**
     * What each relay cannot send without: the smarthost route and passwd.client are built from these
     * ({@see Exim::smarthostRoute()}, `smarthostLogin()`). The route always carries a port, so one left out gave Exim
     * `host::` and every message deferred.
     *
     * @var array<string, list<string>>
     */
    private const RELAY_NEEDS = [
        'sendgrid' => ['sendgrid_api_token'],
        'mailchannels' => ['mailchannels_username', 'mailchannels_password'],
        'amazon_ses' => ['amazon_ses_smtp_endpoint', 'amazon_ses_starttls_port', 'amazon_ses_smtp_username', 'amazon_ses_smtp_password'],
        'smtp' => ['smtp_host', 'smtp_port'],
    ];

    /**
     * Resolves `vault:<key>` mail credentials. Runs before validation, so EximSecret checks the secret that reaches passwd.client.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function resolveEximSecrets(array $params): array
    {
        foreach (self::EXIM_SECRET_FIELDS as $field) {
            if (array_key_exists($field, $params)) {
                $params[$field] = RequestVault::resolve($field, $params[$field], null);
            }
        }

        return $params;
    }

    /**
     * Hosts, ports and the sender domain end up in update-exim4.conf.conf, which update-exim4.conf pastes into
     * a sed expression, so a `|` is refused. `smtp_host` takes no port, since smtp_port is appended to it as
     * `::<port>`. A relay is held to {@see RelayHost} and kept off the engine's own ports, on a save and on a
     * test alike.
     *
     * @return array<string, mixed>
     */
    private static function eximConfigRules(string $prefix = ''): array
    {
        $host = ['string', 'nullable', new UpstreamHost];
        $relay = [...$host, new RelayHost];
        $port = [...explode('|', self::EXIM_PORT_RULE), self::portIsNotTheEnginesOwn(...)];
        $secret = ['string', 'nullable', new EximSecret];
        $username = [...$secret, new EximUsername];
        $rules = [
            'smarthost_provider' => ['string', 'nullable', Rule::in(MailDnsRecords::RELAYS)],
            'sendgrid_api_token' => $secret,
            'mailchannels_username' => $username,
            'mailchannels_password' => $secret,
            'amazon_ses_smtp_endpoint' => $relay,
            'amazon_ses_starttls_port' => $port,
            'amazon_ses_smtp_username' => $username,
            'amazon_ses_smtp_password' => $secret,
            'smtp_host' => $relay,
            'smtp_port' => $port,
            'smtp_username' => $username,
            'smtp_password' => $secret,
            'smtp_implicit_tls' => 'boolean|nullable',
            'sender_domain' => [...$host, self::senderDomainIsNotAnAddress(...)],
        ];

        $prefixed = [];
        foreach ($rules as $field => $rule) {
            $prefixed[$prefix.$field] = $rule;
        }

        return $prefixed;
    }

    /**
     * Refuses a field the rules do not name, at the top and inside `config`: `validated()` drops it,
     * so `smtp` sent for `smtp_host` left the stored relay in place and the mail went out without it.
     * The `<secret>_set` flags of the GET answer are known, so that answer can still be sent back as it is.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $known = array_map('strval', array_keys($this->rules()));
            foreach ($known as $rule) {
                foreach (EximConfigSecrets::HIDDEN_FIELDS as $secret) {
                    if ($rule === $secret || str_ends_with($rule, '.'.$secret)) {
                        $known[] = $rule.'_set';
                    }
                }
            }
            foreach (self::unknownFields($this->all(), $known) as $field) {
                $validator->errors()->add($field, "The {$field} field is not accepted here.");
            }
            $prefix = in_array('config.smarthost_provider', $known, true) ? 'config.' : '';
            $config = $prefix === '' ? $this->all() : $this->input('config');
            $refusal = is_array($config) ? self::relayFieldWithoutItsProvider($config) : null;
            if ($refusal !== null) {
                $validator->errors()->add($prefix.'smarthost_provider', $refusal);
            }
            foreach (is_array($config) ? self::relayNeedsMissing($config) : [] as $field => $message) {
                $validator->errors()->add($prefix.$field, $message);
            }
        });
    }

    /**
     * The fields the relay this save leaves in use has no value for, checked on the stored config with what is
     * sent (and cleared) over it, so a smarthost is never applied without a host. A save that sends no relay
     * setting (only `sender_domain`) is not held to a config it does not touch.
     *
     * @param  array<array-key, mixed>  $config
     * @return array<string, string> message by field
     */
    private static function relayNeedsMissing(array $config): array
    {
        $sent = array_intersect_key($config, self::eximConfigRules());
        unset($sent['sender_domain']);
        $cleared = is_array($config['clear_secrets'] ?? null) ? $config['clear_secrets'] : [];
        if ($sent === [] && $cleared === []) {
            return [];
        }

        $merged = Setting::getEximConfig();
        foreach ($sent as $field => $value) {
            $merged[$field] = is_scalar($value) ? trim((string) $value) : '';
        }
        foreach ($cleared as $field) {
            if (is_string($field)) {
                $merged[$field] = '';
            }
        }

        $provider = (string) ($merged['smarthost_provider'] ?? '');
        $missing = [];
        foreach (self::RELAY_NEEDS[$provider] ?? [] as $field) {
            if (trim((string) ($merged[$field] ?? '')) === '') {
                $missing[$field] = "smarthost_provider \"{$provider}\" needs {$field}: without it every message waits in the queue.";
            }
        }

        return $missing;
    }

    /**
     * A relay's fields are used only while it is the provider, which the stored config keeps when none is sent, so
     * `{"smtp_host": …}` alone would change nothing about how mail goes out.
     *
     * @param  array<array-key, mixed>  $config
     */
    private static function relayFieldWithoutItsProvider(array $config): ?string
    {
        if (array_key_exists('smarthost_provider', $config)) {
            return null;
        }
        $stored = (string) (Setting::getEximConfig()['smarthost_provider'] ?? '');
        $fields = self::eximConfigRules();
        foreach ($config as $field => $value) {
            // A cleared value and the GET answer's `<secret>_set` flags change no relay.
            if (! array_key_exists($field, $fields) || $value === null || $value === '' || $value === false) {
                continue;
            }
            foreach (MailDnsRecords::RELAYS as $relay) {
                if (str_starts_with((string) $field, $relay.'_') && $relay !== $stored) {
                    $now = $stored === '' ? 'no relay is set (direct sending)' : "the provider is \"{$stored}\"";

                    return "{$field} is used only with smarthost_provider \"{$relay}\", and {$now}: send smarthost_provider \"{$relay}\" with it.";
                }
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  list<string>  $known  the rule keys
     * @return list<string>
     */
    private static function unknownFields(array $input, array $known, string $prefix = ''): array
    {
        $unknown = [];
        foreach ($input as $key => $value) {
            $path = $prefix.$key;
            $children = array_filter($known, static fn (string $rule): bool => str_starts_with($rule, $path.'.') && ! str_starts_with($rule, $path.'.*'));
            if (! in_array($path, $known, true) && $children === []) {
                $unknown[] = $path;
            } elseif ($children !== [] && is_array($value) && ! array_is_list($value)) {
                array_push($unknown, ...self::unknownFields($value, $known, $path.'.'));
            }
        }

        return $unknown;
    }

    private static function portIsNotTheEnginesOwn(string $attribute, mixed $value, \Closure $fail): void
    {
        if (is_scalar($value) && in_array((int) $value, ProxyListenPort::RESERVED, true)) {
            $fail('The :attribute '.(int) $value.' is one of the engine\'s own services ('.implode(', ', ProxyListenPort::RESERVED).'), not a mail relay.');
        }
    }

    /** Senders are rewritten to this domain, and an IP address is not one. */
    private static function senderDomainIsNotAnAddress(string $attribute, mixed $value, \Closure $fail): void
    {
        if (is_string($value) && filter_var($value, FILTER_VALIDATE_IP) !== false) {
            $fail('The :attribute must be a domain name, not an IP address.');
        }
    }

    /**
     * `smtp.example.com.` names the same host; it is stored without the dot,
     * so the hostname rule and Exim's readhost take it.
     */
    private function withoutTrailingDots(?string $under = null): void
    {
        $input = $under === null ? $this->all() : $this->input($under);
        if (! is_array($input)) {
            return;
        }
        foreach (['smtp_host', 'amazon_ses_smtp_endpoint', 'sender_domain'] as $field) {
            $value = $input[$field] ?? null;
            if (is_string($value) && strlen($value) > 1 && str_ends_with($value, '.')) {
                $input[$field] = substr($value, 0, -1);
            }
        }
        $this->merge($under === null ? $input : [$under => $input]);
    }
}
