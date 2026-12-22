<?php

namespace App\System\Project;

use App\Lib\Deploy\Dind\TenantNetwork;
use App\System;

/**
 * The network an account's own compose file names: pash-tenants, or pash-default-network for an account created before
 * it existed. Only that one line ever changes: re-rendering the template replaced files an older account mounts.
 */
final class AccountNetworkFile
{
    public function __construct(
        private System $system,
        private string $path,
    ) {}

    /** Whether the file changed; nothing happens without a file. */
    public function pointAtTenantNetwork(): bool
    {
        $compose = $this->contents();
        if ($compose === null) {
            return false;
        }

        return $this->rename($compose);
    }

    /**
     * Before a start: the file stops naming pash-default-network, so the account joins pash-tenants instead. A host
     * without pash-tenants keeps the file as it is. Whether it changed.
     */
    public function pointAtTenantNetworkBeforeStart(): bool
    {
        $compose = $this->contents();
        if ($compose === null || TenantNetwork::composeOnTenantNetwork($compose) === $compose) {
            return false;
        }

        return $this->hostHasTenantNetwork() && $this->rename($compose);
    }

    /**
     * After a start that failed: the file names pash-default-network again, so the next start sees the move is still to
     * be done, the application's database address included.
     */
    public function pointBackAfterFailedStart(): void
    {
        $compose = $this->contents();
        if ($compose === null) {
            return;
        }
        $this->system->filesystem()->filePutContents($this->path, TenantNetwork::composeOnLegacyNetwork($compose));
    }

    private function rename(string $compose): bool
    {
        $moved = TenantNetwork::composeOnTenantNetwork($compose);
        if ($moved === $compose) {
            return false;
        }
        $this->system->filesystem()->filePutContents($this->path, $moved);

        return true;
    }

    private function contents(): ?string
    {
        $filesystem = $this->system->filesystem();

        return $filesystem->fileExists($this->path) ? $filesystem->fileGetContents($this->path) : null;
    }

    private function hostHasTenantNetwork(): bool
    {
        $process = $this->system->runProcess(TenantNetwork::idArgv(), [], 30);

        return $process->isSuccessful() && trim($process->getOutput()) !== '';
    }
}
