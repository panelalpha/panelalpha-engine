<?php

namespace App\Lib\Project;

use App\Auth\TokenAbilities;
use App\Exceptions\ProblemException;
use App\Jobs\ApplyEnvVars;
use App\Lib\Ssl\CertificateFacts;
use App\Lib\Ssl\CertificateStatus;
use App\Lib\Ssl\EngineCertificate;
use App\Lib\Ssl\LocalApiCertificate;
use App\Models\Admin;
use App\Models\PersonalAccessToken;
use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project\Dind;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Which projects may use the Engine API: one `api_access_projects` entry each, its token encrypted and never reported.
 * Allowing opens :2011 in the firewall, mints the scope's token and hands the URL, token and CA to the application.
 */
class ApiAccess
{
    public const SETTING = 'api_access_projects';

    /** Only this project's own token; it may reach no other. */
    public const SCOPE_SELF = 'self';

    /** Full privileges: an unscoped token that can do everything the operator can, on every project and the host itself. */
    public const SCOPE_ALL = 'all';

    public const ENV_URL = 'PANELALPHA_ENGINE_URL';

    public const ENV_TOKEN = 'PANELALPHA_ENGINE_TOKEN';

    public const ENV_CA = 'PANELALPHA_ENGINE_CA';

    /** @var list<string> */
    /**
     * The engine's public API address, as everything outside this server reaches it, beside {@see ENV_URL}, which for a
     * project on this server is the internal name: what an application shows as the server's address or compares a
     * user-given host with.
     */
    public const ENV_PUBLIC_URL = 'PANELALPHA_ENGINE_PUBLIC_URL';

    public const ENV_KEYS = [self::ENV_URL, self::ENV_TOKEN, self::ENV_CA, self::ENV_PUBLIC_URL];

    public const SCOPE_INVALID = 'api_access_scope_invalid';

    public const PROJECT_UNKNOWN = 'api_access_project_unknown';

    public const NOT_ALLOWED = 'api_access_not_allowed';

    public const CONTAINER_ONLY = 'api_access_container_only';

    public const TASK_ACTION = 'api_access_apply';

    /** The one lock every read-modify-write of the setting takes. */
    public const LOCK = 'api-access-projects';

    private const LOCK_SECONDS = 5;

    private const TOKEN_NAME = 'api-access:';

    /** The token the application may still hold from a replacement whose apply failed. */
    private const PENDING = 'pending_revoke_token_id';

    /** Whether that replacement's apply failed, as opposed to not having run yet. */
    private const PENDING_FAILED = 'pending_revoke_failed';

    private ?System $system;

    private ?ApiAccessFirewall $firewall;

    public function __construct(?System $system = null, ?ApiAccessFirewall $firewall = null)
    {
        $this->system = $system;
        $this->firewall = $firewall;
    }

    /**
     * The entry for a project, without the token, or null when it is not allowed.
     *
     * @return null|array<string, mixed>
     */
    public function entryFor(User $user): ?array
    {
        $entry = $this->entryOf($user->username);

        return $entry === null ? null : self::reported($entry);
    }

    /** The project whose API access entry holds this token, current or still pending revocation, or null. */
    public function projectHolding(PersonalAccessToken $token): ?string
    {
        $id = (int) $token->getKey();
        foreach ($this->entries() as $entry) {
            if (in_array($id, [self::idOf($entry['token_id'] ?? null), self::idOf($entry[self::PENDING] ?? null)], true)) {
                return (string) $entry['project'];
            }
        }

        return null;
    }

    /**
     * Every entry, without the tokens.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return array_values(array_map(self::reported(...), $this->entries()));
    }

    /**
     * Allows a project or changes its scope, minting a new token on a change; the old one is revoked once an apply delivers
     * the new one. $deliver false queues no apply, for a first deploy that delivers the token itself.
     *
     * @param  string|list<string>  $scope  self, all, or the projects to allow
     * @param  ?int  $applyTaskId  set to the task the new token travels in, when one is queued
     * @return array<string, mixed> the entry, without the token
     */
    public function allow(User $user, string|array $scope, bool $mcp, bool $deliver = true, ?int &$applyTaskId = null): array
    {
        $this->assertContainerProject($user);
        $planned = $this->mutate(fn (): array => $this->recordAllowance($user, $scope, $mcp));
        $this->firewall()->apply(self::allowedProjects($this->entries()), [$user->username]);

        if ($planned['apply'] && $deliver) {
            $applyTaskId = $this->queueApply($user);
        }

        return self::reported($planned['entry']);
    }

