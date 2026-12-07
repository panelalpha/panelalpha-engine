<?php

namespace App\System\Project\Backup\Manifest;

use App\Lib\Overlay\OverlayStore;
use App\Lib\Project\PublicRouting\ProjectPublicRouting;
use App\Models\BackupSchedule;
use App\Models\ProxyRule;
use App\Models\User;
use App\System\Project as UserProject;
use App\System\Project\SiteIpAccess;
use App\System\Project\SitePasswordProtection;

/** How the project is reached and kept: site password, IP rules, overlay, public routing, its own proxy rules, its backup schedule, its settings. */
final class AccessSection implements ManifestSection
{
    public function name(): string
    {
        return 'access';
    }

    public function describe(UserProject $project): array
    {
        $user = $project->model();
        $details = $user->getDetails();

        return [
            'site_password' => $this->sitePassword($user),
            'ip_access' => SiteIpAccess::rules($user),
            'overlay' => $details[OverlayStore::DETAIL_OVERLAY] ?? null,
            'overlay_show_global' => $details[OverlayStore::DETAIL_SHOW_GLOBAL] ?? null,
            'public_routing' => $details[ProjectPublicRouting::DETAIL] ?? null,
            'proxy_rules' => $this->proxyRules($user),
            'backup_schedule' => $this->backupSchedule($user),
            'settings' => $this->settings($project),
        ];
    }

    /** @return array{enabled: bool, hash: ?string, version: int, username: ?string} */
    private function sitePassword(User $user): array
    {
        return [
            'enabled' => SitePasswordProtection::isEnabled($user),
            'hash' => SitePasswordProtection::passwordHash($user),
            'version' => SitePasswordProtection::version($user),
            'username' => SitePasswordProtection::username($user),
        ];
    }

    /** @return list<array<string, mixed>> the rules made for the project, not the ones the engine generates */
    private function proxyRules(User $user): array
    {
        return ProxyRule::query()->forUser($user->username)->where('is_generated', false)->orderBy('id')->get()
            ->map(static fn (ProxyRule $rule): array => $rule->only([
                'enabled', 'transport', 'listen_ip', 'listen_port', 'server_name',
                'upstream_host', 'upstream_port', 'upstream_protocol', 'metadata',
            ]))
            ->values()
            ->all();
    }

    /** @return ?array<string, mixed> without its store, which belongs to this engine */
    private function backupSchedule(User $user): ?array
    {
        return BackupSchedule::query()->where('user_id', $user->id)->first()
            ?->only(['cron', 'keep_last', 'files', 'databases', 'enabled']);
    }

    /** @return array<string, ?string> the settings that are not another service's credentials */
    private function settings(UserProject $project): array
    {
        $settings = [];
        foreach ($project->settings()->list() as $setting) {
            if (! $setting['secret']) {
                $settings[$setting['key']] = $setting['value'];
            }
        }

        return $settings;
    }
}
