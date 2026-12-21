<?php

namespace App\System\Project;

use App\Exceptions\ProblemException;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Per-project IP allow and deny rules, enforced by the host nginx-proxy vhost of every domain and alias of the
 * project. nginx takes the first rule that matches, so the narrowest range comes first and decides: "deny 0.0.0.0/0"
 * and "allow <office>" let the office in, whichever was added first. A deny goes before an allow of the same range.
 * `deny all` ends the list once any allow rule exists, so an allow list admits only its addresses. The rules live on
 * User.details.
 */
final class SiteIpAccess
{
    public const string DETAIL = 'ip_access_rules';

    public const string ALLOW = 'allow';

    public const string DENY = 'deny';

    public const int MAX_RULES = 200;

    public const string NOT_ENFORCED = 'ip_access_not_enforced';

    public const int NOTE_MAX_LENGTH = 255;

    /** The length of the ::ffff:0:0/96 block that maps IPv4 into IPv6. */
    private const int MAPPED_PREFIX_BITS = 96;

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

    /** @return list<string> the PHP hosting projects with IP rules, which only nginx-proxy applies */
    public static function phpProjectsWithRules(): array
    {
        return User::query()->orderBy('username')->get()
            ->filter(static fn (User $user): bool => $user->getTemplate() !== 'dind' && self::hasRules($user))
            ->map(static fn (User $user): string => (string) $user->username)
            ->values()
            ->all();
    }

    /**
     * The edge server's own vhosts carry no IP rules, so a rule stored for a site it serves would be reported on
     * while every address can open the site.
     *
     * @throws ProblemException 409 `ip_access_not_enforced`
     */
    private static function refuseUnlessEnforced(User $user): void
    {
        if (SitePasswordProtection::enforcedFor($user)) {
            return;
        }

        throw ProblemException::conflict(
            'address',
            self::NOT_ENFORCED,
            "The webserver in front of project '{$user->username}' does not apply IP access rules: only nginx-proxy "
            .'does, and behind an edge server only for Docker projects. Choose nginx-proxy as the proxy server to '
            .'restrict this site by address.',
        );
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
        self::refuseUnlessEnforced($user);

        return self::locked($user, static function () use ($user, $action, $normalized, $note): array {
            return self::append($user, $action, $normalized, $note);
        });
    }

    /**
     * @return array{id: string, action: string, address: string, note: ?string, created_at: string}
     *
     * @throws ValidationException
     */
    private static function append(User $user, string $action, string $normalized, ?string $note): array
    {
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
        return self::locked($user, static function () use ($user, $id): bool {
            $rules = self::rules($user);
            $kept = array_values(array_filter($rules, static fn (array $rule): bool => $rule['id'] !== $id));
            if (count($kept) === count($rules)) {
                return false;
            }
            self::store($user, $kept);

            return true;
        });
    }

    /**
     * The rules are one list on User.details, read, changed and written back whole, beside the site password: each
     * change runs under the project's {@see SiteProtectionLock} on the stored list, so a parallel add or a password
     * change cannot drop a rule another call was told is in place.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     *
     * @throws ProblemException 409 `ip_access_busy`
     */
    private static function locked(User $user, callable $change): mixed
    {
        return SiteProtectionLock::run(
            $user,
            'ip_access',
            'ip_access_busy',
            "Another change of project '{$user->username}''s site protection is still being applied; try again.",
            $change,
        );
    }

    public static function lockKey(User $user): string
    {
        return SiteProtectionLock::key($user);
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
        if (self::isIpv4Mapped($packed) && ($prefix === null || ($prefix >= self::MAPPED_PREFIX_BITS && $prefix <= 128))) {
            $packed = substr($packed, -4);
            $prefix = $prefix === null ? null : $prefix - self::MAPPED_PREFIX_BITS;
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
     * `::ffff:a.b.c.d` names an IPv4 visitor, but nginx compares it as an IPv6 range, which an IPv4 visitor never falls
     * in: an allow rule written that way let nobody in. A mapped address, and a range inside the mapped block, is kept
     * as the IPv4 one it names.
     */
    private static function isIpv4Mapped(string $packed): bool
    {
        return strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff");
    }

    /**
     * The nginx access directives of the project, in the order nginx must see them.
     *
     * @return list<string>
     */
    public static function directives(User $user): array
    {
        $rules = self::rules($user);
        usort($rules, static fn (array $a, array $b): int => [self::hostBits($a['address']), $a['action'] === self::ALLOW]
            <=> [self::hostBits($b['address']), $b['action'] === self::ALLOW]);

        $directives = [];
        $allows = false;
        foreach ($rules as $rule) {
            $directives[] = "{$rule['action']} {$rule['address']};";
            $allows = $allows || $rule['action'] === self::ALLOW;
        }
        if ($allows) {
            $directives[] = 'deny all;';
        }

        return $directives;
    }

    /** How many addresses a stored rule spans, as the bits its prefix leaves free: 0 for one address. */
    private static function hostBits(string $address): int
    {
        $bits = str_contains($address, ':') ? 128 : 32;
        if (! str_contains($address, '/')) {
            return 0;
        }

        return $bits - (int) substr($address, strpos($address, '/') + 1);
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
