<?php

namespace App\Lib\Domains;

use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * The project's env overrides that name its public URL follow it when its main domain or main HTTPS port moves, since
 * an override wins over the URL the engine gives the app on every deploy.
 *
 * A value equal to the old URL becomes the new one. A URL on the old host keeps its scheme, port and path and moves to
 * the new host. Any other value, and one a vault reference set, is the owner's and stays.
 */
final class PublicUrlOverrides
{
    /**
     * @return list<string> the keys whose value changed
     */
    public static function follow(User $user, ?string $before, ?string $after): array
    {
        if ($before === null || $after === null || $before === $after) {
            return [];
        }

        $vars = $user->getEnvVars();
        $vault = array_flip($user->getVaultEnvKeys());
        $changed = [];
        foreach ($vars as $key => $value) {
            if (isset($vault[$key])) {
                continue;
            }
            $moved = self::moved($value, $before, $after);
            if ($moved !== null && $moved !== $value) {
                $vars[$key] = $moved;
                $changed[] = (string) $key;
            }
        }

        if ($changed !== []) {
            $user->setEnvVars($vars, array_intersect_key($vars, array_flip($changed)));
            $user->save();
            Log::info('The project\'s env overrides that named its old address follow it.', [
                'project' => $user->username,
                'keys' => $changed,
                'url' => $after,
            ]);
        }

        return $changed;
    }

    /**
     * $value on the new address, or null when it does not name the old one.
     */
    public static function moved(string $value, string $before, string $after): ?string
    {
        $trimmed = trim($value);
        if (self::sameUrl($trimmed, $before)) {
            return str_ends_with($trimmed, '/') ? rtrim($after, '/').'/' : $after;
        }

        $oldHost = self::host($before);
        $newHost = self::host($after);
        if ($oldHost === null || $newHost === null || $oldHost === $newHost || self::host($trimmed) !== $oldHost) {
            return null;
        }

        // Only the host part between the scheme's `//` and the next `:`, `/`, `?` or `#` is replaced.
        $replaced = preg_replace('#^(https?://)([^/:?\#@]+)(?=[:/?\#]|$)#i', '${1}'.$newHost, $trimmed, 1, $count);

        return $count === 1 && is_string($replaced) ? $replaced : null;
    }

    private static function sameUrl(string $value, string $url): bool
    {
        return strcasecmp(rtrim($value, '/'), rtrim($url, '/')) === 0;
    }

    private static function host(string $url): ?string
    {
        if (preg_match('#^https?://#i', $url) !== 1 || str_contains($url, '@')) {
            return null;
        }
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? rtrim(strtolower($host), '.') : null;
    }
}
