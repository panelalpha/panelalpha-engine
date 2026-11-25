<?php

namespace Tests\Integration\System\Privileged;

use App\Lib\Project\ArchiveDrop;
use App\Models\Domain as DomainModel;
use App\Models\User;
use App\System;
use App\System\Filesystem;
use App\System\ProcessRunner;
use App\System\Project;
use App\System\Project\Domain;
use App\System\Project\FileManager;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeProcess;

/**
 * Content staged in the exchange directory for root (or the account) to copy into place: a write that did not land
 * stops there, removes its file and copies nothing, whatever error handler is installed.
 */
class StagedRootWritesTest extends TestCase
{
    private string $dir;

    private string|false $before;

    private int $umask;

    /** @var list<array<int, string>|string> */
    private array $ran = [];

    protected function setUp(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root writes a 0400 file, so the write never fails');
        }
        $this->before = getenv('PA_EXCHANGE_DIR');
        $this->dir = sys_get_temp_dir().'/pa-staged-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0711);
        putenv('PA_EXCHANGE_DIR='.$this->dir);
        $this->umask = umask(0277);
    }

    protected function tearDown(): void
    {
        if (! isset($this->dir)) {
            return;
        }
        umask($this->umask);
        putenv($this->before === false ? 'PA_EXCHANGE_DIR' : 'PA_EXCHANGE_DIR='.$this->before);
        array_map(static fn (string $file): bool => @chmod($file, 0600) && @unlink($file), glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
    }

    public function test_a_file_write_that_did_not_land_copies_nothing(): void
    {
        $said = $this->assertRefusedWithNothingRun(fn () => (new Filesystem($this->runner()))->filePutContents('/etc/x', 'contents'));

        $this->assertSame('Could not write a file in '.$this->dir.'.', $said);
    }

    public function test_a_rewrite_that_did_not_land_copies_nothing(): void
    {
        $said = $this->assertRefusedWithNothingRun(fn () => (new Filesystem($this->runner()))->overwriteFileUnlessSymlink('/etc/x', 'contents'));

        $this->assertSame('Could not write a file in '.$this->dir.'.', $said);
    }

    public function test_a_certificate_file_that_did_not_land_is_not_installed(): void
    {
        $project = $this->createStub(Project::class);
        $project->method('system')->willReturn($this->system());
        $domain = new Domain($project, $this->createStub(DomainModel::class));
        $install = new \ReflectionMethod($domain, 'installCertFile');

        $said = $this->assertRefusedWithNothingRun(fn () => $install->invoke($domain, "-----BEGIN CERTIFICATE-----\n", '/etc/ssl/x.crt'));

        $this->assertSame('Could not write a file in '.$this->dir.'.', $said);
    }

    public function test_a_file_manager_write_that_did_not_land_is_not_copied_as_the_account(): void
    {
        $project = $this->createStub(Project::class);
        $project->method('system')->willReturn($this->system());
        $project->method('homeDirPath')->willReturn('/home/acme');

        $said = $this->assertRefusedWithNothingRun(fn () => (new FileManager($project))->putContents('notes.txt', 'contents'));

        $this->assertSame('Could not write a file in '.$this->dir.'.', $said);
    }

    public function test_an_archive_that_could_not_be_staged_is_not_uploaded(): void
    {
        $archive = (string) tempnam(sys_get_temp_dir(), 'pa-archive-src-');
        chmod($archive, 0600);
        file_put_contents($archive, 'PK');
        try {
            $said = $this->assertRefusedWithNothingRun(fn () => (new ArchiveDrop)->put($this->createStub(User::class), $archive, 'site.zip'));
            $this->assertSame('Cannot stage the archive', $said);
        } finally {
            @unlink($archive);
        }
    }

    /** @return string what the refusal said */
    private function assertRefusedWithNothingRun(\Closure $write): string
    {
        try {
            $write();
        } catch (\RuntimeException $e) {
            $this->assertSame([], $this->ran);
            $this->assertSame([], glob($this->dir.'/*'));

            return $e->getMessage();
        }
        $this->fail('a write that did not land was handed on');
    }

    private function runner(): ProcessRunner
    {
        $runner = $this->createStub(ProcessRunner::class);
        $runner->method('exec')->willReturnCallback(function (string|array $cmd): string {
            $this->ran[] = $cmd;

            return '';
        });
        $runner->method('runProcess')->willReturn(FakeProcess::failed());

        return $runner;
    }

    private function system(): System
    {
        $system = $this->createStub(System::class);
        $system->method('exec')->willReturnCallback(function (string|array $cmd): string {
            $this->ran[] = $cmd;

            return '';
        });
        $system->method('filesystem')->willReturn(new Filesystem($this->runner()));

        return $system;
    }
}
