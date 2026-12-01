<?php

namespace Tests\Integration\System\Project;

use App\Models\Domain as DomainModel;
use App\Models\ProxyRule;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Domain;
use App\System\Project\RoutingBefore;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** What a failed fill of an empty project puts back of its routing: no route it made, and every vhost rebuilt as it was. */
class RoutingBeforeTest extends TestCase
{
    use InMemoryDatabase;

    private object $record;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->record = (object) ['events' => []];
        $this->app->instance(System::class, $this->system());
    }

    public function test_it_remembers_the_app_port_and_drops_only_the_routes_made_since(): void
    {
        $project = $this->makeUser('app1', ['template' => 'dind', 'app_port' => 8080]);
        $this->makeUser('other', ['template' => 'dind']);
        ProxyRule::ensureGeneratedHttpPair('app1', 'own.example.test', 8080);
        ProxyRule::ensureGeneratedHttpPair('other', 'other.example.test', 3000);
        $before = RoutingBefore::of($project);

        ProxyRule::ensureGeneratedHttpPair('app1', 'app1.example.test', 3000);
        $project->setAppPort(3000);
        $before->dropCreatedRoutes();

        $this->assertSame(8080, $before->appPort);
        $this->assertSame(['own.example.test', 'own.example.test'], ProxyRule::forUser('app1')->orderBy('id')->pluck('server_name')->all());
        $this->assertSame(2, ProxyRule::forUser('other')->count());
    }

    public function test_every_domain_is_rebuilt_and_no_route_is_detected(): void
    {
        $project = $this->makeUser('app1', ['template' => 'dind', 'app_port' => 8080]);
        $this->makeMainDomain($project, 'app1.example.test');
        DomainModel::make(['user_id' => $project->id, 'domain' => 'shop.example.test', 'type' => 'addon', 'details' => []])->save();

        RoutingBefore::of($project)->serveAsBefore(app(System::class));

        $this->assertSame(['rebuild app1.example.test', 'rebuild shop.example.test', 'reload webserver'], $this->record->events);
    }

    private function system(): System
    {
        return new class($this->record) extends System
        {
            public function __construct(private object $record) {}

            public function reloadWebserver(): bool
            {
                $this->record->events[] = 'reload webserver';

                return true;
            }

            public function project(User $model): Project
            {
                return new class($this->record) extends Project
                {
                    public function __construct(private object $record) {}

                    public function syncGeneratedProxyRules(): void
                    {
                        $this->record->events[] = 'detect route';
                    }

                    public function domain(DomainModel $domainModel): Domain
                    {
                        return new class($this, $domainModel, $this->record) extends Domain
                        {
                            public function __construct(Project $project, private DomainModel $domain, private object $record)
                            {
                                parent::__construct($project, $domain);
                            }

                            public function rebuild(): void
                            {
                                $this->record->events[] = 'rebuild '.$this->domain->domain;
                            }
                        };
                    }
                };
            }
        };
    }
}
