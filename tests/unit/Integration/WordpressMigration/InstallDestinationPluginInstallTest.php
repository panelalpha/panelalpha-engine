<?php

namespace Tests\Integration\WordpressMigration;

use App\Models\Domain;
use App\Models\User;
use App\Models\WordpressMigration;
use App\System;
use App\System\Project;
use App\System\Project\FileManager;
use App\System\Project\PhpHosting\WordPress\Migration\AccountFileCopy;
use App\System\Project\PhpHosting\WordPress\Migration\MigrationTarget;
use App\System\Project\PhpHosting\WordPress\Migration\MigratorDestinationConfig;
use App\System\Project\PhpHosting\WordPress\Migration\Steps\InstallDestinationPluginStep;
use App\System\Project\PhpHosting\WordPress\Migration\WordpressMigratorZip;
use Illuminate\Support\Facades\DB;
use Mockery;

/**
 * The destination plugin comes from the WordPress plugin directory at the pinned version through WP-CLI, or from the
 * release zip staged in the account's home when the directory cannot be reached; the retired wordpress-migrator goes
 * first. The import's token reaches it through the one-time setup file, read back with the plugins loaded, and neither
 * the setup file nor the staged zip stays behind.
 */
class InstallDestinationPluginInstallTest extends WordpressMigrationTestCase
{
    use WithTargetTables;

    private const LABEL = 'dest.example.test';

    private const SITE = '/home/alice/dest.example.test/public_html/blog';

    private const SETUP = 'blog/wp-content panelalpha-migrator-setup.php';

    /** @var list<list<string>> */
    private array $wpCli = [];

    /** @var list<list<string>> */
    private array $execs = [];

    /** @var list<string> */
    private array $setupFiles = [];

    private bool $retiredInstalled = false;

    private bool $directoryFails = false;

    private bool $zipFails = false;

    private bool $tokenTaken = true;

