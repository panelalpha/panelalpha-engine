<?php

namespace Tests\Unit\Cron;

use App\Lib\Helpers\CronSchedule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * crond takes a step only after `*` or a range. A step after a bare value (`5/2`) makes it refuse the line,
 * and a refused line makes it read none of the account's crontab: every other job stops with no error
 * anywhere. The grammar below is what crond of the project image accepted and refused.
 */
class CronScheduleStepBaseTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function refused(): array
    {
        return [
            'step after a number' => ['minute', '5/2'],
            'step after zero' => ['minute', '0/1'],
            'step after the last list element' => ['minute', '1,2/3'],
            'step after an hour' => ['hour', '5/2'],
            'step after a weekday name' => ['day_of_week', 'mon/2'],
            'step after a month name' => ['month', 'jan/2'],
            'step after a named month range' => ['month', 'jan-mar/2'],
            // `0/5` would stop every job of the account.
            'minute 0/5' => ['minute', '0/5'],
            'hour 0/5' => ['hour', '0/5'],
            'day of month 1/5' => ['day_of_month', '1/5'],
            'month 1/2' => ['month', '1/2'],
            'day of week 0/2' => ['day_of_week', '0/2'],
            'step after a value in a list' => ['minute', '*/10,0/5'],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_step_crond_refuses_is_refused(string $field, string $value): void
    {
        $this->assertNotSame([], CronSchedule::fieldErrors($field, $value), "{$field} '{$value}' was accepted");
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function accepted(): array
    {
        return [
            'step after a star' => ['minute', '*/2'],
            'step after a range' => ['minute', '1-5/2'],
            'step wider than its range' => ['minute', '1-5/10'],
            'step after a one-value range' => ['minute', '5-5/2'],
            'step after a weekday range' => ['day_of_week', 'mon-fri/2'],
            'plain value' => ['minute', '5'],
            'plain name' => ['month', 'jan'],
        ];
    }

    #[DataProvider('accepted')]
    public function test_a_step_crond_accepts_is_accepted(string $field, string $value): void
    {
        $this->assertSame([], CronSchedule::fieldErrors($field, $value));
    }
}
