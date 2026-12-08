<?php

namespace Tests\Integration\Backup;

use App\Lib\Backup\ManifestKey\ManifestEncryption;
use App\Lib\Backup\ManifestKey\ManifestKeyring;
use App\Lib\Backup\Stored\StoredBackups;
use App\Models\BackupContainer;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Tests\Integration\System\Project\Backup\FakeStorage;
use Tests\Support\FixedManifestKeys;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\Support\StoredManifestFixture;
use Tests\TestCase;

/** pae backup:key:show, :set and :forget, and what the store commands say of a sealed manifest. */
class BackupKeyCommandsTest extends TestCase
{
    use InMemoryDatabase;

    private FakeStorage $store;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        $this->bootInMemoryDatabase();
        LocalRoot::answerLocally();
        $this->store = new FakeStorage;
        $this->app->instance(StoredBackups::class, new StoredBackups(fn (): FakeStorage => $this->store));
        BackupContainer::query()->create(['name' => 'shared', 'driver' => 'local', 'location' => '/srv/backups', 'credentials' => null])->makeDefault();
    }

    protected function tearDown(): void
    {
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_set_takes_the_key_from_a_prompt_and_prints_its_fingerprint_only(): void
    {
        $key = FixedManifestKeys::key(1);

        $this->artisan('backup:key:set')
            ->expectsQuestion('Backup key (32 random bytes, base64)', $key->encoded())
            ->expectsOutputToContain('Backup key '.$key->fingerprint().' is the current key.')
            ->doesntExpectOutputToContain($key->encoded())
            ->assertExitCode(0);

        $this->assertSame($key->fingerprint(), (new ManifestKeyring)->current()?->fingerprint());
    }

    public function test_set_with_reading_only_holds_the_key_and_leaves_the_current_one(): void
    {
        $current = FixedManifestKeys::key(1);
        $reading = FixedManifestKeys::key(2);
        (new ManifestKeyring)->set($current);

        $this->artisan('backup:key:set --reading-only')
            ->expectsQuestion('Backup key (32 random bytes, base64)', $reading->encoded())
            ->expectsOutputToContain('Backup key '.$reading->fingerprint().' is held for reading; the current key did not change.')
            ->doesntExpectOutputToContain($reading->encoded())
            ->assertExitCode(0);
        $this->artisan('backup:key:set --reading-only')
            ->expectsQuestion('Backup key (32 random bytes, base64)', $current->encoded())
            ->expectsOutputToContain('Backup key '.$current->fingerprint().' is the current key.')
            ->assertExitCode(0);

        $this->assertSame($current->fingerprint(), (new ManifestKeyring)->current()?->fingerprint());
        $this->assertSame([$reading->fingerprint()], array_column((new ManifestKeyring)->describe()['earlier'], 'fingerprint'));
    }

    public function test_set_with_reading_only_on_an_engine_without_a_key_makes_none_current(): void
    {
        $reading = FixedManifestKeys::key(2);

        $this->artisan('backup:key:set --reading-only')
            ->expectsQuestion('Backup key (32 random bytes, base64)', $reading->encoded())
            ->expectsOutputToContain('is held for reading')
            ->assertExitCode(0);

        $this->assertNull((new ManifestKeyring)->current());
        $this->assertNotNull((new ManifestKeyring)->find($reading->fingerprint()));
    }

    public function test_set_refuses_what_is_not_a_key(): void
    {
        $this->artisan('backup:key:set')
            ->expectsQuestion('Backup key (32 random bytes, base64)', 'too-short')
            ->expectsOutputToContain('The key must be 32 bytes in standard base64')
            ->assertExitCode(1);

        $this->assertNull((new ManifestKeyring)->current());
    }

    public function test_show_lists_fingerprints_and_never_a_key(): void
    {
        $this->artisan('backup:key:show')->expectsOutputToContain('Current key:  none')->assertExitCode(0);
        (new ManifestKeyring)->set(FixedManifestKeys::key(1));
        (new ManifestKeyring)->set(FixedManifestKeys::key(2));

        $this->assertSame(0, Artisan::call('backup:key:show'));
        $text = Artisan::output();
        $this->assertSame(0, Artisan::call('backup:key:show', ['--json' => true]));
        $json = Artisan::output();

        $this->assertStringContainsString('Current key:  '.FixedManifestKeys::key(2)->fingerprint(), $text);
        $this->assertStringContainsString('Earlier key:  '.FixedManifestKeys::key(1)->fingerprint(), $text);
        $this->assertSame(FixedManifestKeys::key(2)->fingerprint(), json_decode($json, true)['fingerprint']);
        foreach ([$text, $json] as $output) {
            $this->assertStringNotContainsString(FixedManifestKeys::key(1)->encoded(), $output);
            $this->assertStringNotContainsString(FixedManifestKeys::key(2)->encoded(), $output);
        }
    }

    public function test_forget_removes_a_key_by_fingerprint_and_says_when_none_is_current(): void
    {
        (new ManifestKeyring)->set(FixedManifestKeys::key(1));
        (new ManifestKeyring)->set(FixedManifestKeys::key(2));

        $this->artisan('backup:key:forget '.FixedManifestKeys::key(3)->fingerprint().' --force')->expectsOutputToContain('This engine holds no backup key')->assertExitCode(1);
        $this->artisan('backup:key:forget '.FixedManifestKeys::key(1)->fingerprint().' --force')
            ->expectsOutputToContain('Backup key '.FixedManifestKeys::key(1)->fingerprint().' removed.')
            ->assertExitCode(0);
        $this->artisan('backup:key:forget '.FixedManifestKeys::key(2)->fingerprint().' --force')
            ->expectsOutputToContain('No key is current: manifests are written with their secret values in plain.')
            ->assertExitCode(0);

        $this->assertSame(['fingerprint' => null, 'set_at' => null, 'earlier' => [], 'unreadable' => false], (new ManifestKeyring)->describe());
    }

    public function test_the_store_commands_say_how_a_manifest_is_sealed_and_refuse_to_restore_it_without_the_key(): void
    {
        $key = FixedManifestKeys::key(1);
        $this->storeFolder('shop/12', ManifestEncryption::seal(StoredManifestFixture::backup(), $key));
        $this->storeFolder('templates/app', ManifestEncryption::seal(StoredManifestFixture::container(), $key));
        $this->makeUser('app1', ['template' => 'dind', 'mysql_prefix' => 'app1_']);
        $missing = "sealed with the backup key {$key->fingerprint()}, which this engine does not hold";

        $this->artisan('backup:stored:show shop 12')
            ->expectsOutputToContain("Secrets:     sealed with backup key {$key->fingerprint()}, which this engine does not hold")
            ->expectsOutputToContain('Restorable:  no: ')
            ->assertExitCode(0);
        $this->artisan('backup:template:show app')->expectsOutputToContain('which this engine does not hold')->assertExitCode(0);
        $this->artisan('backup:stored:restore-into shop 12 --as=copy --force')->expectsOutputToContain($missing)->assertExitCode(1);
        $this->artisan('backup:stored:fill shop 12 --into=app1 --force')->expectsOutputToContain($missing)->assertExitCode(1);
        $this->artisan('backup:template:restore-into app --as=copy --force')->expectsOutputToContain($missing)->assertExitCode(1);
        $this->artisan('backup:template:fill app --into=app1 --force')->expectsOutputToContain($missing)->assertExitCode(1);
        $this->assertNull(User::findByUsername('copy'));
        $this->assertNull(User::findByUsername('app1')?->getDetails()['source'] ?? null);

        (new ManifestKeyring)->set($key);

        $this->artisan('backup:stored:show shop 12')
            ->expectsOutputToContain("Secrets:     sealed with backup key {$key->fingerprint()}, which this engine holds")
            ->expectsOutputToContain('Restorable:  yes')
            ->assertExitCode(0);
        $this->assertSame(0, Artisan::call('backup:stored:show', ['project' => 'shop', 'backup' => '12', '--json' => true]));
        $this->assertStringNotContainsString('db-pass', Artisan::output());
    }

    public function test_the_show_commands_print_a_plain_manifest_with_its_secret_values_hidden(): void
    {
        $this->storeFolder('shop/12', StoredManifestFixture::backup());
        $this->storeFolder('templates/app', StoredManifestFixture::container());

        $this->assertSame(0, Artisan::call('backup:stored:show', ['project' => 'shop', 'backup' => '12', '--json' => true]));
        $backup = Artisan::output();
        $this->assertSame(0, Artisan::call('backup:template:show', ['name' => 'app', '--json' => true]));
        $template = Artisan::output();

        foreach ([$backup, $template] as $output) {
            $this->assertSame(['hidden' => true], json_decode($output, true)['manifest']['environment']['app_database_password']);
            foreach (['db-pass', 'base64:abc', str_repeat('A', 40), str_repeat('B', 40)] as $secret) {
                $this->assertStringNotContainsString($secret, $output);
            }
        }
        $this->artisan('backup:stored:show shop 12')->expectsOutputToContain('Secrets:     plain')->assertExitCode(0);
    }

    /** @param  array<string, mixed>  $document */
    private function storeFolder(string $folder, array $document): void
    {
        foreach ($document['items'] as $item) {
            if ($item['type'] !== 'manifest') {
                $this->store->objects["{$folder}/{$item['file']}"] = str_repeat('x', $item['size_bytes']);
            }
        }
        $this->store->objects["{$folder}/manifest.json"] = StoredManifestFixture::json($document);
    }
}
