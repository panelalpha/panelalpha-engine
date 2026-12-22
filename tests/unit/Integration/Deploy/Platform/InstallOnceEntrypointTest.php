<?php

namespace Tests\Integration\Deploy\Platform;

use App\Lib\Deploy\Platform\PlatformManifest;
use App\Lib\Deploy\Platform\PlatformStage;
use App\Lib\Deploy\Platform\StageScript;
use PHPUnit\Framework\TestCase;

/** The generated entrypoint, booted: a container keeps the environment of its first deploy, and installs only once. */
class InstallOnceEntrypointTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/pa-install-once-'.bin2hex(random_bytes(4));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_a_restart_after_the_install_upgrades(): void
    {
        $this->assertSame(0, $this->boot(PlatformStage::INSTALL));
        $this->assertSame(0, $this->boot(PlatformStage::INSTALL));
        $this->assertSame(0, $this->boot(PlatformStage::INSTALL));

        $this->assertSame(['install', 'serve', 'upgrade', 'serve', 'upgrade', 'serve'], $this->ran());
    }

    public function test_an_install_that_failed_runs_again(): void
    {
        touch($this->root.'/install-fails');
        $this->assertNotSame(0, $this->boot(PlatformStage::INSTALL));
        unlink($this->root.'/install-fails');
        $this->assertSame(0, $this->boot(PlatformStage::INSTALL));

        $this->assertSame(['install', 'install', 'serve'], $this->ran());
    }

    public function test_an_upgrade_leaves_no_marker(): void
    {
        $this->assertSame(0, $this->boot(PlatformStage::UPGRADE));

        $this->assertSame(['upgrade', 'serve'], $this->ran());
        $this->assertFileDoesNotExist($this->root.'/installed');
    }

    private function boot(string $phase): int
    {
        $log = $this->root.'/ran';
        $script = StageScript::render(PlatformManifest::fromArray([
            'id' => 'demo',
            'label' => 'Demo',
            'priority' => 1,
            'runtime' => 'command',
            'port' => 8000,
            'detect' => ['file' => 'demo.json'],
            'commands' => [
                ['id' => 'seed', 'stage' => 'install', 'run' => "echo install >> {$log}; test ! -e {$this->root}/install-fails"],
                ['id' => 'migrate', 'stage' => 'upgrade', 'run' => "echo upgrade >> {$log}"],
                ['id' => 'serve', 'stage' => 'start', 'serve' => true, 'run' => "sh -c 'echo serve >> {$log}'"],
            ],
        ]));
        file_put_contents($this->root.'/entrypoint.sh', str_replace(StageScript::INSTALLED_MARKER, $this->root.'/installed', $script));
        exec(PlatformStage::PHASE_ENV.'='.$phase.' sh '.escapeshellarg($this->root.'/entrypoint.sh').' 2>&1', $output, $exit);

        return $exit;
    }

    /** @return list<string> */
    private function ran(): array
    {
        return array_values((array) file($this->root.'/ran', FILE_IGNORE_NEW_LINES));
    }
}
