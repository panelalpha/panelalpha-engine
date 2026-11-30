<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @psalm-type ProxyRuleMetadata = array{
 *   description?: string,
 *   source?: string,
 *   original_port?: int,
 *   to?: int,
 *   port_scheme?: string,
 * }
 *
 * @property int $id
 * @property string $owner_scope
 * @property ?string $username
 * @property bool $enabled
 * @property string $transport
 * @property ?string $listen_ip
 * @property int $listen_port
 * @property ?string $server_name
 * @property string $upstream_host
 * @property int $upstream_port
 * @property ?string $upstream_protocol
 * @property bool $is_generated
 * @property ?ProxyRuleMetadata $metadata
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property ?User $user
 *
 * @method static ?ProxyRule find(int $id)
 */
class ProxyRule extends Model
{
    protected $fillable = [
        'owner_scope',
        'username',
        'enabled',
        'transport',
        'listen_ip',
        'listen_port',
        'server_name',
        'upstream_host',
        'upstream_port',
        'upstream_protocol',
        'is_generated',
        'metadata',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'is_generated' => 'boolean',
        'listen_port' => 'integer',
        'upstream_port' => 'integer',
        'metadata' => 'array',
    ];

    /**
     * System rules first, then in creation order.
     *
     * @return array<ProxyRule>
     */
    public static function getEnabled(): array
    {
        /** @var Collection<array-key, ProxyRule> */
        $query = self::query()
            ->where('enabled', true)
            ->orderBy('owner_scope', 'asc')
            ->orderBy('created_at', 'asc')
            ->get();

        return $query->all();
    }

    /**
     * Get the user associated with this proxy rule (for user-owned rules).
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'username', 'username');
    }

    /**
     * Scope to get only system-owned rules.
     */
    public function scopeSystemOwned(Builder $query): Builder
    {
        return $query->where('owner_scope', 'system');
    }

    /**
     * Scope to get only user-owned rules.
     */
    public function scopeUserOwned(Builder $query): Builder
    {
        return $query->where('owner_scope', 'user');
    }

    /**
     * Scope to get rules for a specific user.
     */
    public function scopeForUser(Builder $query, string $username): Builder
    {
        return $query->where('owner_scope', 'user')->where('username', $username);
    }

    /**
     * Remove user-scoped rules that were never linked to a username.
     * Older panel creates omitted username, so FK cascade / forUser() could not clean them.
     */
    public static function pruneOrphanUserRules(): int
    {
        return self::query()
            ->where('owner_scope', 'user')
            ->whereNull('username')
            ->delete();
    }

    /**
     * Move this project's proxy rules from one FQDN to another (domain rename).
     * Also retargets www.$from → www.$to when such rows exist.
     *
     * @return int Number of rows updated
     */
    public static function retargetServerName(string $username, string $from, string $to): int
    {
        $from = trim($from);
        $to = trim($to);
        if ($from === '' || $to === '' || $from === $to) {
            return 0;
        }

        $updated = self::forUser($username)
            ->where('server_name', $from)
            ->update(['server_name' => $to]);

        $wwwFrom = 'www.'.$from;
        $wwwTo = 'www.'.$to;
        $updated += self::forUser($username)
            ->where('server_name', $wwwFrom)
            ->update(['server_name' => $wwwTo]);

        return $updated;
    }

    /**
     * Ensure generated HTTP :80 and :443 rules exist for a domain → account upstream.
     */
    public static function ensureGeneratedHttpPair(
        string $username,
        string $fqdn,
        int $upstreamPort,
        ?string $upstreamProtocol = null
    ): void {
        self::upsertGeneratedHttpRule($username, $fqdn, 80, $upstreamPort, true, $upstreamProtocol);
        self::upsertGeneratedHttpRule($username, $fqdn, 443, $upstreamPort, true, $upstreamProtocol);
    }

