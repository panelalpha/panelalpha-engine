<?php

namespace Tests\Unit\System\Project\Dind;

use App\System\Project\Dind\ConfiguredOutput;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The folders the `output-directory` setting and vercel.json or netlify.toml point a build at are cleaned before it as
 * the recipe's are, but only where git tracks nothing: a Vite project's `public/` holds sources.
 */
class ConfiguredOutputTest extends TestCase
{
    private string $dir = '';

    /** @var list<list<string>> */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pa-configured-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    public function test_the_settings_folder_git_tracks_nothing_in_is_cleaned(): void
    {
        $this->assertSame(['site' => []], $this->configured([])->foldersToClean([], './site/', $this->dir, ''));
        $this->assertSame([['site']], $this->asked);
    }

    public function test_a_folder_git_tracks_a_file_in_is_kept(): void
    {
        file_put_contents($this->dir.'/vercel.json', '{"outputDirectory":"public"}');

        $this->assertSame([], $this->configured(['public/robots.txt'])->foldersToClean([], null, $this->dir, ''));
    }

    public function test_the_platform_files_folder_is_asked_about_below_the_app_root(): void
    {
        file_put_contents($this->dir.'/netlify.toml', "[build]\npublish = \"build\"\n");

        $this->assertSame(['build' => []], $this->configured([])->foldersToClean([], null, $this->dir, 'apps/web'));
        $this->assertSame([['apps/web/build']], $this->asked);
    }

    public function test_the_recipes_own_folder_is_kept_when_the_setting_names_a_folder_git_tracks(): void
    {
        $recipe = ['public' => [], '.cache' => []];

        $this->assertSame(['.cache' => []], $this->configured(['public/favicon.ico'])->foldersToClean($recipe, 'public', $this->dir, ''));
        $this->assertEquals($recipe, $this->configured([])->foldersToClean($recipe, 'public', $this->dir, ''));
        $this->assertSame(['.next' => ['cache']], $this->configured(null)->foldersToClean(['.next' => ['cache']], null, $this->dir, ''));
    }

    public function test_without_a_repository_to_ask_nothing_is_cleaned(): void
    {
        $this->assertSame([], $this->configured(null)->foldersToClean([], 'site', $this->dir, ''));
    }

    public function test_the_app_itself_or_a_way_out_of_it_is_never_asked_about(): void
    {
        foreach (['.', './', '', '../site', '/'] as $setting) {
            $this->assertSame([], $this->configured([])->foldersToClean([], $setting, $this->dir, ''), $setting);
        }
        $this->assertSame([], $this->asked);
    }

    /** @param  ?list<string>  $tracked  what git answers for every question, null for no repository */
    private function configured(?array $tracked): ConfiguredOutput
    {
        return new ConfiguredOutput(function (array $paths) use ($tracked): ?array {
            $this->asked[] = $paths;

            return $tracked;
        });
    }
}
