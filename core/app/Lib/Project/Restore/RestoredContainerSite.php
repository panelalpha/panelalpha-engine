<?php

namespace App\Lib\Project\Restore;

use App\Models\User;
use App\System;
use App\System\Project\Backup\Manifest\WordPressReader;
use App\System\Project\PhpHosting\WordPress\ContainerSiteCopy;
use App\System\Project\PhpHosting\WordPress\WordPress;
use Illuminate\Support\Facades\Log;

/** A WordPress in the containers of a project a restore made, whose database still names the addresses it was backed up on. */
final readonly class RestoredContainerSite
{
    public function __construct(
        private ContainerSiteCopy $copy,
        private WordPressReader $reader,
    ) {}

    public static function in(System $system): self
    {
        return new self(
            new ContainerSiteCopy(static fn (User $project): WordPress => WordPress::for($project, system: $system, skipPlugins: true)),
            new WordPressReader,
        );
    }

    /** @param  list<string>  $sourceHosts  each becomes $user's domain once WordPress answers; none for one that was never installed */
    public function pointAtItself(User $user, array $sourceHosts): void
    {
        if ($this->reader->isInstalled($user)) {
            $this->rewrite($user, $sourceHosts);
        }
    }

    /** @param  list<string>  $knownHosts  rewritten with the hosts its own database names; nothing without an installed WordPress */
    public function pointAtItselfFromItsOwnAddresses(User $user, array $knownHosts): void
    {
        $named = $this->holdsInstalledWordPress($user) ? $this->copy->sourceHosts($user) : [];
        $hosts = $named === [] ? [] : array_diff([...$knownHosts, ...$named], ['', (string) $user->domain]);
        if ($hosts !== []) {
            $this->rewrite($user, array_values(array_unique($hosts)));
        }
    }

    /** @param  list<string>  $sourceHosts */
    private function rewrite(User $user, array $sourceHosts): void
    {
        if (! $this->copy->pointCopyAtItself($user, $sourceHosts)) {
            Log::warning("WordPress in '{$user->username}' uses a database another project owns; its addresses were not rewritten.");
        }
    }

    /** Containers that cannot be asked are taken to hold none, so a restore that went through is not failed by the question. */
    private function holdsInstalledWordPress(User $user): bool
    {
        try {
            return $this->reader->version($user) !== null && $this->reader->isInstalled($user);
        } catch (\RuntimeException $e) {
            Log::warning("The containers of '{$user->username}' could not be asked for a WordPress: ".$e->getMessage());

            return false;
        }
    }
}
