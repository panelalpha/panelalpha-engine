<?php

namespace App\System\Services\Webserver;

use App\Lib\Domains\HttpsPorts;
use App\Models\ProxyRule;
use App\System;
use App\System\Privileged;
use Illuminate\Support\Facades\Log;

/**
 * Whether a proxy rule may listen on its port: sites-http runs on the host's network, so a port something else
 * binds keeps the old config on reload and stops the next sites-http restart, and every site, at bind.
 */
final class ProxyListenPort
{
    /** The webserver's own listeners: only an http rule shares them. */
    public const WEBSERVER = [80, 443];

    /** The engine's own listeners (scripts/firewall/ufw.sh managed_rules). */
    public const RESERVED = [21, 22, 2011, 2222, 30000, 30001, 30002, 30003, 30004, 30005, 30006, 30007, 30008, 30009];

    /** The lowest port a project's own rule may listen on: below it are the host's privileged services' ports. */
    public const FIRST_PROJECT_PORT = 1024;

    private const RECHECKS = 3;

    /** @param  int  $recheckPause  seconds between probes of a port the webserver may still be letting go of */
    public function __construct(private System $system, private int $recheckPause = 1) {}

    /**
     * Why a rule may not listen there, or null when it may. http {} and stream {} cannot share a socket;
     * rules of one kind share nginx's listener when they bind the port the same way.
     *
     * @param  ?string  $serverName  an http rule's: one named after a domain is rendered into that domain's vhost
     */
    public function refusal(string $transport, string $listenIp, int $port, ?string $serverName = null): ?string
    {
        if (in_array($port, self::WEBSERVER, true)) {
            return $transport === 'http' ? null : "Port {$port} is the webserver's own; only an http rule can listen on it.";
        }
        if (in_array($port, self::RESERVED, true)) {
            return "Port {$port} is reserved by the engine.";
        }
        $httpsNames = $transport === 'udp' ? [] : HttpsPorts::namesOn($port);
        if ($httpsNames !== []) {
            return "Port {$port} carries HTTPS for {$httpsNames[0]}.";
        }

        $protocol = $transport === 'udp' ? 'udp' : 'tcp';
        $sameProtocol = $protocol === 'udp' ? ['udp'] : ['http', 'tcp'];
        /** @var list<ProxyRule> $rules */
        $rules = ProxyRule::query()
            ->where('enabled', true)
            ->where('listen_port', $port)
            ->whereIn('transport', $sameProtocol)
            ->get()
            ->all();
        foreach ($rules as $rule) {
            if (($rule->transport === 'http') !== ($transport === 'http')) {
                return "Port {$port} is already used by proxy rule {$rule->id} ({$rule->transport}).";
            }
        }
        if ($rules !== []) {
            return self::mixedBindRefusal($transport, $listenIp, $port, $serverName, $rules);
        }

        return $this->boundOnHost($protocol, $listenIp, $port) ? self::inUse($port) : null;
    }

    /**
     * A port nginx-proxy binds on every address and on named addresses at once fails every reload with EADDRINUSE
     * once either socket is open, so no later change of any site is applied.
     *
     * @param  list<ProxyRule>  $rules  the enabled rules of this transport family on the port
     */
    private static function mixedBindRefusal(string $transport, string $listenIp, int $port, ?string $serverName, array $rules): ?string
    {
        $domainNames = $transport === 'http' ? array_keys(ProxyRuleServerName::owners()) : [];
        $everyAddress = self::bindsEveryAddress($transport, $listenIp, $serverName, false, $domainNames);
        foreach ($rules as $rule) {
            if (self::bindsEveryAddress($rule->transport, $rule->listen_ip, $rule->server_name, (bool) $rule->is_generated, $domainNames) !== $everyAddress) {
                $theirs = $everyAddress ? 'named addresses' : 'every address';

                return "Port {$port} is already used by proxy rule {$rule->id} on {$theirs}; nginx-proxy cannot listen "
                    .'on one port both on every address and on named ones. Use the same listen_ip as that rule, or another port.';
            }
        }

        return null;
    }

    /**
     * How nginx-proxy renders the rule's `listen`: a `*` rule in a vhost of its own binds the bare port, while one named
     * after a domain, or generated for it, is rendered into that domain's vhost on the account's addresses.
     *
     * @param  list<string>  $domainNames  lowercased domain and alias names
     */
    private static function bindsEveryAddress(string $transport, ?string $listenIp, ?string $serverName, bool $generated, array $domainNames): bool
    {
        if (! in_array(trim((string) $listenIp), ['', '*'], true)) {
            return false;
        }
        if ($transport !== 'http') {
            return true;
        }
        $name = strtolower((string) $serverName);

        return ! $generated && ! ($name !== '' && $name !== '_' && in_array($name, $domainNames, true));
    }

