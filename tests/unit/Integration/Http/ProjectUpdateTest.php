<?php

namespace Tests\Integration\Http;

use App\Exceptions\ProblemException;
use App\Exceptions\ProjectBusyException;
use App\Http\Middleware\Authenticate;
use App\Lib\Domains\MainDomainRename;
use App\Lib\Host\HostCpus;
use App\Models\Domain;
use App\Models\ProxyRule;
use App\Models\Tunnel;
use App\Models\User;
use App\System;
use App\System\Project as ProjectAggregate;
use App\System\Project\Dind;
use App\System\Project\Dind\CpuLimitDeferred;
use App\System\Project\PhpHosting;
use App\System\Project\Runtime;
use Mockery;
use Mockery\MockInterface;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * `PUT /projects/{project}`: what it writes, and the one case of a domain
 * change that must leave the vhost alone. Nothing here touches the host.
 */
class ProjectUpdateTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
    }

    public function test_limits_settings_and_email_are_written_and_the_rest_left_alone(): void
    {
        $this->bindProject($this->makeUser('alice', ['template' => 'wordpress', 'inodes_limit' => 5000, 'bandwidth_limit' => 7]));

        $this->putJson('/api/projects/alice', [
            'email' => 'ops@example.test',
            'disk_space_limit' => 2048,
            'cpu_limit' => 1.5,
            'subdomains_limit' => 3,
            'redis_config' => 'maxmemory 64mb',
        ])->assertOk();

        $user = User::findByUsernameOrFail('alice');
        $this->assertSame('ops@example.test', $user->email);
        $this->assertSame(2048, $user->getDiskSpaceLimit());
        $this->assertSame(1.5, $user->getCpuLimit());
        $this->assertSame(3, $user->getSubdomainsLimit());
        $this->assertSame('maxmemory 64mb', $user->getDetails()['redis_config'] ?? null);
        $this->assertSame(5000, $user->getInodesLimit(), 'not sent, not touched');
        $this->assertSame(7, $user->getBandwidthLimit(), 'not sent, not touched');
    }

    public function test_a_limit_can_be_cleared(): void
    {
        $this->makeUser('alice', ['template' => 'wordpress', 'ftp_accounts_limit' => 4]);

        $this->putJson('/api/projects/alice', ['ftp_accounts_limit' => null])->assertOk();

        $this->assertNull(User::findByUsernameOrFail('alice')->getFtpAccountsLimit());
    }

    public function test_a_limit_between_minus_one_and_zero_is_refused_and_not_stored(): void
    {
        $this->makeUser('alice', ['template' => 'wordpress', 'cpu_limit' => 2.0]);

        $this->putJson('/api/projects/alice', ['cpu_limit' => -0.5])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'cpu_limit')
            ->assertJsonPath('problems.0.code', 'cpu_limit_min')
            ->assertJsonPath('problems.0.expected', '-1 for unlimited, or 0 or more');

        $this->assertSame(2.0, User::findByUsernameOrFail('alice')->getCpuLimit());
    }

    /** A 0 MB quota leaves the account no room to make its own home. */
    public function test_a_disk_limit_of_zero_is_refused_and_not_stored(): void
    {
        $this->makeUser('alice', ['template' => 'wordpress', 'disk_space_limit' => 1024]);

        $this->putJson('/api/projects/alice', ['disk_space_limit' => 0])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'disk_space_limit')
            ->assertJsonPath('problems.0.code', 'disk_space_limit_min')
            ->assertJsonPath('problems.0.expected', '-1 for unlimited, or 1 or more');

        $this->assertSame(1024, User::findByUsernameOrFail('alice')->getDiskSpaceLimit());
    }

    /** A live project kept answering while every write it made failed on the inode quota. */
    public function test_an_inodes_limit_of_zero_is_refused_and_not_stored(): void
    {
        $this->makeUser('alice', ['template' => 'wordpress', 'inodes_limit' => 50000]);

        $this->putJson('/api/projects/alice', ['inodes_limit' => 0])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'inodes_limit')
            ->assertJsonPath('problems.0.code', 'inodes_limit_min')
            ->assertJsonPath('problems.0.expected', '-1 for unlimited, or 1 or more');

        $this->assertSame(50000, User::findByUsernameOrFail('alice')->getInodesLimit());
    }

    public function test_more_cpus_than_the_server_has_is_refused_and_not_stored(): void
    {
        $this->makeUser('alice', ['template' => 'wordpress', 'cpu_limit' => 2.0]);
        HostCpus::fake(8);
        try {
            $this->putJson('/api/projects/alice', ['cpu_limit' => 99])
                ->assertStatus(422)
                ->assertJsonPath('problems.0.field', 'cpu_limit')
                ->assertJsonPath('problems.0.code', 'cpu_limit_max');
        } finally {
            HostCpus::fake(null);
        }

        $this->assertSame(2.0, User::findByUsernameOrFail('alice')->getCpuLimit());
    }

    public function test_minus_one_is_still_stored_as_unlimited(): void
    {
        $this->makeUser('alice', ['template' => 'wordpress', 'cpu_limit' => 2.0]);

        $this->putJson('/api/projects/alice', ['cpu_limit' => -1])->assertOk();

        $this->assertSame(-1.0, User::findByUsernameOrFail('alice')->getCpuLimit());
    }

    /** The same name in another case is not a rename: no vhost rebuilt, nothing stored. */
    public function test_the_same_domain_in_another_case_changes_nothing(): void
    {
        $user = $this->makeUser('alice', ['template' => 'wordpress'], 'shop.example.test');
        $this->makeMainDomain($user, 'shop.example.test');

        $this->putJson('/api/projects/alice', ['domain' => 'SHOP.example.test'])->assertOk();

        $this->assertSame('shop.example.test', User::findByUsernameOrFail('alice')->domain);
        $this->assertSame('shop.example.test', User::findByUsernameOrFail('alice')->getMainDomain()?->domain);
    }

    /**
     * `details.domain` described the creation-time name. Left alone, a later
     * deploy reads it to judge the new URL: the old proxy TLS verdict hides a
     * broken certificate, and the old "resolves on this host only" marks a
     * working site partial for ever.
     */
    public function test_a_rename_records_an_allocation_for_the_new_name(): void
    {
        $allocation = MainDomainRename::allocationFor('shop.example.test');

        $this->assertSame('requested', $allocation['source']);
        $this->assertNull($allocation['publicly_resolvable'], 'DNS for a caller-chosen name is unknown, not false');
        $this->assertSame('engine', $allocation['tls_terminated_at']);
        $this->assertNull($allocation['tunnel']);
        $this->assertNull($allocation['fallback_reason']);
    }

    public function test_the_renamed_main_domain_keeps_its_settings_and_moves_its_www_alias(): void
    {
        $user = $this->makeUser('alice', ['template' => 'wordpress'], 'old.test');
        $domain = $this->makeMainDomain($user, 'old.test');
        $domain->setDetails(['aliases' => ['www.old.test'], 'force_https_redirect' => true]);
        $domain->save();

        $renamed = MainDomainRename::replacement($domain, 'new.test');

        $this->assertSame('new.test', $renamed->domain);
        $this->assertSame(['www.new.test'], $renamed->getAliases());
        $this->assertTrue($renamed->getDetails()['force_https_redirect']);
        $this->assertSame('/old.test/public_html', $renamed->getDetails()['document_root'], 'the document root does not move');
        $this->assertFalse($renamed->exists, 'built, not saved');
    }

    /** Its other aliases are still held by the old row, which is this same domain. */
    public function test_the_renamed_main_domain_keeps_its_other_aliases(): void
    {
        $user = $this->makeUser('alice', ['template' => 'wordpress'], 'old.test');
        $domain = $this->makeMainDomain($user, 'old.test');
        $domain->setDetails(['aliases' => ['www.old.test', 'shop.test']]);
        $domain->save();

        $renamed = MainDomainRename::replacement($domain, 'new.test');

        $this->assertSame(['www.new.test', 'shop.test'], $renamed->getAliases());
    }

    public function test_a_www_alias_another_domain_holds_is_still_refused(): void
    {
        $user = $this->makeUser('alice', ['template' => 'wordpress'], 'old.test');
        $domain = $this->makeMainDomain($user, 'old.test');
        $domain->setDetails(['aliases' => ['www.old.test']]);
        $domain->save();
        $other = $this->makeMainDomain($this->makeUser('bob', ['template' => 'wordpress'], 'bob.test'), 'bob.test');
        $other->setDetails(['aliases' => ['www.new.test']]);
        $other->save();

        $this->expectExceptionMessage('Domain already exists');
        MainDomainRename::replacement($domain, 'new.test');
    }

    public function test_another_projects_domain_is_refused_with_422_before_anything_changes(): void
    {
        $this->makeMainDomain($this->makeUser('alice', ['template' => 'wordpress'], 'old.test'), 'old.test');
        $this->makeMainDomain($this->makeUser('bob', ['template' => 'wordpress'], 'bob.test'), 'bob.test');

        $this->putJson('/api/projects/alice', ['domain' => 'BOB.test', 'email' => 'ops@example.test'])
            ->assertStatus(422)
            ->assertJsonPath('errors.domain', ['bob.test is already on this engine.'])
            ->assertJsonPath('problems', [[
                'field' => 'domain',
                'code' => 'domain_taken',
                'message' => 'bob.test is already on this engine.',
                'hints' => [],
            ]]);

        $alice = User::findByUsernameOrFail('alice');
        $this->assertSame('old.test', $alice->domain);
        $this->assertSame('old.test', $alice->getMainDomain()?->domain);
        $this->assertNull($alice->email, 'nothing in the request was applied');
        $this->assertSame(['bob.test', 'old.test'], Domain::query()->orderBy('domain')->pluck('domain')->all());
    }

    public function test_an_addon_domain_alias_or_tunnel_of_another_project_is_refused(): void
    {
        $this->makeMainDomain($this->makeUser('alice', ['template' => 'wordpress'], 'old.test'), 'old.test');
        $bob = $this->makeUser('bob', ['template' => 'wordpress'], 'bob.test');
        $bobMain = $this->makeMainDomain($bob, 'bob.test');
        $bobMain->setDetails(['aliases' => ['www.bob.test', 'bob-alias.test']]);
        $bobMain->save();
        Domain::create(['user_id' => $bob->id, 'domain' => 'shop.test', 'type' => 'addon', 'details' => []]);
        Tunnel::create([
            'domain_id' => $bobMain->id,
            'user_id' => $bob->id,
            'provider' => Tunnel::PROVIDER_PANELALPHA,
            'hostname' => 'api-bob.panelalpha.test',
        ]);

        foreach (['shop.test' => 'shop.test', 'bob-alias.test' => 'bob-alias.test', 'www.bob.test' => 'bob.test', 'api-bob.panelalpha.test' => 'api-bob.panelalpha.test'] as $given => $taken) {
            $this->putJson('/api/projects/alice', ['domain' => $given])
                ->assertStatus(422)
                ->assertJsonPath('problems.0.code', 'domain_taken')
                ->assertJsonPath('problems.0.message', "{$taken} is already on this engine.");
        }
        $this->assertSame('old.test', User::findByUsernameOrFail('alice')->getMainDomain()?->domain);
    }

    /** replacement() would refuse the www alias with a bare exception, a 500. */
    public function test_a_taken_www_alias_the_rename_would_move_is_refused_with_422(): void
    {
        $alice = $this->makeMainDomain($this->makeUser('alice', ['template' => 'wordpress'], 'old.test'), 'old.test');
        $alice->setDetails(['aliases' => ['www.old.test']]);
        $alice->save();
        $bob = $this->makeMainDomain($this->makeUser('bob', ['template' => 'wordpress'], 'bob.test'), 'bob.test');
        $bob->setDetails(['aliases' => ['www.new.test']]);
        $bob->save();

        $this->putJson('/api/projects/alice', ['domain' => 'new.test'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.code', 'domain_taken')
            ->assertJsonPath('problems.0.message', 'www.new.test is already on this engine.');
    }

    /** What the main domain holds goes with the rename, so it does not count against it. */
    public function test_names_the_main_domain_holds_itself_are_free(): void
    {
        $alice = $this->makeUser('alice', ['template' => 'wordpress'], 'old.test');
        $main = $this->makeMainDomain($alice, 'old.test');
        $main->setDetails(['aliases' => ['www.old.test', 'shop.test']]);
        $main->save();
        Tunnel::create([
            'domain_id' => $main->id,
            'user_id' => $alice->id,
            'provider' => Tunnel::PROVIDER_PANELALPHA,
            'hostname' => 'api-old.panelalpha.test',
        ]);
        $this->makeMainDomain($this->makeUser('bob', ['template' => 'wordpress'], 'bob.test'), 'bob.test');

        foreach (['new.test', 'old.test', 'shop.test', 'www.old.test', 'api-old.panelalpha.test'] as $free) {
            $this->assertNull(MainDomainRename::takenName($alice, $free), $free);
        }
    }

    /** Two rows, and one vhost file, for one name: the project's own addon is as taken as anyone's. */
    public function test_the_projects_own_addon_domain_is_taken(): void
    {
        $alice = $this->makeUser('alice', ['template' => 'wordpress'], 'old.test');
        $this->makeMainDomain($alice, 'old.test');
        Domain::create(['user_id' => $alice->id, 'domain' => 'shop.test', 'type' => 'addon', 'details' => []]);

        $this->assertSame('shop.test', MainDomainRename::takenName($alice, 'shop.test'));
    }

    /**
     * The main domain holds www.<own alias> itself, so renaming to that alias is not refused for it. The alias becomes
     * the name, so it is no longer kept as an alias of itself.
     */
    public function test_renaming_to_its_own_alias_keeps_the_www_name_it_already_holds(): void
    {
        $alice = $this->makeUser('alice', ['template' => 'wordpress'], 'old.test');
        $main = $this->makeMainDomain($alice, 'old.test');
        $main->setDetails(['aliases' => ['www.old.test', 'other.test', 'www.other.test']]);
        $main->save();

        $this->assertNull(MainDomainRename::takenName($alice, 'other.test'));
        $this->assertSame(['www.other.test'], MainDomainRename::replacement($main, 'other.test')->getAliases());
    }

    /** Its own tunnel is deleted with the old row, so a www. name it serves is not taken either. */
    public function test_a_www_name_its_own_tunnel_serves_goes_with_it(): void
    {
        $alice = $this->makeUser('alice', ['template' => 'wordpress'], 'old.test');
        $main = $this->makeMainDomain($alice, 'old.test');
        $main->setDetails(['aliases' => ['www.old.test']]);
        $main->save();
        Tunnel::create([
            'domain_id' => $main->id,
            'user_id' => $alice->id,
            'provider' => Tunnel::PROVIDER_PANELALPHA,
            'hostname' => 'www.new.test',
        ]);

        $this->assertNull(MainDomainRename::takenName($alice, 'new.test'));
        $this->assertSame(['www.new.test'], MainDomainRename::replacement($main, 'new.test')->getAliases());
    }

    /**
     * Another project took the name between validation and the rename: the unique
     * users.domain refuses the claim before any proxy rule or vhost is touched.
     */
    public function test_a_name_taken_after_validation_is_refused_before_anything_is_rewritten(): void
    {
        $alice = $this->makeUser('alice', ['template' => 'dind'], 'old.test');
        $this->makeMainDomain($alice, 'old.test');
        $rule = ProxyRule::create([
            'owner_scope' => 'user',
            'username' => 'alice',
            'enabled' => true,
            'transport' => 'http',
            'listen_ip' => '*',
            'listen_port' => 80,
            'server_name' => 'old.test',
            'upstream_host' => 'alice',
            'upstream_port' => 3000,
            'upstream_protocol' => 'http',
            'is_generated' => true,
        ]);
        // bob's users row exists, its domain row not yet: the moment a concurrent create commits.
        $this->makeUser('bob', ['template' => 'wordpress'], 'race.test');

        try {
            MainDomainRename::apply($alice, 'race.test');
            $this->fail('the rename went ahead');
        } catch (ProblemException $e) {
            $this->assertSame('domain_taken', $e->problems[0]['code']);
        }

        $this->assertSame('old.test', User::findByUsernameOrFail('alice')->domain);
        $this->assertSame('old.test', $alice->domain);
        $this->assertSame(['old.test'], Domain::query()->pluck('domain')->all());
        $this->assertSame('old.test', $rule->fresh()?->server_name);
    }

    public function test_a_rename_that_lost_the_race_to_another_changes_nothing(): void
    {
        $alice = $this->makeUser('alice', ['template' => 'wordpress'], 'old.test');
        $this->makeMainDomain($alice, 'old.test');
        // Another request renamed the project after this one read it.
        User::query()->whereKey($alice->id)->update(['domain' => 'first.test']);

        try {
            MainDomainRename::apply($alice, 'second.test');
            $this->fail('the rename went ahead');
        } catch (ProjectBusyException $e) {
            $this->assertSame(409, $e->getCode());
        }

        $this->assertSame('first.test', User::findByUsernameOrFail('alice')->domain);
        $this->assertSame(['old.test'], Domain::query()->pluck('domain')->all());
    }

    public function test_an_unknown_project_is_still_404(): void
    {
        $this->makeMainDomain($this->makeUser('bob', ['template' => 'wordpress'], 'bob.test'), 'bob.test');

        $this->putJson('/api/projects/nobody', ['domain' => 'bob.test'])->assertNotFound();
    }

    public function test_a_container_projects_cpu_limit_is_put_on_its_account_at_once(): void
    {
        $user = $this->makeUser('dock', ['template' => 'dind', 'memory_limit' => 512]);
        /** @var Dind&MockInterface $runtime */
        $runtime = Mockery::mock(Dind::class);
        $runtime->shouldReceive('applyCpuLimit')->once();
        $runtime->shouldNotReceive('applyMemoryLimit');
        $this->bindRuntime($user, $runtime);

        $this->putJson('/api/projects/dock', ['cpu_limit' => 2])
            ->assertOk()
            ->assertJsonMissingPath('warnings');

        $this->assertSame(2.0, User::findByUsernameOrFail('dock')->getCpuLimit());
    }

    /**
     * The app's own containers are capped from the account's limit when they are deployed: the account took a new
     * limit at once while the app kept its old cap, and nothing said so.
     */
    public function test_a_container_projects_memory_limit_says_the_app_takes_it_at_the_next_rebuild(): void
    {
        $user = $this->makeUser('dock', ['template' => 'dind', 'memory_limit' => 256]);
        /** @var Dind&MockInterface $runtime */
        $runtime = Mockery::mock(Dind::class);
        $runtime->shouldReceive('applyMemoryLimit')->once();
        $this->bindRuntime($user, $runtime);

        $this->putJson('/api/projects/dock', ['memory_limit' => 512])
            ->assertOk()
            ->assertJsonCount(1, 'warnings')
            ->assertJsonPath('warnings.0', fn (string $warning): bool => str_contains($warning, "the app's containers")
                && str_contains($warning, 'rebuild the project'));

        $this->assertSame(512, User::findByUsernameOrFail('dock')->getMemoryLimit());
    }

    /** A PHP hosting account is a container as well: the limits must reach it, not only the project's record. */
    public function test_a_php_hosting_projects_memory_and_cpu_limits_are_put_on_its_account_at_once(): void
    {
        $user = $this->makeUser('site', ['template' => 'wordpress', 'memory_limit' => 2048]);
        /** @var PhpHosting&MockInterface $runtime */
        $runtime = Mockery::mock(PhpHosting::class);
        $runtime->shouldReceive('applyMemoryLimit')->once();
        $runtime->shouldReceive('applyCpuLimit')->once();
        $this->bindProject($user, $runtime);

        $this->putJson('/api/projects/site', ['memory_limit' => 512, 'cpu_limit' => 0.5])
            ->assertOk()
            ->assertJsonMissingPath('warnings');

        $this->assertSame(512, User::findByUsernameOrFail('site')->getMemoryLimit());
    }

    /** Not an error page and not a silent success: the limit is stored, and the answer says when it applies. */
    public function test_a_cpu_limit_the_running_account_cannot_take_is_stored_with_a_warning(): void
    {
        $user = $this->makeUser('dock', ['template' => 'dind', 'memory_limit' => 512, 'cpu_limit' => 1.0]);
        /** @var Dind&MockInterface $runtime */
        $runtime = Mockery::mock(Dind::class);
        $runtime->shouldReceive('applyCpuLimit')->once()
            ->andThrow(CpuLimitDeferred::refusedByTheRootBroker("pa-root: refused: there is no action 'docker.limitCpu'\n"));
        $this->bindRuntime($user, $runtime);

        $this->putJson('/api/projects/dock', ['cpu_limit' => null])
            ->assertOk()
            ->assertJsonPath('warnings', [
                'The CPU limit is saved, but the running account keeps its current one until its container is next '
                    ."recreated: the root broker refused it (there is no action 'docker.limitCpu').",
            ]);

        $this->assertNull(User::findByUsernameOrFail('dock')->getCpuLimit());
    }

    /**
     * A container project's rebuild redeploys the app inside its running account and keeps the account container, so
     * the answer said a rebuild applies limits that one never did.
     */
    public function test_device_limits_of_a_container_project_are_stored_without_promising_a_rebuild_applies_them(): void
    {
        $user = $this->makeUser('dock', ['template' => 'dind', 'memory_limit' => 512]);
        /** @var Dind&MockInterface $runtime */
        $runtime = Mockery::mock(Dind::class);
        $this->bindRuntime($user, $runtime);

        $this->putJson('/api/projects/dock', ['device_read_bps' => 2097152])
            ->assertOk()
            ->assertJsonCount(1, 'warnings')
            ->assertJsonPath('warnings.0', fn (string $warning): bool => str_contains($warning, 'a rebuild redeploys the app without recreating the account container')
                && ! str_contains($warning, 'rebuild the project to apply them'));

        $this->assertSame(2097152, User::findByUsernameOrFail('dock')->getDetails()['device_read_bps'] ?? null);
    }

    /** 200 and read back as set, while the running container never took them and nothing said a rebuild applies them. */
    public function test_device_limits_and_pool_settings_are_stored_with_a_warning_that_a_rebuild_applies_them(): void
    {
        $user = $this->makeUser('site', ['template' => 'wordpress', 'memory_limit' => 2048]);
        /** @var PhpHosting&MockInterface $runtime */
        $runtime = Mockery::mock(PhpHosting::class);
        $this->bindProject($user, $runtime);

        $this->putJson('/api/projects/site', ['device_read_bps' => 1048576, 'php_fpm_pool_settings' => 'pm.max_children = 8'])
            ->assertOk()
            ->assertJsonPath('warnings', [
                'The disk read and write limits are saved, but the running account keeps its current ones until its '
                    .'container is next recreated: rebuild the project to apply them.',
                'The php-fpm pool settings are saved, but php-fpm keeps its current pool until the project is next '
                    .'rebuilt: rebuild the project to apply them.',
            ]);

        $this->assertSame(1048576, User::findByUsernameOrFail('site')->getDetails()['device_read_bps'] ?? null);
    }

    public function test_pool_and_lsphp_settings_that_name_no_setting_are_refused_and_not_stored(): void
    {
        $this->makeUser('alice', ['template' => 'wordpress', 'php_fpm_pool_settings' => 'pm.max_children = 5']);

        foreach (['[[[[not ini', "pm.max_children = 4\nfoo bar = 1", 'listen = /tmp/other.sock', 'pm.max_children=4'] as $bad) {
            $this->putJson('/api/projects/alice', ['php_fpm_pool_settings' => $bad])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('php_fpm_pool_settings');
        }
        $this->putJson('/api/projects/alice', ['lsphp_settings' => 'PHP_LSAPI_CHILDREN=<35>'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('lsphp_settings');

        $this->assertSame('pm.max_children = 5', User::findByUsernameOrFail('alice')->getDetails()['php_fpm_pool_settings'] ?? null);
    }

    /** php-fpm made the socket with them at its next start, and the webserver could no longer reach PHP: a 503. */
    public function test_pool_settings_for_the_socket_owner_and_mode_are_refused_and_not_stored(): void
    {
        $this->makeUser('alice', ['template' => 'wordpress', 'php_fpm_pool_settings' => 'pm.max_children = 5']);

        foreach (['listen.mode = 0600', 'listen.owner = nobody', 'listen.group = nogroup', 'listen.acl_users = nobody', 'listen.acl_groups = nogroup'] as $bad) {
            $this->putJson('/api/projects/alice', ['php_fpm_pool_settings' => "pm.max_children = 4
{$bad}"])
                ->assertUnprocessable()
                ->assertJsonPath('errors.php_fpm_pool_settings.0', fn (string $message): bool => str_contains($message, 'which the engine sets itself'));
        }

        $this->assertSame('pm.max_children = 5', User::findByUsernameOrFail('alice')->getDetails()['php_fpm_pool_settings'] ?? null);
    }

    /** php-fpm refused the whole pool over each, so every later rebuild of the project failed until it was corrected. */
    public function test_pool_settings_php_fpm_does_not_take_are_refused_and_not_stored(): void
    {
        $this->makeUser('alice', ['template' => 'wordpress', 'php_fpm_pool_settings' => 'pm.max_children = 5']);

        $refused = [
            "pm.max_children = 5\nfoo = bar" => 'names no pool setting php-fpm knows',
            'unknown[thing] = 1' => 'names no pool setting php-fpm knows',
            'request_terminate_timeout = 999999999999999999999' => 'has a value php-fpm refuses for request_terminate_timeout',
            'request_terminate_timeout = -5' => 'has a value php-fpm refuses for request_terminate_timeout',
            'catch_workers_output = maybe' => 'has a value php-fpm refuses for catch_workers_output',
            'process.priority = 40' => 'has a value php-fpm refuses for process.priority',
            'pm.max_children = 99999999999' => 'has a value php-fpm refuses for pm.max_children',
            'pm.max_spawn_rate = 4' => 'which php-fpm before PHP 8.1 does not know',
        ];
        foreach ($refused as $bad => $why) {
            $this->putJson('/api/projects/alice', ['php_fpm_pool_settings' => $bad])
                ->assertUnprocessable()
                ->assertJsonPath('errors.php_fpm_pool_settings.0', fn (string $message): bool => str_contains($message, $why));
        }

        $this->assertSame('pm.max_children = 5', User::findByUsernameOrFail('alice')->getDetails()['php_fpm_pool_settings'] ?? null);
    }

    public function test_pool_settings_php_fpm_takes_are_stored(): void
    {
        $this->bindProject($this->makeUser('alice', ['template' => 'wordpress']));
        $pool = "request_terminate_timeout = 30s\npm.process_idle_timeout = 10\nenv[APP_ENV] = production\n"
            ."catch_workers_output = yes\nrlimit_core = unlimited\nprocess.priority = -5\n"
            .'access.format = "%R - %u %t \\"%m %r\\" %s"';

        $this->putJson('/api/projects/alice', ['php_fpm_pool_settings' => $pool])->assertOk();

        $this->assertSame($pool, User::findByUsernameOrFail('alice')->getDetails()['php_fpm_pool_settings'] ?? null);
    }

    public function test_pool_settings_in_their_format_are_stored(): void
    {
        $this->bindProject($this->makeUser('alice', ['template' => 'wordpress']));
        $pool = "pm = dynamic\npm.max_children = 7\nphp_admin_value[memory_limit] = 256M\n# kept for later";

        $this->putJson('/api/projects/alice', ['php_fpm_pool_settings' => $pool])->assertOk();

        $this->assertSame($pool, User::findByUsernameOrFail('alice')->getDetails()['php_fpm_pool_settings'] ?? null);
    }

    /**
     * php-fpm refuses the whole pool over these, so the project's PHP died at its next rebuild after a save that said
     * 200 and read the value back as set.
     */
    public function test_pool_sizes_php_fpm_refuses_are_a_422_and_not_stored(): void
    {
        $this->makeUser('alice', ['template' => 'wordpress', 'php_fpm_pool_settings' => 'pm.max_children = 5']);

        $refused = [
            "pm = dynamic\npm.max_children = -3",
            'pm.max_children = 0',
            'pm = bogus',
            'pm.min_spare_servers = -9',
            'pm.max_requests = -1',
            'pm.max_children = 2',
            "pm.min_spare_servers = 4\npm.max_spare_servers = 3",
            "pm.start_servers = 4\npm.max_spare_servers = 3",
        ];
        foreach ($refused as $bad) {
            $this->putJson('/api/projects/alice', ['php_fpm_pool_settings' => $bad])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('php_fpm_pool_settings');
        }

        $this->assertSame('pm.max_children = 5', User::findByUsernameOrFail('alice')->getDetails()['php_fpm_pool_settings'] ?? null);
    }

    /** The relations php-fpm checks are the dynamic manager's; static and ondemand take any positive count. */
    public function test_pool_sizes_php_fpm_starts_with_are_stored(): void
    {
        $this->bindProject($this->makeUser('alice', ['template' => 'wordpress']));

        foreach ([
            'pm = static'."\n".'pm.max_children = 2',
            'pm = ondemand'."\n".'pm.max_children = 1',
            "pm.max_children = 20\npm.start_servers = 0\npm.min_spare_servers = 2\npm.max_spare_servers = 6",
            "pm.max_children = 100000\npm.max_requests = 0",
        ] as $pool) {
            $this->putJson('/api/projects/alice', ['php_fpm_pool_settings' => $pool])->assertOk();
            $this->assertSame($pool, User::findByUsernameOrFail('alice')->getDetails()['php_fpm_pool_settings'] ?? null);
        }
    }

    /** The API said 800 MB while the host kept the 300 MB quota the project was created with. */
    public function test_a_new_disk_or_inode_limit_sets_the_quota_at_once(): void
    {
        $project = $this->bindProject($this->makeUser('alice', ['template' => 'wordpress', 'disk_space_limit' => 300]));

        $this->putJson('/api/projects/alice', ['disk_space_limit' => 800])->assertOk()->assertJsonMissingPath('warnings');
        $this->putJson('/api/projects/alice', ['inodes_limit' => 9000])->assertOk();
        $this->putJson('/api/projects/alice', ['subdomains_limit' => 3])->assertOk();

        $this->assertSame([800, 800], $project->quotaCalls, 'one quota per disk or inode change, none for another limit');
        $this->assertSame(800, User::findByUsernameOrFail('alice')->getDiskSpaceLimit());
    }

    public function test_a_quota_the_server_cannot_set_is_saved_with_a_warning(): void
    {
        $failed = $this->bindProject($this->makeUser('alice', ['template' => 'wordpress']), quota: false);

        $this->putJson('/api/projects/alice', ['disk_space_limit' => 800])
            ->assertOk()
            ->assertJsonPath('warnings', ['The disk limit is saved, but this server does not enforce it: setting the disk quota failed, and the engine log says why.']);
        $this->assertSame(800, User::findByUsernameOrFail('alice')->getDiskSpaceLimit());

        $this->bindProject(User::findByUsernameOrFail('alice'), quota: new \RuntimeException('quotacheck: no quota on /'));
        $this->putJson('/api/projects/alice', ['disk_space_limit' => 900])->assertOk()->assertJsonCount(1, 'warnings');
        $this->assertSame([800], $failed->quotaCalls);
    }

    public function test_an_inode_limit_setquota_cannot_parse_is_refused_and_not_stored(): void
    {
        $project = $this->bindProject($this->makeUser('alice', ['template' => 'wordpress', 'inodes_limit' => 5000]));

        $this->putJson('/api/projects/alice', ['inodes_limit' => 9223372036854775807])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'inodes_limit');

        $this->assertSame(5000, User::findByUsernameOrFail('alice')->getInodesLimit());
        $this->assertSame([], $project->quotaCalls);

        $this->putJson('/api/projects/alice', ['inodes_limit' => 1099511627776])->assertOk();
        $this->assertSame(1099511627776, User::findByUsernameOrFail('alice')->getInodesLimit());
    }

    /**
     * A quota setquota refuses changes nothing on the account, so the save fails and the stored limits stay the ones
     * the account runs with.
     */
    public function test_limits_setquota_refuses_fail_the_request_and_are_put_back(): void
    {
        $refusal = 'setquota: Cannot set quota for user alice from kernel on /dev/sda1: Numerical result out of range';
        $project = $this->bindProject(
            $this->makeUser('alice', ['template' => 'wordpress', 'disk_space_limit' => 300, 'inodes_limit' => 5000]),
            quota: false,
            refusal: $refusal,
        );

        $this->putJson('/api/projects/alice', ['disk_space_limit' => 800, 'inodes_limit' => 900000, 'email' => 'ops@example.test'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['disk_space_limit', 'inodes_limit'])
            ->assertJsonPath('errors.inodes_limit.0', 'The disk and inode limits were not changed: setquota refused them ('
                .$refusal.'), so the account keeps its previous quota. The rest of the request was applied.');

        $user = User::findByUsernameOrFail('alice');
        $this->assertSame(300, $user->getDiskSpaceLimit());
        $this->assertSame(5000, $user->getInodesLimit());
        $this->assertSame('ops@example.test', $user->email);
        $this->assertSame([800], $project->quotaCalls);
    }

    private function bindRuntime(User $user, Dind $runtime): void
    {
        $this->bindProject($user, $runtime);
    }

    /** @return ProjectAggregate&object{quotaCalls: list<?int>} */
    private function bindProject(User $user, ?Runtime $runtime = null, bool|\Throwable $quota = true, ?string $refusal = null): ProjectAggregate
    {
        $project = new class(new System, $user, $runtime, $quota, $refusal) extends ProjectAggregate
        {
            /** @var list<?int> the disk limit each quota was set with */
            public array $quotaCalls = [];

            public function __construct(System $system, private User $user, private ?Runtime $fake, private bool|\Throwable $quota, private ?string $refusal)
            {
                parent::__construct($system, $user);
            }

            public function quotaRefusal(): ?string
            {
                return $this->refusal;
            }

            public function runtime(): Runtime
            {
                return $this->fake ?? parent::runtime();
            }

            public function configureQuota(): bool
            {
                // The controller saved the limit before it set the quota; this double holds the model as it was bound.
                $this->quotaCalls[] = User::findByUsernameOrFail($this->user->username)->getDiskSpaceLimit();
                if ($this->quota instanceof \Throwable) {
                    throw $this->quota;
                }

                return $this->quota;
            }
        };
        $this->app->instance(System::class, new class($project) extends System
        {
            public function __construct(private ProjectAggregate $project) {}

            public function project(User $model): ProjectAggregate
            {
                return $this->project;
            }
        });

        return $project;
    }
}
