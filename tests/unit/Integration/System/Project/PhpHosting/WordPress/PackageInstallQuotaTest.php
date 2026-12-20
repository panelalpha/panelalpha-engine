<?php

namespace Tests\Integration\System\Project\PhpHosting\WordPress;

use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\FileManager;
use App\System\Project\PhpHosting\WordPress\ExtensionPackage;
use App\System\Project\PhpHosting\WordPress\Migration\AccountFileCopy;
use App\System\Project\PhpHosting\WordPress\PackageHandover;
use App\System\Project\PhpHosting\WordPress\PackageInstall;
use App\System\Project\PhpHosting\WordPress\QuotaExceeded;
use App\System\Project\PhpHosting\WordPress\WpCli;
use Mockery;
use Tests\TestCase;
use ZipArchive;

/**
 * The account's copy of a plugin or theme ZIP that the disk limit stops answered `cat: write error: Disk quota
 * exceeded`, reported as an invalid plugin; it names the limit, and WP-CLI never runs.
 */
class PackageInstallQuotaTest extends TestCase
{
    private string $zip;

    /** @var list<list<string>> */
    private array $wpCli = [];

    private string $placeError = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->zip = sys_get_temp_dir().'/pa-package-quota-test-'.bin2hex(random_bytes(6)).'.zip';
        $archive = new ZipArchive;
        $archive->open($this->zip, ZipArchive::CREATE);
        $archive->addFromString('my-plugin/my-plugin.php', "<?php\n/*\nPlugin Name: My Plugin\nVersion: 1.1\n*/");
        $archive->close();
    }

    protected function tearDown(): void
    {
        @unlink($this->zip);
        Mockery::close();
        parent::tearDown();
    }

    public function test_a_copy_the_disk_limit_stops_is_answered_as_the_limit(): void
    {
        $this->placeError = 'cat: write error: Disk quota exceeded';

        try {
            $this->install()->installZip(ExtensionPackage::PLUGIN, $this->zip, 'file', false);
            $this->fail('a copy the limit stopped must fail');
        } catch (QuotaExceeded $e) {
            $this->assertSame(QuotaExceeded::MESSAGE, $e->getMessage());
        }

        $this->assertNotContains('install', array_map(static fn (array $args): string => $args[1], $this->wpCli));
    }

    public function test_a_copy_that_fails_otherwise_keeps_its_own_error(): void
    {
        $this->placeError = "Refusing to use '/home/alice/.panelalpha': '.panelalpha' is a symlink.";

        $this->expectExceptionMessage("'.panelalpha' is a symlink");

        $this->install()->installZip(ExtensionPackage::PLUGIN, $this->zip, 'file', false);
    }

    private function install(): PackageInstall
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'alice';
        $user->setDetails(['template' => 'default', 'UID' => 1001, 'GID' => 1001]);
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn('/home/alice');
        $project->shouldReceive('resolvePath')
            ->andReturnUsing(fn (string $path): string => (new FileManager($project))->resolvePath($path));
        $project->shouldReceive('runWpCli')->andReturnUsing(function (array $args): array {
            $this->wpCli[] = $args;

            return ['exit_code' => $args[1] === 'is-installed' ? 1 : 0, 'stdout' => '', 'stderr' => ''];
        });
        $user->shouldReceive('project')->andReturn($project);

        $system = new class($this->placeError) extends System
        {
            public function __construct(private readonly string $placeError) {}

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                if (str_contains(implode(' ', (array) $cmd), 'placeFile')) {
                    throw new \RuntimeException($this->placeError);
                }

                return '';
            }
        };

        return new PackageInstall(
            $user,
            WpCli::for($user, '/home/alice/example.test/public_html'),
            new PackageHandover($user, false, new AccountFileCopy($system)),
        );
    }
}
