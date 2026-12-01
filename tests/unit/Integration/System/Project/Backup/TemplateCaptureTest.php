<?php

namespace Tests\Integration\System\Project\Backup;

use App\Lib\Backup\Template\TemplateLocation;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\User;
use App\Support\JobDeadline;
use App\System;
use App\System\Filesystem;
use App\System\Project;
use App\System\Project\Backup\AppStack;
use App\System\Project\Backup\Manifest\BackupManifest;
use App\System\Project\Backup\Manifest\ManifestSection;
use App\System\Project\Backup\ProjectContent;
use App\System\Project\Backup\TemplateCapture;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** A template's capture against a store held in memory: what goes up, in which order, and what a failed run removes. */
class TemplateCaptureTest extends TestCase
{
    use InMemoryDatabase;

    private const string FOLDER = 'engines/templates/starter/';

    private BackupContainer $container;

    private ?BackupDouble $content = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        $this->bootInMemoryDatabase();
        $this->container = BackupContainer::query()->create(['name' => 'shared', 'driver' => 'local', 'location' => '/srv/backups', 'credentials' => ['prefix' => 'engines']]);
    }

    public function test_a_container_project_goes_up_item_by_item_with_the_manifest_last(): void
    {
        $storage = new FakeStorage;

        $sizeBytes = $this->capture($this->makeUser('alice', ['template' => 'dind']))->run($storage);

        $this->assertSame([
            self::FOLDER.'files.tar.gz',
            self::FOLDER.'panelalpha.tar.gz',
            self::FOLDER.'volume-dbdata.tar.gz',
            self::FOLDER.'database-alice_app.sql.gz',
            self::FOLDER.'manifest.json',
        ], $storage->putKeys);
        $this->assertSame(array_sum(array_map(strlen(...), $storage->objects)), $sizeBytes);
        $this->assertSame(0, BackupRecord::query()->count(), 'no backup row records a template');
        $this->assertSame(['composeStop', 'tarProject', 'tarAccountConfig', 'tarVolume', 'dumpDatabase', 'composeStart'], $this->content?->calls);
        $this->assertFalse(DeployLogger::isLockedFor('alice'), 'the deploy lock is released');
    }

    public function test_the_manifest_lists_every_item_it_followed_with_its_size_and_checksum(): void
    {
        $storage = new FakeStorage;

        $this->capture($this->makeUser('alice', ['template' => 'dind']))->run($storage);

        $manifest = json_decode($storage->objects[self::FOLDER.'manifest.json'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('template', $manifest['backup']['kind']);
        $this->assertNull($manifest['backup']['id']);
        $this->assertSame(['files.tar.gz', 'panelalpha.tar.gz', 'volume-dbdata.tar.gz', 'database-alice_app.sql.gz'], array_column($manifest['items'], 'file'));
        foreach ($manifest['items'] as $item) {
            $stored = $storage->objects[self::FOLDER.$item['file']];
            $this->assertSame(strlen($stored), $item['size_bytes']);
            $this->assertSame(hash('sha256', $stored), $item['sha256']);
        }
        $this->assertSame('proj_dbdata', $manifest['items'][2]['docker_name']);
    }

    public function test_a_php_hosting_project_goes_up_as_its_home_and_databases_without_a_stop(): void
    {
        $storage = new FakeStorage;

        $this->capture($this->makeUser('alice'))->run($storage);

        $this->assertSame([
            self::FOLDER.'home.tar.gz',
            self::FOLDER.'database-alice_app.sql.gz',
            self::FOLDER.'manifest.json',
        ], $storage->putKeys);
        $this->assertSame(['tarHome', 'dumpDatabase'], $this->content?->calls);
    }

    public function test_a_failed_upload_removes_the_keys_it_stored_and_the_emptied_folder(): void
    {
        $storage = new FakeStorage(failPutOn: 3);

        try {
            $this->capture($this->makeUser('alice', ['template' => 'dind']))->run($storage);
            $this->fail('The capture did not fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('upload failed', $e->getMessage());
        }

        $this->assertSame([self::FOLDER.'files.tar.gz', self::FOLDER.'panelalpha.tar.gz'], $storage->putKeys);
        $this->assertSame([], $storage->objects);
        $this->assertSame([self::FOLDER], $storage->deletePrefixCalls);
        $this->assertContains('composeStart', $this->content->calls ?? []);
        $this->assertFalse(DeployLogger::isLockedFor('alice'), 'the deploy lock is released');
    }

    public function test_a_failed_upload_leaves_what_another_writer_stored_under_the_name(): void
    {
        $storage = new FakeStorage(failPutOn: 3);
        $storage->objects[self::FOLDER.'volume-other.tar.gz'] = 'another engine';
        $storage->objects['engines/templates/starter-2/manifest.json'] = '{}';

        try {
            $this->capture($this->makeUser('alice', ['template' => 'dind']))->run($storage);
            $this->fail('The capture did not fail.');
        } catch (\RuntimeException) {
        }

        $this->assertSame(
            [self::FOLDER.'volume-other.tar.gz' => 'another engine', 'engines/templates/starter-2/manifest.json' => '{}'],
            $storage->objects,
        );
        $this->assertSame([], $storage->deletePrefixCalls, 'a folder that still holds something is not removed');
    }

    public function test_a_manifest_that_could_not_describe_the_project_is_not_uploaded_and_the_items_go(): void
    {
        $storage = new FakeStorage;
        $unreadable = new class implements ManifestSection
        {
            public function name(): string
            {
                return 'mysql';
            }

            public function describe(Project $project): array
            {
                throw new \RuntimeException('MySQL did not answer');
            }
        };

        try {
            $this->capture($this->makeUser('alice', ['template' => 'dind']), [$unreadable])->run($storage);
            $this->fail('The capture did not fail.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('mysql: MySQL did not answer', $e->getMessage());
        }

        $this->assertNotContains(self::FOLDER.'manifest.json', $storage->putKeys);
        $this->assertCount(4, $storage->putKeys);
        $this->assertSame([], $storage->objects);
    }

    /** @param  list<ManifestSection>  $sections */
    private function capture(User $user, array $sections = []): TemplateCapture
    {
        $project = new Project($this->systemWithFreeSpace(), $user);
        $record = new BackupRecord;
        $record->user_id = $user->id;
        $this->content = new BackupDouble($project, $record);

        return new class($project, new TemplateLocation($this->container, 'starter'), $this->content, $sections) extends TemplateCapture
        {
            /** @param  list<ManifestSection>  $sections */
            public function __construct(
                private readonly Project $captured,
                TemplateLocation $location,
                private readonly BackupDouble $double,
                private readonly array $sections,
            ) {
                parent::__construct($captured, $location, JobDeadline::startingNow());
            }

            protected function content(): ProjectContent
            {
                return $this->double->content();
            }

            protected function stack(): AppStack
            {
                return $this->double->stack();
            }

            protected function manifest(BackupRecord $record, array $items): BackupManifest
            {
                return new BackupManifest($this->captured, $record, $this->sections, $items);
            }
        };
    }

    private function systemWithFreeSpace(): System
    {
        return new class extends System
        {
            public function __construct() {}

            public function filesystem(): Filesystem
            {
                return new class($this) extends Filesystem
                {
                    public function assertFreeSpace(int $bytes): void {}
                };
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return '';
            }
        };
    }
}
