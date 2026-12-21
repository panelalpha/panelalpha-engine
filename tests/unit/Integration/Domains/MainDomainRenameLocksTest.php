<?php

namespace Tests\Integration\Domains;

use App\Exceptions\DockerErrorException;
use App\Exceptions\ProblemException;
use App\Lib\Deploy\DeployLog\StepWatchdog;
use App\Lib\Domains\DomainSetLock;
use App\Lib\Domains\MainDomainRename;
use App\Lib\Domains\NewDomain;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Domain as ProjectDomain;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Mockery\MockInterface;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A main domain rename beside the other changes of domains: an addon create of the same name in another project, and
 * an alias or PHP version change of the old row in the same project, which took locks the rename did not take. Also the
 * names a rename must not leave the renamed row with.
 */
class MainDomainRenameLocksTest extends TestCase
{
    use InMemoryDatabase;

    /** @var array<string, ProjectDomain&MockInterface> */
    private array $vhosts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['limits.create_lock_wait_seconds' => 0]);
        Setting::setRuntimeSettings(['license_key' => 'K', 'default_ipv4' => TestNetwork::public(10)]);
        config(['connect.url' => 'https://connect.panelalpha.com']);
        $this->app->instance(System::class, $this->hostWithVhosts());
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    /** Validation passed before another project added the name; the rename went on and two projects served it. */
    public function test_a_name_another_project_added_after_validation_is_refused(): void
    {
        $alice = $this->makeUser('alice', ['template' => 'wordpress'], 'old.example.test');
        $this->makeMainDomain($alice, 'old.example.test');
        $bob = $this->makeUser('bob', ['template' => 'wordpress'], 'bob.example.test');
        Domain::create(['user_id' => $bob->id, 'domain' => 'race.example.test', 'type' => 'addon', 'details' => []]);
        $this->vhost('old.example.test')->allows('delete');
        $this->vhost('race.example.test')->allows('create');

        try {
            MainDomainRename::apply($alice, 'race.example.test');
            $this->fail('The rename was not refused.');
        } catch (ProblemException $e) {
            $this->assertSame('domain_taken', $e->problems[0]['code']);
        }

        $this->assertSame([$bob->id], Domain::query()->where('domain', 'race.example.test')->pluck('user_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame('old.example.test', User::query()->whereKey($alice->id)->value('domain'));
    }

    /** The rename's new row is saved after its vhost is up; meanwhile the claim on the project is what holds the name. */
    public function test_a_name_being_renamed_to_is_refused_to_another_projects_new_domain(): void
    {
        $alice = $this->makeUser('alice', ['template' => 'wordpress'], 'old.example.test');
        $this->makeMainDomain($alice, 'old.example.test');
        $this->vhost('old.example.test')->allows('delete');
        $during = null;
        $this->vhost('race.example.test')->allows('create')->andReturnUsing(function () use (&$during): void {
            $during = NewDomain::nameProblem('race.example.test', []);
        });

        MainDomainRename::apply($alice, 'race.example.test');

        $this->assertSame([NewDomain::DOMAIN_EXISTS, 'race.example.test'], $during);
    }

    /**
     * An alias update or PHP version change of the old row ran beside the rename and wrote its vhost back after the
     * rename removed the row: an Apache vhost for the old name pointing at a missing certificate.
     */
    public function test_the_rename_holds_the_projects_domain_lock(): void
    {
        $alice = $this->makeUser('alice', ['template' => 'wordpress'], 'old.example.test');
        $this->makeMainDomain($alice, 'old.example.test');
        $this->vhost('old.example.test')->allows('delete');
        $held = null;
        $this->vhost('new.example.test')->allows('create')->andReturnUsing(function () use ($alice, &$held): void {
            $lock = Cache::lock(DomainSetLock::key($alice), 1);
            $held = ! $lock->get();
            if (! $held) {
                $lock->release();
            }
        });

        MainDomainRename::apply($alice, 'new.example.test');

        $this->assertTrue($held, 'a domain change of the project could run beside the rename');
        $this->assertTrue(Cache::lock(DomainSetLock::key($alice), 1)->get(), 'the rename leaves the lock free');
    }

    /** The row is renamed to one of its own aliases, which then stayed as an alias of itself and kept serving after the next rename. */
    public function test_a_rename_to_its_own_alias_does_not_keep_it_as_an_alias(): void
    {
        $alice = $this->makeUser('alice', ['template' => 'wordpress'], 'old.example.test');
        $main = $this->makeMainDomain($alice, 'old.example.test');
        $main->setDetails(['aliases' => ['al.example.test']]);
        $main->save();
        $this->vhost('old.example.test')->allows('delete');
        $this->vhost('al.example.test')->allows('create');

        MainDomainRename::apply($alice, 'al.example.test');

        $this->assertSame([], Domain::query()->where('domain', 'al.example.test')->firstOrFail()->getAliases());
    }

    /** The renamed row keeps the old one's redirect, so a rename to the redirect's own target redirected to itself. */
    public function test_a_rename_to_the_redirects_target_is_refused(): void
    {
        $alice = $this->makeUser('alice', ['template' => 'wordpress'], 'old.example.test');
        $main = $this->makeMainDomain($alice, 'old.example.test');
        $main->setDetails(['redirect_enabled' => true, 'redirect_url' => 'http://new.example.test/']);
        $main->save();

        $this->assertSame('redirect_loop', MainDomainRename::refusal($alice, 'new.example.test')['code'] ?? null);
        $this->assertSame('redirect_loop', MainDomainRename::refusal($alice, 'www.new.example.test')['code'] ?? null);
        $this->assertNull(MainDomainRename::refusal($alice, 'other.example.test'));
    }

    public function test_a_rename_to_a_name_with_www_twice_is_refused(): void
    {
        $alice = $this->makeUser('alice', ['template' => 'wordpress'], 'old.example.test');
        $this->makeMainDomain($alice, 'old.example.test');

        $this->assertSame('invalid_domain', MainDomainRename::refusal($alice, 'www.www.dbl.example.test')['code'] ?? null);
    }

    /** `www.intranet` became `intranet`, which served every request for that bare name from this project. */
    public function test_a_rename_that_leaves_a_single_label_once_www_is_taken_off_is_refused(): void
    {
        $alice = $this->makeUser('alice', ['template' => 'wordpress'], 'old.example.test');
        $this->makeMainDomain($alice, 'old.example.test');

        $this->assertSame(
            ['code' => 'invalid_domain', 'message' => 'www.intranet leaves intranet once its www. is taken off, which is not a domain name of at least two labels.'],
            MainDomainRename::refusal($alice, 'www.intranet')
        );
        $this->assertNull(MainDomainRename::refusal($alice, 'www.intranet.example.test'));
    }

    /** Apache's configtest output, with container paths and other sites' files, went into the 422. */
    public function test_a_rename_the_webserver_refuses_answers_without_the_webservers_output(): void
    {
        $alice = $this->makeUser('alice', ['template' => 'wordpress'], 'old.example.test');
        $this->makeMainDomain($alice, 'old.example.test');
        $this->vhost('new.example.test')->allows('create')->andThrow(new DockerErrorException(
            "AH00526: Syntax error on line 32 of /etc/apache2/sites-enabled/old.example.test.conf:\nSSLCertificateFile: file '/etc/apache2/ssl-certs/old.example.test.crt' does not exist or is empty"
        ));

        try {
            MainDomainRename::apply($alice, 'new.example.test');
            $this->fail('The rename did not fail.');
        } catch (ProblemException $e) {
            $this->assertSame('domain_rename_failed', $e->problems[0]['code']);
            $this->assertStringNotContainsString('/etc/apache2', $e->getMessage());
            $this->assertStringNotContainsString('/etc/apache2', (string) $e->problems[0]['message']);
        }

        $this->assertSame('old.example.test', User::query()->whereKey($alice->id)->value('domain'));
    }

    private function vhost(string $name): ProjectDomain&MockInterface
    {
        return $this->vhosts[$name] ??= Mockery::mock(ProjectDomain::class);
    }

    /** The recording vhost of $domain, which answers model() with that row. */
    public function vhostOf(Domain $domain): ProjectDomain
    {
        $vhost = $this->vhost((string) $domain->domain);
        $vhost->allows('model')->andReturn($domain);
        $vhost->allows('republishOnHost');

        return $vhost;
    }

    private function hostWithVhosts(): System
    {
        $test = $this;

        return new class ($test) extends System {
            public function __construct(private readonly MainDomainRenameLocksTest $test) {}

            public function project(User $model): Project
            {
                $project = Mockery::mock(Project::class);
                $project->allows('domain')->andReturnUsing(fn (Domain $domain): ProjectDomain => $this->test->vhostOf($domain));
                $project->allows('runtime')->andThrow(new \RuntimeException('no runtime in this test'));

                return $project;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return FakeProcess::ok();
            }

            public function runProcessWithCallbacks(
                string|array $cmd,
                array $env = [],
                int $timeout = 600,
                ?callable $onStart = null,
                ?callable $onOutput = null,
                ?StepWatchdog $watchdog = null
            ): Process {
                return FakeProcess::ok();
            }
        };
    }
}
