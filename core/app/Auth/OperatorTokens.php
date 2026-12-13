<?php

namespace App\Auth;

use App\Models\Admin;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\NewAccessToken;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The operator's own tokens of one kind: `api` for software, `mcp` for assistants. Minted, narrowed, revoked and
 * deleted the same way by `pae configure` and the API, always within the caller's own token: {@see CallerScope}.
 */
class OperatorTokens
{
    private const LIFETIME = '/^(\d+)\s*([smhdw])$/i';

    public const REVOKED = 'This token is revoked: it reaches nothing, and its projects and commands are no longer changed.';

    private const UNIT_SECONDS = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800];

    /** The latest moment `expires_at`, a TIMESTAMP column, can hold (2038-01-19 03:14:07 UTC). */
    private const LATEST_EXPIRY = 2147483647;

    public function __construct(
        private readonly string $ability,
        private readonly CallerScope $caller,
    ) {}

    /** The caller defaults to the token of the current request; the console has none and holds everything. */
    public static function api(?CallerScope $caller = null): self
    {
        return new self(TokenAbilities::API, $caller ?? CallerScope::forCurrentRequest());
    }

    public static function mcp(?CallerScope $caller = null): self
    {
        return new self(TokenAbilities::MCP, $caller ?? CallerScope::forCurrentRequest());
    }

    /**
     * The tokens of this kind the caller covers, oldest first. A token from before the split carries `*` and
     * satisfies both kinds, so it is listed under both.
     *
     * @return list<PersonalAccessToken>
     */
    public function all(): array
    {
        $tokens = [];
        foreach (Admin::rootAccount()->tokens()->orderBy('id')->get() as $token) {
            if ($token instanceof PersonalAccessToken && $this->isOfThisKind($token) && $this->caller->covers($token)) {
                $tokens[] = $token;
            }
        }

        return $tokens;
    }

    /**
     * @throws ModelNotFoundException when the root account has no token of this kind under $id
     * @throws AuthorizationException when the caller does not cover it
     */
    public function find(int $id): PersonalAccessToken
    {
        $token = Admin::rootAccount()->tokens()->whereKey($id)->first();

        if (! $token instanceof PersonalAccessToken || ! $this->isOfThisKind($token)) {
            throw (new ModelNotFoundException)->setModel(PersonalAccessToken::class, [$id]);
        }

        $this->caller->mayManage($token);

        return $token;
    }

    /** Whether the caller may see and change $token. */
    public function covers(PersonalAccessToken $token): bool
    {
        return $this->caller->covers($token);
    }

    /**
     * A new token of this kind; its plaintext is in the result and nowhere else.
     *
     * @param  ?string  $lifetime  a number and a unit (30m, 12h, 90d, 2w), or null for a token that never expires
     * @param  list<string>|null  $projects  the projects it may reach, or null for every project
     * @param  list<string>|null  $limit  the REST operations or MCP commands it may call, or null for all
     *
     * @throws AuthorizationException|ValidationException when it would reach past the caller
     */
    public function mint(string $name, ?string $lifetime = null, ?array $projects = null, ?array $limit = null): NewAccessToken
    {
        $api = $this->ability === TokenAbilities::API;
        $abilities = TokenAbilities::build(
            api: $api,
            mcp: ! $api,
            commands: $api ? null : $limit,
            routes: $api ? $limit : null,
            projects: self::storedNames($projects),
        );
        $expiresAt = $lifetime === null || trim($lifetime) === '' ? null : self::expiry($lifetime);

        $this->caller->mayGrant($abilities, $expiresAt);

        return Admin::rootAccount()->createToken($name, $abilities, $expiresAt);
    }

    /**
     * Limits what the token may call: REST operations for an `api` token, MCP commands for an `mcp` one. Null
     * lifts the limit.
     *
     * @param  list<string>|null  $keys
     */
    public function limit(PersonalAccessToken $token, ?array $keys): PersonalAccessToken
    {
        $abilities = TokenAbilities::of($token);

        return $this->change($token, $this->ability === TokenAbilities::API ? $abilities->withRoutes($keys) : $abilities->withCommands($keys));
    }

    /**
     * Replaces the projects the token may reach; null removes the scope, an empty list leaves it no project.
     *
     * @param  list<string>|null  $projects
     */
    public function scope(PersonalAccessToken $token, ?array $projects): PersonalAccessToken
    {
        return $this->change($token, TokenAbilities::of($token)->withProjects(self::storedNames($projects)));
    }

    /**
     * Each project as it is stored. The `exists` rule matches a name in any case (MySQL's collation), while a token
     * compares names exactly, so a scope kept as typed ("pa565A") reached nothing. Unknown names are left as given.
     *
     * @param  list<string>|null  $projects
     * @return list<string>|null
     */
    private static function storedNames(?array $projects): ?array
    {
        if ($projects === null || $projects === []) {
            return $projects;
        }

        $lower = array_values(array_unique(array_map(strtolower(...), $projects)));
        $stored = User::query()
            ->whereRaw('LOWER(username) IN ('.implode(',', array_fill(0, count($lower), '?')).')', $lower)
            ->pluck('username')
            ->mapWithKeys(fn (string $username): array => [strtolower($username) => $username])
            ->all();

        return array_values(array_unique(array_map(fn (string $p): string => $stored[strtolower($p)] ?? $p, $projects)));
    }

    /**
     * Refused everywhere at once; it stays listed, and cannot be un-revoked. Revoking it again changes nothing:
     * `revoked_at` keeps the moment it was first revoked, as `pae api:mcp-tokens:revoke` and the wizard keep it.
     */
    public function revoke(PersonalAccessToken $token): PersonalAccessToken
    {
        $this->caller->mayManage($token);
        if (! $token->isRevoked()) {
            $token->forceFill(['revoked_at' => Carbon::now()])->save();
        }

        return $token;
    }

    public function delete(PersonalAccessToken $token): void
    {
        $this->caller->mayManage($token);
        $token->delete();
    }

    /** What the token may call of this kind's surface, null when it is not limited. */
    public function limitOf(PersonalAccessToken $token): ?array
    {
        $abilities = TokenAbilities::of($token);

        return $this->ability === TokenAbilities::API ? $abilities->routes() : $abilities->commands();
    }

    /** @return array<string, mixed> */
    public function toArray(PersonalAccessToken $token): array
    {
        $abilities = TokenAbilities::of($token);

        return [
            'id' => $token->id,
            'name' => $token->name,
            $this->ability === TokenAbilities::API ? 'routes' : 'commands' => $this->limitOf($token),
            'projects' => $abilities->projects(),
            'legacy' => $abilities->isLegacy(),
            'expires_at' => $token->expires_at,
            'last_used_at' => $token->last_used_at,
            'revoked_at' => $token->revoked_at,
            'created_at' => $token->created_at,
        ];
    }

    public static function badLifetime(string $lifetime): ?string
    {
        if (trim($lifetime) === '') {
            return null;
        }
        if (preg_match(self::LIFETIME, trim($lifetime), $m) !== 1) {
            return 'Give a number and a unit, like 90d — or leave it empty.';
        }
        if (ltrim($m[1], '0') === '') {
            // A token that expires as it is made can never authenticate; `pae` refuses --expires=0d the same way.
            return 'A token has to last at least 1'.strtolower($m[2]).', like 90d — or leave it empty for a token that does not expire.';
        }

        return self::tooLong($m[1], $m[2]);
    }

    /**
     * Why a lifetime of $amount $unit cannot be stored, or null when it can. A larger one overflowed into a date
     * centuries ago (999999999d gave year 933), and anything past 2038 does not fit the column.
     */
    public static function tooLong(string $amount, string $unit): ?string
    {
        $left = self::LATEST_EXPIRY - Carbon::now()->getTimestamp();
        $digits = ltrim($amount, '0');

        if (strlen($digits) <= 15 && (int) $digits <= intdiv($left, self::UNIT_SECONDS[strtolower($unit)])) {
            return null;
        }

        return 'That is longer than a token can last: it has to expire by '
            .Carbon::createFromTimestampUTC(self::LATEST_EXPIRY)->toDateString()
            .'. Leave it empty for a token that does not expire.';
    }

    public static function expiry(string $lifetime): Carbon
    {
        preg_match(self::LIFETIME, trim($lifetime), $m);

        return Carbon::now()->add(match (strtolower($m[2])) {
            's' => 'seconds',
            'm' => 'minutes',
            'h' => 'hours',
            'w' => 'weeks',
            default => 'days',
        }, (int) $m[1]);
    }

    /**
     * A revoked token cannot be changed: a 200 would suggest the change took effect.
     *
     * @param  array<int, string>  $abilities
     *
     * @throws ConflictHttpException (409) when the token is revoked
     */
    private function change(PersonalAccessToken $token, array $abilities): PersonalAccessToken
    {
        $this->caller->mayManage($token);
        if ($token->isRevoked()) {
            throw new ConflictHttpException(self::REVOKED);
        }
        $this->caller->mayGrant($abilities, $token->expires_at);
        $token->forceFill(['abilities' => $abilities])->save();

        return $token;
    }

    private function isOfThisKind(PersonalAccessToken $token): bool
    {
        $abilities = TokenAbilities::of($token);

        return $this->ability === TokenAbilities::API ? $abilities->mayUseApi() : $abilities->mayUseMcp();
    }
}
