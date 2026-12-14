<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Mail\EximFailureLog;
use Tests\TestCase;

/** GET /system/mail/failures: what the relay failed, as the API answers it. */
class SystemMailFailuresHttpTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(Authenticate::class);
        $this->dir = sys_get_temp_dir().'/exim-failures-http-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->app->instance(EximFailureLog::class, new EximFailureLog($this->dir));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    private function log(string $contents): void
    {
        file_put_contents($this->dir.'/mainlog', $contents);
    }

    public function test_the_failures_since_a_time_are_answered_with_what_was_read(): void
    {
        $recent = gmdate('Y-m-d H:i:s', time() - 60);
        $this->log(gmdate('Y-m-d H:i:s', time() - 7200)." 1aaaaa-000001-AA ** old@example.com: Unrouteable address\n"
            ."{$recent} 1bbbbb-000002-BB <= no-reply@x.panelalpha.direct H=(core) P=esmtp S=10\n"
            ."{$recent} 1bbbbb-000002-BB ** dead@example.com R=dnslookup T=remote_smtp: SMTP error from remote mail server after RCPT TO:<dead@example.com>: 550 5.1.1 User unknown\n");
        $since = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);

        $response = $this->getJson('/api/system/mail/failures?since='.urlencode($since))->assertOk();

        $this->assertSame([[
            'time' => gmdate(DATE_ATOM, strtotime($recent.' UTC')),
            'id' => '1bbbbb-000002-BB',
            'sender' => 'no-reply@x.panelalpha.direct',
            'recipient' => 'dead@example.com',
            'error' => 'SMTP error from remote mail server after RCPT TO:<dead@example.com>: 550 5.1.1 User unknown',
            'status' => 'failed',
        ]], $response->json('data'));
        $this->assertSame(['since' => gmdate(DATE_ATOM, strtotime($since)), 'limit' => EximFailureLog::DEFAULT_LIMIT, 'log' => 'readable'], $response->json('meta'));
    }

    public function test_unix_seconds_and_a_limit_are_taken(): void
    {
        $t = gmdate('Y-m-d H:i:s', time() - 10);
        $this->log("{$t} 1aaaaa-000001-AA ** a@example.com: Unrouteable address\n{$t} 1aaaaa-000002-AA ** b@example.com: Unrouteable address\n");

        $response = $this->getJson('/api/system/mail/failures?since='.(time() - 3600).'&limit=1')->assertOk();

        $this->assertSame(['b@example.com'], array_column($response->json('data'), 'recipient'));
        $this->assertSame(1, $response->json('meta.limit'));
    }

    public function test_without_since_the_last_seven_days_are_read(): void
    {
        $response = $this->getJson('/api/system/mail/failures')->assertOk();

        $this->assertEqualsWithDelta(time() - EximFailureLog::DEFAULT_WINDOW_SECONDS, strtotime($response->json('meta.since')), 5);
        $this->assertSame('missing', $response->json('meta.log'));
        $this->assertSame([], $response->json('data'));
    }

    /** `since[]=1` was a 500: the time check read the list as a string. */
    public function test_a_since_that_is_not_one_value_is_refused(): void
    {
        foreach (['since[]=1', 'since[a]=1'] as $query) {
            $response = $this->getJson('/api/system/mail/failures?'.$query)->assertStatus(422);

            $this->assertContains('since_invalid', array_column((array) $response->json('problems'), 'code'), $query);
        }
    }

    public function test_a_since_or_limit_it_cannot_read_is_refused(): void
    {
        foreach (['since=yesterday', 'since=2026-12-06', 'since=2026-13-45T00:00:00Z', 'limit=0', 'limit='.(EximFailureLog::MAX_LIMIT + 1), 'limit=x'] as $query) {
            $this->getJson('/api/system/mail/failures?'.$query)->assertStatus(422);
        }
    }
}
