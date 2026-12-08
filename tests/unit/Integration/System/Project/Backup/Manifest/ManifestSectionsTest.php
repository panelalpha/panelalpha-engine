<?php

namespace Tests\Integration\System\Project\Backup\Manifest;

use App\Models\BackupContainer;
use App\Models\BackupSchedule;
use App\Models\MysqlDatabase;
use App\Models\ProxyRule;
use App\Models\SftpAccount;
use App\Models\User;
use App\System\Project\Backup\Manifest\AccessSection;
use App\System\Project\Backup\Manifest\DatabasesSection;
use App\System\Project\Backup\Manifest\DeploySection;
use App\System\Project\Backup\Manifest\EnvironmentSection;
use App\System\Project\Backup\Manifest\LimitsSection;
use App\System\Project\Backup\Manifest\ProjectSection;
use App\System\Project\Backup\Manifest\SftpSection;
use App\System\Project\Backup\Manifest\WordPressReader;
use App\System\Project\Backup\Manifest\WordPressSection;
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

    public function test_the_project_section_carries_the_account_values_a_restore_rewrites(): void
    {
        $user = $this->makeUser('alice', ['template' => 'dind', 'home_dir' => '/home/alice', 'UID' => 1201, 'GID' => 1202]);
        $this->makeMainDomain($user, 'shop.example.test');

        $project = (new ProjectSection())->describe($this->project($user->fresh()));

        $this->assertSame('alice.example.test', $project['domain']);
        $this->assertSame('https://shop.example.test', $project['public_url']);
        $this->assertSame('/home/alice', $project['home_dir']);
        $this->assertSame(1201, $project['uid']);
        $this->assertSame(1202, $project['gid']);
        $this->assertSame('active', $project['status']);
    }

    public function test_the_databases_section_names_the_application_database(): void
    {
        $user = $this->makeUser('alice', ['template' => 'dind', 'mysql_prefix' => 'alice_']);
        MysqlDatabase::create(['user_id' => $user->id, 'database' => 'alice_app']);
        MysqlDatabase::create(['user_id' => $user->id, 'database' => 'alice_stats']);

        $mysql = (new DatabasesSection())->describe($this->project($user->fresh()));

        $this->assertSame(['alice_app', 'alice_stats'], $mysql['databases']);
        $this->assertSame('alice_app', $mysql['app_database']);
    }

    public function test_a_project_without_the_deploys_database_names_no_application_database(): void
    {
        $user = $this->makeUser('alice', ['mysql_prefix' => 'alice_']);
        MysqlDatabase::create(['user_id' => $user->id, 'database' => 'alice_wp']);

        $this->assertNull((new DatabasesSection())->describe($this->project($user->fresh()))['app_database']);
    }

    public function test_the_wordpress_section_records_the_addresses_and_the_document_root_below_the_main_domain(): void
    {
        $user = $this->wordPressUser(null);

        $wordpress = $this->wordPressSection()->describe($this->project($user));

        $this->assertSame([
            'home' => 'https://shop.example.test',
            'siteurl' => 'https://shop.example.test/wp',
            'document_root' => 'public_html',
            'install_path' => 'public_html',
            'version' => '6.8.1',
            'woocommerce' => ['version' => '9.4.2'],
        ], $wordpress);
    }

    public function test_a_container_wordpress_records_its_addresses_and_versions_without_paths(): void
    {
        $container = $this->makeUser('bob', ['template' => 'dind']);

        $wordpress = $this->wordPressSection('6.7')->describe($this->project($container));

        $this->assertSame([
            'home' => 'https://shop.example.test',
            'siteurl' => 'https://shop.example.test/wp',
            'document_root' => null,
            'install_path' => null,
            'version' => '6.7',
            'woocommerce' => ['version' => null],
        ], $wordpress);
    }

    public function test_a_wordpress_in_a_subdirectory_records_its_own_path_below_the_main_domain(): void
    {
        $user = $this->wordPressUser('/home/alice/shop.example.test/public_html/blog');

        $wordpress = $this->wordPressSection()->describe($this->project($user));

        $this->assertSame('public_html', $wordpress['document_root']);
        $this->assertSame('public_html/blog', $wordpress['install_path']);
    }

    public function test_a_document_root_outside_the_main_domains_directory_is_recorded_as_null(): void
    {
        $user = $this->wordPressUser(null);
        $domain = $user->getMainDomain();
        $domain->setDocumentRoot('/public_html');
        $domain->save();

        $wordpress = $this->wordPressSection()->describe($this->project($user->fresh()));

        $this->assertNull($wordpress['document_root']);
        $this->assertNull($wordpress['install_path']);
    }

    public function test_a_php_project_and_a_container_without_wordpress_have_no_wordpress_section(): void
    {
        $php = $this->makeUser('alice');
        $php->setAttribute('app_type', 'php');
        $php->save();
        $container = $this->makeUser('bob', ['template' => 'dind']);

        $this->assertSame([], $this->wordPressSection()->describe($this->project($php)));
        $this->assertSame([], $this->wordPressSection()->describe($this->project($container)));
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

    public function test_a_wordpress_that_was_never_installed_has_no_wordpress_section(): void
    {
        $php = $this->wordPressUser(null);
        $container = $this->makeUser('bob', ['template' => 'dind']);
        $section = $this->wordPressSection('6.7', installed: false);

        $this->assertSame([], $section->describe($this->project($php)));
        $this->assertSame([], $section->describe($this->project($container)));
    }

    private function wordPressUser(?string $installPath): User
    {
        $user = $this->makeUser('alice', [], 'shop.example.test');
        $user->setAttribute('app_type', 'wordpress');
        $user->setAttribute('app_path', $installPath);
        $user->save();
        $this->makeMainDomain($user, 'shop.example.test');

        return $user->fresh();
    }

    private function wordPressSection(?string $containerVersion = null, bool $installed = true): WordPressSection
    {
        return new WordPressSection(new class($containerVersion, $installed) extends WordPressReader {
            public function __construct(private readonly ?string $containerVersion, private readonly bool $installed) {}

            public function isInstalled(User $user): bool
            {
                return $this->installed;
            }

            public function option(User $user, string $option): string
            {
                return ['home' => 'https://shop.example.test', 'siteurl' => 'https://shop.example.test/wp'][$option];
            }

            public function version(User $user): ?string
            {
                return $user->project()->runsInDind() ? $this->containerVersion : '6.8.1';
            }

            public function woocommerceVersion(User $user): ?string
            {
                return $user->username === 'alice' ? '9.4.2' : null;
            }
        });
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
