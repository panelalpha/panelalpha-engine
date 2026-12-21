<?php

namespace App\Lib\Project;

use App\Lib\Git\DeployKey;
use App\Lib\Host\ProjectMemory;
use App\Lib\Limits\ResourceLimit;
use App\Models\User;
use App\System\Project\Dind\Strategy\AccountSecrets;

/**
 * The `details` blob a freshly created project starts life with. Its limits come from {@see ResourceLimit}, so a new one
 * need not be listed here, nor the asymmetry of disk_space_limit defaulting to -1 and every other limit to null.
 */
final class NewProjectDetails
{
    /** Copied straight through when present, null when absent. */
    private const SETTINGS = [
        'php_fpm_pool_settings',
        'lsphp_settings',
        'redis_config',
    ];

    /**
     * Where the code comes from. `git_token` is resolved from the vault before this point
     * (the plaintext, a literal, or null) and encrypted by the User model from here on.
     */
    private const SOURCE = [
        'template',
        'git_repo',
        'git_branch',
        'git_token',
    ];

    /**
     * @param  array<string, mixed>  $params  validated create parameters
     * @param  array<string, mixed>  $domainDetails  what the allocator resolved: where the name came from,
     *                                               whether it reaches this host from outside, and which preferred rung was skipped and why
     * @param  array<string, string>  $envVars
     * @return array<string, mixed>
     */
    public static function build(array $params, array $domainDetails, array $envVars): array
    {
        $details = self::account((string) $params['username']) + self::limits($params, ProjectMemory::resolve(...));

        foreach (self::SETTINGS as $key) {
            $details[$key] = $params[$key] ?? null;
        }

        $details['dedicated_ipv4'] = ! empty($params['dedicated_ipv4']);
        $details['dedicated_ipv6'] = ! empty($params['dedicated_ipv6']);

        foreach (self::SOURCE as $key) {
            $details[$key] = $params[$key] ?? null;
        }
        if (is_array($params[DeployKey::DETAIL] ?? null)) {
            $details[DeployKey::DETAIL] = $params[DeployKey::DETAIL];
        }

        $details['env_vars'] = $envVars;
        $details['domain'] = $domainDetails;

        return $details;
    }

    /**
     * The blob for a clone or staging mirror, from the copied project: its stored keys, dedicated-address flags off (a copy
     * gets its own address or none), its memory limit at most this host's ({@see ProjectMemory::forCopy()}), a salt of its
     * own for its generated secrets ({@see AccountSecrets}), and the git branch and token via
     * {@see User::copiedDeploySnapshot()} instead.
     *
     * @param  array<string, mixed>  $source  the copied project's details
     * @return array<string, mixed>
     */
    public static function forCopy(string $username, array $source): array
    {
        $details = self::account($username) + self::limits($source, ProjectMemory::forCopy(...));

        foreach (self::SETTINGS as $key) {
            $details[$key] = $source[$key] ?? null;
        }

        $details['dedicated_ipv4'] = false;
        $details['dedicated_ipv6'] = false;
        $details['template'] = $source['template'] ?? null;
        $details['git_repo'] = $source['git_repo'] ?? null;
        $details['app_port'] = $source['app_port'] ?? null;

        return $details;
    }

    /**
     * Where the account lives, and the salt its generated secrets are derived with: a project that takes a deleted
     * project's name gets secrets of its own.
     *
     * @return array<string, string>
     */
    private static function account(string $username): array
    {
        return [
            'home_dir' => "/home/{$username}",
            'mysql_prefix' => $username.'_',
            ...AccountSecrets::newProjectDetails(),
        ];
    }

    /**
     * Every resource limit from $values. A limit that cannot be unset takes the host default, also for a copy of a
     * project stored without one.
     *
     * @param  array<string, mixed>  $values
     * @param  callable(?int): int  $memoryMb  the memory limit a project with the stored one gets
     * @return array<string, int|float|null>
     */
    private static function limits(array $values, callable $memoryMb): array
    {
        $limits = [];
        foreach (ResourceLimit::all() as $limit) {
            $value = self::limitValue($limit, $values[$limit->key] ?? null);
            $limits[$limit->key] = $limit->alwaysApplies
                ? $memoryMb($value === null ? null : (int) $value)
                : $value;
        }

        return $limits;
    }

    /**
     * A limit normalised as the console stores it, so -1 is "no limit"; the
     * default when nothing was given.
     */
    private static function limitValue(ResourceLimit $limit, mixed $raw): int|float|null
    {
        if ($raw === null) {
            return $limit->startsUnlimited ? ResourceLimit::UNLIMITED : null;
        }

        return $limit->normalize($raw);
    }
}
