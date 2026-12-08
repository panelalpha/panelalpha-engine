<?php

namespace Tests\Integration\Backup;

use App\Jobs\FillFromStored;
use App\Jobs\RestoreStoredInto;
use App\Lib\Backup\ManifestKey\ManifestEncryption;
use App\Lib\Backup\ManifestKey\ManifestKey;
use App\Lib\Backup\ManifestKey\ManifestKeyring;
use App\Lib\Host\ApiFeatures;
use App\Models\McpActivityLog;
use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\FixedManifestKeys;
use Tests\Support\InMemoryBackupStore;
use Tests\Support\StoredManifestFixture;
use Tests\TestCase;

/**
 * The backup key over the API, and what an engine does with a manifest whose secret values are sealed: it restores with
 * the key, and without it refuses before anything is made while list and inspect still answer.
 */
class BackupKeyHttpTest extends TestCase
{
    use InMemoryBackupStore;

    private const array SECRETS = ['base64:abc', 'db-pass', 'AAAAAAAAAA', 'BBBBBBBBBB'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBackupStore();
    }

    protected function tearDown(): void
    {
        $this->shutBackupStore();
        parent::tearDown();
    }

    public function test_a_fresh_engine_holds_no_key(): void
    {
        $response = $this->getJson('/api/system/backup-key');

        $response->assertOk();
        $this->assertSame([
            'set' => false, 'fingerprint' => null, 'set_at' => null, 'cipher' => 'xchacha20-poly1305-ietf', 'earlier' => [], 'unreadable' => false,
        ], $response->json('data'));
    }

    public function test_setting_a_key_answers_its_fingerprint_and_never_the_key(): void
    {
        $key = FixedManifestKeys::key(1);

        $set = $this->setKey($key);
        $read = $this->getJson('/api/system/backup-key');

        $set->assertOk();
        $set->assertJsonPath('data.set', true);
        $set->assertJsonPath('data.fingerprint', $key->fingerprint());
        $set->assertJsonPath('data.earlier', []);
        $this->assertNotNull($set->json('data.set_at'));
        $this->assertSame($set->json('data'), $read->json('data'));
        foreach ([$set, $read] as $response) {
            $this->assertStringNotContainsString($key->encoded(), (string) $response->getContent());
        }
        $this->assertStringNotContainsString($key->encoded(), (string) Setting::query()->where('name', ManifestKeyring::SETTING)->value('value'));
    }

    public function test_a_second_key_keeps_the_first_for_reading_and_either_is_removed_by_fingerprint(): void
    {
        $first = FixedManifestKeys::key(1);
        $second = FixedManifestKeys::key(2);
        $this->setKey($first);

        $rotated = $this->setKey($second);
        $withoutEarlier = $this->deleteJson('/api/system/backup-key/'.$first->fingerprint());
        $withoutCurrent = $this->deleteJson('/api/system/backup-key/'.$second->fingerprint());

        $rotated->assertJsonPath('data.fingerprint', $second->fingerprint());
        $this->assertSame([$first->fingerprint()], array_column($rotated->json('data.earlier'), 'fingerprint'));
        $withoutEarlier->assertOk();
        $withoutEarlier->assertJsonPath('data.fingerprint', $second->fingerprint());
        $withoutEarlier->assertJsonPath('data.earlier', []);
        $withoutCurrent->assertOk();
        $withoutCurrent->assertJsonPath('data.set', false);
        $withoutCurrent->assertJsonPath('data.fingerprint', null);
    }

    public function test_removing_the_current_key_keeps_the_earlier_ones_and_makes_none_current(): void
    {
        $first = FixedManifestKeys::key(1);
        $second = FixedManifestKeys::key(2);
        $this->setKey($first);
        $this->setKey($second);

        $response = $this->deleteJson('/api/system/backup-key/'.$second->fingerprint());

        $response->assertJsonPath('data.set', false);
        $this->assertSame([$first->fingerprint()], array_column($response->json('data.earlier'), 'fingerprint'));
    }

    public function test_a_fingerprint_this_engine_does_not_hold_is_not_found(): void
    {
        $this->setKey(FixedManifestKeys::key(1));

        foreach ([FixedManifestKeys::key(2)->fingerprint(), 'not-a-fingerprint', strtoupper(FixedManifestKeys::key(1)->fingerprint())] as $fingerprint) {
            $this->assertProblem($this->deleteJson('/api/system/backup-key/'.$fingerprint), 404, 'fingerprint', 'backup_key_not_found');
        }
        $this->getJson('/api/system/backup-key')->assertJsonPath('data.fingerprint', FixedManifestKeys::key(1)->fingerprint());
    }

