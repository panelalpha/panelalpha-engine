<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Mail\EximFailureLog;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** `since=2026-02-30T00:00:00Z` answered 200 filtered from March 2; a date or time that does not exist is a 422. */
class SystemMailFailuresSinceDateTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(Authenticate::class);
        $this->dir = sys_get_temp_dir().'/exim-failures-since-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir.'/mainlog', '');
        $this->app->instance(EximFailureLog::class, new EximFailureLog($this->dir));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    /** @return array<string, array{0: string}> */
    public static function impossible(): array
    {
        return [
            'February 30' => ['2026-02-30T00:00:00Z'],
            'month and day zero' => ['2026-00-00T00:00:00Z'],
            'April 31' => ['2026-04-31T00:00:00Z'],
            'hour 24' => ['2026-12-06T24:00:00Z'],
            'second 60' => ['2026-12-06T23:59:60Z'],
            'minute 60' => ['2026-12-06T23:60:00Z'],
            'offset hour 24' => ['2026-12-06T10:00:00+24:00'],
            'offset minute 60' => ['2026-12-06T10:00:00+01:60'],
            'seconds past year 9999' => ['999999999999'],
        ];
    }

    #[DataProvider('impossible')]
    public function test_a_date_or_time_that_does_not_exist_is_refused(string $since): void
    {
        $this->getJson('/api/system/mail/failures?since='.urlencode($since))->assertStatus(422);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function real(): array
    {
        return [
            'leap day' => ['2028-02-29T00:00:00Z', '2028-02-29T00:00:00+00:00'],
            'last second of a day' => ['2026-12-06T23:59:59Z', '2026-12-06T23:59:59+00:00'],
            'offset' => ['2026-12-06 10:30+02:00', '2026-12-06T08:30:00+00:00'],
            'last second of year 9999' => ['253402300799', '9999-12-31T23:59:59+00:00'],
        ];
    }

    #[DataProvider('real')]
    public function test_a_real_date_is_read_as_it_is(string $since, string $meta): void
    {
        $this->getJson('/api/system/mail/failures?since='.urlencode($since))
            ->assertOk()
            ->assertJsonPath('meta.since', $meta);
    }
}
