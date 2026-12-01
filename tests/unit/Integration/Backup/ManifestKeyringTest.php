<?php

namespace Tests\Integration\Backup;

use App\Lib\Backup\ManifestKey\ManifestKeyring;
use App\Lib\Backup\ManifestKey\ManifestKeysUnreadable;
use App\Lib\Backup\ManifestKey\TooManyManifestKeys;
use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Tests\Support\FixedManifestKeys;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** The backup keys an engine holds: one current, the earlier ones kept for reading, all sealed with its APP_KEY. */
class ManifestKeyringTest extends TestCase
{
    use InMemoryDatabase;

    private ManifestKeyring $keys;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useAppKey('k');
        $this->bootInMemoryDatabase();
        $this->keys = new ManifestKeyring;
    }

    public function test_an_engine_holds_no_key_until_one_is_set(): void
    {
        $this->assertNull($this->keys->current());
        $this->assertSame(['fingerprint' => null, 'set_at' => null, 'earlier' => [], 'unreadable' => false], $this->keys->describe());
        $this->assertNull(Setting::get(ManifestKeyring::SETTING));
    }

    public function test_a_key_set_is_the_current_one_and_the_one_it_replaces_is_kept_for_reading(): void
    {
        $first = FixedManifestKeys::key(1);
        $second = FixedManifestKeys::key(2);

        $this->keys->set($first);
        $this->keys->set($second);

        $this->assertSame($second->fingerprint(), $this->keys->current()?->fingerprint());
        $this->assertSame($first->bytes(), $this->keys->find($first->fingerprint())?->bytes());
        $this->assertSame($second->bytes(), $this->keys->find($second->fingerprint())?->bytes());
        $this->assertNull($this->keys->find(FixedManifestKeys::key(3)->fingerprint()));
        $this->assertSame($second->fingerprint(), $this->keys->describe()['fingerprint']);
        $this->assertSame([$first->fingerprint()], array_column($this->keys->describe()['earlier'], 'fingerprint'));
    }

    public function test_setting_a_key_already_held_makes_it_current_again_without_a_copy(): void
    {
        $first = FixedManifestKeys::key(1);
        $second = FixedManifestKeys::key(2);
        $this->keys->set($first);
        $this->keys->set($second);

        $this->keys->set($first);
        $this->keys->set($first);

        $this->assertSame($first->fingerprint(), $this->keys->current()?->fingerprint());
        $this->assertSame([$second->fingerprint()], array_column($this->keys->describe()['earlier'], 'fingerprint'));
    }

    public function test_a_key_kept_for_reading_is_held_and_the_current_one_stays(): void
    {
        $current = FixedManifestKeys::key(1);
        $reading = FixedManifestKeys::key(2);
        $this->keys->set($current);
        $before = $this->keys->describe();

        $this->keys->keep($reading);

        $this->assertSame($current->fingerprint(), $this->keys->current()?->fingerprint());
        $this->assertSame($before['set_at'], $this->keys->describe()['set_at']);
        $this->assertSame($reading->bytes(), $this->keys->find($reading->fingerprint())?->bytes());
        $this->assertSame([$reading->fingerprint()], array_column($this->keys->describe()['earlier'], 'fingerprint'));
    }

    public function test_a_key_kept_for_reading_without_a_current_key_makes_none_current(): void
    {
        $reading = FixedManifestKeys::key(2);

        $this->keys->keep($reading);

        $this->assertNull($this->keys->current());
        $this->assertNotNull($this->keys->find($reading->fingerprint()));
        $this->assertSame(['fingerprint' => null, 'set_at' => null, 'unreadable' => false], array_diff_key($this->keys->describe(), ['earlier' => true]));
        $this->assertSame([$reading->fingerprint()], array_column($this->keys->describe()['earlier'], 'fingerprint'));
    }

    public function test_keeping_a_key_already_held_changes_nothing(): void
    {
        $earlier = FixedManifestKeys::key(1);
        $current = FixedManifestKeys::key(2);
        $this->keys->set($earlier);
        $this->keys->set($current);
        $row = Crypt::decryptString((string) Setting::query()->where('name', ManifestKeyring::SETTING)->value('value'));

        $this->travel(1)->hours();
        $this->keys->keep($current);
        $this->keys->keep($earlier);

        $this->assertSame($row, Crypt::decryptString((string) Setting::query()->where('name', ManifestKeyring::SETTING)->value('value')));
        $this->assertSame($current->fingerprint(), $this->keys->current()?->fingerprint());
    }

    public function test_a_key_kept_for_reading_counts_towards_the_limit(): void
    {
        foreach (range(1, ManifestKeyring::MAX_KEYS) as $byte) {
            $this->keys->keep(FixedManifestKeys::key($byte));
        }
        $this->keys->keep(FixedManifestKeys::key(3));

        try {
            $this->keys->keep(FixedManifestKeys::key(200));
            $this->fail('A seventeenth key was held.');
        } catch (TooManyManifestKeys) {
            $this->assertNull($this->keys->current());
            $this->assertCount(ManifestKeyring::MAX_KEYS, $this->keys->describe()['earlier']);
        }
    }

    public function test_the_stored_row_holds_no_key_in_plain(): void
    {
        $key = FixedManifestKeys::key(1);

        $this->keys->set($key);

        $row = (string) Setting::query()->where('name', ManifestKeyring::SETTING)->value('value');
        $this->assertStringNotContainsString($key->encoded(), $row);
        $this->assertStringNotContainsString($key->fingerprint(), $row);
        $this->assertStringContainsString($key->encoded(), Crypt::decryptString($row));
        $this->assertStringNotContainsString($key->encoded(), (string) json_encode($this->keys->describe()));
    }

    public function test_a_key_set_by_another_process_is_seen_without_a_restart(): void
    {
        $this->assertNull($this->keys->current());
        Setting::getAllSettings();

        (new ManifestKeyring)->set(FixedManifestKeys::key(1));

        $this->assertSame(FixedManifestKeys::key(1)->fingerprint(), $this->keys->current()?->fingerprint());
    }

    public function test_forgetting_an_earlier_key_leaves_the_current_one(): void
    {
        $first = FixedManifestKeys::key(1);
        $second = FixedManifestKeys::key(2);
        $this->keys->set($first);
        $this->keys->set($second);

        $this->assertTrue($this->keys->forget($first->fingerprint()));

        $this->assertNull($this->keys->find($first->fingerprint()));
        $this->assertSame($second->fingerprint(), $this->keys->current()?->fingerprint());
        $this->assertFalse($this->keys->forget($first->fingerprint()));
    }

    public function test_forgetting_the_current_key_leaves_none_current_and_promotes_no_earlier_one(): void
    {
        $first = FixedManifestKeys::key(1);
        $second = FixedManifestKeys::key(2);
        $this->keys->set($first);
        $this->keys->set($second);

        $this->assertTrue($this->keys->forget($second->fingerprint()));

        $this->assertNull($this->keys->current());
        $this->assertNotNull($this->keys->find($first->fingerprint()));
        $this->assertSame([$first->fingerprint()], array_column($this->keys->describe()['earlier'], 'fingerprint'));
    }

    public function test_forgetting_the_last_key_removes_the_row(): void
    {
        $this->keys->set(FixedManifestKeys::key(1));

        $this->keys->forget(FixedManifestKeys::key(1)->fingerprint());

        $this->assertSame(0, Setting::query()->where('name', ManifestKeyring::SETTING)->count());
    }

    public function test_no_more_keys_are_held_than_the_limit(): void
    {
        foreach (range(1, ManifestKeyring::MAX_KEYS) as $byte) {
            $this->keys->set(FixedManifestKeys::key($byte));
        }
        $this->keys->set(FixedManifestKeys::key(3));

        $this->expectException(TooManyManifestKeys::class);

        $this->keys->set(FixedManifestKeys::key(200));
    }

    public function test_keys_sealed_with_another_app_key_are_unreadable_and_nothing_is_written_plain(): void
    {
        $this->keys->set(FixedManifestKeys::key(1));
        $this->useAppKey('z');

        $this->assertSame(['fingerprint' => null, 'set_at' => null, 'earlier' => [], 'unreadable' => true], $this->keys->describe());
        $this->assertNull($this->keys->find(FixedManifestKeys::key(1)->fingerprint()));
        $this->assertFalse($this->keys->forget(FixedManifestKeys::key(1)->fingerprint()));
        try {
            $this->keys->current();
            $this->fail('An unreadable key read as no key.');
        } catch (ManifestKeysUnreadable $e) {
            $this->assertStringContainsString('Set the backup key again', $e->getMessage());
        }
    }

    public function test_setting_the_key_again_replaces_keys_that_cannot_be_read(): void
    {
        $this->keys->set(FixedManifestKeys::key(1));
        $this->useAppKey('z');

        $this->keys->set(FixedManifestKeys::key(2));

        $this->assertSame(FixedManifestKeys::key(2)->fingerprint(), $this->keys->current()?->fingerprint());
        $this->assertSame([], $this->keys->describe()['earlier']);
    }

    private function useAppKey(string $byte): void
    {
        config(['app.key' => 'base64:'.base64_encode(str_repeat($byte, 32))]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
    }
}
