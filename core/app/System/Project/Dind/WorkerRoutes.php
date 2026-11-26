<?php

namespace App\System\Project\Dind;

use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\Workload\Workload;
use App\Lib\Domains\DomainAllocator;
use App\Lib\Domains\DomainPlan;
use App\Lib\Project\ProjectCreator;
use App\Lib\Project\PublicRouting\ProjectPublicRouting;
use App\Models\Domain;
use App\Models\User;

/**
 * A worker has no domain and no route: its main domain goes with its vhost, certificate, tunnel and rules, and comes
 * back under the project's own name when it runs as web again.
 */
class WorkerRoutes
{
    /**
     * Before a worker deploy: nothing is routed to it. Its domain stays until the worker has settled, so a failed switch
     * leaves a web project with the domain it had. Refused while the project has domains besides its main one.
     *
     * @throws \InvalidArgumentException naming the domains in the way
     */
    public function prepare(User $user): void
    {
        self::assertNoOtherDomains($user);
        $user->setAppPort(null);
        $user->save();
    }

    /** Once the worker runs: its main domain goes, with its vhost, certificate, tunnel and rules. */
    public function withdraw(User $user, ?DeployLogger $logger): void
    {
        $user->setAppPort(null);
        $user->setDetails([Workload::DETAIL_DOMAIN_WITHDRAWN => true]);
        $user->save();
        $main = $user->getMainDomain();
        if ($main !== null) {
            $main->projectDomain()->delete();
            $main->delete();
            $logger?->info("Removed the domain {$main->domain}, its certificate and its rules: a worker has no route");
        }
        app(ProjectPublicRouting::class)->routePorts($user, $logger);
    }

    /** @throws \InvalidArgumentException */
    public static function assertNoOtherDomains(User $user): void
    {
        $others = self::otherDomains($user);
        if ($others !== []) {
            throw new \InvalidArgumentException(
                'A worker has no domain, and this project has '.implode(', ', $others)
                .'. Remove those domains first, or keep the project a web project.'
            );
        }
    }

    /** The main domain a worker gave up, published again under the project's name, or a new one when that is taken. */
    public function restoreDomain(User $user, ?DeployLogger $logger): void
    {
        $user->setDetails([Workload::DETAIL_DOMAIN_WITHDRAWN => null]);
        $user->save();
        if ($user->getMainDomain() !== null) {
            return;
        }
        $domain = ProjectCreator::mainDomainRow($user, $this->freeName($user));
        $domain->save();
        $user->unsetRelation('domains');
        $domain->projectDomain()->create();
        $logger?->info("Gave the project the domain {$domain->domain}: it runs as a web project");
    }

    /** @return list<string> */
    private static function otherDomains(User $user): array
    {
        $names = [];
        foreach ($user->domains()->getQuery()->where('type', '!=', 'main')->get() as $domain) {
            /** @var Domain $domain */
            $names[] = (string) $domain->domain;
        }

        return $names;
    }

    private function freeName(User $user): string
    {
        $name = (string) $user->domain;
        if ($name !== '' && ! Domain::domainOrAliasExists($name)) {
            return $name;
        }
        $allocated = app(DomainAllocator::class)->allocate($user->username, null, DomainPlan::TUNNEL_NONE);
        $user->domain = $allocated->domain;
        $user->setDetails(['domain' => $allocated->toDetails()]);
        $user->save();

        return $allocated->domain;
    }
}
