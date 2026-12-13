<?php

namespace App\Lib\Overlay;

use App\Models\Domain;
use App\Models\User;
use App\System;
use App\System\Services\Webserver\NginxProxy;
use App\System\Services\Webserver\VhostLock;
use App\System\Services\Webserver\WebserverInterface;
use Illuminate\Support\Facades\Log;

/**
 * Sets and removes overlays, then re-renders the nginx-proxy vhosts they reach.
 * Only nginx-proxy writes overlays into pages.
 */
class OverlayService
{
    public function __construct(
        private readonly OverlayStore $store = new OverlayStore,
        private readonly System $system = new System,
    ) {}

    public function setGlobal(Overlay $overlay): void
    {
        $this->store->setGlobal($overlay);
        $this->applyToAllProjects();
    }

    public function removeGlobal(): void
    {
        if ($this->store->global() === null) {
            return;
        }

        $this->store->forgetGlobal();
        $this->applyToAllProjects();
    }

    public function setProject(User $user, ?Overlay $overlay, bool $showGlobal): void
    {
        $this->store->setProject($user, $overlay, $showGlobal);
        $this->applyToProjects([$user]);
    }

    public function removeProject(User $user): void
    {
        $this->setProject($user, null, true);
    }

    /**
     * @return array{html: ?string, position: ?string, show_global: bool, global: ?array{html: string, position: string}, active: bool}
     */
    public function projectState(User $user): array
    {
        $own = $this->store->project($user);

        return [
            'html' => $own?->html,
            'position' => $own?->position->value,
            'show_global' => $this->store->showsGlobal($user),
            'global' => $this->store->global()?->toArray(),
            'active' => $this->store->effective($user) !== [],
        ];
    }

    public function global(): ?Overlay
    {
        return $this->store->global();
    }

    private function applyToAllProjects(): void
    {
        $this->applyToProjects(User::query()->whereHas('domains')->with('domains')->get()->all());
    }

    /**
     * Only nginx-proxy writes overlays into pages, so only its vhosts are written again: the front's and, behind an
     * edge server, the internal one's. Other drivers never render the overlay, and asking them would rewrite and
     * reload the shared (Open)LiteSpeed backend once per domain. Each domain is written under the vhost lock.
     *
     * @param  list<User>  $users
     */
    private function applyToProjects(array $users): void
    {
        $this->warnWhenNotEnforced();

        $webserver = $this->system->webserver();
        $proxies = array_values(array_filter(
            [$webserver->driver(), $webserver->internalProxyDriver()],
            static fn (?WebserverInterface $driver): bool => $driver instanceof NginxProxy,
        ));
        if ($proxies === []) {
            return;
        }

        foreach ($users as $user) {
            $user->loadMissing('domains');
            foreach ($user->domains as $domain) {
                $this->rebuildOverlayVhost($proxies, $domain);
            }
        }
        $webserver->scheduleWebserverReloadInBackground();
    }

    /**
     * @param  list<NginxProxy>  $proxies
     */
    private function rebuildOverlayVhost(array $proxies, Domain $domain): void
    {
        try {
            VhostLock::run(static function () use ($proxies, $domain): void {
                if (! VhostLock::stillStored($domain)) {
                    return;
                }
                foreach ($proxies as $proxy) {
                    $proxy->rebuildDomainConfig($domain);
                }
            });
        } catch (\Throwable $e) {
            Log::warning("Overlay: rebuilding the vhost of {$domain->domain} failed: ".$e->getMessage());
        }
    }

    private function warnWhenNotEnforced(): void
    {
        $webserver = $this->system->webserver()->getCurrentWebserver();
        if ($webserver !== 'nginx-proxy') {
            Log::warning("Overlay changed, but the webserver is '{$webserver}'; only nginx-proxy writes overlays into pages.");
        }
    }
}