    /**
     * Upsert each domain's generated :80/:443 pair in place and drop the user's
     * other generated rows, such as *:appPort ones or a removed domain's.
     *
     * @param  list<string>  $fqdns
     */
    public static function syncGeneratedHttpPairs(
        string $username,
        array $fqdns,
        int $upstreamPort,
        ?string $upstreamProtocol = null,
        ?string $schemeSource = null
    ): void {
        $keep = [];
        foreach (array_values(array_unique($fqdns)) as $index => $fqdn) {
            foreach ([80, 443] as $listenPort) {
                $rule = self::upsertGeneratedHttpRule($username, $fqdn, $listenPort, $upstreamPort, $index === 0, $upstreamProtocol, $schemeSource);
                if ($rule !== null) {
                    $keep[] = $rule->id;
                }
            }
        }

        self::forUser($username)->where('is_generated', true)->whereNotIn('id', $keep)->delete();
    }

    /**
     * The port and protocol the project's generated rules serve, which a redeploy beside the running version
     * keeps on the running one; null before the first deploy routed anything.
     *
     * @return ?array{port: int, protocol: ?string}
     */
    public static function generatedUpstreamOf(string $username): ?array
    {
        /** @var ?self $rule */
        $rule = self::forUser($username)
            ->where('transport', 'http')
            ->where('is_generated', true)
            ->orderByDesc('listen_port')
            ->first();

        return $rule === null ? null : [
            'port' => (int) $rule->upstream_port,
            'protocol' => $rule->upstream_protocol === 'https' ? 'https' : null,
        ];
    }

    /**
     * Persist one generated HTTP listen → upstream rule for a project domain.
     * Returns null when a hand-made rule already owns that domain and port.
     * $upstreamProtocol is 'https' when the recipe declares (or a deploy's probe found) the app port speaks TLS;
     * $schemeSource says which of the two it was.
     */
    public static function upsertGeneratedHttpRule(
        string $username,
        string $fqdn,
        int $listenPort,
        int $upstreamPort,
        bool $isPrimary = false,
        ?string $upstreamProtocol = null,
        ?string $schemeSource = null
    ): ?self {
        if (self::handMadeRuleServes($username, $fqdn, $listenPort)) {
            return null;
        }

        $rule = self::generatedRuleFor($username, $fqdn, $listenPort);
        $previous = is_array($rule->metadata) ? $rule->metadata : [];
        $previousSource = self::schemeSourceOf($previous);
        $rule->fill([
            'enabled' => true,
            'listen_ip' => '*',
            'upstream_host' => $username,
            'upstream_port' => $upstreamPort,
            'is_generated' => true,
            'metadata' => self::generatedMetadata($username, $listenPort, $upstreamPort, $isPrimary, $upstreamProtocol, $schemeSource),
        ]);
        $rule->upstream_protocol = self::upstreamProtocolAfter(
            $rule->exists,
            $rule->exists ? $rule->upstream_protocol : null,
            $previousSource,
            $upstreamProtocol
        );
        $rule->save();

        return $rule;
    }

    /** @return array<string, mixed> */
    private static function generatedMetadata(
        string $username,
        int $listenPort,
        int $upstreamPort,
        bool $isPrimary,
        ?string $upstreamProtocol,
        ?string $schemeSource = null
    ): array {
        return [
            'description' => ($isPrimary ? 'Primary' : 'Additional')
                ." {$listenPort}→{$upstreamPort} for {$username}",
            'source' => 'auto-detected-from-compose',
            'detected_port' => $upstreamPort,
        ] + ($upstreamProtocol === 'https'
            ? [
                'port_scheme' => 'https',
                'port_scheme_source' => $schemeSource === 'probe' ? 'probe' : 'recipe',
            ]
            : []);
    }

