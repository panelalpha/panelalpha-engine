<?php

namespace Tests\Unit\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\Serve\BuildOutput;
use Symfony\Component\Process\Process;

/** A checkout in a temporary directory, its files dated before or after the build started. */
trait BuiltTree
{
    private const STARTED = 1_800_000_000;

    private const BEFORE = self::STARTED - 60;

    private const DURING = self::STARTED + 30;

    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pa-serve-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    private function put(string $relative, string $contents = 'x', int $mtime = self::BEFORE): void
    {
        $path = $this->dir.'/'.$relative;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
        touch($path, $mtime);
    }

    private function built(string $relative, string $contents = 'x'): void
    {
        $this->put($relative, $contents, self::DURING);
    }

    /**
     * @param  array<string, mixed>  $decision
     * @param  list<string>  $nitroOutputs
     */
    private function buildOf(array $decision, string $appRoot = '', array $nitroOutputs = []): BuildOutput
    {
        return new BuildOutput($this->dir, $appRoot, self::STARTED, $decision, static fn (): array => $nitroOutputs);
    }
}
