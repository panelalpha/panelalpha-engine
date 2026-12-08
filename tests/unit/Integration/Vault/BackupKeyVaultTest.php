<?php

namespace Tests\Integration\Vault;

use App\Http\Middleware\Authenticate;
use App\Lib\Backup\ManifestKey\ManifestKeyring;
use App\Mcp\Tools\Api\System\SystemBackupKeySetTool;
use App\Models\SecretVaultEntry;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Request;
use Tests\Support\FixedManifestKeys;

/**
 * The backup key set from the vault: a global `encryption_key` entry is read in place of the key, held to the rule a
 * key sent directly is held to, and nothing else in the vault can stand in for it.
 */
class BackupKeyVaultTest extends VaultTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(Authenticate::class);
    }

    public function test_a_global_entry_sets_the_key_it_holds_and_counts_one_use(): void
    {
        $key = FixedManifestKeys::key(1);
        [$entry] = $this->keyEntry($key->encoded());

        $response = $this->setKey($entry->reference());

        $response->assertOk();
        $this->assertSame($key->fingerprint(), $response->json('data.fingerprint'));
        $this->assertSame($key->fingerprint(), (new ManifestKeyring)->current()?->fingerprint());
        $this->assertStringNotContainsString($key->encoded(), (string) $response->getContent());
        $this->assertSame(1, $entry->refresh()->use_count);
        $this->assertNull($entry->project);
    }

    public function test_a_global_entry_adds_a_key_for_reading_only(): void
    {
        $current = FixedManifestKeys::key(1);
        $reading = FixedManifestKeys::key(2);
        (new ManifestKeyring)->set($current);
        [$entry] = $this->keyEntry($reading->encoded());

        $response = $this->putJson('/api/system/backup-key', ['encryption_key' => $entry->reference(), 'current' => false]);

        $response->assertOk();
        $response->assertJsonPath('data.fingerprint', $current->fingerprint());
        $this->assertSame([$reading->fingerprint()], array_column($response->json('data.earlier'), 'fingerprint'));
        $this->assertSame($current->fingerprint(), (new ManifestKeyring)->current()?->fingerprint());
        $this->assertSame(1, $entry->refresh()->use_count);
    }

    public function test_the_tool_and_the_command_add_a_key_for_reading_only_from_a_reference(): void
    {
        $current = FixedManifestKeys::key(1);
        (new ManifestKeyring)->set($current);
        [$forTool] = $this->keyEntry(FixedManifestKeys::key(2)->encoded());
        [$forCommand] = $this->keyEntry(FixedManifestKeys::key(3)->encoded());

        $answer = (string) (new SystemBackupKeySetTool)->handle(new Request(['encryption_key' => $forTool->reference(), 'current' => false]))->content();
        $this->artisan('backup:key:set --reading-only --vault='.$forCommand->reference())->expectsOutputToContain('is held for reading')->assertExitCode(0);

        $this->assertSame($current->fingerprint(), json_decode($answer, true)['data']['data']['fingerprint']);
        $this->assertSame($current->fingerprint(), (new ManifestKeyring)->current()?->fingerprint());
        $this->assertSame(
            [FixedManifestKeys::key(2)->fingerprint(), FixedManifestKeys::key(3)->fingerprint()],
            array_column((new ManifestKeyring)->describe()['earlier'], 'fingerprint'),
        );
    }

    public function test_the_space_around_a_pasted_key_is_ignored(): void
    {
        $key = FixedManifestKeys::key(2);
        [$entry] = $this->keyEntry("  {$key->encoded()}\n");

        $this->setKey($entry->reference())->assertOk()->assertJsonPath('data.fingerprint', $key->fingerprint());
    }

    public function test_a_literal_key_is_still_taken(): void
    {
        $key = FixedManifestKeys::key(3);

        $this->setKey($key->encoded())->assertOk()->assertJsonPath('data.fingerprint', $key->fingerprint());
    }

    public function test_an_entry_of_another_type_is_refused_unread(): void
    {
        [$entry] = $this->globalEntry(SecretVaultEntry::TYPE_GIT_TOKEN, FixedManifestKeys::key(1)->encoded());

        $this->assertRefused($this->setKey($entry->reference()), "holds a 'git_token', not a 'encryption_key'");
        $this->assertSame(0, $entry->refresh()->use_count);
    }

    public function test_an_unknown_reference_is_refused(): void
    {
        $this->assertRefused($this->setKey('vault:nosuchreference'), 'No vault entry');
    }

    public function test_an_entry_with_nothing_pasted_is_refused(): void
    {
        [$entry] = $this->keyEntry(null);

        $this->assertRefused($this->setKey($entry->reference()), 'has no secret pasted yet');
    }

    public function test_a_project_entry_is_refused_whether_or_not_a_project_owns_it(): void
    {
        $encoded = FixedManifestKeys::key(1)->encoded();
        foreach ([null, 'shop'] as $owner) {
            [$entry] = $this->projectEntry(SecretVaultEntry::TYPE_ENCRYPTION_KEY, $encoded, $owner);

            $this->assertRefused($this->setKey($entry->reference()), 'is a project secret');
            $this->assertSame(0, $entry->refresh()->use_count);
            $this->assertSame($owner, $entry->project);
        }
    }

    public function test_what_the_entry_holds_is_held_to_the_rule_of_a_literal_key(): void
    {
        [$entry] = $this->keyEntry(base64_encode(str_repeat('a', 31)));

        $response = $this->setKey($entry->reference());

        $this->assertRefused($response, '32');
        $this->assertSame($this->setKey(base64_encode(str_repeat('a', 31)))->json('errors'), $response->json('errors'));
    }

    public function test_the_tool_sets_the_key_from_a_reference_and_answers_no_key(): void
    {
        $key = FixedManifestKeys::key(4);
        [$entry] = $this->keyEntry($key->encoded());

        $answer = (string) (new SystemBackupKeySetTool)->handle(new Request(['encryption_key' => $entry->reference()]))->content();

        $this->assertSame($key->fingerprint(), json_decode($answer, true)['data']['data']['fingerprint']);
        $this->assertStringNotContainsString($key->encoded(), $answer);
        $this->assertSame(1, $entry->refresh()->use_count);
    }

    public function test_the_tool_refuses_a_project_entry(): void
    {
        [$entry] = $this->projectEntry(SecretVaultEntry::TYPE_ENCRYPTION_KEY, FixedManifestKeys::key(1)->encoded());

        $answer = (string) (new SystemBackupKeySetTool)->handle(new Request(['encryption_key' => $entry->reference()]))->content();

        $this->assertStringContainsString('is a project secret', $answer);
        $this->assertNull((new ManifestKeyring)->current());
    }

    public function test_the_command_reads_the_key_from_a_global_entry(): void
    {
        $key = FixedManifestKeys::key(5);
        [$entry] = $this->keyEntry($key->encoded());

        $this->artisan('backup:key:set --vault='.$entry->reference())->expectsOutputToContain($key->fingerprint())->assertExitCode(0);

        $this->assertSame(1, $entry->refresh()->use_count);
    }

    public function test_the_command_refuses_a_project_entry_and_a_value_that_is_no_reference(): void
    {
        [$entry] = $this->projectEntry(SecretVaultEntry::TYPE_ENCRYPTION_KEY, FixedManifestKeys::key(1)->encoded());

        $this->artisan('backup:key:set --vault='.$entry->reference())->expectsOutputToContain('is a project secret')->assertExitCode(1);
        $this->artisan('backup:key:set --vault='.FixedManifestKeys::key(1)->encoded())->expectsOutputToContain('vault:<key>')->assertExitCode(1);
        $this->assertNull((new ManifestKeyring)->current());
    }

    public function test_the_paste_page_saves_a_key_and_nothing_else(): void
    {
        $key = FixedManifestKeys::key(6);
        [$entry, $ref] = $this->keyEntry(null);

        $this->post('/vault/'.$ref, ['secret' => 'not a key'])->assertSee('32');
        $this->assertNull($entry->refresh()->filled_at);

        $this->post('/vault/'.$ref, ['secret' => $key->encoded()])->assertOk();
        $this->assertNotNull($entry->refresh()->filled_at);
        $this->setKey($entry->reference())->assertOk()->assertJsonPath('data.fingerprint', $key->fingerprint());
    }

    public function test_the_paste_page_explains_the_key(): void
    {
        [, $ref] = $this->keyEntry(null);

        $this->get('/vault/'.$ref)->assertOk()->assertSee('openssl rand -base64 32');
    }

    /** @return array{0: SecretVaultEntry, 1: string} */
    private function keyEntry(?string $secret): array
    {
        return $this->globalEntry(SecretVaultEntry::TYPE_ENCRYPTION_KEY, $secret);
    }

    private function setKey(string $value): TestResponse
    {
        return $this->putJson('/api/system/backup-key', ['encryption_key' => $value]);
    }

    private function assertRefused(TestResponse $response, string $message): void
    {
        $response->assertStatus(422);
        $this->assertStringContainsString($message, (string) $response->json('errors.encryption_key.0'));
        $this->assertNull((new ManifestKeyring)->current());
    }
}
