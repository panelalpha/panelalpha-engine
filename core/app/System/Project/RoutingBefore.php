<?php

namespace App\System\Project;

use App\Models\ProxyRule;
use App\Models\User;
use App\System;

/**
 * An empty project's app port and proxy rules before a fill routed its domains to the application it brought, so a
 * failed fill can remove the routes it made and serve the domains as before.
 */
final readonly class RoutingBefore
{
    /** @param  list<int>  $routes  the ids of its proxy rules */
    private function __construct(
        private User $project,
        public ?int $appPort,
        private array $routes,
    ) {}

    public static function of(User $project): self
    {
        return new self(
            $project,
            $project->getAppPort(),
            ProxyRule::forUser($project->username)->pluck('id')->map(intval(...))->all(),
        );
    }

    /** The routes made to the application the fill started: a project that had none answers with its own page again. */
    public function dropCreatedRoutes(): void
    {
        ProxyRule::forUser($this->project->username)->whereNotIn('id', $this->routes)->delete();
    }

    /** No route is detected here: an empty project has no application, and a route to one would answer 502. */
    public function serveAsBefore(System $system): void
    {
        foreach ($this->project->getDomains() as $domain) {
            $domain->projectDomain()->rebuild();
        }
        $system->reloadWebserver();
    }
}