    /**
     * Mints a new token with the scope the project has, less any project deleted since; the tokens it
     * replaces are revoked once an apply has delivered the new one.
     *
     * @param  ?int  $applyTaskId  set to the task the new token travels in
     * @return array<string, mixed> the entry, without the token
     */
    public function rotate(User $user, ?int &$applyTaskId = null): array
    {
        $this->assertContainerProject($user);
        $planned = $this->mutate(function () use ($user): array {
            $entry = $this->entryOf($user->username);
            if ($entry === null) {
                throw ProblemException::one(
                    'project',
                    self::NOT_ALLOWED,
                    "Project '{$user->username}' is not allowed to use the Engine API."
                );
            }

            return $this->replaceToken(
                $user->username,
                $entry,
                self::rotatedScope($entry),
                (bool) ($entry['mcp'] ?? false)
            );
        });
        $applyTaskId = $this->queueApply($user);

        return self::reported($planned['entry']);
    }

    /**
     * Revokes every token the project was given and clears the entry, answering false when there was none. The
     * variables leave the application on the next apply, queued here unless the project is going away.
     */
    public function deny(User|string $project, bool $apply = true): bool
    {
        $username = $project instanceof User ? $project->username : $project;
        if (! $this->mutate(fn (): bool => $this->forgetAllowance($username))) {
            return false;
        }

        $this->firewall()->apply(self::allowedProjects($this->entries()), [$username]);

        $user = $project instanceof User ? $project : User::findByUsername($username);
        if ($apply && $user !== null) {
            $this->queueApply($user);
        }

        return true;
    }

    /**
     * Takes a deleted project out of every allowance's list, so a project later created under its name is not handed
     * to their next token. A list left empty stays empty: its token reaches no project, never itself or every project.
     */
    public function removeFromScopes(string $project): void
    {
        $this->mutate(function () use ($project): void {
            $entries = $this->entries();
            $kept = array_map(static fn (array $entry): array => self::withoutScopedProject($entry, $project), $entries);
            if ($kept !== $entries) {
                $this->store($kept);
            }
        });
    }

    /**
     * The apply that handed the application $env finished: every token minted for the project before the one it
     * carries is deleted. That one stays the previous token when a newer one is still waiting for its apply.
     *
     * @param  array<string, string>  $env  what {@see envFor()} gave the apply
     */
    public function confirmDelivery(string $project, array $env): void
    {
        $delivered = self::tokenIdIn($env);
        if ($delivered === null) {
            return;
        }

        $this->mutate(function () use ($project, $delivered): void {
            self::tokensOf($project)->where('id', '<', $delivered)->delete();

            $entry = $this->entryOf($project);
            if ($entry !== null) {
                $this->store($this->withEntry(self::afterDelivery($entry, $delivered)));
            }
        });
    }

    /**
     * Marks the replacement a project is waiting for as one whose apply failed:
     * the token it would have retired is still valid, and now says so.
     */
    public function markPendingFailure(string $project): void
    {
        $this->mutate(function () use ($project): void {
            $entry = $this->entryOf($project);
            if ($entry === null || self::idOf($entry[self::PENDING] ?? null) === null) {
                return;
            }

            $entry[self::PENDING_FAILED] = true;
            $this->store($this->withEntry($entry));
        });
    }

    /**
     * Whether a project may use the Engine API at all: an entry that was written
     * for it.
     */
    public static function allows(User $user): bool
    {
        return (new self)->entryFor($user) !== null;
    }

    /** Whether the project still holds a token an earlier allowance left valid, with or without an entry. */
    public static function hasValidToken(User|string $project): bool
    {
        return self::validTokensOf($project instanceof User ? $project->username : $project)->exists();
    }

