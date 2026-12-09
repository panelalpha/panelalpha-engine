<?php

namespace Tests\Integration\Domains;

use App\Lib\Domains\MainDomainSwitch;
use App\Models\Domain;
use App\Models\ProxyRule;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Domain as ProjectDomain;
use Mockery;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * Making an addon the main domain: the old main becomes an addon and the project takes the name. A container
 * project's addon without rules of its own is routed to the app the generated rules already point at; a PHP hosting
 * project's vhosts are left as they are.
 */
class MainDomainSwitchTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_the_main_domain_is_already_main(): void
    {
        $user = $this->makeUser('shop', ['template' => 'wordpress'], 'shop.example.test');

        $this->assertNull(MainDomainSwitch::refusal($user, $this->makeMainDomain($user, 'shop.example.test')));
    }

    public function test_an_addon_without_rules_is_routed_to_the_running_app_and_rendered(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind'], 'shop.example.test');
        $this->makeMainDomain($user, 'shop.example.test');
        $addon = $this->makeMainDomain($user, 'new.example.test');
        $addon->type = 'addon';
        $addon->save();
        ProxyRule::ensureGeneratedHttpPair('shop', 'shop.example.test', 8080, 'https');
        $vhost = Mockery::mock(ProjectDomain::class);
        $vhost->expects('rebuild')->once();
        $addon->setRelation('user', $this->ownerRenderingWith($user, $vhost));

        MainDomainSwitch::apply($user, $addon);

        $this->assertSame(['new.example.test' => 'main', 'shop.example.test' => 'addon'], Domain::query()->orderBy('domain')->pluck('type', 'domain')->all());
        $this->assertSame('new.example.test', User::findByUsernameOrFail('shop')->domain);
        $rules = ProxyRule::query()->where('server_name', 'new.example.test')->orderBy('listen_port')->get();
        $this->assertSame([80, 443], $rules->pluck('listen_port')->map(static fn ($port): int => (int) $port)->all());
        $this->assertSame([8080, 8080], $rules->pluck('upstream_port')->map(static fn ($port): int => (int) $port)->all());
        $this->assertSame(['https', 'https'], $rules->pluck('upstream_protocol')->all());
    }

    public function test_a_php_hosting_project_changes_rows_only(): void
    {
        $user = $this->makeUser('blog', ['template' => 'wordpress'], 'blog.example.test');
        $this->makeMainDomain($user, 'blog.example.test');
        $addon = $this->makeMainDomain($user, 'new.example.test');
        $addon->type = 'addon';
        $addon->save();
        $project = Mockery::mock(Project::class);
        $project->expects('domain')->never();
        $addon->setRelation('user', $this->ownerWithProject($user, $project));

        $this->assertNull(MainDomainSwitch::refusal($user, $addon));
        MainDomainSwitch::apply($user, $addon);

        $this->assertSame(['blog.example.test' => 'addon', 'new.example.test' => 'main'], Domain::query()->orderBy('domain')->pluck('type', 'domain')->all());
        $user = User::findByUsernameOrFail('blog');
        $this->assertSame('new.example.test', $user->domain);
        $this->assertSame('requested', $user->getDetails()['domain']['source'] ?? null);
        $this->assertSame(0, ProxyRule::query()->count(), 'a PHP hosting site answers for its names itself');
    }

    private function ownerRenderingWith(User $user, ProjectDomain $vhost): User
    {
        $project = Mockery::mock(Project::class);
        $project->allows('domain')->andReturn($vhost);

        return $this->ownerWithProject($user, $project);
    }

    private function ownerWithProject(User $user, Project $project): User
    {
        $owner = new class ($project) extends User {
            protected $table = 'users';

            public function __construct(private ?Project $fake = null)
            {
                parent::__construct();
            }

            public function project(?System $system = null): Project
            {
                return $this->fake ?? parent::project($system);
            }
        };
        $owner->setRawAttributes($user->getAttributes(), true);
        $owner->exists = true;

        return $owner;
    }
}
