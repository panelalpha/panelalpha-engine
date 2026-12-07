<?php

namespace Tests\Integration\Deploy\Platform\RecipeSource;

use App\Lib\Deploy\Platform\RecipeSource\GitRecipeFetcher;
use App\Lib\Deploy\Platform\RecipeSource\RecipeFetchFailed;
use App\Lib\Deploy\Platform\RecipeSource\RecipeStore;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function test_a_missing_repository_reads_as_not_found_without_gits_prefix(): void
    {
        try {
            $this->fetcher()->head('file://'.$this->dir.'/missing', 'master');
            $this->fail('A missing repository was read.');
        } catch (RecipeFetchFailed $e) {
            $this->assertStringContainsString('was not found, or it is private.', $e->getMessage());
            $this->assertStringNotContainsString('fatal:', $e->getMessage());
        }
    }

    public function test_a_source_that_never_answers_is_given_up_on_at_the_check_timeout(): void
    {
        // Accepts connections into the backlog and never answers: what a host dropping replies looks like to git.
        $server = stream_socket_server('tcp://localhost:0', $errno, $error);
        $this->assertNotFalse($server, $error);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        $started = microtime(true);

        try {
            (new GitRecipeFetcher(60, 1024 * 1024, ['http'], 1))->head("http://localhost:{$port}/recipes", 'master');
            $this->fail('A source that never answered was read.');
        } catch (RecipeFetchFailed $e) {
            $this->assertSame("Could not check http://localhost:{$port}/recipes: localhost did not answer within 1 s.", $e->getMessage());
        } finally {
            fclose($server);
        }
        $this->assertLessThan(10, microtime(true) - $started);
    }

    public function test_a_timed_out_check_also_stops_the_helper_git_started(): void
    {
        // Stands in for git whose git-remote-http hangs in connect() to a host dropping packets: a child that keeps
        // the output pipes open after its parent is stopped.
        $git = $this->dir.'/git';
        file_put_contents($git, "#!/bin/sh\nsleep 30 &\nsleep 30\n");
        chmod($git, 0755);
        $started = microtime(true);

        try {
            (new GitRecipeFetcher(60, 1024 * 1024, ['https'], 1, $git))->head('https://recipes.example.test/recipes', 'master');
            $this->fail('A check that never finished was read.');
        } catch (RecipeFetchFailed $e) {
            $this->assertSame('Could not check https://recipes.example.test/recipes: recipes.example.test did not answer within 1 s.', $e->getMessage());
        }
        $this->assertLessThan(8, microtime(true) - $started, 'The run waited for the helper instead of stopping it.');
    }

    public function test_a_refused_connection_names_the_host_not_the_command(): void
    {
        $server = stream_socket_server('tcp://localhost:0', $errno, $error);
        $this->assertNotFalse($server, $error);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        fclose($server);

        try {
            (new GitRecipeFetcher(60, 1024 * 1024, ['http'], 10))->head("http://localhost:{$port}/recipes", 'master');
            $this->fail('A refused connection was read.');
        } catch (RecipeFetchFailed $e) {
            $this->assertSame("Could not check http://localhost:{$port}/recipes: localhost is unreachable (the connection was refused or dropped).", $e->getMessage());
        }
    }

    /** @return array<string, array{string, string}> */
    public static function gitErrors(): array
    {
        $url = 'https://github.com/panelalpha/panelalpha-engine-recipes';

        return [
            'no DNS' => ["fatal: unable to access '{$url}/': Could not resolve host: github.com", 'github.com could not be resolved (no DNS answer).'],
            'timed out' => ["fatal: unable to access '{$url}/': Failed to connect to github.com port 443 after 130001 ms: Connection timed out", 'github.com did not answer in time.'],
            'refused' => ["fatal: unable to access '{$url}/': Failed to connect to github.com port 443 after 1 ms: Couldn't connect to server", 'github.com is unreachable (the connection was refused or dropped).'],
            'stalled' => ["fatal: unable to access '{$url}/': Operation too slow. Less than 1000 bytes/sec transferred the last 20 seconds", 'the transfer from github.com stalled.'],
            'private' => ["fatal: could not read Username for 'https://github.com': terminal prompts disabled", 'the repository was not found, or it is private.'],
            'not found' => ["remote: Repository not found.\nfatal: repository '{$url}/' not found", 'the repository was not found, or it is private.'],
            'certificate' => ["fatal: unable to access '{$url}/': SSL certificate problem: unable to get local issuer certificate", 'the TLS connection to github.com failed (certificate or handshake).'],
            'anything else' => ["warning: something\nfatal: protocol error: bad pack header", 'protocol error: bad pack header.'],
            'nothing said' => ['', 'git exited with code 128.'],
        ];
    }

    #[DataProvider('gitErrors')]
    public function test_git_errors_read_as_one_sentence(string $stderr, string $expected): void
    {
        $this->assertSame($expected, GitRecipeFetcher::explain($stderr, 'https://github.com/panelalpha/panelalpha-engine-recipes', 128));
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
