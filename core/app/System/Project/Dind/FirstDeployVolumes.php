<?php

namespace App\System\Project\Dind;

/**
 * Whether a first deploy stopped for disk takes the account's volumes down with its stack: only when this deploy made
 * every one of them, since compose `down -v` cannot take only some.
 */
final class FirstDeployVolumes
{
    private const COMPOSE_PROJECT_LABEL = 'com.docker.compose.project';

    private const ANONYMOUS_LABEL = 'com.docker.volume.anonymous';

    /**
     * True when every volume was created once the deploy had started, each named one by compose for $composeProject.
     * A volume the engine created itself (a restore's) has no compose label, whatever its time says.
     *
     * @param  list<array<string, mixed>>  $volumes  the account daemon's `docker volume ls`
     */
    public static function allMadeByTheDeploy(array $volumes, string $composeProject, int $deployStartedAt): bool
    {
        foreach ($volumes as $volume) {
            $labels = is_array($volume['Labels'] ?? null) ? $volume['Labels'] : [];
            $anonymous = array_key_exists(self::ANONYMOUS_LABEL, $labels);
            if (! $anonymous && ($labels[self::COMPOSE_PROJECT_LABEL] ?? null) !== $composeProject) {
                return false;
            }
            $createdAt = is_string($volume['CreatedAt'] ?? null) ? strtotime($volume['CreatedAt']) : false;
            if ($createdAt === false || $createdAt < $deployStartedAt) {
                return false;
            }
        }

        return true;
    }
}