    /**
     * A scope as an operator reads it: `self`, `all`, or the projects named.
     *
     * @param  string|list<string>  $scope
     */
    public static function scopeLabel(string|array $scope): string
    {
        return ApiAccessScope::label($scope);
    }

    /**
     * The account's environment variables without the engine's own names: one
     * stored before they were refused is neither shown nor stored again.
     *
     * @param  array<string, string>  $vars
     * @return array<string, string>
     */
    public static function withoutReservedKeys(array $vars): array
    {
        foreach (self::ENV_KEYS as $key) {
            unset($vars[$key]);
        }

        return $vars;
    }

    /**
     * What the allowed project's application is told on every deploy, and
     * nothing at all for a project that is not allowed.
     *
     * @return array<string, string>
     */
    public function envFor(User $user): array
    {
        $entry = $this->entryOf($user->username);
        if ($entry === null) {
            return [];
        }

        $token = self::plainToken($entry);
        if ($token === null) {
            return [];
        }

        $url = $this->apiUrl();
        $public = $url === null ? [] : [self::ENV_PUBLIC_URL => $url];
        $local = $this->localEndpoint($user);
        if ($local !== null) {
            return [self::ENV_URL => $local['url'], self::ENV_TOKEN => $token, self::ENV_CA => $local['ca']] + $public;
        }

        $env = $url === null ? [] : [self::ENV_URL => $url];
        $env[self::ENV_TOKEN] = $token;

        $ca = self::certificateAuthority($url, $this->servedCertificate());
        if ($ca !== null) {
            $env[self::ENV_CA] = $ca;
        }

        return $env + $public;
    }

    /**
     * The projects whose application holds another address or CA than {@see envFor()} gives now: each gets an apply,
     * with the token it already has. A project that runs no application yet is left to its first deploy.
     *
     * @return array<string, int> the apply task of each project, by name
     */
    public function refresh(): array
    {
        $stale = [];
        foreach ($this->entries() as $entry) {
            $user = User::findByUsername((string) $entry['project']);
            if ($user !== null && $this->deliversOtherAddress($user)) {
                $stale[$user->username] = $user;
            }
        }
        if ($stale === []) {
            return [];
        }

        $this->firewall()->apply(self::allowedProjects($this->entries()), array_keys($stale));

        return array_map(fn (User $user): int => (int) $this->queueApply($user), $stale);
    }

    /**
     * The compose `extra_hosts` entry that makes {@see envFor()}'s address resolve in the project's application; null
     * when the project is not allowed or is given the public address.
     */
    public function hostEntryFor(User $user): ?string
    {
        return $this->entryOf($user->username) === null ? null : ($this->localEndpoint($user)['host'] ?? null);
    }

    private function deliversOtherAddress(User $user): bool
    {
        $held = $this->heldEnv($user);
        if ($held === null) {
            return false;
        }

        $wanted = $this->envFor($user);
        foreach ([self::ENV_URL, self::ENV_CA, self::ENV_PUBLIC_URL] as $key) {
            if (($held[$key] ?? null) !== ($wanted[$key] ?? null)) {
                return true;
            }
        }

        return $this->heldHostEntry($user) !== $this->hostEntryFor($user);
    }

    /**
     * What the project's application holds now; null when it runs none the engine generated. A seam, so a test can
     * choose.
     *
     * @return null|array<string, string>
     */
    protected function heldEnv(User $user): ?array
    {
        $runtime = $user->project($this->system())->runtime();

        return $runtime instanceof Dind ? $runtime->composeWriter()->apiAccessEnv() : null;
    }

    /** The engine's internal name as the project's run file pins it. A seam, so a test can choose. */
    protected function heldHostEntry(User $user): ?string
    {
        $runtime = $user->project($this->system())->runtime();

        return $runtime instanceof Dind ? $runtime->composeWriter()->engineHostEntry() : null;
    }

    /**
     * Where the project reaches the API by the engine's internal name, the CA it pins and the `extra_hosts` entry that
     * resolves the name; null keeps the public address: no internal certificate, or the account is not on the tenant
     * network. A seam, so a test can choose.
     *
     * @return null|array{url: string, ca: string, host: string}
     */
    protected function localEndpoint(User $user): ?array
    {
        $endpoint = (new LocalApiCertificate($this->system()))->endpoint();
        $host = $endpoint === null ? null : LocalApiCertificate::hostEntryFor($this->system(), $user->username);

        return $host === null ? null : $endpoint + ['host' => $host];
    }

