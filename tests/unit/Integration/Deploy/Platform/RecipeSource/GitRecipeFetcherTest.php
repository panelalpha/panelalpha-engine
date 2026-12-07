<?php

namespace Tests\Integration\Deploy\Platform\RecipeSource;

use App\Lib\Deploy\Platform\RecipeSource\GitRecipeFetcher;
use App\Lib\Deploy\Platform\RecipeSource\RecipeFetchFailed;
use App\Lib\Deploy\Platform\RecipeSource\RecipeStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** The fetcher against a repository on disk, served over file:// in place of https. */
class GitRecipeFetcherTest extends TestCase
{
    private string $dir = '';

    private string $repo = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/recipe-fetch-'.bin2hex(random_bytes(6));
        $this->repo = $this->dir.'/recipes';
        mkdir($this->repo.'/github.com/acme/app', 0755, true);
        file_put_contents($this->repo.'/github.com/acme/app/panelalpha.yaml', "id: acme-app\nlabel: App\nstrategy: static\n");
        file_put_contents($this->repo.'/README.md', "recipes\n");
        $this->git(['init', '-q', '-b', 'master']);
        $this->git(['add', '-A']);
        $this->git(['-c', 'user.name=t', '-c', 'user.email=t@example.test', 'commit', '-q', '-m', 'recipes']);
    }

    protected function tearDown(): void
    {
        RecipeStore::removeTree($this->dir);
        parent::tearDown();
    }

    public function test_the_head_is_the_branch_commit(): void
    {
        $this->assertSame($this->commit(), $this->fetcher()->head($this->url(), 'master'));
    }

    public function test_a_missing_branch_fails(): void
    {
        $this->expectException(RecipeFetchFailed::class);
        $this->expectExceptionMessage("no branch '2.5'");

        $this->fetcher()->head($this->url(), '2.5');
    }

    public function test_an_unreachable_repository_fails(): void
    {
        $this->expectException(RecipeFetchFailed::class);

        $this->fetcher()->head('file://'.$this->dir.'/missing', 'master');
    }

    public function test_a_fetch_writes_the_files_without_the_repository_metadata(): void
    {
        $target = $this->dir.'/target';
        mkdir($target);

        $commit = $this->fetcher()->fetch($this->url(), 'master', $target);

        $this->assertSame($this->commit(), $commit);
        $this->assertFileExists($target.'/github.com/acme/app/panelalpha.yaml');
        $this->assertDirectoryDoesNotExist($target.'/.git');
    }

    public function test_only_the_allowed_transports_are_used(): void
    {
        $target = $this->dir.'/target';
        mkdir($target);

        $this->expectException(RecipeFetchFailed::class);

        (new GitRecipeFetcher)->fetch($this->url(), 'master', $target);
    }

    public function test_a_download_over_the_size_cap_is_stopped(): void
    {
        file_put_contents($this->repo.'/big.bin', random_bytes(2 * 1024 * 1024));
        $this->git(['add', '-A']);
        $this->git(['-c', 'user.name=t', '-c', 'user.email=t@example.test', 'commit', '-q', '-m', 'big']);
        $target = $this->dir.'/target';
        mkdir($target);

        $this->expectException(RecipeFetchFailed::class);
        $this->expectExceptionMessage('larger than');

        (new GitRecipeFetcher(60, 1024 * 1024, ['file']))->fetch($this->url(), 'master', $target);
    }

    private function fetcher(): GitRecipeFetcher
    {
        return new GitRecipeFetcher(60, 64 * 1024 * 1024, ['file']);
    }

    private function url(): string
    {
        return 'file://'.$this->repo;
    }

    private function commit(): string
    {
        return trim($this->git(['rev-parse', 'HEAD']));
    }

    /** @param  list<string>  $args */
    private function git(array $args): string
    {
        $process = new Process(['git', ...$args], $this->repo, ['GIT_CONFIG_NOSYSTEM' => '1']);
        $process->mustRun();

        return $process->getOutput();
    }
}
