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
    private const int ATTEMPTS = 24;

    public function __construct(
        private ContainerSiteCopy $copy,
        private WordPressReader $reader,
        private int $retrySeconds = 5,
    ) {}

    public static function in(System $system): self
    {
        return new self(
            new ContainerSiteCopy(static fn (User $project): WordPress => WordPress::for($project, system: $system, skipPlugins: true)),
            new WordPressReader,
        );
    }

    /** @param  list<string>  $sourceHosts  each becomes $user's domain; tried again while the database starts with the stack */
    public function pointAtItself(User $user, array $sourceHosts): void
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                if (! $this->copy->pointCopyAtItself($user, $sourceHosts)) {
                    Log::warning("WordPress in '{$user->username}' uses a database another project owns; its addresses were not rewritten.");
                }

                return;
            } catch (\RuntimeException $e) {
                if ($attempt >= self::ATTEMPTS) {
                    throw $e;
                }
                sleep($this->retrySeconds);
            }
        }
    }

    /** @param  list<string>  $knownHosts  rewritten with the hosts its own database names; nothing without an installed WordPress */
    public function pointAtItselfFromItsOwnAddresses(User $user, array $knownHosts): void
    {
        $named = $this->holdsWordPress($user) ? $this->hostsOnceItAnswers($user) : [];
        $hosts = $named === [] ? [] : array_diff([...$knownHosts, ...$named], ['', (string) $user->domain]);
        if ($hosts !== []) {
            $this->pointAtItself($user, array_values(array_unique($hosts)));
        }
    }

    /** Containers that cannot be asked are taken to hold none, so a restore that went through is not failed by the question. */
    private function holdsWordPress(User $user): bool
    {
        try {
            return $this->reader->version($user) !== null;
        } catch (\RuntimeException $e) {
            Log::warning("The containers of '{$user->username}' could not be asked for a WordPress: ".$e->getMessage());

            return false;
        }
    }

    /** @return list<string> none when no installed WordPress answered in time */
    private function hostsOnceItAnswers(User $user): array
    {
        for ($attempt = 1; ; $attempt++) {
            $hosts = $this->copy->sourceHosts($user);
            if ($hosts !== [] || $attempt >= self::ATTEMPTS) {
                return $hosts;
            }
            sleep($this->retrySeconds);
        }
    }
}
