<?php

namespace Tests\Integration\System\Project\Backup\Manifest;

use App\Models\BackupContainer;
use App\Models\BackupSchedule;
use App\Models\ProxyRule;
use App\Models\SftpAccount;
use App\System\Project\Backup\Manifest\AccessSection;
use App\System\Project\Backup\Manifest\DeploySection;
use App\System\Project\Backup\Manifest\EnvironmentSection;
use App\System\Project\Backup\Manifest\LimitsSection;
use App\System\Project\Backup\Manifest\ProjectSection;
use App\System\Project\Backup\Manifest\SftpSection;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** The manifest sections that read the project's own rows: what each one carries, and what it leaves out. */
class ManifestSectionsTest extends TestCase
{
    use InMemoryDatabase;
    use ManifestFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        $this->bootInMemoryDatabase();
    }

    public function test_the_project_section_names_the_runtime_the_main_domain_and_the_state(): void
    {
        $user = $this->makeUser('alice', ['template' => 'dind', 'protected' => 'on']);
        $user->status = 'suspended';
        $user->save();
        $user->domains()->create(['domain' => 'shop.example.test', 'type' => 'main', 'details' => []]);

        $project = (new ProjectSection())->describe($this->project($user->fresh()));

        $this->assertSame('alice', $project['username']);
        $this->assertSame('container', $project['runtime']);
        $this->assertSame('dind', $project['template']);
        $this->assertSame('shop.example.test', $project['main_domain']);
        $this->assertTrue($project['suspended']);
        $this->assertTrue($project['protected']);
        $this->assertFalse($project['system']);
    }

    public function test_the_limits_section_keeps_unset_and_unlimited_apart(): void
    {
        $user = $this->makeUser('alice', ['template' => 'dind']);
        $user->setDiskSpaceLimit(2048);
        $user->setMemoryLimit(-1);
        $user->save();

        $limits = (new LimitsSection())->describe($this->project($user));

        $this->assertSame(2048, $limits['disk_space_limit']);
        $this->assertSame(-1, $limits['memory_limit']);
        $this->assertNull($limits['cpu_limit']);
    }

    public function test_the_environment_section_carries_a_container_projects_env_vars_and_app_secrets(): void
    {
        $user = $this->makeUser('alice', [
            'template' => 'dind',
            'env_vars' => ['APP_KEY' => 'base64:abc'],
            'app_credentials' => ['username' => 'admin', 'password' => 's3cret'],
            'app_db_password' => 'db-pass',
        ]);

        $environment = (new EnvironmentSection())->describe($this->project($user));

        $this->assertSame(['APP_KEY' => 'base64:abc'], $environment['env_vars']);
        $this->assertSame(['username' => 'admin', 'password' => 's3cret'], $environment['app_credentials']);
        $this->assertSame('db-pass', $environment['app_database_password']);
    }

    public function test_a_classic_project_has_no_environment_section(): void
    {
        $user = $this->makeUser('alice');

        $this->assertSame([], (new EnvironmentSection())->describe($this->project($user)));
    }

    public function test_the_deploy_section_names_other_services_credentials_without_their_values(): void
    {
        $user = $this->makeUser('alice', [
            'template' => 'dind',
            'deploy_strategy' => 'compose',
            'git_repo' => 'https://github.com/acme/shop.git',
            'git_token' => 'ghp_secret_value',
            'registry_auth' => 'user:pass',
        ]);

        $deploy = (new DeploySection())->describe($this->project($user->fresh()));

        $this->assertSame(['git_token', 'registry_auth'], $deploy['credentials_not_included']);
        $this->assertSame('compose', $deploy['snapshot']['deploy_strategy']);
        $this->assertSame('git', $deploy['source']['type']);
        $encoded = json_encode($deploy, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('ghp_secret_value', $encoded);
        $this->assertStringNotContainsString('user:pass', $encoded);
    }

    public function test_the_sftp_section_carries_the_stored_hash_and_key(): void
    {
        $user = $this->makeUser('alice', ['template' => 'dind']);
        SftpAccount::create([
            'user_id' => $user->id,
            'username' => 'alice_deploy',
            'auth_method' => 'password,public_key',
            'password' => '$6$rounds=5000$salt$hash',
            'public_key' => 'ssh-ed25519 AAAA alice',
            'details' => [],
        ]);

        $accounts = (new SftpSection())->describe($this->project($user));

        $this->assertSame([[
            'username' => 'alice_deploy',
            'auth_method' => 'password,public_key',
            'password_hash' => '$6$rounds=5000$salt$hash',
            'public_key' => 'ssh-ed25519 AAAA alice',
            'details' => [],
        ]], $accounts);
    }

    public function test_the_access_section_keeps_the_projects_own_rules_and_schedule_without_engine_ties(): void
    {
        $user = $this->makeUser('alice', ['template' => 'dind', 'cloudflare_api_token' => 'cf-secret']);
        $container = BackupContainer::create(['name' => 'local', 'driver' => 'local', 'location' => '/tmp/backups']);
        BackupSchedule::create([
            'user_id' => $user->id, 'container_id' => $container->id, 'cron' => '0 3 * * *',
            'keep_last' => 14, 'files' => true, 'databases' => false, 'enabled' => true,
        ]);
        $this->proxyRule('alice', 8080, generated: false);
        $this->proxyRule('alice', 8081, generated: true);

        $access = (new AccessSection())->describe($this->project($user));

        $this->assertSame(
            ['cron' => '0 3 * * *', 'keep_last' => 14, 'files' => true, 'databases' => false, 'enabled' => true],
            $access['backup_schedule'],
        );
        $this->assertCount(1, $access['proxy_rules']);
        $this->assertSame(8080, $access['proxy_rules'][0]['listen_port']);
        $this->assertArrayNotHasKey('cloudflare-api-token', $access['settings']);
        $this->assertStringNotContainsString('cf-secret', json_encode($access, JSON_THROW_ON_ERROR));
        $this->assertFalse($access['site_password']['enabled']);
    }

    private function proxyRule(string $username, int $port, bool $generated): void
    {
        ProxyRule::query()->insert([
            'owner_scope' => 'user', 'username' => $username, 'enabled' => true, 'transport' => 'tcp',
            'listen_ip' => '*', 'listen_port' => $port, 'server_name' => null, 'upstream_host' => 'alice',
            'upstream_port' => 5432, 'upstream_protocol' => null, 'is_generated' => $generated,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
