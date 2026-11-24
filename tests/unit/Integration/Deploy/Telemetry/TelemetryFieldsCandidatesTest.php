<?php

namespace Tests\Integration\Deploy\Telemetry;

use App\Lib\Deploy\Detect\PlaceholderPage;
use App\Lib\Deploy\Telemetry\TelemetryFields;
use App\System;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingSystem;
use Tests\TestCase;

/** The recipes a report lists are read off the tree the user shipped, not the placeholder a deploy left beside it. */
class TelemetryFieldsCandidatesTest extends TestCase
{
    use InMemoryDatabase;

    private string $home;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->home = sys_get_temp_dir().'/pa-telemetry-candidates-'.bin2hex(random_bytes(4));
        mkdir($this->home.'/project', 0777, true);
        $this->app->instance(System::class, new class($this->home) extends RecordingSystem
        {
            public function __construct(private readonly string $home) {}

            public function projectHomeDirPath(string $username): string
            {
                return $this->home;
            }
        });
        $this->makeUser('alice');
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->home));
        parent::tearDown();
    }

    public function test_the_engines_placeholder_index_is_no_static_candidate(): void
    {
        $this->write('README.md', "# a desktop app\n");
        $this->write('index.html', '<title>'.PlaceholderPage::NOT_CONFIGURED_TITLE.'</title>');

        $this->assertNotContains('static', (new TelemetryFields('alice'))->candidates());
    }

    public function test_an_index_the_user_shipped_is_a_static_candidate(): void
    {
        $this->write('index.html', '<title>My site</title>');

        $this->assertContains('static', (new TelemetryFields('alice'))->candidates());
    }

    private function write(string $name, string $contents): void
    {
        file_put_contents($this->home.'/project/'.$name, $contents);
    }
}