    /**
     * Only a container project has somewhere to put the address, token and certificate, and a tenant-network
     * address the firewall can admit; a classic project allowed here would read as allowed and change nothing.
     */
    private function assertContainerProject(User $user): void
    {
        if ($user->project($this->system())->runsInDind()) {
            return;
        }

        throw ProblemException::one(
            'project',
            self::CONTAINER_ONLY,
            "Engine API access is delivered into a container project's application. "
                ."'{$user->username}' is a PHP hosting project: its token would work, but nothing would "
                .'ever be handed the address, the certificate or the token itself.'
        );
    }

    /**
     * The setting under the one lock every read-modify-write takes, so two allowances at once lose no entry.
     * A seam, so a test can shorten the wait or watch the section.
     */
    protected function mutate(callable $work): mixed
    {
        return Cache::lock(self::LOCK, self::LOCK_SECONDS)->block(self::LOCK_SECONDS, function () use ($work) {
            Setting::flushCache();

            return $work();
        });
    }

    /**
     * Stores the allowance a call asked for, or finds the one already there.
     *
     * @param  string|list<string>  $scope
     * @return array{entry: array<string, mixed>, apply: bool}
     */
    private function recordAllowance(User $user, string|array $scope, bool $mcp): array
    {
        if ($scope === []) {
            throw ApiAccessScope::problem($scope);
        }

        $previous = $this->entryOf($user->username);
        if ($previous !== null && self::sameAllowance($previous, $scope, $mcp)) {
            return ['entry' => $previous, 'apply' => false];
        }

        return $this->replaceToken($user->username, $previous, $scope, $mcp);
    }

    /**
     * Mints the token the scope needs and stores it; an apply has to carry it.
     *
     * @param  null|array<string, mixed>  $previous
     * @param  string|list<string>  $scope
     * @return array{entry: array<string, mixed>, apply: bool}
     */
    private function replaceToken(string $project, ?array $previous, string|array $scope, bool $mcp): array
    {
        $fresh = $this->freshEntry($project, $previous, $scope, $mcp);
        $this->store($this->withEntry($fresh));

        return ['entry' => $fresh, 'apply' => true];
    }

    /**
     * Whether the allowance already in force is the one the caller names, token
     * aside: the same scope spelled the same way and the same MCP flag.
     *
     * @param  array<string, mixed>  $entry
     * @param  string|list<string>  $scope
     */
    private static function sameAllowance(array $entry, string|array $scope, bool $mcp): bool
    {
        return ($entry['mcp'] ?? false) === $mcp
            && ApiAccessScope::canonical($entry['scope'] ?? self::SCOPE_SELF) === ApiAccessScope::canonical($scope);
    }

    /**
     * Takes the entry away, deleting every token minted for the project; with no entry, still any token an earlier
     * allowance left valid. True when there was an entry.
     */
    private function forgetAllowance(string $project): bool
    {
        self::tokensOf($project)->delete();
        if ($this->entryOf($project) === null) {
            return false;
        }

        $this->store($this->withoutEntry($project));

        return true;
    }

    /**
     * The certificate :2011 presents, or null when there is none.
     */
    protected function servedCertificate(): ?string
    {
        return (new EngineCertificate($this->system()))->served();
    }

    /**
     * The host the engine runs on; the container's binding when the caller named
     * none, so a test can replace it the way it replaces the engine's own.
     */
    private function system(): System
    {
        return $this->system ?? app(System::class);
    }

    /**
     * The PEM a client has to be given: what :2011 serves is self-signed, or not for the name in the URL.
     * A trusted certificate for that name is already in the client's store.
     */
    private static function certificateAuthority(?string $url, ?string $pem): ?string
    {
        if ($pem === null || $pem === '') {
            return null;
        }

        $facts = CertificateFacts::fromPem($pem);
        if ($facts === null) {
            return $pem;
        }

        $status = CertificateStatus::of($facts, (string) (parse_url((string) $url, PHP_URL_HOST) ?: ''));
        if (($status['self_signed'] ?? true) !== true && ($status['covers_domain'] ?? false) === true) {
            return null;
        }

        return $pem;
    }