    /**
     * Why a project's (user) rule may not listen there, or null when it may. sites-http runs on the host's network
     * as root, so a client's rule on 1-1023 took ports the host's own services (mail, DNS, ...) need. Only an http
     * rule on the webserver's own 80/443 is below the line; a system rule is the operator's and is not limited.
     */
    public static function projectPortRefusal(?string $ownerScope, string $transport, int $port): ?string
    {
        if ($ownerScope === 'system' || $port >= self::FIRST_PROJECT_PORT) {
            return null;
        }
        if (in_array($port, self::WEBSERVER, true) && $transport === 'http') {
            return null;
        }

        return "Port {$port} is a privileged port; a project's rule listens on ".self::FIRST_PROJECT_PORT.' or above.';
    }

    private static function inUse(int $port): string
    {
        return "Port {$port} is already in use on this host.";
    }

    /**
     * Why a stored, disabled rule may not be switched on: it takes its port again, an http rule its name on that
     * port and a tcp/udp rule its address, where nginx serves one rule. A rule switched off moments ago is still
     * bound by the webserver until its queued reload lands, so a bound port is probed again once it has reloaded.
     */
    public function switchOnRefusal(ProxyRule $rule): ?string
    {
        $listenIp = $rule->listen_ip ?? '*';
        $port = (int) $rule->listen_port;

        $refusal = self::projectPortRefusal($rule->owner_scope, $rule->transport, $port)
            ?? $this->refusal($rule->transport, $listenIp, $port, $rule->server_name)
            ?? ProxyRuleDuplicate::ruleRefusal($rule->transport, $listenIp, $port, $rule->server_name, (int) $rule->id);
        if ($refusal !== self::inUse($port)) {
            return $refusal;
        }

        return $this->stillBoundAfterReload($rule->transport === 'udp' ? 'udp' : 'tcp', $listenIp, $port) ? $refusal : null;
    }

    private function stillBoundAfterReload(string $protocol, string $listenIp, int $port): bool
    {
        try {
            $this->system->webserver()->reloadRouting();
        } catch (\Throwable $e) {
            Log::warning('Could not reload the webserver before probing a proxy rule\'s port again: '.$e->getMessage());

            return true;
        }

        for ($probe = 0; $probe < self::RECHECKS; $probe++) {
            if ($probe > 0) {
                sleep($this->recheckPause);
            }
            if (! $this->boundOnHost($protocol, $listenIp, $port)) {
                return false;
            }
        }

        return true;
    }

    /** A check that cannot run never refuses a rule. */
    public function boundOnHost(string $protocol, string $listenIp, int $port): bool
    {
        try {
            $listing = $this->system->execOnHost(Privileged::network()->listeningSockets($protocol === 'udp' ? 'udp' : 'tcp'));
        } catch (\Throwable $e) {
            Log::warning('Could not list the host\'s listening sockets for a proxy rule: '.$e->getMessage());

            return false;
        }

        foreach (self::listening($listing) as [$address, $boundPort]) {
            if ($boundPort === $port && self::overlaps($listenIp, $address)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Local address and port of each socket in `ss -Hln -t|-u` output: State Recv-Q Send-Q Local:Port Peer:Port.
     *
     * @return list<array{string, int}>
     */
    public static function listening(string $listing): array
    {
        $sockets = [];
        foreach (preg_split('/\R/', $listing) ?: [] as $line) {
            $fields = preg_split('/\s+/', trim($line)) ?: [];
            if (count($fields) < 4 || ! preg_match('/^(.*):(\d+)$/', $fields[3], $m)) {
                continue;
            }
            $address = preg_replace('/%.*$/', '', trim($m[1], '[]')) ?? '';
            $sockets[] = [$address, (int) $m[2]];
        }

        return $sockets;
    }

    /** Whether a rule on $listenIp and a socket bound to $address would collide. */
    private static function overlaps(string $listenIp, string $address): bool
    {
        if ($listenIp === '*' || in_array($address, ['*', '0.0.0.0', '::'], true)) {
            return true;
        }

        return @inet_pton($listenIp) === @inet_pton($address);
    }
}