    public function test_only_32_bytes_in_standard_base64_are_taken_as_a_key(): void
    {
        $key = FixedManifestKeys::key(1)->encoded();
        $bodies = [
            [],
            ['encryption_key' => null],
            ['encryption_key' => ['a']],
            ['encryption_key' => 'secret'],
            ['encryption_key' => rtrim($key, '=')],
            ['encryption_key' => bin2hex(FixedManifestKeys::key(1)->bytes())],
            ['encryption_key' => base64_encode(str_repeat('a', 32))],
            ['encryption_key' => base64_encode(random_bytes(31))],
            ['key' => $key],
        ];

        foreach ($bodies as $body) {
            $response = $this->putJson('/api/system/backup-key', $body);
            $this->assertSame(422, $response->getStatusCode(), (string) json_encode($body));
            $this->assertArrayHasKey('encryption_key', $response->json('errors'));
            $this->assertStringNotContainsString($key, (string) $response->getContent());
        }
        $this->getJson('/api/system/backup-key')->assertJsonPath('data.set', false);
    }

    public function test_no_more_keys_than_the_limit_are_held(): void
    {
        foreach (range(1, ManifestKeyring::MAX_KEYS) as $byte) {
            $this->setKey(FixedManifestKeys::key($byte))->assertOk();
        }

        $this->assertProblem($this->setKey(FixedManifestKeys::key(100)), 409, 'encryption_key', 'backup_keys_full');
    }

