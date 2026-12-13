<?php

namespace App\Lib\Deploy\Dind;

use App\Lib\Deploy\CacheManager\ImageTransfer;
use App\Lib\Deploy\Platform\Runtime\HostNodeBuild;
use App\Lib\Deploy\ProjectCache;
use App\Lib\Deploy\SafeName;
use App\System\Privileged;
use App\System\Project\Dind\AccountTeardown;

/**
 * Reclaim the Docker-related disk a removed DinD account leaves outside its account container (its
 * node_modules volume, host build caches, ~/docker) in the host's namespaces.
 */
class DindAccountCleanup
{
    /**
     * The requests that reclaim an account's Docker disk: its node_modules volume through the host's daemon,
     * then its caches and ~/docker on disk. No image: the host holds none of an account's
     * ({@see AccountTeardown::delete()}).
     *
     * @return list<list<string>>
     */
    public static function hostCleanupArgvs(string $username, string $homeDir): array
    {
        SafeName::assert($username, 'username for Docker cleanup');
        if (! preg_match('#^/home/[a-zA-Z0-9_.-]+$#', rtrim($homeDir, '/'))) {
            throw new \InvalidArgumentException('Refusing Docker cleanup outside /home/{user}');
        }

        return [
            Privileged::host()->removeAccountDockerStore(HostNodeBuild::nodeModulesVolumeName($username)),
            Privileged::host()->removeAccountDockerFiles(
                ProjectCache::dirFor($username),
                ProjectCache::legacyDirsFor($username),
                rtrim($homeDir, '/').'/docker',
            ),
        ];
    }

    /**
     * Refs the host would recognise, from one-ref-per-line output (`docker
     * images`, `docker ps --format {{.Image}}`).
     *
     * @return list<string>
     */
    public static function parseImageRefLines(string $output): array
    {
        $refs = [];
        foreach (preg_split("/\r\n|\n|\r/", trim($output)) ?: [] as $line) {
            $ref = ImageTransfer::normalizeImageRef(trim($line));
            if ($ref !== null && ! in_array($ref, $refs, true)) {
                $refs[] = $ref;
            }
        }

        return $refs;
    }
}
