<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\System\Services\Webserver;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/**
 * A plugin or theme `file` the project home does not hold is a 422 `file_not_found` on `file`, whether it is
 * missing, climbs out of the home with `../` or is an absolute path elsewhere on the host: none of them says more
 * about what is outside the home than a missing file does, and none reaches WP-CLI.
 */
class WpInstallFromProjectFileHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const HOME = '/home/alice';

    private ScriptedBroker $broker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->broker = new ScriptedBroker;
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->answer('account.isFile', '', 1);
        $this->makeUser('alice', ['template' => 'default', 'UID' => 1001, 'GID' => 1001]);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->uninstall();
        parent::tearDown();
    }

    /** @return array<string, array{string, string}> */
    public static function filesNotInTheHome(): array
    {
        $cases = [];
        foreach (['plugins', 'themes'] as $kind) {
            $cases["{$kind}: a missing file"] = [$kind, 'uploads/gone.zip'];
            $cases["{$kind}: a path that climbs out of the home"] = [$kind, '../../etc/passwd'];
            $cases["{$kind}: an absolute path outside the home"] = [$kind, '/etc/passwd'];
        }

        return $cases;
    }

    #[DataProvider('filesNotInTheHome')]
    public function test_a_file_the_home_does_not_hold_is_a_file_not_found_on_file(string $kind, string $file): void
    {
        $response = $this->postJson("/api/projects/alice/wp/{$kind}/install", ['file' => $file]);

        $response->assertStatus(422);
        $this->assertSame([[
            'field' => 'file',
            'code' => 'file_not_found',
            'message' => "File '{$file}' not found in project 'alice'.",
        ]], $this->problems($response));
        $this->assertNotContains('account.fileStream', $this->broker->actions());
    }

    public function test_an_absolute_path_outside_the_home_is_looked_for_inside_it(): void
    {
        $this->postJson('/api/projects/alice/wp/plugins/install', ['file' => '/etc/passwd'])->assertStatus(422);

        $this->assertSame([['1001', '1001', self::HOME.'/etc/passwd']], $this->broker->valuesOf('account.isFile'));
    }

    public function test_a_path_that_climbs_out_of_the_home_asks_the_broker_nothing(): void
    {
        $this->postJson('/api/projects/alice/wp/plugins/install', ['file' => '../../etc/passwd'])->assertStatus(422);

        $this->assertSame([], $this->broker->requests());
    }

    /** @return list<array<string, mixed>> */
    private function problems(TestResponse $response): array
    {
        return array_map(
            static fn (array $problem): array => array_intersect_key($problem, array_flip(['field', 'code', 'message'])),
            $response->json('problems') ?? [],
        );
    }
}
