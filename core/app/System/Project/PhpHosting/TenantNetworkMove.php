<?php

namespace App\System\Project\PhpHosting;

use App\Lib\Deploy\Dind\TenantNetwork;
use App\System as EngineSystem;
use App\System\Privileged;
use App\System\Project\AccountNetworkFile;
use App\System\Project\Dind\TenantNetworkMove as DindTenantNetworkMove;
use App\System\Project\PhpHosting;
use Illuminate\Support\Facades\Log;

/**
 * Moves a running PHP-hosting account to pash-tenants without a restart, as {@see DindTenantNetworkMove} does for DinD:
 * nothing pins an address (sites-db by hostname, mail by host.docker.internal), so it joins, is bound, and leaves.
 */
final class TenantNetworkMove
{
    public function __construct(
        private PhpHosting $project,
    ) {}

    /**
     * The firewall goes on again once the new port exists, which carries nothing until it is bound; the proxy,
     * which caches the account's address for 30s, is reloaded to re-resolve it. A stopped account is moved by its
     * next start instead: {@see beforeStart()}, {@see afterStart()}.
     *
     * @return DindTenantNetworkMove::MOVED|DindTenantNetworkMove::ALREADY|DindTenantNetworkMove::NOT_RUNNING
     */
    public function run(): string
    {
        if (! $this->project->isRunning()) {
            return DindTenantNetworkMove::NOT_RUNNING;
        }

        $account = $this->project->username();
        $system = $this->project->system();
        $networks = $this->networks();

        $system->exec(TenantNetwork::firewallArgv(), [], 60);
        if (! array_key_exists(TenantNetwork::NAME, $networks)) {
            $system->exec(Privileged::docker()->connectNetwork(TenantNetwork::NAME, $account), [], 60);
            $system->exec(TenantNetwork::firewallArgv(), [], 60);
        }

        $this->composeFile()->pointAtTenantNetwork();

        if (! array_key_exists(TenantNetwork::LEGACY_NAME, $networks)) {
            return DindTenantNetworkMove::ALREADY;
        }
        $system->exec(Privileged::docker()->disconnectNetwork(TenantNetwork::LEGACY_NAME, $account), [], 60);

        $this->reloadProxy($system);

        return DindTenantNetworkMove::MOVED;
    }

    /**
     * Before a stopped account starts: its compose file names pash-tenants, so it never joins pash-default-network
     * again. Whether the file changed, and {@see afterStart()} has the rest of the move to do.
     */
    public function beforeStart(): bool
    {
        return $this->composeFile()->pointAtTenantNetworkBeforeStart();
    }

    /**
     * A start that failed leaves the whole move to the next one. The start's own error is the one to report, so a
     * failure here is only logged.
     */
    public function startFailed(): void
    {
        try {
            $this->composeFile()->pointBackAfterFailedStart();
        } catch (\Throwable $e) {
            Log::warning("The network move of {$this->project->username()} was not put back after a failed start: {$e->getMessage()}");
        }
    }

    /** Once that account is up on pash-tenants, the proxy re-resolves it, as after {@see run()}. */
    public function afterStart(): void
    {
        $this->reloadProxy($this->project->system());
    }

    private function reloadProxy(EngineSystem $system): void
    {
        try {
            $system->reloadWebserver();
        } catch (\Throwable) {
        }
    }

    /** @return array<string, mixed> the account container's networks, by name */
    private function networks(): array
    {
        $json = $this->project->system()->exec(TenantNetwork::accountNetworksArgv($this->project->username()), [], 30);
        $networks = json_decode(trim($json), true);

        return is_array($networks) ? $networks : [];
    }

    /** The network's name only, so a recreate keeps the account where it now is. */
    private function composeFile(): AccountNetworkFile
    {
        return new AccountNetworkFile($this->project->system(), $this->project->composeFilePath());
    }
}
