<?php

namespace App\Http\Resources;

use App\Lib\Deploy\Credentials\AppCredentials;
use App\Lib\Deploy\Workload\Workload;
use App\Lib\Findings\Hints\FindingPresenter;
use App\Lib\Host\ProjectDisk;
use App\Lib\Limits\ResourceLimit;
use App\Lib\Project\Create\ProjectSourceView;
use App\Lib\Project\ProjectListFacts;
use App\Lib\Project\ProjectOverview;
use App\Lib\Project\PublicRouting\ProjectPublicRouting;
use App\Lib\Project\PublicRouting\PublicRoutingGrants;
use App\Lib\Ssl\KeptCertificate;
use App\Lib\Usage\ProjectTraffic;
use App\Lib\Usage\StoredProjectUsage;
use App\Models\User;
use App\System\Project\Dind\AppDatabase;
use App\System\Project\Dind\Networking;
use App\System\Project\Dind\Strategy\AccountSecrets;
use App\System\Project\SiteIpAccess;
use App\System\Project\SitePasswordProtection;
use App\System\Services\Mysql\TableBaseline;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array. `unreadable_secrets` names the
     * secrets stored for this project that cannot be decoded ([] when all
     * decode); `app` is the same facts normalized: what it is, whether it is
     * up, where it answers; `usage` is the CPU and memory of the project's DinD
     * container, sampled every minute.
     *
     * @param  Request  $request
     * @return array|Arrayable|\JsonSerializable
     */
    public function toArray($request)
    {
        $user = $this->resource;
        assert(is_object($user) && get_class($user) === User::class);

        $user->loadMissing(['liveUser', 'stagingUser']);
        $facts = $this->listFacts($request, $user);

        $resource = [
            'id' => $user->id,
            'username' => $user->username,
            'domain' => Workload::shownDomain($user),
            'name' => $user->name,
            'email' => $user->email,
            'status' => $user->status,
            'protected' => $user->isProtected(),
            'system' => $user->isSystem(),
            'public_routing' => ProjectPublicRouting::view($user, app(PublicRoutingGrants::class)),
            'staging_of' => $user->relationLoaded('liveUser')
                ? ($user->liveUser?->username)
                : null,
            'staging' => $user->relationLoaded('stagingUser')
                ? ($user->stagingUser?->username)
                : null,
            'details' => $this->publicDetails($user),
            'app_credentials' => $this->appCredentials($user),
            'disk' => $this->disk($user, $request),
            'bandwidth' => $this->bandwidth($user, $request),
            'visitors' => $this->visitors($user, $request),
            'unreadable_secrets' => $user->unreadableSecrets(),
            'warning' => $user->unreadableSecretsWarning(),
            'app' => ProjectOverview::for($user, $facts),
            'source' => ProjectSourceView::of($user),
            'usage' => $facts->usageOf($user),
            'config' => $user->getConfig(),
            'email_verified_at' => $user->email_verified_at,
            'created_at' => $user->created_at,
            'updated_at' => $user->updated_at,
        ];

        if ($request->boolean('with_domain_names')) {
            $resource['domain_names'] = $user->listAllDomainNames();
        }

        return $resource;
    }

    /**
     * The stored measurement; a request never runs `du`.
     *
     * @return ?array<string, mixed>
     */
    private function disk(User $user, Request $request): ?array
    {
        $disk = ProjectDisk::fromRow($this->storedUsage($request, $user));
        if ($disk === null) {
            return null;
        }

        $limit = ResourceLimit::scaled($user->getDiskSpaceLimit(), 1024 * 1024);

        return [
            'files_bytes' => $disk['files_bytes'],
            'docker_bytes' => $disk['docker_bytes'],
            'total_bytes' => $disk['total_bytes'],
            'limit_bytes' => $limit,
            'over_limit' => self::overLimit($disk['total_bytes'], $limit),
            'measured_at' => $disk['measured_at'],
        ];
    }

    /**
     * No quota bounds what a container project's Docker writes (it is root's, never the account's), so a project 4.7 times
     * over its limit read as fine: the measurement says it. Null when either side is unknown or there is no limit.
     */
    private static function overLimit(int|float|null $total, int|float|null $limit): ?bool
    {
        if ($total === null || $limit === null || $limit < 0) {
            return null;
        }

        return $total > $limit;
    }

    /**
     * The stored measurement; a request never reads the statistics.
     *
     * @return ?array<string, mixed>
     */
    private function bandwidth(User $user, Request $request): ?array
    {
        $measured = ProjectTraffic::fromRow($this->storedUsage($request, $user));
        if ($measured === null) {
            return null;
        }

        return [
            'month' => $measured['month'],
            'used_bytes' => $measured['used_bytes'],
            'limit_bytes' => ResourceLimit::scaled($user->getBandwidthLimit(), 1024 * 1024),
            'measured_at' => $measured['measured_at'],
        ];
    }

    /**
     * Stored with the transfer; null until a sample has read the visitors.
     *
     * @return ?array{month: string, unique: int, visits: int, measured_at: string}
     */
    private function visitors(User $user, Request $request): ?array
    {
        $measured = ProjectTraffic::fromRow($this->storedUsage($request, $user));
        if ($measured === null || $measured['unique'] === null || $measured['visits'] === null) {
            return null;
        }

        return [
            'month' => $measured['month'],
            'unique' => $measured['unique'],
            'visits' => $measured['visits'],
            'measured_at' => $measured['measured_at'],
        ];
    }

    /** Loaded once for a whole list by UserCollection; a project shown alone loads its own. */
    private function listFacts(Request $request, User $user): ProjectListFacts
    {
        $facts = $request->attributes->get(ProjectListFacts::class);

        return $facts instanceof ProjectListFacts && $facts->covers($user) ? $facts : ProjectListFacts::load([$user]);
    }

    /** Read once per request, so a project list costs one query however long it is. */
    private function storedUsage(Request $request, User $user): ?object
    {
        if (! $request->attributes->has(StoredProjectUsage::class)) {
            $request->attributes->set(StoredProjectUsage::class, StoredProjectUsage::all());
        }

        /** @var array<string, object> $rows */
        $rows = $request->attributes->get(StoredProjectUsage::class);

        return $rows[(string) $user->username] ?? null;
    }

    /**
     * That the app has a login the engine generated, and where to read it. Never a value.
     *
     * @return array<string, mixed>
     */
    private function appCredentials(User $user): array
    {
        $stored = $user->getAppCredentials();

        return AppCredentials::pointer(
            $stored,
            $stored === null ? null : Networking::publicUrlOf($user),
            (string) $user->username
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function publicDetails(User $user): array
    {
        $details = $user->getDetails();
        $passwordProtected = ! empty($details['site_password_enabled'])
            && is_string($details['site_password_hash'] ?? null)
            && $details['site_password_hash'] !== '';
        $passwordUsername = $passwordProtected && is_string($details[SitePasswordProtection::DETAIL_USERNAME] ?? null)
            ? $details[SitePasswordProtection::DETAIL_USERNAME]
            : null;

        unset(
            $details['git_token'],
            $details['env_vars'],
            $details[User::DETAIL_VAULT_ENV_KEYS],
            $details['app_credentials'],
            $details['site_git'],
            $details['git_deploy_key'],
            $details['cloudflare_api_token'],
            $details['cloudflare_tunnel_token'],
            $details['registry_auth'],
            $details[AppDatabase::PASSWORD_DETAIL],
            $details['site_password_hash'],
            $details['site_password_enabled'],
            $details['site_password_version'],
            $details[SitePasswordProtection::DETAIL_USERNAME],
            $details[SiteIpAccess::DETAIL],
            $details[User::DETAIL_PROTECTED],
            $details[User::DETAIL_SYSTEM],
            $details[ProjectPublicRouting::DETAIL],
            $details[KeptCertificate::DETAIL],
            $details[TableBaseline::DETAIL],
            $details[AccountSecrets::SALT_DETAIL],
        );

        $details['password_protection'] = $passwordProtected;
        $details['password_protection_username'] = $passwordUsername;

        return FindingPresenter::inDetails($details, (string) $user->username);
    }
}
