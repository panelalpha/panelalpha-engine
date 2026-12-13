<?php

namespace App\System\Project;

/**
 * A project's site password and IP rules, given to a staging copy or a restored project before its vhosts are
 * written, so a private site does not come back public. The password travels as its hash, never in plain.
 */
final class SiteProtectionCopy
{
    /**
     * From a project's own details (a live project, or the record a kept backup holds of a deleted one).
     *
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    public static function fromDetails(array $details): array
    {
        $enabled = (bool) ($details[SitePasswordProtection::DETAIL_ENABLED] ?? false);

        return self::of(
            $enabled ? ($details[SitePasswordProtection::DETAIL_HASH] ?? null) : null,
            $details[SitePasswordProtection::DETAIL_VERSION] ?? null,
            $details[SitePasswordProtection::DETAIL_USERNAME] ?? null,
            $details[SiteIpAccess::DETAIL] ?? null,
        );
    }

    /**
     * From a backup manifest's `access` section ({@see Backup\Manifest\AccessSection}), its secret values opened.
     *
     * @param  array<string, mixed>  $access
     * @return array<string, mixed>
     */
    public static function fromManifestAccess(array $access): array
    {
        $password = is_array($access['site_password'] ?? null) ? $access['site_password'] : [];
        $enabled = ($password['enabled'] ?? false) === true;

        return self::of(
            $enabled ? ($password['hash'] ?? null) : null,
            $password['version'] ?? null,
            $password['username'] ?? null,
            $access['ip_access'] ?? null,
        );
    }

    /** @return array<string, mixed> */
    private static function of(mixed $hash, mixed $version, mixed $username, mixed $rules): array
    {
        $details = [];
        if (is_string($hash) && $hash !== '') {
            $details[SitePasswordProtection::DETAIL_ENABLED] = true;
            $details[SitePasswordProtection::DETAIL_HASH] = $hash;
            $details[SitePasswordProtection::DETAIL_VERSION] = is_int($version) && $version > 0 ? $version : 1;
            if (is_string($username) && SitePasswordProtection::isValidUsername($username)) {
                $details[SitePasswordProtection::DETAIL_USERNAME] = $username;
            }
        }

        $kept = [];
        foreach (is_array($rules) ? $rules : [] as $rule) {
            $address = is_array($rule) && is_string($rule['address'] ?? null) ? SiteIpAccess::normalizeAddress($rule['address']) : null;
            if ($address === null || ! in_array($rule['action'] ?? null, [SiteIpAccess::ALLOW, SiteIpAccess::DENY], true) || ! is_string($rule['id'] ?? null)) {
                continue;
            }
            $kept[] = [
                'id' => $rule['id'],
                'action' => $rule['action'],
                'address' => $address,
                'note' => is_string($rule['note'] ?? null) && $rule['note'] !== '' ? $rule['note'] : null,
                'created_at' => is_string($rule['created_at'] ?? null) ? $rule['created_at'] : '',
            ];
        }
        if ($kept !== []) {
            $details[SiteIpAccess::DETAIL] = array_slice($kept, 0, SiteIpAccess::MAX_RULES);
        }

        return $details;
    }
}
