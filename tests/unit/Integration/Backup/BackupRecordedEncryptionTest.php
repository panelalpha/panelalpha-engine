<?php

namespace Tests\Integration\Backup;

use App\Http\Middleware\Authenticate;
use App\Lib\Backup\ManifestKey\ManifestKey;
use App\Lib\Backup\ManifestKey\ManifestKeyring;
use App\Lib\Backup\ManifestKey\RecordedEncryption;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FixedManifestKeys;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * `encryption` on a project's backups and on kept backups: what the engine recorded on the row when it wrote the
 * manifest, with `readable` judged by the keys held now, and no manifest read to answer.
 */
class BackupRecordedEncryptionTest extends TestCase
{
    use InMemoryDatabase;

    private const array NOT_RECORDED = ['recorded' => false];

    private User $project;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        $this->project = $this->makeUser('shop', ['template' => 'dind']);
    }

    public function test_a_row_says_plain_sealed_or_not_recorded_and_never_takes_one_for_another(): void
    {
        $key = FixedManifestKeys::key(1);
        (new ManifestKeyring)->set($key);
        $unfinished = $this->backup(manifest: false, recorded: null);
        $before = $this->backup(manifest: true, recorded: null);
        $plain = $this->backup(manifest: true, recorded: RecordedEncryption::record(null));
        $sealed = $this->backup(manifest: true, recorded: RecordedEncryption::record($key->fingerprint()));

        $rows = collect($this->getJson('/api/projects/shop/backups')->assertOk()->json('data'))->keyBy('id');

        $this->assertNull($rows[$unfinished->id]['encryption']);
        $this->assertSame(self::NOT_RECORDED, $rows[$before->id]['encryption']);
        $this->assertNull($rows[$plain->id]['encryption']);
        $this->assertSame($this->sealedWith($key, readable: true), $rows[$sealed->id]['encryption']);
        foreach ($rows as $row) {
            $this->assertArrayHasKey('encryption', $row);
        }
    }

    public function test_readable_follows_the_keys_held_now_on_the_list_and_on_the_single_backup(): void
    {
        $key = FixedManifestKeys::key(1);
        $sealed = $this->backup(manifest: true, recorded: RecordedEncryption::record($key->fingerprint()));

        $without = $this->getJson("/api/projects/shop/backups/{$sealed->id}")->json('data.encryption');
        (new ManifestKeyring)->set(FixedManifestKeys::key(2));
        (new ManifestKeyring)->keep($key);
        $asEarlier = $this->getJson('/api/projects/shop/backups')->json('data.0.encryption');
        (new ManifestKeyring)->forget($key->fingerprint());
        $removed = $this->getJson("/api/projects/shop/backups/{$sealed->id}")->json('data.encryption');

        $this->assertSame($this->sealedWith($key, readable: false), $without);
        $this->assertSame($this->sealedWith($key, readable: true), $asEarlier);
        $this->assertSame($this->sealedWith($key, readable: false), $removed);
    }

    public function test_a_list_reads_the_keys_once_however_many_rows_it_has(): void
    {
        $key = FixedManifestKeys::key(1);
        (new ManifestKeyring)->set($key);
        foreach (range(1, 4) as $ignored) {
            $this->backup(manifest: true, recorded: RecordedEncryption::record($key->fingerprint()));
        }
        $keyReads = 0;
        DB::listen(static function (QueryExecuted $query) use (&$keyReads): void {
            $keyReads += (int) in_array(ManifestKeyring::SETTING, $query->bindings, true);
        });

        $response = $this->getJson('/api/projects/shop/backups');

        $this->assertCount(4, $response->json('data'));
        $this->assertSame(1, $keyReads);
    }

    public function test_kept_backups_carry_it_too(): void
    {
        $key = FixedManifestKeys::key(1);
        $kept = $this->backup(manifest: true, recorded: RecordedEncryption::record($key->fingerprint()));
        $old = $this->backup(manifest: true, recorded: null);
        foreach ([$kept, $old] as $backup) {
            $backup->forceFill(['user_id' => null, 'project_deleted_at' => Carbon::parse('2026-01-01', 'UTC'), 'project_kind' => 'container'])->save();
        }

        $listed = collect($this->getJson('/api/backups/kept')->assertOk()->json('data'))->keyBy('id');
        $shown = $this->getJson("/api/backups/kept/{$kept->id}")->assertOk();

        $this->assertSame($this->sealedWith($key, readable: false), $listed[$kept->id]['encryption']);
        $this->assertSame(self::NOT_RECORDED, $listed[$old->id]['encryption']);
        $this->assertSame($this->sealedWith($key, readable: false), $shown->json('data.encryption'));
    }

    public function test_the_commands_print_the_key_of_each_backup(): void
    {
        $key = FixedManifestKeys::key(1);
        $sealed = $this->backup(manifest: true, recorded: RecordedEncryption::record($key->fingerprint()));
        $this->backup(manifest: true, recorded: null);

        $this->assertSame(0, Artisan::call('project:backup:list', ['project' => 'shop']));
        $list = Artisan::output();
        $this->assertSame(0, Artisan::call('project:backup:show', ['project' => 'shop', 'backup' => (string) $sealed->id]));
        $notHeld = Artisan::output();
        (new ManifestKeyring)->set($key);
        $this->assertSame(0, Artisan::call('project:backup:show', ['project' => 'shop', 'backup' => (string) $sealed->id]));
        $held = Artisan::output();

        $this->assertStringContainsString($key->fingerprint().' (not held)', $list);
        $this->assertStringContainsString('not recorded', $list);
        $this->assertStringContainsString('Backup key:  '.$key->fingerprint().' (not held)', $notHeld);
        $this->assertMatchesRegularExpression('/Backup key:  '.$key->fingerprint().'\s*$/m', $held);
    }

    public function test_recording_keeps_a_fingerprint_and_never_a_key(): void
    {
        $key = FixedManifestKeys::key(1);
        $backup = $this->backup(manifest: true, recorded: null);

        $backup->recordManifestEncryption($key->fingerprint());
        $sealed = $backup->fresh()?->manifest_encryption;
        $backup->recordManifestEncryption(null);

        $this->assertSame(['sealed' => true, 'cipher' => 'xchacha20-poly1305-ietf', 'key_fingerprint' => $key->fingerprint()], $sealed);
        $this->assertSame(['sealed' => false], $backup->fresh()?->manifest_encryption);
        $this->assertStringNotContainsString($key->encoded(), (string) json_encode($sealed));
    }

    /** @return array{cipher: string, key_fingerprint: string, readable: bool} */
    private function sealedWith(ManifestKey $key, bool $readable): array
    {
        return ['cipher' => 'xchacha20-poly1305-ietf', 'key_fingerprint' => $key->fingerprint(), 'readable' => $readable];
    }

    /** @param  array<string, mixed>|null  $recorded */
    private function backup(bool $manifest, ?array $recorded): BackupRecord
    {
        $container = BackupContainer::query()->firstOrCreate(
            ['name' => 'disk'],
            ['driver' => 'local', 'location' => '/opt/panelalpha/backups/disk', 'credentials' => null],
        );
        $backup = BackupRecord::query()->forceCreate([
            'user_id' => $this->project->id,
            'username' => 'shop',
            'container_id' => $container->id,
            'async_status' => ['backup' => $manifest ? 'completed' : 'running'],
            'manifest_encryption' => $recorded,
        ]);
        foreach ($manifest ? ['files', 'manifest'] : ['files'] as $type) {
            BackupItem::query()->create([
                'backup_id' => $backup->id,
                'remote_path' => "shop/{$backup->id}/{$type}",
                'size_bytes' => 7,
                'details' => ['type' => $type, 'sha256' => str_repeat('a', 64)],
            ]);
        }

        return $backup;
    }
}
