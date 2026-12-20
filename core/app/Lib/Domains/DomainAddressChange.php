<?php

namespace App\Lib\Domains;

use App\Exceptions\DeployBusyException;
use App\Exceptions\ProblemException;
use App\Exceptions\ProjectBusyException;
use App\Lib\Project\ProjectRebuild;
use App\Models\Domain;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project\Dind\Networking;
use App\System\Services\Webserver\PanelHostNames;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A domain made the main one, or moved to other HTTPS ports: refused before anything changes, applied, and the project
 * redeployed when the URL its app is told changes, with the env overrides that named the old URL following it
 * ({@see PublicUrlOverrides}).
 */
class DomainAddressChange
{
    public const MAIN_PORT_REMOVED = 'https_port_main_removed';

    public const MAIN_REQUIRED = 'main_domain_required';

    public function __construct(
        private readonly HttpsPortsChange $ports,
        private readonly ProjectRebuild $rebuild,
        private readonly System $system,
    ) {}

    /**
     * The redeploy's task, when one was queued. The caller holds the project's {@see DomainSetLock}. Ports are compared
     * as numbers: the request's integer rule takes "443" too.
     *
     * @param  array{main?: bool, https_ports?: list<int>, https_port?: int}  $params
     *
     * @throws ProblemException
     * @throws DeployBusyException|ProjectBusyException while a deploy or a backup runs, when the address would change
     */
    public function apply(User $user, Domain $domain, array $params): ?Task
    {
        if (($params['main'] ?? null) === false && $domain->type === 'main') {
            throw ProblemException::one('main', self::MAIN_REQUIRED, "{$domain->domain} is the project's main domain: "
                .'make another domain the main one instead.');
        }
        $makeMain = ($params['main'] ?? false) === true && $domain->type !== 'main';
        $mainBefore = HttpsPorts::main($domain);
        $ports = array_values(array_unique(array_map('intval', $params[HttpsPorts::PORTS_KEY] ?? HttpsPorts::of($domain))));
        $main = (int) ($params[HttpsPorts::MAIN_KEY] ?? $mainBefore);
        // A client that sends back the ports the domain has asks for nothing, on any project.
        $portsAsked = (array_key_exists(HttpsPorts::PORTS_KEY, $params) || array_key_exists(HttpsPorts::MAIN_KEY, $params))
            && ! self::portsUnchanged($domain, $ports, (int) $main);
        if (! $makeMain && ! $portsAsked) {
            return null;
        }

        if ($portsAsked) {
            $this->assertPorts($domain, $ports, $main, array_key_exists(HttpsPorts::MAIN_KEY, $params));
        }
        if ($makeMain) {
            $refusal = MainDomainSwitch::refusal($user, $domain);
            if ($refusal !== null) {
                throw ProblemException::one('main', $refusal['code'], $refusal['message']);
            }
        }

        $change = fn () => $this->change($user, $domain, $makeMain, $portsAsked, $ports, $main);
        $urlChanges = $makeMain || ($domain->type === 'main' && $main !== $mainBefore);
        if (! $urlChanges || $user->getAppPort() === null) {
            $change();

            return null;
        }

        return $this->rebuild->whileIdle($user, function () use ($change, $user): Task {
            $change();

            return $this->rebuild->queue($user, ProjectRebuild::REBUILD, null, null, null);
        });
    }

    /**
     * @param  list<int>  $ports
     *
     * @throws ProblemException
     */
    private function assertPorts(Domain $domain, array $ports, int $main, bool $mainSent): void
    {
        $mainBefore = HttpsPorts::main($domain);
        if (! $mainSent && ! in_array($mainBefore, $ports, true)) {
            throw ProblemException::one(
                HttpsPorts::PORTS_KEY,
                self::MAIN_PORT_REMOVED,
                "Port {$mainBefore} is the domain's main HTTPS port: make another port the main one before removing it."
            );
        }
        $this->ports->assertAllowed($domain, $ports, $main);
    }

    /** @param  list<int>  $ports */
    private static function portsUnchanged(Domain $domain, array $ports, int $main): bool
    {
        $held = HttpsPorts::of($domain);
        $asked = array_map('intval', $ports);
        sort($held);
        sort($asked);

        return $domain->sslEnabled() && $main === HttpsPorts::main($domain) && $asked === $held;
    }

    /** @param list<int> $ports */
    private function change(User $user, Domain $domain, bool $makeMain, bool $portsAsked, array $ports, int $main): void
    {
        $before = Networking::publicUrlOf($user);
        // The switch first: a request that lost the race to another switch changes nothing.
        if ($makeMain) {
            MainDomainSwitch::applyIfStored($user, $domain);
        }
        if ($portsAsked) {
            $this->ports->apply($domain, $ports, $main);
        }
        $after = Networking::publicUrlOf($user);
        PublicUrlOverrides::follow($user, $before, $after);
        if ($makeMain && $after !== $before && PanelHostNames::isPanel($user)) {
            $this->renderPanelRedirect();
        }
    }

    /**
     * The engine's own names redirect to the panel's URL from the host's main config ({@see PanelHostNames}), which
     * only a full render writes, so it is rendered here rather than waiting for the redeploy. A failed render leaves
     * the switch in place: the redeploy renders again.
     */
    private function renderPanelRedirect(): void
    {
        try {
            $this->system->webserver()->rebuildDomains();
        } catch (Throwable $e) {
            Log::warning('Could not render the webserver after the panel\'s main domain changed; the engine\'s names redirect to the old one until the next render.', [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