    private string $zip;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.wordpress_migrator.version' => '1.2.2']);
        $this->createTargetTables();
        $this->zip = (string) tempnam(sys_get_temp_dir(), 'wp-migrator-install-test-');
        file_put_contents($this->zip, 'zip');
        DB::table('domains')->insert([
            'user_id' => 999,
            'domain' => self::LABEL,
            'type' => 'main',
            'details' => json_encode(['document_root' => '/dest.example.test/public_html']),
        ]);
        $user = $this->alice();
        Domain::retrieved(static function (Domain $domain) use ($user): void {
            $domain->setRelation('user', $user);
        });
    }

    protected function tearDown(): void
    {
        @unlink($this->zip);
        $this->dropTargetTables();
        Mockery::close();
        parent::tearDown();
    }

    public function test_the_plugin_comes_from_the_directory_at_the_pinned_version_and_takes_the_imports_token(): void
    {
        $migration = $this->import();

        $this->step()->run($migration);

        $this->assertSame([
            ['plugin', 'is-installed', 'wordpress-migrator', '--path='.self::SITE],
            ['plugin', 'install', 'panelalpha-migrator', '--version=1.2.2', '--force', '--activate', '--path='.self::SITE],
            ['eval', MigratorDestinationConfig::storedTokenHashCode(), '--path='.self::SITE],
        ], $this->wpCli);
        $stored = $migration->fresh();
        $token = (string) $stored?->migrator_token;
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        $this->assertSame(WordpressMigration::STEP_STATUS_COMPLETED, $stored?->stepStatus(WordpressMigration::STEP_INSTALL_DESTINATION_PLUGIN));
        $this->assertCount(1, $this->setupFiles);
        $this->assertStringContainsString("'token' => '".$token."'", $this->setupFiles[0]);
        $this->assertStringContainsString("'mode' => 'destination'", $this->setupFiles[0]);
        $this->assertStringContainsString("'showButtons' => false", $this->setupFiles[0]);
        $this->assertStringContainsString('removeFileBelow', $this->journal());
        $this->assertStringContainsString(self::SETUP, $this->journal(), 'the setup file is removed after the read-back');
        $this->assertStringNotContainsString($token, implode(' ', array_merge(...$this->wpCli)), 'the token is never on a WP-CLI command line');
    }

    public function test_the_release_zip_is_installed_when_the_directory_cannot_be_reached(): void
    {
        $this->directoryFails = true;
        $migration = $this->import();

        $this->step()->run($migration);

        $this->assertSame(
            ['plugin', 'install', '/home/alice/.panelalpha/panelalpha-migrator/'.$migration->id.'.zip', '--force', '--activate', '--path='.self::SITE],
            $this->wpCli[2],
        );
        $this->assertStringContainsString('.panelalpha/panelalpha-migrator '.$migration->id.'.zip', $this->journal(), 'the staged zip is removed');
        $this->assertSame(WordpressMigration::STEP_STATUS_COMPLETED, $migration->fresh()?->stepStatus(WordpressMigration::STEP_INSTALL_DESTINATION_PLUGIN));
    }

    public function test_an_install_that_fails_both_ways_names_both_and_leaves_nothing_behind(): void
    {
        $this->directoryFails = true;
        $this->zipFails = true;
        $migration = $this->import();

        try {
            $this->step()->run($migration);
            $this->fail('a plugin WP-CLI could not install must fail the step');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('neither from the WordPress plugin directory (Error: Download failed.', $e->getMessage());
            $this->assertStringContainsString('nor from its release zip (Error: no zip', $e->getMessage());
        }

        $this->assertSame([], $this->setupFiles);
        $this->assertStringContainsString('.panelalpha/panelalpha-migrator '.$migration->id.'.zip', $this->journal());
        $this->assertNull($migration->fresh()?->migrator_token);
    }

    public function test_the_retired_plugin_is_deleted_before_the_install(): void
    {
        $this->retiredInstalled = true;

        $this->step()->run($this->import());

        $this->assertSame(['plugin', 'uninstall', 'wordpress-migrator', '--deactivate', '--path='.self::SITE], $this->wpCli[1]);
        $this->assertSame('panelalpha-migrator', $this->wpCli[2][2]);
    }

    public function test_a_token_the_plugin_did_not_take_fails_the_step_and_its_setup_file_goes(): void
    {
        $this->tokenTaken = false;
        $migration = $this->import();

        try {
            $this->step()->run($migration);
            $this->fail('a token the plugin did not take must fail the step');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('did not take this import\'s token from wp-content/panelalpha-migrator-setup.php', $e->getMessage());
        }

        $this->assertStringContainsString(self::SETUP, $this->journal());
        $this->assertNull($migration->fresh()?->migrator_token);
    }

    public function test_a_resumed_run_hands_over_the_token_the_import_already_has(): void
    {
        $migration = $this->import();
        $this->step()->run($migration);
        $first = $migration->fresh()?->migrator_token;

        $this->step()->run($migration->fresh() ?? $migration);

        $this->assertSame($first, $migration->fresh()?->migrator_token);
        $this->assertStringContainsString("'token' => '".$first."'", $this->setupFiles[1]);
    }

    public function test_the_step_is_named_for_the_status_it_records(): void
    {
        $this->assertSame(WordpressMigration::STEP_INSTALL_DESTINATION_PLUGIN, $this->step()->name());
    }

    private function step(): InstallDestinationPluginStep
    {
        $zip = new class ($this->zip) extends WordpressMigratorZip {
            public function __construct(private readonly string $path) {}

            public function installZipFor(int $migrationId, ?string $releaseUrl = null): string
            {
                return $this->path;
            }
        };

        return new InstallDestinationPluginStep($zip, new AccountFileCopy($this->system()));
    }

    private function import(): WordpressMigration
    {
        return WordpressMigration::start(
            sourceUrl: 'https://wp.com/blog',
            username: 'admin',
            password: 'secret',
            target: MigrationTarget::newProject(self::LABEL, null),
        )->fresh() ?? throw new \RuntimeException('the import was not stored');
    }

    private function journal(): string
    {
        return implode("\n", array_map(static fn (array $argv): string => implode(' ', $argv), $this->execs));
    }

    private function system(): System
    {
        $test = $this;

        return new class ($test) extends System {
            public function __construct(private readonly InstallDestinationPluginInstallTest $test) {}

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->test->recordExec((array) $cmd);

                return '';
            }
        };
    }

    /** @param  list<string>  $argv */
    public function recordExec(array $argv): void
    {
        $this->execs[] = $argv;
        if (($argv[2] ?? '') === 'exec "${@:2}" < "$1"' && str_contains(implode(' ', $argv), MigratorDestinationConfig::SETUP_FILE)) {
            $this->setupFiles[] = (string) file_get_contents($argv[4]);
        }
    }

    /**
     * @param  list<string>  $args
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    private function runWpCli(array $args): array
    {
        $this->wpCli[] = $args;
        $failed = ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: no zip'];

        return match (true) {
            $args[1] === 'is-installed' => ['exit_code' => $this->retiredInstalled ? 0 : 1, 'stdout' => '', 'stderr' => ''],
            $args[0] === 'eval' => ['exit_code' => 0, 'stdout' => $this->storedTokenHash()."\n", 'stderr' => ''],
            $args[1] === 'install' && $args[2] === 'panelalpha-migrator' && $this->directoryFails => ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: Download failed.'],
            $args[1] === 'install' && $args[2] !== 'panelalpha-migrator' && $this->zipFails => $failed,
            default => ['exit_code' => 0, 'stdout' => 'ok', 'stderr' => ''],
        };
    }

    private function storedTokenHash(): string
    {
        $setup = (string) end($this->setupFiles);
        if (! $this->tokenTaken || preg_match("/'token' => '([0-9a-f]{64})'/", $setup, $match) !== 1) {
            return hash('sha256', '');
        }

        return hash('sha256', $match[1]);
    }

    private function alice(): User
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'alice';
        $user->setDetails(['template' => 'default', 'UID' => 1001, 'GID' => 1001]);
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn('/home/alice');
        $project->shouldReceive('resolvePath')
            ->andReturnUsing(fn (string $path): string => (new FileManager($project))->resolvePath($path));
        $project->shouldReceive('runWpCli')->andReturnUsing(fn (array $args): array => $this->runWpCli($args));
        $user->shouldReceive('project')->andReturn($project);

        return $user;
    }
}