    /**
     * Who asked for the https a stored rule already has: 'recipe' (a declaration, the
     * default for rows written before this was recorded), 'probe' (a deploy measured it),
     * null when nobody did and an operator may have switched it by hand.
     *
     * @param  array<string, mixed>  $metadata
     */
    private static function schemeSourceOf(array $metadata): ?string
    {
        $source = $metadata['port_scheme_source'] ?? null;
        if ($source === 'recipe' || $source === 'probe') {
            return $source;
        }

        return ($metadata['port_scheme'] ?? null) === 'https' ? 'recipe' : null;
    }

    /**
     * An enabled hand-made rule for the domain and port, the system's or this project's own:
     * the vhost renders one rule per port and an operator's rule beats the generated one.
     */
    private static function handMadeRuleServes(string $username, string $fqdn, int $listenPort): bool
    {
        return self::query()
            ->where('transport', 'http')
            ->where('listen_port', $listenPort)
            ->where('server_name', $fqdn)
            ->where('is_generated', false)
            ->where('enabled', true)
            ->where(static fn (Builder $q) => $q->where('owner_scope', 'system')->orWhere('username', $username))
            ->exists();
    }

    /** The project's existing generated rule for the domain and port, or a new unsaved one. */
    private static function generatedRuleFor(string $username, string $fqdn, int $listenPort): self
    {
        $key = [
            'owner_scope' => 'user',
            'username' => $username,
            'transport' => 'http',
            'listen_port' => $listenPort,
            'server_name' => $fqdn,
        ];

        /** @var self */
        return self::query()->where($key)->where('is_generated', true)->first() ?? new self($key);
    }

    /**
     * The upstream protocol a rule takes after this sync.
     *
     * https when the project now says the app port speaks TLS. Otherwise http -- when nothing
     * was ever declared, when a recipe dropped its key, and when the https came from a deploy's
     * own probe that no longer finds TLS there (a measurement never outlives the next one). An
     * operator's hand switch to https on an existing rule, recorded by nobody, still stays.
     */
    public static function upstreamProtocolAfter(
        bool $exists,
        ?string $current,
        ?string $currentSource,
        ?string $upstreamProtocol
    ): string {
        if ($upstreamProtocol === 'https') {
            return 'https';
        }
        if ($currentSource === 'probe' || ! $exists || $current === null || $currentSource === 'recipe') {
            return 'http';
        }

        return $current === 'https' ? 'https' : 'http';
    }

    /**
     * The enabled HTTP rule that already serves $serverName on $listenPort,
     * ignoring the listen address and the owner. Two such rules reach the
     * vhost renderer, which keys one entry per port and keeps the last row:
     * which listen IP or upstream serves the domain then depends on row order,
     * so whichever rule is already there has to be found at write time.
     */
    public static function conflictingHttpRule(?string $serverName, int $listenPort, ?int $ignoreId = null): ?self
    {
        $name = trim((string) $serverName);
        $query = self::query()
            ->where('enabled', true)
            ->where('transport', 'http')
            ->where('listen_port', $listenPort);
        if ($name === '') {
            $query->whereNull('server_name');
        } else {
            $query->where('server_name', $name);
        }
        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }

        /** @var ?self */
        return $query->first();
    }

    /**
     * The enabled tcp or udp rule that already listens on this address and port.
     * stream.conf renders a server block per rule and no server name, so nginx
     * serves only one of two such rules.
     */
    public static function conflictingStreamRule(string $transport, string $listenIp, int $listenPort, ?int $ignoreId = null): ?self
    {
        $query = self::query()
            ->where('enabled', true)
            ->where('transport', $transport)
            ->where('listen_ip', $listenIp)
            ->where('listen_port', $listenPort);
        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }

        /** @var ?self */
        return $query->first();
    }

    /**
     * Scope to get only enabled rules.
     */
    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('enabled', true);
    }

    /**
     * Scope to get HTTP rules.
     */
    public function scopeHttp(Builder $query): Builder
    {
        return $query->where('transport', 'http');
    }

    /**
     * Scope to get stream rules (TCP/UDP).
     */
    public function scopeStream(Builder $query): Builder
    {
        return $query->whereIn('transport', ['tcp', 'udp']);
    }
}
