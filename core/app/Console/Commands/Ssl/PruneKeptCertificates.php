<?php

namespace App\Console\Commands\Ssl;

use App\Lib\Ssl\KeptCertificate;
use App\Models\User;
use App\System;
use Illuminate\Console\Command;
use Throwable;

/**
 * A deleted domain keeps its certificate for a re-add moments later ({@see KeptCertificate}). Once that window has
 * passed and the name was not added back, its certificate and private key have no reader left, so they are removed.
 */
class PruneKeptCertificates extends Command
{
    protected $signature = 'ssl:kept:prune';

    protected $description = 'Remove the certificate and key a deleted domain kept, once the window to add it back has passed';

    public function handle(System $system): int
    {
        $pruned = 0;
        foreach (User::query()->where('details', 'like', '%'.KeptCertificate::DETAIL.'%')->get() as $user) {
            $domain = KeptCertificate::expiredDomain($user);
            if ($domain === null) {
                continue;
            }
            try {
                if (KeptCertificate::discard($system, $user, $domain)) {
                    $pruned++;
                }
                KeptCertificate::forget($user);
                $user->save();
            } catch (Throwable $e) {
                $this->warn("{$user->username}: the certificate kept for {$domain} was not removed: {$e->getMessage()}");
            }
        }
        $this->info("Removed the kept certificate of {$pruned} deleted domain(s).");

        return 0;
    }
}
