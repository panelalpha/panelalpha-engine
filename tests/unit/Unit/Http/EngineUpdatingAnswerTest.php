<?php

namespace Tests\Unit\Http;

use PHPUnit\Framework\TestCase;

/**
 * While an update replaces the code, a request is answered 503 before the autoloader runs, rather than loading half of
 * each release. index.php asks core/public/engine-updating.php.
 */
class EngineUpdatingAnswerTest extends TestCase
{
    private string $flag;

    protected function setUp(): void
    {
        parent::setUp();
        $guard = dirname(__DIR__, 4).'/core/public/engine-updating.php';
        if (! is_file($guard)) {
            $this->fail('index.php has no answer for a request during an update: core/public/engine-updating.php is missing.');
        }
        require_once $guard;
        $this->flag = sys_get_temp_dir().'/engine-updating-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        @unlink($this->flag);
        parent::tearDown();
    }

    public function test_an_api_or_mcp_request_during_an_update_is_a_503_naming_the_update(): void
    {
        touch($this->flag);

        foreach (['/api/projects', '/api/users', '/mcp'] as $uri) {
            $body = engine_update_refusal($this->flag, $uri, time());

            $this->assertNotNull($body, $uri);
            $this->assertSame('engine_updating', json_decode((string) $body, true)['code'] ?? null, $uri);
        }
    }

    public function test_without_an_update_and_for_the_site_password_checks_requests_are_served(): void
    {
        $this->assertNull(engine_update_refusal($this->flag, '/api/projects', time()));

        touch($this->flag);
        $this->assertNull(engine_update_refusal($this->flag, '/api/internal/site-password/shop/check', time()));
    }

    /** One an installer could not remove, because core was down when it ended, never keeps the API refusing. */
    public function test_a_flag_left_behind_stops_counting(): void
    {
        touch($this->flag, time() - ENGINE_UPDATING_SECONDS - 1);

        $this->assertNull(engine_update_refusal($this->flag, '/api/projects', time()));
    }
}
