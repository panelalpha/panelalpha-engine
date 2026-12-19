<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\Setting;
use App\System;
use App\System\Services\Exim;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** `PUT /system/exim-config` with `{}` or `null` answered 200 `data: []` and rewrote and applied the config for nothing. */
class EximConfigEmptySaveTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Setting::set('exim', json_encode(['smarthost_provider' => 'smtp', 'smtp_host' => 'smtp.example.com', 'smtp_port' => '587', 'smtp_password' => 'hunter2']));
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_an_empty_save_answers_the_stored_config_and_writes_nothing(): void
    {
        $exim = $this->recordingExim();
        $read = $this->getJson('/api/system/exim-config')->assertOk()->json('data');

        foreach (['{}', 'null', '{"clear_secrets":[]}'] as $body) {
            $data = $this->call('PUT', '/api/system/exim-config', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body)
                ->assertOk()
                ->json('data');

            $this->assertSame($read, $data, $body);
        }
        $this->assertSame(0, $exim->writes);
        $this->assertStringNotContainsString('hunter2', (string) json_encode($read));
    }

    private function recordingExim(): Exim
    {
        $system = $this->createStub(System::class);
        $exim = new class ($system) extends Exim {
            public int $writes = 0;

            protected function writeEximConfig(): void
            {
                $this->writes++;
            }
        };
        $system->method('exim')->willReturn($exim);
        $this->app->instance(System::class, $system);

        return $exim;
    }
}
