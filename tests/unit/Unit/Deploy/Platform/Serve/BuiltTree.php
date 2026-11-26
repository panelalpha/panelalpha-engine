<?php

namespace Tests\Unit\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\Serve\BuildOutput;
use App\Lib\Deploy\Platform\Serve\TreeListing;
use Symfony\Component\Process\Process;

/** A checkout in a temporary directory: files that were there before the build, and files the build wrote. */
trait BuiltTree
{
    private const BEFORE = 1_800_000_000;

    private const DURING = self::BEFORE + 90;

    private string $dir = '';

    /** @var array<string, array{int, int}> */
    private array $before = [];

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

    private function put(string $relative, string $contents = 'x'): void
    {
        $this->write($relative, $contents, self::BEFORE);
        $this->before[$relative] = [strlen($contents), self::BEFORE];
    }

    private function built(string $relative, string $contents = 'x'): void
    {
        $this->write($relative, $contents, self::DURING);
    }

    /** A file the build added with an old time, as a copy that keeps times does. */
    private function copiedIn(string $relative, string $contents = 'x'): void
    {
        $this->write($relative, $contents, self::BEFORE);
    }

    private function write(string $relative, string $contents, int $mtime): void
    {
        $path = $this->dir.'/'.$relative;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
        touch($path, $mtime);
    }

    /**
     * @param  array<string, mixed>  $decision
     * @param  list<string>  $nitroOutputs
     */
    private function buildOf(array $decision, string $appRoot = '', array $nitroOutputs = []): BuildOutput
    {
        $prefix = $appRoot === '' ? '' : trim($appRoot, '/').'/';
        $before = [];
        foreach ($this->before as $relative => $stamp) {
            if ($prefix === '' || str_starts_with($relative, $prefix)) {
                $before[substr($relative, strlen($prefix))] = $stamp;
            }
        }

        return new BuildOutput($this->dir, $appRoot, TreeListing::ofFiles($before), $decision, static fn (): array => $nitroOutputs);
    }
}
