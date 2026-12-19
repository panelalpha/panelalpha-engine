<?php

namespace Tests\Integration\Deploy\Compose;

use App\Lib\Deploy\Compose\LinkedSource;
use App\Lib\Deploy\Compose\ServiceHardener;
use PHPUnit\Framework\TestCase;

/**
 * The account owns ~/.panelalpha and can make links in it, so `../.panelalpha/sock` with
 * `sock -> /var/run/docker.sock` is the inner daemon's socket however trusted the directory is.
 */
class LinkedSourceInPanelalphaTest extends TestCase
{
    private string $root;

    private string $home;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/linked-panelalpha-' . bin2hex(random_bytes(4));
        $this->home = $this->root . '/acct';
        mkdir($this->home . '/project', 0755, true);
        mkdir($this->home . '/.panelalpha/data', 0755, true);
        symlink('/var/run/docker.sock', $this->home . '/.panelalpha/sock');
    }

    protected function tearDown(): void
    {
        LinkedSource::checkLinksAsRootWith(null);
        @chmod($this->home . '/.panelalpha', 0755);
        exec('rm -rf ' . escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_a_bind_through_a_link_in_panelalpha_is_removed(): void
    {
        $service = ServiceHardener::withoutEscapes([
            'image' => 'nginx:alpine',
            'volumes' => [
                '../.panelalpha/sock:/h44sock',
                '/home/acct/.panelalpha/sock:/abs',
                ['type' => 'bind', 'source' => '../.panelalpha/sock', 'target' => '/long'],
                '../.panelalpha/data:/data',
            ],
        ], accountUser: 'acct', projectDir: $this->home . '/project');

        $this->assertSame(['../.panelalpha/data:/data'], $service['volumes']);
    }

    public function test_a_secret_config_or_env_file_through_a_link_in_panelalpha_is_removed(): void
    {
        $compose = [
            'services' => ['app' => ['image' => 'busybox', 'secrets' => ['a', 'b'], 'configs' => ['c']]],
            'secrets' => [
                'a' => ['file' => '../.panelalpha/sock'],
                'b' => ['file' => '../.panelalpha/data/pw.txt'],
            ],
            'configs' => ['c' => ['file' => '/home/acct/.panelalpha/sock']],
        ];

        [$clean, $removed] = ServiceHardener::withoutUnsafeFileSources($compose, accountUser: 'acct', projectDir: $this->home . '/project');

        $this->assertSame(['b' => ['file' => '../.panelalpha/data/pw.txt']], $clean['secrets']);
        $this->assertSame([], $clean['configs']);
        $this->assertSame(['secret a: file ../.panelalpha/sock', 'config c: file /home/acct/.panelalpha/sock'], $removed);
        $this->assertSame(
            ['../.panelalpha/sock'],
            ServiceHardener::forbiddenEnvFiles(['env_file' => ['../.panelalpha/sock', '../.panelalpha/data/app.env']], accountUser: 'acct', projectDir: $this->home . '/project')
        );
    }

    /**
     * Core cannot search the real 0700 ~/.panelalpha, so root says what is a link there.
     * 0000, not 0700: this process owns the directory, so 0700 would still let it search.
     */
    public function test_a_link_core_cannot_see_in_panelalpha_is_asked_of_root(): void
    {
        $this->hidePanelalphaFromCore();
        $asked = [];
        LinkedSource::checkLinksAsRootWith(static function (string $path) use (&$asked): bool {
            $asked[] = $path;

            return str_ends_with($path, '/.panelalpha/sock');
        });

        $service = ServiceHardener::withoutEscapes([
            'image' => 'nginx:alpine',
            'volumes' => ['../.panelalpha/sock:/s', '../.panelalpha/data/x:/d', '../.panelalpha:/state'],
        ], accountUser: 'acct', projectDir: $this->home . '/project');

        $this->assertSame(['../.panelalpha/data/x:/d', '../.panelalpha:/state'], $service['volumes']);
        $this->assertContains($this->home . '/.panelalpha/sock', $asked);
    }

    public function test_a_bind_in_panelalpha_is_removed_when_root_cannot_tell_whether_it_is_a_link(): void
    {
        $this->hidePanelalphaFromCore();
        LinkedSource::checkLinksAsRootWith(static fn (string $path): ?bool => null);

        $service = ServiceHardener::withoutEscapes([
            'image' => 'nginx:alpine',
            'volumes' => ['../.panelalpha/sock:/s', '../.panelalpha/data/x:/d', './data:/data'],
        ], accountUser: 'acct', projectDir: $this->home . '/project');

        $this->assertSame(['./data:/data'], $service['volumes']);
    }

    private function hidePanelalphaFromCore(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root searches every directory');
        }
        chmod($this->home . '/.panelalpha', 0000);
    }
}
