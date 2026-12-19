<?php

namespace Tests\Integration\System\Services;

use App\Models\Setting;
use App\System;
use App\System\Services\Exim;
use Illuminate\Support\Facades\DB;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A save reads the stored mail settings before it waits for the config lock (its validation does), and another save
 * can change them while it waits. What it merges over and what it writes to Exim's files is read again under the lock.
 */
class EximConfigFreshUnderLockTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Setting::set('exim', json_encode(['smarthost_provider' => 'smtp', 'smtp_host' => 'mail.example.com', 'smtp_port' => '587']));
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_a_save_keeps_the_value_another_save_stored_while_it_waited(): void
    {
        // Read before the lock, as validation reads it.
        $this->assertSame('', Setting::getEximConfig()['smtp_username']);
        $this->storedMeanwhile(['smtp_username' => 'alice2']);

        $this->exim()->updateEximConfig(['smtp_password' => 'pwBob2']);

        Setting::flushCache();
        $stored = Setting::getEximConfig();
        $this->assertSame('alice2', $stored['smtp_username'], 'the parallel save was undone');
        $this->assertSame('pwBob2', $stored['smtp_password']);
    }

    public function test_a_rebuild_writes_what_is_stored_now(): void
    {
        $this->assertSame('mail.example.com', Setting::getEximConfig()['smtp_host']);
        $this->storedMeanwhile(['smtp_host' => 'relay.example.net']);
        $exim = $this->exim();

        $exim->rebuildEximConfig();

        $this->assertSame('relay.example.net', $exim->written['smtp_host'] ?? null);
    }

    /** @param  array<string, string>  $changes  stored by another process, behind this one's copy */
    private function storedMeanwhile(array $changes): void
    {
        $stored = json_decode((string) DB::table('settings')->where('name', 'exim')->value('value'), true);
        DB::table('settings')->where('name', 'exim')->update(['value' => json_encode([...$stored, ...$changes])]);
    }

    private function exim(): Exim
    {
        $system = $this->createStub(System::class);

        return new class ($system) extends Exim {
            /** @var array<string, string> */
            public array $written = [];

            protected function writeEximConfig(): void
            {
                $this->written = $this->eximConfig();
            }
        };
    }
}