    public function test_keys_sealed_with_another_app_key_read_as_unreadable_until_the_key_is_set_again(): void
    {
        $this->setKey(FixedManifestKeys::key(1));
        config(['app.key' => 'base64:'.base64_encode(str_repeat('z', 32))]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');

        $unreadable = $this->getJson('/api/system/backup-key');
        $again = $this->setKey(FixedManifestKeys::key(1));

        $unreadable->assertJsonPath('data.unreadable', true);
        $unreadable->assertJsonPath('data.set', false);
        $again->assertJsonPath('data.unreadable', false);
        $again->assertJsonPath('data.fingerprint', FixedManifestKeys::key(1)->fingerprint());
    }

    public function test_system_info_lists_the_feature(): void
    {
        $this->assertContains('backup_manifest_key', ApiFeatures::ALL);
        $this->assertContains('backup_key_reading_only', ApiFeatures::ALL);
    }

    public function test_the_list_and_the_inspect_of_a_sealed_backup_answer_with_and_without_its_key(): void
    {
        $key = FixedManifestKeys::key(1);
        $this->storeBackup('shop', 12, ManifestEncryption::seal(StoredManifestFixture::backup(), $key));
        $this->storeBackup('shop', 13, StoredManifestFixture::backup(['backup' => ['id' => 13]]));

        $without = [$this->getJson('/api/backup-containers/shared/stored-backups'), $this->getJson('/api/backup-containers/shared/stored-backups/shop/12')];
        $this->setKey($key);
        $with = [$this->getJson('/api/backup-containers/shared/stored-backups'), $this->getJson('/api/backup-containers/shared/stored-backups/shop/12')];

        $sealed = ['cipher' => 'xchacha20-poly1305-ietf', 'key_fingerprint' => $key->fingerprint()];
        $this->assertSame([...$sealed, 'readable' => false], $without[0]->json('data.0.encryption'));
        $this->assertSame([...$sealed, 'readable' => false], $without[1]->json('data.encryption'));
        $this->assertSame([false, 'backup_key_mismatch'], [$without[1]->json('data.restorable'), $without[1]->json('data.refusal.code')]);
        $this->assertStringContainsString($key->fingerprint(), $without[1]->json('data.refusal.message'));
        $this->assertSame([...$sealed, 'readable' => true], $with[0]->json('data.0.encryption'));
        $this->assertSame([...$sealed, 'readable' => true], $with[1]->json('data.encryption'));
        $this->assertSame([true, null], [$with[1]->json('data.restorable'), $with[1]->json('data.refusal')]);
        $this->assertNull($with[0]->json('data.1.encryption'));
        foreach ([...$without, ...$with] as $response) {
            $response->assertOk();
            $this->assertHoldsNoSecret((string) $response->getContent());
        }
        foreach ([$without[1], $with[1]] as $inspect) {
            $inspect->assertJsonPath('data.runtime', 'container');
            $inspect->assertJsonPath('data.manifest.schema_version', 2);
            $inspect->assertJsonPath('data.manifest.mysql.prefix', 'shop_');
            $inspect->assertJsonPath('data.manifest.environment.app_database_password', ['encrypted' => true]);
            $inspect->assertJsonPath('data.manifest.environment.env_vars', ['APP_KEY' => ['encrypted' => true]]);
            $inspect->assertJsonPath('data.manifest.mysql.users.0.sign_in', ['plugin' => 'mysql_native_password', 'authentication_string' => ['encrypted' => true]]);
            $this->assertCount(5, $inspect->json('data.items_present'));
        }
    }

    public function test_a_plain_manifest_is_inspected_with_its_secret_values_hidden_whether_or_not_a_key_is_set(): void
    {
        $this->storeBackup('shop', 13, StoredManifestFixture::backup(['backup' => ['id' => 13]]));
        $this->storeTemplate('plain', StoredManifestFixture::container());

        foreach ([null, FixedManifestKeys::key(1)] as $key) {
            if ($key !== null) {
                $this->setKey($key);
            }
            $backup = $this->getJson('/api/backup-containers/shared/stored-backups/shop/13');
            $template = $this->getJson('/api/backup-containers/shared/templates/plain');

            $backup->assertJsonPath('data.restorable', true);
            foreach ([$backup, $template] as $response) {
                $response->assertOk();
                $response->assertJsonPath('data.encryption', null);
                $response->assertJsonPath('data.manifest.schema_version', 1);
                $response->assertJsonPath('data.manifest.mysql.prefix', 'shop_');
                $response->assertJsonPath('data.manifest.environment.app_database_password', ['hidden' => true]);
                $response->assertJsonPath('data.manifest.environment.app_credentials', ['hidden' => true]);
                $response->assertJsonPath('data.manifest.environment.env_vars', ['APP_KEY' => ['hidden' => true]]);
                $response->assertJsonPath('data.manifest.mysql.users.0.sign_in', ['plugin' => 'mysql_native_password', 'authentication_string' => ['hidden' => true]]);
                $this->assertHoldsNoSecret((string) $response->getContent());
            }
        }
    }

    public function test_a_project_is_still_made_from_a_plain_manifest_whose_inspect_hides_its_secret_values(): void
    {
        $this->storeBackup('shop', 13, StoredManifestFixture::backup(['backup' => ['id' => 13]]));

        $response = $this->create('fromplain', ['type' => 'backup', 'container' => 'shared', 'project' => 'shop', 'backup' => '13']);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $this->assertHoldsNoSecret((string) $response->getContent());
        Queue::assertPushed(RestoreStoredInto::class, 1);
    }

    public function test_a_template_inspect_says_how_its_secret_values_are_sealed(): void
    {
        $key = FixedManifestKeys::key(1);
        $this->storeTemplate('app', ManifestEncryption::seal(StoredManifestFixture::container(), $key));

        $without = $this->getJson('/api/backup-containers/shared/templates/app');
        $this->setKey($key);
        $with = $this->getJson('/api/backup-containers/shared/templates/app');

        $without->assertJsonPath('data.encryption.readable', false);
        $with->assertJsonPath('data.encryption', ['cipher' => 'xchacha20-poly1305-ietf', 'key_fingerprint' => $key->fingerprint(), 'readable' => true]);
        foreach ([$without, $with] as $response) {
            $response->assertOk();
            $response->assertJsonPath('data.manifest.project.runtime', 'container');
            $this->assertHoldsNoSecret((string) $response->getContent());
        }
    }

    public function test_the_template_list_says_how_each_manifest_is_sealed_at_one_manifest_read_each(): void
    {
        $key = FixedManifestKeys::key(1);
        $this->storeTemplate('plain', StoredManifestFixture::container());
        $this->storeTemplate('sealed', ManifestEncryption::seal(StoredManifestFixture::container(), $key));
        $this->store->objects['engines/templates/half/files.tar.gz'] = 'abc';

        $without = $this->getJson('/api/backup-containers/shared/templates');
        $this->setKey($key);
        $this->store->calls = [];
        $with = $this->getJson('/api/backup-containers/shared/templates');

        $sealed = ['cipher' => 'xchacha20-poly1305-ietf', 'key_fingerprint' => $key->fingerprint()];
        $this->assertSame(['half', 'plain', 'sealed'], array_column($without->json('data'), 'name'));
        $this->assertSame([null, null, [...$sealed, 'readable' => false]], array_column($without->json('data'), 'encryption'));
        $this->assertSame([null, null, [...$sealed, 'readable' => true]], array_column($with->json('data'), 'encryption'));
        $this->assertSame(
            ['readStream:engines/templates/plain/manifest.json', 'readStream:engines/templates/sealed/manifest.json'],
            array_values(array_filter($this->store->calls, static fn (string $call): bool => str_starts_with($call, 'readStream:'))),
        );
        foreach ([$without, $with] as $response) {
            $response->assertOk();
            $this->assertHoldsNoSecret((string) $response->getContent());
        }
    }

    public function test_a_key_is_added_for_reading_without_becoming_current(): void
    {
        $current = FixedManifestKeys::key(1);
        $reading = FixedManifestKeys::key(2);
        $before = $this->setKey($current)->json('data');

        $added = $this->addReadingKey($reading);

        $added->assertOk();
        $this->assertSame([$before['fingerprint'], $before['set_at']], [$added->json('data.fingerprint'), $added->json('data.set_at')]);
        $this->assertSame([$reading->fingerprint()], array_column($added->json('data.earlier'), 'fingerprint'));
        $this->assertSame($current->fingerprint(), (new ManifestKeyring)->current()?->fingerprint());
        $this->assertNotNull((new ManifestKeyring)->find($reading->fingerprint()));
        $this->assertStringNotContainsString($reading->encoded(), (string) $added->getContent());
    }

    public function test_a_reading_key_on_an_engine_without_a_current_key_makes_none_current(): void
    {
        $reading = FixedManifestKeys::key(2);
        $this->storeTemplate('app', ManifestEncryption::seal(StoredManifestFixture::container(), $reading));

        $added = $this->addReadingKey($reading);

        $added->assertOk();
        $added->assertJsonPath('data.set', false);
        $added->assertJsonPath('data.fingerprint', null);
        $this->assertSame([$reading->fingerprint()], array_column($added->json('data.earlier'), 'fingerprint'));
        $this->assertNull((new ManifestKeyring)->current());
        $this->getJson('/api/backup-containers/shared/templates/app')->assertJsonPath('data.encryption.readable', true);
    }

    public function test_a_reading_key_already_held_changes_nothing_whether_it_is_current_or_earlier(): void
    {
        $earlier = FixedManifestKeys::key(1);
        $current = FixedManifestKeys::key(2);
        $this->setKey($earlier);
        $held = $this->setKey($current)->json('data');

        $asCurrent = $this->addReadingKey($current);
        $asEarlier = $this->addReadingKey($earlier);

        foreach ([$asCurrent, $asEarlier] as $response) {
            $response->assertOk();
            $this->assertSame($held, $response->json('data'));
        }
    }

    public function test_a_reading_key_counts_towards_the_limit_and_a_held_one_is_still_answered_at_the_limit(): void
    {
        $this->setKey(FixedManifestKeys::key(1));
        foreach (range(2, ManifestKeyring::MAX_KEYS) as $byte) {
            $this->addReadingKey(FixedManifestKeys::key($byte))->assertOk();
        }

        $this->assertProblem($this->addReadingKey(FixedManifestKeys::key(100)), 409, 'encryption_key', 'backup_keys_full');
        $this->addReadingKey(FixedManifestKeys::key(5))->assertOk();
        $this->getJson('/api/system/backup-key')->assertJsonPath('data.fingerprint', FixedManifestKeys::key(1)->fingerprint());
        $this->assertCount(ManifestKeyring::MAX_KEYS - 1, $this->getJson('/api/system/backup-key')->json('data.earlier'));
    }

    public function test_current_is_a_boolean_and_true_is_the_request_as_it_was(): void
    {
        $key = FixedManifestKeys::key(1);

        foreach (['no', 2, ['a'], null] as $current) {
            $response = $this->putJson('/api/system/backup-key', ['encryption_key' => $key->encoded(), 'current' => $current]);
            $this->assertSame(422, $response->getStatusCode(), (string) json_encode($current));
            $this->assertArrayHasKey('current', $response->json('errors'));
            $this->assertStringNotContainsString($key->encoded(), (string) $response->getContent());
        }
        $this->getJson('/api/system/backup-key')->assertJsonPath('data.earlier', []);
        $this->putJson('/api/system/backup-key', ['encryption_key' => $key->encoded(), 'current' => true])->assertJsonPath('data.fingerprint', $key->fingerprint());
    }

    public function test_a_project_is_made_and_filled_from_a_sealed_backup_and_template_with_the_key(): void
    {
        $key = FixedManifestKeys::key(1);
        $this->storeBackup('shop', 12, ManifestEncryption::seal(StoredManifestFixture::backup(), $key));
        $this->storeTemplate('app', ManifestEncryption::seal(StoredManifestFixture::container(), $key));
        $this->container('app1');
        $this->setKey(FixedManifestKeys::key(2));
        $this->setKey($key);
        $this->setKey(FixedManifestKeys::key(3));

        $created = $this->create('frombackup', ['type' => 'backup', 'container' => 'shared', 'project' => 'shop', 'backup' => '12']);
        $templated = $this->create('fromtemplate', ['type' => 'template', 'container' => 'shared', 'name' => 'app']);
        $filled = $this->fill('app1', ['type' => 'template', 'container' => 'shared', 'name' => 'app']);

        foreach ([$created, $templated, $filled] as $response) {
            $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
            $this->assertHoldsNoSecret((string) $response->getContent());
            $this->assertStringNotContainsString($key->encoded(), (string) json_encode(Task::query()->findOrFail((int) $response->json('data.id'))->details));
        }
        $this->assertNotNull(User::findByUsername('frombackup'));
        $this->assertNotNull(User::findByUsername('fromtemplate'));
        Queue::assertPushed(RestoreStoredInto::class, 2);
        Queue::assertPushed(FillFromStored::class, 1);
    }

    public function test_without_the_key_a_create_and_a_fill_are_refused_before_anything_is_made(): void
    {
        $key = FixedManifestKeys::key(1);
        $this->storeBackup('shop', 12, ManifestEncryption::seal(StoredManifestFixture::backup(), $key));
        $this->storeTemplate('app', ManifestEncryption::seal(StoredManifestFixture::container(), $key));
        $this->container('app1');
        $backup = ['type' => 'backup', 'container' => 'shared', 'project' => 'shop', 'backup' => '12'];
        $template = ['type' => 'template', 'container' => 'shared', 'name' => 'app'];

        foreach (['no key' => null, 'another key' => FixedManifestKeys::key(2)] as $case => $held) {
            if ($held !== null) {
                $this->setKey($held);
            }
            $refusals = [
                'source.backup' => [$this->create('copyproj', $backup), $this->fill('app1', $backup)],
                'source.name' => [$this->create('copyproj', $template), $this->fill('app1', $template)],
            ];
            foreach ($refusals as $field => $responses) {
                foreach ($responses as $response) {
                    $this->assertProblem($response, 409, $field, 'backup_key_mismatch');
                    $response->assertJsonPath('problems.0.key_fingerprint', $key->fingerprint());
                    $this->assertStringContainsString($key->fingerprint(), $response->json('problems.0.message'), $case);
                }
            }
        }
        $this->assertNull(User::findByUsername('copyproj'));
        $this->assertNull(User::findByUsername('app1')?->getDetails()['source'] ?? null);
        $this->assertSame(0, Task::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_a_tampered_sealed_value_is_refused_as_an_invalid_manifest_before_anything_is_made(): void
    {
        $key = FixedManifestKeys::key(1);
        $this->setKey($key);
        $swapped = ManifestEncryption::seal(StoredManifestFixture::backup(), $key);
        [$swapped['mysql']['users'][0]['sign_in'], $swapped['mysql']['users'][1]['sign_in']] = [$swapped['mysql']['users'][1]['sign_in'], $swapped['mysql']['users'][0]['sign_in']];
        $replaced = ManifestEncryption::seal(StoredManifestFixture::backup(['backup' => ['id' => 13]]), $key);
        $replaced['environment']['app_database_password'] = 'chosen-by-someone-else';
        $this->storeBackup('shop', 12, $swapped);
        $this->storeBackup('shop', 13, $replaced);
        $this->container('app1');

        foreach (['12', '13'] as $id) {
            $source = ['type' => 'backup', 'container' => 'shared', 'project' => 'shop', 'backup' => $id];
            $this->assertProblem($this->create('copyproj', $source), 422, 'source.backup', 'manifest_invalid');
            $this->assertProblem($this->fill('app1', $source), 422, 'source.backup', 'manifest_invalid');
            $this->assertProblem($this->getJson("/api/backup-containers/shared/stored-backups/shop/{$id}"), 422, 'backup', 'manifest_invalid');
        }
        $this->assertSame(['manifest_invalid', 'manifest_invalid'], array_column($this->getJson('/api/backup-containers/shared/stored-backups')->json('data'), 'error'));
        $this->assertNull(User::findByUsername('copyproj'));
        $this->assertNull(User::findByUsername('app1')?->getDetails()['source'] ?? null);
        Queue::assertNothingPushed();
    }

    public function test_a_task_whose_key_was_removed_since_the_call_fails_with_the_code_and_a_fill_stays_empty(): void
    {
        $key = FixedManifestKeys::key(1);
        $document = ManifestEncryption::seal(StoredManifestFixture::backup(), $key);
        $this->storeBackup('shop', 12, $document);
        $sha = hash('sha256', StoredManifestFixture::json($document));
        $source = ['type' => 'backup', 'container' => $this->container->id, 'project' => 'shop', 'backup' => 12];
        $target = $this->container('target');
        $target->setDetails(['source' => $source]);
        $target->save();

        $created = $this->failedTask(RestoreStoredInto::class, $source, $sha);
        $filled = $this->failedTask(FillFromStored::class, $source, $sha);

        foreach ([$created, $filled] as $details) {
            $this->assertSame('backup_key_mismatch', $details['error_code']);
            $this->assertSame($key->fingerprint(), $details['key_fingerprint']);
            $this->assertStringContainsString($key->fingerprint(), $details['error']);
        }
        $this->assertNull($target->refresh()->getDetails()['source'] ?? null);
    }

    public function test_a_key_argument_never_reaches_the_mcp_activity_log(): void
    {
        $key = FixedManifestKeys::key(1)->encoded();

        $logged = McpActivityLog::redact(['encryption_key' => $key, 'calls' => [['arguments' => ['encryption_key' => $key]]]]);

        $this->assertStringNotContainsString($key, (string) json_encode($logged));
    }

    private function setKey(ManifestKey $key): TestResponse
    {
        return $this->putJson('/api/system/backup-key', ['encryption_key' => $key->encoded()]);
    }

    private function addReadingKey(ManifestKey $key): TestResponse
    {
        return $this->putJson('/api/system/backup-key', ['encryption_key' => $key->encoded(), 'current' => false]);
    }

    /** @param  array<string, mixed>  $source */
    private function create(string $name, array $source): TestResponse
    {
        return $this->postJson('/api/projects', ['name' => $name, 'domain' => ['name' => "{$name}.test"], 'source' => $source]);
    }

    /** @param  array<string, mixed>  $source */
    private function fill(string $username, array $source): TestResponse
    {
        return $this->putJson("/api/projects/{$username}/source", ['source' => $source]);
    }

    /**
     * @param  class-string<RestoreStoredInto|FillFromStored>  $job
     * @param  array<string, mixed>  $source
     * @return array<string, mixed> the failed task's details
     */
    private function failedTask(string $job, array $source, string $sha256): array
    {
        $task = Task::start(jobType: $job, queue: 'default', username: 'target');
        try {
            (new $job($source, $sha256, 'target'))->attachTask($task)->handle();
            $this->fail('The restore did not fail.');
        } catch (\Throwable) {
            $this->assertSame(Task::STATUS_FAILED, $task->refresh()->status);
        }

        return $task->details ?? [];
    }

    private function assertHoldsNoSecret(string $content): void
    {
        foreach ([...self::SECRETS, '$encrypted'] as $secret) {
            $this->assertStringNotContainsString($secret, $content);
        }
    }

    /** @param  array<string, mixed>  $document */
    private function storeBackup(string $project, int $id, array $document): void
    {
        $this->storeFolder("{$project}/{$id}", $document);
    }

    /** @param  array<string, mixed>  $document */
    private function storeTemplate(string $name, array $document): void
    {
        $this->storeFolder("templates/{$name}", $document);
    }

    /** @param  array<string, mixed>  $document */
    private function storeFolder(string $folder, array $document): void
    {
        foreach ($document['items'] as $item) {
            if ($item['type'] !== 'manifest') {
                $this->store->objects["engines/{$folder}/{$item['file']}"] = str_repeat('x', $item['size_bytes']);
            }
        }
        $this->store->objects["engines/{$folder}/manifest.json"] = StoredManifestFixture::json($document);
    }
}
