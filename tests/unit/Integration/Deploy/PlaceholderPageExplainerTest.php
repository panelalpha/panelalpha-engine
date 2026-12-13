<?php

namespace Tests\Integration\Deploy;

use App\Lib\Deploy\Health\Explainers\PlaceholderPageExplainer;
use App\Lib\Deploy\Health\ProbedResponse;
use App\Lib\Deploy\Platform\ProjectContext;
use PHPUnit\Framework\TestCase;

/**
 * A git project nothing recognised was warned "Check the deploy log for the detected project type", and that log said
 * only "Unknown": the warning names what ~/project holds, and the deploy log gets the same line with the reason.
 */
class PlaceholderPageExplainerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/pa-placeholder-explainer-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
        parent::tearDown();
    }

    public function test_the_warning_of_an_unrecognised_project_names_what_it_holds_and_where_the_reason_is(): void
    {
        file_put_contents($this->dir . '/README', "Hello World!\n");

        $explanation = (new PlaceholderPageExplainer())->explain(ProjectContext::at($this->dir), ProbedResponse::none('http://example.test/'));

        $this->assertSame(
            '~/project holds 1 entry at its top level, so an application was uploaded and no recipe recognised it (README).',
            $explanation['detail'],
        );
        $this->assertStringContainsString('the warnings after it give the reason', $explanation['fix']);
    }

    public function test_the_deploy_log_line_names_the_first_entries_and_counts_the_rest(): void
    {
        foreach (range(1, 10) as $n) {
            file_put_contents(sprintf('%s/f%02d.txt', $this->dir, $n), 'x');
        }
        file_put_contents($this->dir . '/.hidden', 'x');

        $this->assertSame(
            '~/project holds 10 entries at its top level: f01.txt, f02.txt, f03.txt, f04.txt, f05.txt, f06.txt, f07.txt, f08.txt and 2 more.',
            PlaceholderPageExplainer::holding($this->dir),
        );
    }

    public function test_the_deploy_log_line_of_an_empty_project_says_it_is_empty(): void
    {
        $this->assertSame('~/project is empty.', PlaceholderPageExplainer::holding($this->dir));
    }
}