    private function apiUrl(): ?string
    {
        $domain = trim((string) Setting::get('cert_domain'));
        $base = self::hostOnly(rtrim((string) config('app.url'), '/'));
        if ($domain !== '' && ($base === null || ! $this->servedCertificateNamesOnly((string) parse_url($base, PHP_URL_HOST), $domain))) {
            return 'https://'.$domain.':2011/api';
        }

        return $base === null ? null : $base.':2011/api';
    }

    /**
     * Whether :2011 serves a certificate for $host but not for $name. The name is recorded before its certificate is
     * issued, and an issue that failed left a self-signed certificate without it: every call over it failed TLS.
     */
    private function servedCertificateNamesOnly(string $host, string $name): bool
    {
        $pem = $this->servedCertificate();
        $facts = $pem === null || $pem === '' ? null : CertificateFacts::fromPem($pem);
        if ($facts === null || $host === '') {
            return false;
        }

        return CertificateStatus::covers($facts['domains'], trim($host, '[]')) && ! CertificateStatus::covers($facts['domains'], $name);
    }

    /**
     * The scheme and host of an engine URL, without the port it may carry: a shipped engine answers on
     * `https://<host>:2011`, and the API port has to be added exactly once.
     */
    private static function hostOnly(string $url): ?string
    {
        if (preg_match('#^(https?://[^/]+?)(:\d+)?$#i', $url, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * @param  string|list<string>  $scope
     * @return array<string, mixed>
     */
    private function freshEntry(string $project, ?array $previous, string|array $scope, bool $mcp): array
    {
        $new = Admin::rootAccount()->createToken(
            self::TOKEN_NAME.$project,
            TokenAbilities::build(api: true, mcp: $mcp, projects: ApiAccessScope::projects($project, $scope))
        );

        $pending = self::idOf($previous[self::PENDING] ?? null);

        return [
            'project' => $project,
            'scope' => ApiAccessScope::canonical($scope),
            'mcp' => $mcp,
            'token_id' => (int) $new->accessToken->getKey(),
            'token' => Crypt::encryptString($new->plainTextToken),
            'allowed_at' => $previous['allowed_at'] ?? now()->toIso8601String(),
            self::PENDING => $pending ?? self::idOf($previous['token_id'] ?? null),
            self::PENDING_FAILED => $pending !== null && (bool) ($previous[self::PENDING_FAILED] ?? false),
        ];
    }

    /**
     * The scope a rotation mints: a listed name that is gone, or that the old token does not reach, is never granted
     * again, since a project later created under that name is someone else's.
     *
     * @param  array<string, mixed>  $entry
     * @return string|list<string>
     */
    private static function rotatedScope(array $entry): string|array
    {
        $scope = $entry['scope'] ?? self::SCOPE_SELF;
        if (! is_array($scope)) {
            return (string) $scope;
        }

        $reached = ApiAccessScope::reachedBy(self::idOf($entry['token_id'] ?? null));

        return array_values(array_filter(
            $scope,
            static fn (mixed $name): bool => is_string($name)
                && ($reached === null || TokenAbilities::scopeNames($reached, $name))
                && User::existsByUsername($name)
        ));
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private static function withoutScopedProject(array $entry, string $project): array
    {
        $scope = $entry['scope'] ?? null;
        if (! is_array($scope)) {
            return $entry;
        }

        $kept = array_values(array_filter(
            $scope,
            static fn (mixed $name): bool => ! is_string($name) || mb_strtolower($name) !== mb_strtolower($project)
        ));
        if ($kept !== $scope) {
            $entry['scope'] = $kept;
        }

        return $entry;
    }

    private function queueApply(User $user): ?int
    {
        $task = Task::start(
            jobType: ApplyEnvVars::class,
            queue: 'default',
            username: $user->username,
            details: ['action' => self::TASK_ACTION, 'project' => $user->username],
        );
        ApplyEnvVars::dispatch($user->username, [], (int) $user->getKey())->attachTask($task);

        return (int) $task->getKey();
    }

    /**
     * A token id out of a stored value, whatever a hand-edited setting holds.
     */
    private static function idOf(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * The id of the token $env carries, or null when it carries none this engine issued.
     *
     * @param  array<string, string>  $env
     */
    private static function tokenIdIn(array $env): ?int
    {
        $token = $env[self::ENV_TOKEN] ?? null;

        return $token === null ? null : self::idOf(PersonalAccessToken::findToken($token)?->getKey());
    }

    /**
     * The project's valid tokens, by the name every one minted for it carries, untracked ones included.
     *
     * @return Builder<PersonalAccessToken>
     */
    private static function validTokensOf(string $project): Builder
    {
        return self::tokensOf($project)->whereNull('revoked_at');
    }

    /**
     * Every token minted for the project, revoked by an earlier engine included, so a removal takes them all.
     *
     * @return Builder<PersonalAccessToken>
     */
    private static function tokensOf(string $project): Builder
    {
        return PersonalAccessToken::query()
            ->whereMorphedTo('tokenable', Admin::rootAccount())
            ->where('name', self::TOKEN_NAME.$project);
    }

    /**
     * The entry once $delivered is in use: nothing is pending when it is the entry's token, and otherwise it is the
     * one previous token still valid, since every older one is gone.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private static function afterDelivery(array $entry, int $delivered): array
    {
        if (self::idOf($entry['token_id'] ?? null) === $delivered) {
            unset($entry[self::PENDING], $entry[self::PENDING_FAILED]);

            return $entry;
        }

        return [self::PENDING => $delivered] + $entry;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private static function plainToken(array $entry): ?string
    {
        $token = $entry['token'] ?? null;
        if (! is_string($token) || $token === '') {
            return null;
        }

        try {
            return Crypt::decryptString($token);
        } catch (Throwable) {
            return null;
        }
    }

    private function firewall(): ApiAccessFirewall
    {
        return $this->firewall ??= new ApiAccessFirewall($this->system());
    }

    /**
     * The stored entries. A setting that cannot be read at all, outside a booted engine as in a deploy
     * step's unit test, allows nobody, like the database hostname the deploy reads beside it.
     *
     * @return list<array<string, mixed>>
     */
    private function entries(): array
    {
        try {
            $raw = Setting::get(self::SETTING);
        } catch (Throwable) {
            return [];
        }

        $decoded = json_decode((string) $raw, true);
        if (! is_array($decoded)) {
            return [];
        }

        $entries = [];
        foreach ($decoded as $entry) {
            if (is_array($entry) && is_string($entry['project'] ?? null) && $entry['project'] !== '') {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     */
    private function store(array $entries): void
    {
        Setting::set(self::SETTING, json_encode(array_values($entries)));
    }

    /**
     * @return null|array<string, mixed>
     */
    private function entryOf(string $project): ?array
    {
        foreach ($this->entries() as $entry) {
            if ($entry['project'] === $project) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return list<array<string, mixed>>
     */
    private function withEntry(array $entry): array
    {
        $entries = array_values(array_filter(
            $this->entries(),
            static fn (array $existing): bool => $existing['project'] !== $entry['project']
        ));
        $entries[] = $entry;

        return $entries;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function withoutEntry(string $project): array
    {
        return array_values(array_filter(
            $this->entries(),
            static fn (array $entry): bool => $entry['project'] !== $project
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<string>
     */
    private static function allowedProjects(array $entries): array
    {
        return array_values(array_map(
            static fn (array $entry): string => (string) $entry['project'],
            $entries
        ));
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private static function reported(array $entry): array
    {
        unset($entry['token']);
        $pending = self::idOf($entry[self::PENDING] ?? null);
        $entry[self::PENDING] = $pending;
        $entry['warning'] = $pending === null
            ? null
            : self::pendingWarning((bool) ($entry[self::PENDING_FAILED] ?? false));

        return $entry;
    }

    /**
     * What a token the application may still be holding means: it is retired by
     * the apply that replaces it, which may not have run yet.
     */
    public static function pendingWarning(bool $applyFailed): string
    {
        return $applyFailed
            ? 'previous token still valid: the apply that replaces it failed'
            : 'previous token still valid until the apply that replaces it finishes';
    }
}
