<?php

namespace App\System\Project\Dind;

use App\Lib\Deploy\Dind\TenantNetwork;
use App\System\AccountContainers;
use App\System\Privileged;
use App\System\Privileged\RootCompose;
use App\System\Project\Dind as DindProject;
use Illuminate\Support\Facades\Log;

/**
 * Outer account-container compose up/down/teardown on the host.
 */
final class OuterLifecycle
{
    public function __construct(
        private DindProject $project,
    ) {}

    /**
     * A container sysbox forgot (it was restarted meanwhile) either cannot start at all or starts
     * with its image unmapped; both are recreated.
     */
    public function up(): void
    {
        $this->startMovingNetwork($this->startMapped(...));
    }

    private function startMapped(bool $moved): void
    {
        try {
            $this->composeUp($moved);
        } catch (\Exception $e) {
            if (! self::isSysboxStartRefusal($e)) {
                throw $e;
            }
            (new AccountMapping($this->project))->afterRefusedStart()->recreate();

            return;
        }
        (new AccountMapping($this->project))->ensureMapped();
    }

    private static function isSysboxStartRefusal(\Exception $e): bool
    {
        return AccountRuntime::isSysbox() && AccountMapping::isStartRefusal($e->getMessage());
    }

    /** A new account container in place of the old one; {@see AccountMapping}. */
    public function recreate(): void
    {
        $this->startMovingNetwork(fn () => $this->composeUp(forceRecreate: true));
    }

    /**
     * $start with the network move around it: an account the start puts on pash-tenants has the rest of its move done
     * once it is up, and keeps the whole move for its next start when this one fails.
     *
     * @param  callable(bool): void  $start  told whether the account's compose file changed networks
     */
    private function startMovingNetwork(callable $start): void
    {
        $moved = $this->prepareStart();
        try {
            $start($moved);
        } catch (\Throwable $e) {
            if ($moved) {
                $this->tenantNetworkMove()->startFailed();
            }
            throw $e;
        }
        $this->finishTenantNetworkMove($moved);
    }

    /**
     * The tenant firewall, then an account still on pash-default-network put on pash-tenants, as the update moves a
     * running one. Whether it was, which recreates its container.
     */
    private function prepareStart(): bool
    {
        $this->prepareTenantNetwork();

        return $this->tenantNetworkMove()->beforeStart();
    }

    /**
     * The tenant firewall is applied again after up: a port is bound to its container's address
     * only once the container exists, and until then the bridge drops its frames.
     */
    private function composeUp(bool $forceRecreate = false): void
    {
        $this->project->system()->exec($this->compose()->up($forceRecreate));
        $this->prepareTenantNetwork();
    }

    /** A failure only warns: the account is on pash-tenants already, and only its app's database pin is left behind. */
    private function finishTenantNetworkMove(bool $moved): void
    {
        if (! $moved) {
            return;
        }
        try {
            $this->tenantNetworkMove()->afterStart();
        } catch (\Throwable $e) {
            $this->warn('The account moved to '.TenantNetwork::NAME.', but its app did not follow: '.trim($e->getMessage()));
        }
    }

    private function tenantNetworkMove(): TenantNetworkMove
    {
        return new TenantNetworkMove($this->project);
    }

    private function compose(): RootCompose
    {
        return Privileged::compose($this->project->composeFilePath());
    }

    /**
     * Compose cannot start the account without pash-tenants, whose firewall a reboot drops. A failure only
     * warns: with no rules, enable_icc still drops traffic between the network's members.
     */
    private function prepareTenantNetwork(): void
    {
        try {
            $this->project->system()->exec(TenantNetwork::firewallArgv(), [], 60);
        } catch (\Exception $e) {
            $this->project->shell()->logger()?->warn(
                'The tenant network firewall could not be applied: '.trim($e->getMessage())
            );
        }
    }

    /** The deploy's log when a deploy runs, and the engine's log either way. */
    private function warn(string $message): void
    {
        $this->project->shell()->logger()?->warn($message);
        Log::warning("{$this->project->username()}: {$message}");
    }

    public function down(): void
    {
        $this->project->system()->exec($this->compose()->down());
    }

    public function tearDown(): void
    {
        if (! $this->project->exists()) {
            throw new \Exception(
                "Project of the user '{$this->project->username()}' doesn't exist"
            );
        }

        $this->deleteOuterStack();
    }

    /**
     * Outer compose down (when present) and force-remove the account's DinD container.
     * Safe when compose was never written or was already removed.
     */
    public function deleteOuterStack(): void
    {
        if ($this->project->exists()) {
            $this->project->system()->runProcess($this->compose()->downWithVolumes());
        }
        $this->removeAccountContainer();
    }

    /** Only the account's own container: a foreign one may share the name. */
    private function removeAccountContainer(): void
    {
        $username = $this->project->username();
        if ((new AccountContainers($this->project->system()))->ownsContainerNamed($username)) {
            $this->project->system()->runProcess(Privileged::docker()->forceRemoveContainer($username));
        }
    }
}
