<?php

namespace Tests\Integration\Backup;

use App\Http\Middleware\Authenticate;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A restore into a new project needs the parts a project is made of: refused before the new project is created, not
 * reported as a restore that completed into an empty site or failed once the project existed.
 */
class BackupRestoreIntoPartsHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
    }

    public function test_a_backup_holding_only_a_database_is_refused(): void
    {
        $source = $this->classicUser();
        $backup = $this->completedBackup($source, ['database', 'manifest']);

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'backup_has_no_files');
        $this->assertNull(User::findByUsername('copyproj'));
        Queue::assertNothingPushed();
    }

    public function test_a_container_backup_holding_only_volumes_and_databases_is_refused(): void
    {
        $source = $this->makeUser('d'.bin2hex(random_bytes(4)), ['template' => 'dind', 'mysql_prefix' => 'd']);
        $backup = $this->completedBackup($source, ['volume', 'database', 'manifest']);

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'backup_has_no_files');
        $this->assertNull(User::findByUsername('copyproj'));
    }

    public function test_a_wordpress_backup_without_its_database_is_refused(): void
    {
        $source = $this->classicUser();
        $source->setAttribute('app_type', 'wordpress');
        $source->save();
        $backup = $this->completedBackup($source, ['files', 'manifest']);

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'backup_has_no_database');
        $this->assertNull(User::findByUsername('copyproj'));
        Queue::assertNothingPushed();
    }

    public function test_a_files_only_backup_of_a_plain_php_site_is_not_refused_for_its_parts(): void
    {
        $source = $this->classicUser();
        $source->setAttribute('app_type', 'php');
        $source->save();
        $backup = $this->completedBackup($source, ['files', 'manifest']);

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertNotContains(
            $response->json('problems.0.code'),
            ['backup_has_no_files', 'backup_has_no_database'],
            (string) $response->getContent(),
        );
    }

    private function classicUser(): User
    {
        return $this->makeUser('c'.bin2hex(random_bytes(4)), ['template' => 'default', 'mysql_prefix' => 'c']);
    }

    /** @param  list<string>  $types */
    private function completedBackup(User $user, array $types): BackupRecord
    {
        $container = new BackupContainer;
        $container->name = 'store-'.bin2hex(random_bytes(4));
        $container->driver = 'local';
        $container->location = sys_get_temp_dir();
        $container->credentials = null;
        $container->save();

        $backup = BackupRecord::prepare($user, $container, 'api');
        $backup->setBackupStatus('completed');
        $backup->save();
        foreach ($types as $type) {
            $item = new BackupItem;
            $item->backup_id = $backup->id;
            $item->remote_path = $user->username.'/'.$backup->id.'/'.$type;
            $item->size_bytes = 1;
            $item->details = ['type' => $type, 'name' => $type];
            $item->save();
        }

        return $backup->fresh(['container', 'items']);
    }

    private function uri(User $source, BackupRecord $backup): string
    {
        return "/api/projects/{$source->username}/backups/{$backup->id}/restore-into";
    }
}
