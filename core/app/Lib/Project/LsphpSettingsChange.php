<?php

namespace App\Lib\Project;

use App\Models\User;
use App\System;
use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\LiteSpeedStack;
use Illuminate\Support\Facades\Log;

/**
 * New LSPHP settings saved on a running LiteSpeed account: lsphp reads them from its environment only when it
 * starts, so each running lsphp gets the new command and restarts. A new PHP_LSAPI_CHILDREN also changes the
 * vhosts' maxConns ({@see User::getLsPhpMaxConns()}), so those are rendered again.
 */
final class LsphpSettingsChange
{
    public function __construct(private System $system) {}

    /**
     * Best effort: the settings are saved either way, and a failure here is logged; the next rebuild applies them.
     *
     * @param  array<string, string>  $before  {@see User::getLsPhpSettings()} before the save
     */
    public function apply(User $user, array $before): void
    {
        if ($user->getLsPhpSettings() === $before) {
            return;
        }

        try {
            $runtime = $user->project($this->system)->runtime();
            if (! $runtime instanceof PhpHosting) {
                return;
            }
            $stack = $runtime->stackVariant();
            if (! $stack instanceof LiteSpeedStack) {
                return;
            }

            $runtime->phpRuntime()->syncPhpHandlersScripts();
            $runtime->syncServices();
            foreach ($stack->usedPhpVersions() as $phpVersion) {
                $runtime->phpRuntime()->restartPhpHandler($phpVersion);
            }

            if ($user->getLsPhpMaxConns() !== max(1, (int) ($before['PHP_LSAPI_CHILDREN'] ?? 0))) {
                $this->renderPhpVhosts($user);
            }
        } catch (\Throwable $e) {
            Log::warning('New LSPHP settings saved, but not applied to the running account', [
                'username' => $user->username,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function renderPhpVhosts(User $user): void
    {
        $rendered = false;
        foreach ($user->getDomains() as $domain) {
            if ($domain->getPhpVersion() === null) {
                continue;
            }
            $domain->projectDomain()->rebuild();
            $rendered = true;
        }
        if ($rendered) {
            $this->system->reloadWebserver();
        }
    }
}
