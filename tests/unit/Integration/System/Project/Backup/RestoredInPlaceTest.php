<?php

namespace Tests\Integration\System\Project\Backup;

use App\Lib\Backup\Stored\StoredProject;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Backup\RestoredInPlace;
use App\System\Project\Dind\CopiedFrom;
use Tests\Support\InMemoryDatabase;
use Tests\Support\StoredManifestFixture;
use Tests\TestCase;

/**
 * After a restore in place the files name the project as it was backed up. They are compared with the project as it is
 * now, read from the backup's manifest, and the login the project holds is written again.
 */
class RestoredInPlaceTest extends TestCase
{
    use InMemoryDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->dir = sys_get_temp_dir().'/pa-restored-in-place-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    public function test_the_files_are_repointed_from_the_project_as_the_manifest_describes_it(): void
    {
        $project = $this->project();

        (new RestoredInPlace($project))->agreeWithRecord($this->manifest(StoredManifestFixture::backup()));

        $this->assertSame(['repointRunFile', 'repointAppFiles', 'deliverStoredAppCredentials'], $project->steps);
        $this->assertInstanceOf(StoredProject::class, $project->from);
        $this->assertSame('db-pass', $project->from->appDatabase()['password'] ?? null, 'the password the files were backed up with');
        $this->assertSame('https://shop.example.test', $project->from->publicUrl());
        $this->assertSame(1201, $project->from->uid());
    }

    public function test_a_backup_without_a_manifest_only_gets_the_login_written_again(): void
    {
        $project = $this->project();

        (new RestoredInPlace($project))->agreeWithRecord(null);

        $this->assertSame(['deliverStoredAppCredentials'], $project->steps);
    }

    public function test_a_manifest_that_cannot_be_read_does_not_fail_the_restore(): void
    {
        $project = $this->project();
        file_put_contents($this->dir.'/manifest.json', '{"schema_version": 1}');

        (new RestoredInPlace($project))->agreeWithRecord($this->dir.'/manifest.json');

        $this->assertSame(['deliverStoredAppCredentials'], $project->steps);
    }

    public function test_a_step_that_fails_fails_the_restore(): void
    {
        $project = $this->project();
        $project->failRepoint = true;

        $this->expectExceptionMessage('it is a symlink');

        (new RestoredInPlace($project))->agreeWithRecord($this->manifest(StoredManifestFixture::backup()));
    }

    /** @param array<string, mixed> $document */
    private function manifest(array $document): string
    {
        $path = $this->dir.'/manifest.json';
        file_put_contents($path, StoredManifestFixture::json($document));

        return $path;
    }

    private function project(): RepointRecordingProject
    {
        return new RepointRecordingProject(new class extends System
        {
            public function __construct() {}
        }, $this->makeUser('shop', ['template' => 'dind', 'mysql_prefix' => 'shop_', 'UID' => 1201, 'GID' => 1201]));
    }
}

final class RepointRecordingProject extends Project
{
    /** @var list<string> */
    public array $steps = [];

    public ?CopiedFrom $from = null;

    public bool $failRepoint = false;

    public function __construct(System $system, User $model)
    {
        parent::__construct($system, $model);
    }

    public function repointRunFileCopiedFrom(CopiedFrom $source, ?string $path = null): void
    {
        if ($this->failRepoint) {
            throw new \RuntimeException("Refusing to rewrite 'docker-compose.panelalpha.yml': it is a symlink.");
        }
        $this->steps[] = 'repointRunFile';
        $this->from = $source;
    }

    public function repointAppFilesCopiedFrom(CopiedFrom $source): void
    {
        $this->steps[] = 'repointAppFiles';
    }

    public function deliverStoredAppCredentials(): void
    {
        $this->steps[] = 'deliverStoredAppCredentials';
    }
}
