<?php

namespace Tests\Integration\Backup;

use App\Http\Middleware\Authenticate;
use App\Jobs\RestoreBackup;
use App\Jobs\RestoreBackupInto;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use App\Models\BackupSchedule;
use App\Models\User;
use App\System;
use App\System\Services\Mysql;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/**
 * A restore, a restore into a new project and a backup schedule take only the fields they have. Another one, a typo
 * of a real one among them, is a 422 that names it before anything is queued or stored.
 */
class BackupBodyUnknownFieldHttpTest extends TestCase
{
    use InMemoryDatabase;

    private string $storageRoot;

    /** @var list<string> */
    private array $createdTemplateDirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->storageRoot = sys_get_temp_dir().'/pa-backup-fields-'.bin2hex(random_bytes(4));
        $this->bootInMemoryDatabase();
        $this->provideTemplate('default');
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
        $this->app->instance(System::class, new class(new RecordingMysql) extends System
        {
            public function __construct(private readonly Mysql $recorded) {}

            public function mysql(): Mysql
            {
                return $this->recorded;
            }
        });
        mkdir($this->storageRoot, 0777, true);
    }

    protected function tearDown(): void
    {
        LocalRoot::answerByBroker();
        exec('rm -rf '.escapeshellarg($this->storageRoot));
        foreach ($this->createdTemplateDirs as $dir) {
            @rmdir($dir);
            @rmdir(dirname($dir));
            @rmdir(dirname($dir, 2));
        }
        parent::tearDown();
    }

    public function test_a_restore_with_a_field_it_does_not_have_restores_nothing(): void
    {
        $user = $this->classicUser();
        $backup = $this->completedBackup($user);

        $files = $this->postJson($this->restoreUri($user, $backup), ['confirm' => true, 'files' => false]);
        $typo = $this->postJson($this->restoreUri($user, $backup), ['confirm' => true, 'only' => ['files' => true], 'delete_existing_file' => false]);

        $this->assertUnknown($files, 'files');
        $this->assertUnknown($typo, 'delete_existing_file');
        Queue::assertNotPushed(RestoreBackup::class);
        $this->assertNull($backup->fresh()?->restore_details);
    }

    public function test_a_restore_with_its_own_fields_is_still_accepted(): void
    {
        $user = $this->classicUser();
        $backup = $this->completedBackup($user);

        $response = $this->postJson($this->restoreUri($user, $backup), [
            'confirm' => true,
            'only' => ['files' => true],
            'delete_existing_files' => false,
        ]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        Queue::assertPushed(RestoreBackup::class);
    }

    public function test_a_restore_into_a_new_project_with_a_field_it_does_not_have_creates_nothing(): void
    {
        $user = $this->classicUser();
        $backup = $this->completedBackup($user);

        $response = $this->postJson($this->restoreIntoUri($user, $backup), ['new_username' => 'copyproj', 'disk' => 100]);

        $this->assertUnknown($response, 'disk');
        $this->assertNull(User::findByUsername('copyproj'));
        Queue::assertNotPushed(RestoreBackupInto::class);
    }

    public function test_a_restore_into_a_new_project_takes_its_limits_typed_or_flat(): void
    {
        $user = $this->classicUser();
        $backup = $this->completedBackup($user);

        $typed = $this->postJson($this->restoreIntoUri($user, $backup), [
            'new_username' => 'copyone',
            'domain' => 'copyone.test',
            'email' => 'ops@example.test',
            'limits' => ['disk' => 100],
            'settings' => ['php_fpm_pool_settings' => 'pm.max_children = 4'],
        ]);
        $flat = $this->postJson($this->restoreIntoUri($user, $backup), [
            'new_username' => 'copytwo',
            'domain' => 'copytwo.test',
            'disk_space_limit' => 100,
        ]);

        $this->assertSame(202, $typed->getStatusCode(), (string) $typed->getContent());
        $this->assertSame(100, User::findByUsername('copyone')?->getDetails()['disk_space_limit'] ?? null);
        $this->assertSame(202, $flat->getStatusCode(), (string) $flat->getContent());
        $this->assertSame(100, User::findByUsername('copytwo')?->getDetails()['disk_space_limit'] ?? null);
    }

    public function test_a_schedule_with_a_field_it_does_not_have_is_not_stored(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();

        $response = $this->putJson("/api/projects/{$user->username}/backup-schedule", [
            'container' => (string) $container->id,
            'cron' => '0 3 * * *',
            'keep_last_days' => 3,
        ]);

        $this->assertUnknown($response, 'keep_last_days');
        $this->assertSame(0, BackupSchedule::query()->where('user_id', $user->id)->count());
    }

    public function test_a_schedule_with_every_field_it_has_is_still_stored(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();

        $response = $this->putJson("/api/projects/{$user->username}/backup-schedule", [
            'container' => (string) $container->id,
            'cron' => '0 3 * * *',
            'keep_last' => 3,
            'files' => true,
            'databases' => false,
            'enabled' => true,
        ]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('data.keep_last', 3);
    }

    private function assertUnknown(TestResponse $response, string $field): void
    {
        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame([[$field, 'unknown_field']], array_map(
            static fn (array $problem): array => [$problem['field'], $problem['code']],
            $response->json('problems') ?? [],
        ));
    }

    private function restoreUri(User $user, BackupRecord $backup): string
    {
        return "/api/projects/{$user->username}/backups/{$backup->id}/restore";
    }

    private function restoreIntoUri(User $user, BackupRecord $backup): string
    {
        return "/api/projects/{$user->username}/backups/{$backup->id}/restore-into";
    }

    /** A create refuses a template that is not installed. */
    private function provideTemplate(string $template): void
    {
        $dir = (new System)->projectFilesTemplateDirPath($template);
        if (is_dir($dir)) {
            return;
        }
        if (! @mkdir($dir, 0777, true)) {
            $this->markTestSkipped("The {$template} project template is not installed in this environment.");
        }
        $this->createdTemplateDirs[] = $dir;
    }

    private function classicUser(): User
    {
        return $this->makeUser('c'.bin2hex(random_bytes(4)), ['template' => 'default', 'mysql_prefix' => 'c']);
    }

    private function localContainer(): BackupContainer
    {
        $container = new BackupContainer();
        $container->name = 'store-'.bin2hex(random_bytes(4));
        $container->driver = 'local';
        $container->location = $this->storageRoot;
        $container->credentials = null;
        $container->save();

        return $container;
    }

    private function completedBackup(User $user): BackupRecord
    {
        $backup = BackupRecord::prepare($user, $this->localContainer(), 'api');
        $backup->setBackupStatus('completed');
        $backup->save();

        $key = $user->username.'/'.$backup->id.'/home.tar.gz';
        $path = $this->storageRoot.'/'.$key;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, 'stub-home');

        $item = new BackupItem();
        $item->backup_id = $backup->id;
        $item->remote_path = $key;
        $item->size_bytes = strlen('stub-home');
        $item->details = ['type' => 'files', 'name' => 'home', 'scope' => 'home', 'sha256' => hash('sha256', 'stub-home')];
        $item->save();

        return $backup->fresh(['container', 'items']);
    }
}
