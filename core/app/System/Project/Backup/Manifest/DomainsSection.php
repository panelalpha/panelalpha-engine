<?php

namespace App\System\Project\Backup\Manifest;

use App\Models\Domain as DomainModel;
use App\System\Project as UserProject;
use App\System\Project\Domain;

/** Every domain with its settings, and the certificate of each one the engine cannot simply make again. */
final class DomainsSection implements ManifestSection
{
    private const array KEPT_CERTIFICATES = ['custom', 'issued'];

    public function name(): string
    {
        return 'domains';
    }

    public function describe(UserProject $project): array
    {
        return DomainModel::query()->where('user_id', $project->model()->id)->orderBy('id')->get()
            ->map(fn (DomainModel $domain): array => $this->domain($project, $domain))
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function domain(UserProject $project, DomainModel $model): array
    {
        return [
            'domain' => $model->domain,
            'type' => $model->type,
            'details' => $model->details ?? [],
            'certificate' => $this->certificate($project->domain($model)),
        ];
    }

    /** @return array{kind: string, files?: array<string, string>} */
    private function certificate(Domain $domain): array
    {
        $kind = $domain->certificateKind();

        return in_array($kind, self::KEPT_CERTIFICATES, true)
            ? ['kind' => $kind, 'files' => $domain->certificateFiles()]
            : ['kind' => $kind];
    }
}
