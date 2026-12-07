<?php

namespace App\System\Project;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Per-project IP allow and deny rules, enforced by the host nginx-proxy vhost of every domain and alias of the
 * project. Deny rules come first, then allow rules, then `deny all` once any allow rule exists, so an allow list
 * admits only its addresses and a deny rule always wins. The rules live on User.details.
 */
final class SiteIpAccess
{
    public const string DETAIL = 'ip_access_rules';

    public const string ALLOW = 'allow';

    public const string DENY = 'deny';

    public const int MAX_RULES = 200;

    public const int NOTE_MAX_LENGTH = 255;

    /**
     * @return list<array{id: string, action: string, address: string, note: ?string, created_at: string}>
     */
    public static function rules(User $user): array
    {
        $stored = $user->getDetails()[self::DETAIL] ?? [];
        if (! is_array($stored)) {
            return [];
        }

        $rules = [];
        foreach ($stored as $rule) {
            if (! is_array($rule)) {
                continue;
            }
            $action = $rule['action'] ?? null;
            $address = is_string($rule['address'] ?? null) ? self::normalizeAddress($rule['address']) : null;
            if (! in_array($action, [self::ALLOW, self::DENY], true) || $address === null || ! is_string($rule['id'] ?? null)) {
                continue;
            }
            $rules[] = [
                'id' => $rule['id'],
                'action' => $action,
                'address' => $address,
                'note' => is_string($rule['note'] ?? null) && $rule['note'] !== '' ? $rule['note'] : null,
                'created_at' => is_string($rule['created_at'] ?? null) ? $rule['created_at'] : '',
            ];
        }

        return $rules;
    }

    public static function hasRules(User $user): bool
    {
        return self::rules($user) !== [];
    }

    /**
     * Adds one rule and applies it before answering.
     *
     * @return array{id: string, action: string, address: string, note: ?string, created_at: string}
     *
     * @throws ValidationException on an invalid action or address, a duplicate, or one rule too many
     */
    public static function add(User $user, string $action, string $address, ?string $note = null): array
    {
        if (! in_array($action, [self::ALLOW, self::DENY], true)) {
            throw ValidationException::withMessages(['action' => 'The action must be allow or deny.']);
        }
        $normalized = self::normalizeAddress($address);
        if ($normalized === null) {
            throw ValidationException::withMessages(['address' => 'The address must be an IPv4 or IPv6 address or a CIDR range.']);
        }

        $rules = self::rules($user);
        foreach ($rules as $rule) {
            if ($rule['action'] === $action && $rule['address'] === $normalized) {
                throw ValidationException::withMessages(['address' => "The project already has a {$action} rule for {$normalized}."]);
            }
        }
        if (count($rules) >= self::MAX_RULES) {
            throw ValidationException::withMessages(['address' => 'A project holds at most '.self::MAX_RULES.' IP access rules.']);
        }

        $note = $note === null ? null : trim($note);
        $rule = [
            'id' => bin2hex(random_bytes(8)),
            'action' => $action,
            'address' => $normalized,
            'note' => $note === '' ? null : $note,
            'created_at' => now()->toIso8601ZuluString(),
        ];
        $rules[] = $rule;
        self::store($user, $rules);

        return $rule;
    }

    /** Removes one rule; false when the project has no rule of that id. */
    public static function remove(User $user, string $id): bool
    {
        $rules = self::rules($user);
        $kept = array_values(array_filter($rules, static fn (array $rule): bool => $rule['id'] !== $id));
        if (count($kept) === count($rules)) {
            return false;
        }
        self::store($user, $kept);

        return true;
    }

    /**
     * An address or CIDR range in its canonical spelling, the host bits of a range cleared and a full-length prefix
     * dropped; null when it is neither.
     */
    public static function normalizeAddress(string $address): ?string
    {
        $address = trim($address);
        $prefix = null;
        if (str_contains($address, '/')) {
            [$address, $prefixText] = explode('/', $address, 2);
            if (! ctype_digit($prefixText) || strlen($prefixText) > 3) {
                return null;
            }
            $prefix = (int) $prefixText;
        }

        $packed = filter_var($address, FILTER_VALIDATE_IP) === false ? false : @inet_pton($address);
        if ($packed === false) {
            return null;
        }
        $bits = strlen($packed) * 8;
        if ($prefix === null || $prefix === $bits) {
            return (string) inet_ntop($packed);
        }
        if ($prefix > $bits) {
            return null;
        }

        $masked = '';
        for ($i = 0; $i < strlen($packed); $i++) {
            $keep = max(0, min(8, $prefix - $i * 8));
            $mask = $keep === 0 ? 0 : (0xFF << (8 - $keep)) & 0xFF;
            $masked .= chr(ord($packed[$i]) & $mask);
        }

        return inet_ntop($masked).'/'.$prefix;
    }

    /**
     * The nginx access directives of the project, in the order nginx must see them.
     *
     * @return list<string>
     */
    public static function directives(User $user): array
    {
        $rules = self::rules($user);
        $deny = array_values(array_filter($rules, static fn (array $rule): bool => $rule['action'] === self::DENY));
        $allow = array_values(array_filter($rules, static fn (array $rule): bool => $rule['action'] === self::ALLOW));

        $directives = [];
        foreach ($deny as $rule) {
            $directives[] = "deny {$rule['address']};";
        }
        foreach ($allow as $rule) {
            $directives[] = "allow {$rule['address']};";
        }
        if ($allow !== []) {
            $directives[] = 'deny all;';
        }

        return $directives;
    }

    /**
     * @return array{ip_access_enabled: bool, ip_access_directives: list<string>}
     */
    public static function nginxTemplateVars(User $user): array
    {
        $directives = self::directives($user);

        return [
            'ip_access_enabled' => $directives !== [],
            'ip_access_directives' => $directives,
        ];
    }

    /**
     * @param  list<array{id: string, action: string, address: string, note: ?string, created_at: string}>  $rules
     */
    private static function store(User $user, array $rules): void
    {
        $details = $user->getDetails();
        if ($rules === []) {
            unset($details[self::DETAIL]);
        } else {
            $details[self::DETAIL] = $rules;
        }
        $user->details = $details;
        $user->save();

        SitePasswordProtection::rebuildVhosts($user, 'IP access protection');
        SitePasswordProtection::syncTunnelOrigins($user);
    }
}
