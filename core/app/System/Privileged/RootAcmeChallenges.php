<?php

namespace App\System\Privileged;

/** A domain's HTTP-01 challenge files, named by the domain alone: the broker makes the path below the engine's. */
final class RootAcmeChallenges
{
    private const AREA = 'acme';

    /** @return list<string> */
    public function removeChallenges(string $domain, string ...$domains): array
    {
        return Root::action(self::AREA, __FUNCTION__, self::hostnames([$domain, ...$domains]));
    }

    /**
     * Only the directories nothing was added to or removed from for $minutes.
     *
     * @return list<string>
     */
    public function removeStaleChallenges(int $minutes, string $domain, string ...$domains): array
    {
        return Root::action(self::AREA, __FUNCTION__, [
            HostValues::positive($minutes, 'minutes'),
            ...self::hostnames([$domain, ...$domains]),
        ]);
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private static function hostnames(array $names): array
    {
        return array_map(static fn (string $name): string => Arguments::hostname($name), $names);
    }
}
