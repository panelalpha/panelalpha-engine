<?php

namespace Tests\Unit\System\Project\Dind;

use App\System\Project\Dind\PushedLoginNames;
use PHPUnit\Framework\TestCase;

class PushedLoginNamesTest extends TestCase
{
    public function test_names_with_one_answer_change(): void
    {
        $names = new PushedLoginNames;
        $names->add('stg_crm', 'live_crm');
        $names->add('stg_crm', 'live_crm');
        $names->add('stg_web', 'live_web');
        $names->login('stg_crm', 'stg_web');

        $this->assertSame(['stg_crm' => 'live_crm', 'stg_web' => 'live_web'], $names->names());
        $this->assertNull($names->warning('stg', 'live'));
    }

    public function test_a_name_that_stays_keeps_everything_that_signs_in_with_it_and_nothing_else(): void
    {
        $names = new PushedLoginNames;
        foreach (['stg_a' => 'live_a', 'stg_b' => 'live_b', 'stg_c' => 'live_c', 'stg_u' => 'live_u', 'stg_v' => 'live_v'] as $from => $to) {
            $names->add($from, $to);
        }
        $names->login('stg_a', 'stg_u');
        $names->login('stg_b', 'stg_u');
        $names->login('stg_c', 'stg_v');
        $names->keep('stg_b', 'no access');

        $this->assertSame(['stg_c' => 'live_c', 'stg_v' => 'live_v'], $names->names());
        $this->assertSame(
            "The pushed files still name stg's 'stg_b', 'stg_u', 'stg_a': no access. Put that right on live and push again, or change the names in live's settings.",
            $names->warning('stg', 'live')
        );
    }

    public function test_a_name_with_two_answers_stays(): void
    {
        $names = new PushedLoginNames;
        $names->add('stg_crm', 'live_prod');
        $names->add('stg_crm', 'live_crm');

        $this->assertSame([], $names->names());
        $this->assertStringContainsString("'stg_crm' is 'live_prod' and 'live_crm' there", (string) $names->warning('stg', 'live'));
    }

    public function test_a_name_that_stays_and_holds_one_that_changes_is_guarded_from_the_change(): void
    {
        $names = new PushedLoginNames;
        $names->add('stg_crm', 'live_crm');
        $names->add('stg_crm_new', 'live_crm_new');
        $names->keepCovered('stg_crm_new', 'not there');

        $this->assertSame(['stg_crm' => 'live_crm', 'stg_crm_new' => 'stg_crm_new'], $names->names());
        $this->assertNull($names->warning('stg', 'live'), 'the caller warns about that one itself');
    }
}
