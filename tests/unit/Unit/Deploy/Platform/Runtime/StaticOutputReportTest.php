<?php

namespace Tests\Unit\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Runtime\StaticOutputReport;
use PHPUnit\Framework\TestCase;

/**
 * The deploy log line a static build that wrote no index.html leaves: what it wrote, where the project's own
 * page is, and what a static site needs. The failure line itself is not built here — Monitoring groups by it.
 */
class StaticOutputReportTest extends TestCase
{
    public function test_a_build_that_wrote_assets_beside_the_page_names_them_and_the_root_page(): void
    {
        $report = $this->report(['main.js', 'main.js.map'], true, ['index.html']);

        $this->assertSame(
            'The build wrote dist/main.js, dist/main.js.map, but no index.html. '
            .'The project keeps its own index.html in the project root, not in dist/. '
            .'Nothing in dist/ can be served as a static site: build the page\'s index.html into dist/, '
            .'or deploy the project with a strategy that runs its own server.',
            $report
        );
    }

    public function test_a_build_that_created_no_output_directory_is_named_as_such(): void
    {
        $report = $this->report([], false, ['index.html']);

        $this->assertStringStartsWith('The build created no dist/. The project keeps its own index.html in the project root, not in dist/.', $report);
    }

    public function test_a_project_with_no_page_anywhere_says_so(): void
    {
        $report = $this->report(['main.js'], true, []);

        $this->assertStringContainsString('The project has no index.html outside dist/ either.', $report);
    }

    public function test_a_page_in_a_source_directory_is_named_by_that_directory(): void
    {
        $report = $this->report([], true, ['public/index.html']);

        $this->assertStringContainsString('The project keeps its own index.html in public/, not in dist/.', $report);
    }

    public function test_an_empty_output_directory_is_not_reported_as_files(): void
    {
        $report = $this->report(['', '.', '..'], true, ['index.html']);

        $this->assertStringStartsWith('The build left dist/ empty.', $report);
    }

    /** A Next/Vite workspace writes dozens of chunks; the line stays readable and says how many it left out. */
    public function test_a_bundlers_many_files_are_counted_not_listed(): void
    {
        $report = $this->report(
            ['a.js', 'b.js', 'c.js', 'd.js', 'e.js', 'f.js', 'g.js', 'h.js'],
            true,
            []
        );

        $this->assertStringContainsString(
            'The build wrote dist/a.js, dist/b.js, dist/c.js, dist/d.js, dist/e.js, dist/f.js and 2 more, but no index.html.',
            $report
        );
    }

    /** The `static` strategy looks for the page at the root itself, so it has no page hint and no dist to name. */
    public function test_the_root_strategy_reports_the_root_page(): void
    {
        $report = StaticOutputReport::describe('.', [], true, static fn (string $relative): bool => false);

        $this->assertSame(
            'The project has no index.html at its root. '
            .'A static site needs an index.html at the project root: build one into the checkout, '
            .'or deploy the project with a strategy that runs its own server.',
            $report
        );
    }

    /**
     * A framework that builds its pages from sources has no index.html to point at: the note says where the pages are
     * and what to change, in place of the two index.html sentences.
     */
    public function test_a_pages_note_replaces_the_index_html_sentences(): void
    {
        $note = 'The astro.config at the repository root has no src/pages, so Astro built 0 pages.';
        $report = StaticOutputReport::describe('dist', [], true, static fn (string $relative): bool => false, $note);

        $this->assertSame('The build left dist/ empty. '.$note, $report);
    }

    /**
     * @param  list<string>  $written
     * @param  list<string>  $project  files of the project, relative to its root
     */
    private function report(array $written, bool $outputExists, array $project): string
    {
        $files = array_fill_keys($project, true);

        return StaticOutputReport::describe('dist', $written, $outputExists, static fn (string $relative): bool => isset($files[$relative]));
    }
}
