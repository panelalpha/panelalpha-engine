<?php

namespace Tests\Integration\System\Project\Backup\Manifest;

use App\Lib\Backup\ManifestKey\ManifestEncryption;
use App\Lib\Backup\ManifestKey\ManifestKeyring;
use App\Lib\Backup\ManifestKey\ManifestKeysUnreadable;
use App\Models\BackupItem;
use App\System\Project as UserProject;
use App\System\Project\Backup\Manifest\BackupManifest;
use App\System\Project\Backup\Manifest\ManifestSection;
use Illuminate\Support\Facades\Crypt;
use Tests\Support\FixedManifestKeys;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** manifest.json: the document's frame, its items and a section that cannot be read. */
class BackupManifestTest extends TestCase
{
    use InMemoryDatabase;
    use ManifestFixtures;

    private string $stagingDir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        $this->bootInMemoryDatabase();
        $this->stagingDir = sys_get_temp_dir() . '/pa-manifest-' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->stagingDir, 0700, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->stagingDir . '*') ?: []);
        rmdir($this->stagingDir);
        parent::tearDown();
    }

    public function test_the_document_names_its_version_the_engine_and_the_backup(): void
    {
        config(['system.version' => '9.9.9']);
        $user = $this->makeUser('alice', ['template' => 'dind']);
        $record = $this->backupOf($user);

        $document = (new BackupManifest($this->project($user), $record, []))->document();

        $this->assertSame(1, $document['schema_version']);
        $this->assertSame(['version' => '9.9.9'], $document['engine']);
        $this->assertSame($record->id, $document['backup']['id']);
        $this->assertSame('manual', $document['backup']['kind']);
        $this->assertSame(['files' => true, 'databases' => true], $document['backup']['contents']);
        $this->assertSame([], $document['incomplete']);
    }

    public function test_items_are_listed_with_their_file_size_and_checksum(): void
    {
        $user = $this->makeUser('alice', ['template' => 'dind']);
        $record = $this->backupOf($user);
        BackupItem::create([
            'backup_id' => $record->id,
            'remote_path' => 'alice/' . $record->id . '/volume-data.tar.gz',
            'size_bytes' => 12,
            'details' => ['type' => 'volume', 'name' => 'data', 'sha256' => str_repeat('a', 64), 'docker_name' => 'project_data'],
        ]);

        $items = (new BackupManifest($this->project($user), $record, []))->document()['items'];

        $this->assertSame([[
            'file' => 'volume-data.tar.gz',
            'size_bytes' => 12,
            'type' => 'volume',
            'name' => 'data',
            'sha256' => str_repeat('a', 64),
            'docker_name' => 'project_data',
        ]], $items);
    }

    public function test_a_section_that_fails_is_listed_as_incomplete_and_the_rest_are_kept(): void
    {
        $user = $this->makeUser('alice', ['template' => 'dind']);
        $manifest = new BackupManifest($this->project($user), $this->backupOf($user), [
            $this->section('first', fn (): array => ['kept' => true]),
            $this->section('broken', fn (): array => throw new \RuntimeException('sites-db is down')),
            $this->section('last', fn (): array => ['kept' => true]),
        ]);

        $document = $manifest->document();

        $this->assertSame(['kept' => true], $document['first']);
        $this->assertSame(['kept' => true], $document['last']);
        $this->assertArrayNotHasKey('broken', $document);
        $this->assertSame([['section' => 'broken', 'error' => 'sites-db is down']], $document['incomplete']);
    }

    public function test_with_a_backup_key_the_written_manifest_has_its_secret_values_sealed_and_the_rest_readable(): void
    {
        $user = $this->makeUser('alice', ['template' => 'dind']);
        $key = FixedManifestKeys::key(1);
        $manifest = new BackupManifest($this->project($user), $this->backupOf($user), [
            $this->section('project', fn (): array => ['username' => 'alice']),
            $this->section('environment', fn (): array => ['env_vars' => ['TOKEN' => 'env-secret'], 'app_credentials' => null, 'app_database_password' => 'db-secret']),
            $this->section('mysql', fn (): array => ['prefix' => 'alice_', 'users' => [['name' => 'alice_app', 'sign_in' => ['plugin' => 'mysql_native_password', 'authentication_string' => '*HASH']]]]),
        ], null, new FixedManifestKeys($key));

        $json = (string) file_get_contents($manifest->write($this->stagingDir)['path']);
        $written = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        foreach (['env-secret', 'db-secret', '*HASH'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertSame(2, $written['schema_version']);
        $this->assertSame($key->fingerprint(), $written['encryption']['key_fingerprint']);
        $this->assertSame(['username' => 'alice'], $written['project']);
        $this->assertSame(['TOKEN'], array_keys($written['environment']['env_vars']));
        $this->assertSame('alice_app', $written['mysql']['users'][0]['name']);
        $this->assertSame('db-secret', ManifestEncryption::open($written, $key)['environment']['app_database_password']);
        $this->assertSame(1, $manifest->document()['schema_version']);
        $this->assertSame($key->fingerprint(), $manifest->sealedWith());
    }

    public function test_the_key_set_on_the_engine_is_the_one_a_manifest_is_sealed_with(): void
    {
        $user = $this->makeUser('alice', ['template' => 'dind']);
        $manifest = new BackupManifest($this->project($user), $this->backupOf($user), [
            $this->section('environment', fn (): array => ['app_database_password' => 'db-secret']),
        ]);

        $plain = json_decode((string) file_get_contents($manifest->write($this->stagingDir)['path']), true, flags: JSON_THROW_ON_ERROR);
        $plainSealedWith = $manifest->sealedWith();
        (new ManifestKeyring)->set(FixedManifestKeys::key(1));
        (new ManifestKeyring)->set(FixedManifestKeys::key(2));
        $sealed = json_decode((string) file_get_contents($manifest->write($this->stagingDir)['path']), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame([1, 'db-secret'], [$plain['schema_version'], $plain['environment']['app_database_password']]);
        $this->assertArrayNotHasKey('encryption', $plain);
        $this->assertSame(FixedManifestKeys::key(2)->fingerprint(), $sealed['encryption']['key_fingerprint']);
        $this->assertSame([null, FixedManifestKeys::key(2)->fingerprint()], [$plainSealedWith, $manifest->sealedWith()]);
    }

    public function test_a_manifest_is_not_written_plain_when_the_stored_key_cannot_be_read(): void
    {
        $user = $this->makeUser('alice', ['template' => 'dind']);
        (new ManifestKeyring)->set(FixedManifestKeys::key(1));
        config(['app.key' => 'base64:' . base64_encode(str_repeat('z', 32))]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        $manifest = new BackupManifest($this->project($user), $this->backupOf($user), []);

        try {
            $manifest->write($this->stagingDir);
            $this->fail('The manifest was written.');
        } catch (ManifestKeysUnreadable) {
            $this->assertFileDoesNotExist($this->stagingDir . 'manifest.json');
        }
    }

    public function test_write_puts_the_json_in_the_staging_directory_and_returns_its_entry(): void
    {
        $user = $this->makeUser('alice', ['template' => 'dind']);
        $manifest = new BackupManifest($this->project($user), $this->backupOf($user), [
            $this->section('project', fn (): array => ['username' => 'alice']),
        ]);

        $entry = $manifest->write($this->stagingDir);

        $this->assertSame([
            'path' => $this->stagingDir . 'manifest.json',
            'file' => 'manifest.json',
            'type' => 'manifest',
            'name' => 'manifest',
        ], $entry);
        $written = json_decode((string) file_get_contents($entry['path']), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['username' => 'alice'], $written['project']);
    }

    /** @param \Closure(): array<array-key, mixed> $describe */
    private function section(string $name, \Closure $describe): ManifestSection
    {
        return new class ($name, $describe) implements ManifestSection {
            public function __construct(private string $sectionName, private \Closure $describe)
            {
            }

            public function name(): string
            {
                return $this->sectionName;
            }

            public function describe(UserProject $project): array
            {
                return ($this->describe)();
            }
        };
    }
}
