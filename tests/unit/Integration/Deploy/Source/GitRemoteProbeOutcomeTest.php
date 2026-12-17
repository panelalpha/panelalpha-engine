<?php

namespace Tests\Integration\Deploy\Source;

use App\Lib\Deploy\Source\GitProbeResult;
use App\Lib\Deploy\Source\GitRefsUnavailableException;
use App\Lib\Deploy\Source\GitRemoteProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\GitRemoteProbeOutcomeFixtures;

/**
 * How the probe reads each answer ls-remote can give, with `run()` faked: the outcome,
 * the problem it reports, how often it asks, and that a credential helper never outlives it.
 */
class GitRemoteProbeOutcomeTest extends TestCase
{
    use GitRemoteProbeOutcomeFixtures;

    /**
     * @param array{timedOut: bool, ok: bool, stderr: string} $answer
     * @param ?array<string, mixed> $problem
     */
    #[DataProvider('answers')]
    public function test_each_answer_is_read_the_same_way(
        array $answer,
        ?string $token,
        int $attempts,
        string $outcome,
        int $runs,
        ?array $problem
    ): void {
        $probe = $this->probe($answer, $attempts);

        $result = $probe->check('git_repo', self::URL, $token);

        $this->assertSame($outcome, $result->outcome);
        $this->assertSame($problem, $result->problem);
        $this->assertCount($runs, $probe->commands);
    }

    public static function answers(): array
    {
        $timedOut = ['timedOut' => true, 'ok' => false, 'stderr' => ''];
        $refused = static fn (string $stderr): array => ['timedOut' => false, 'ok' => false, 'stderr' => $stderr];
        $reset = $refused("fatal: unable to access 'https://example.test/o/r.git/': Recv failure: Connection reset by peer");
        // A forge that answers a gone or private repository with a bare 404 leaves only git's own line to go on.
        $gone = $refused("remote: Not Found\nfatal: repository 'https://example.test/o/r.git/' not found");

        return [
            'timed out twice' => [$timedOut, null, 2, 'unchecked', 2, [
                'field' => 'git_repo',
                'code' => 'git_repo_timeout',
                'message' => 'example.test did not answer within 7s (2 attempts). This says nothing about whether the repository exists or is public: it was not checked, so nothing was created. Retry; if it keeps timing out, the host is down or slow to reach from this engine.',
                'retryable' => true,
            ]],
            'timed out once' => [$timedOut, null, 1, 'unchecked', 1, [
                'field' => 'git_repo',
                'code' => 'git_repo_timeout',
                'message' => 'example.test did not answer within 7s. This says nothing about whether the repository exists or is public: it was not checked, so nothing was created. Retry; if it keeps timing out, the host is down or slow to reach from this engine.',
                'retryable' => true,
            ]],
            'answered' => [['timedOut' => false, 'ok' => true, 'stderr' => ''], null, 2, 'verified', 1, null],
            'unreachable' => [$refused('fatal: unable to access: Could not resolve host: example.test'), null, 2, 'unchecked', 1, [
                'field' => 'git_repo',
                'code' => 'git_repo_unreachable',
                'message' => 'Could not reach example.test. The engine must be able to open an HTTPS connection to it.',
                'retryable' => true,
            ]],
            'auth with token' => [$refused('remote: HTTP Basic: Access denied'), 'tok', 2, 'refused', 1, [
                'field' => 'git_token',
                'code' => 'git_token_rejected',
                'message' => 'The token was refused by example.test. Check it has not expired and that it grants read access to this repository.',
            ]],
            'auth without token' => [$refused('fatal: could not read Username for https://example.test'), null, 2, 'refused', 1, [
                'field' => 'git_repo',
                'code' => 'git_repo_requires_token',
                'message' => 'This repository is private, or does not exist. Send a token that can read it, or check the address.',
            ]],
            'missing without token' => [$refused('remote: Repository not found.'), null, 2, 'refused', 1, [
                'field' => 'git_repo',
                'code' => 'git_repo_requires_token',
                'message' => 'This repository is private, or does not exist. Send a token that can read it, or check the address.',
            ]],
            'missing with token' => [$refused('remote: Repository not found.'), 'tok', 2, 'refused', 1, [
                'field' => 'git_repo',
                'code' => 'git_repo_not_found',
                'message' => 'No such repository on example.test, or the token cannot see it.',
            ]],
            'gone repository with token' => [$gone, 'tok', 2, 'refused', 1, [
                'field' => 'git_repo',
                'code' => 'git_repo_not_found',
                'message' => 'No such repository on example.test, or the token cannot see it.',
            ]],
            'gone repository without token' => [$gone, null, 2, 'refused', 1, [
                'field' => 'git_repo',
                'code' => 'git_repo_requires_token',
                'message' => 'This repository is private, or does not exist. Send a token that can read it, or check the address.',
            ]],
            'a missing branch is not a missing repository' => [$refused("fatal: Remote branch 'main' not found in upstream origin"), 'tok', 2, 'refused', 1, [
                'field' => 'git_repo',
                'code' => 'git_repo_unreadable',
                'message' => "The repository could not be read: fatal: Remote branch 'main' not found in upstream origin",
            ]],
            'connection reset twice' => [$reset, null, 2, 'unchecked', 2, [
                'field' => 'git_repo',
                'code' => 'git_repo_interrupted',
                'message' => "The connection to example.test was cut before it answered (2 attempts): fatal: unable to access 'https://example.test/o/r.git/': Recv failure: Connection reset by peer. This says nothing about whether the repository exists or is public: it was not checked, so nothing was created. Retry; if it keeps happening, the network between this engine and example.test is dropping connections.",
                'retryable' => true,
            ]],
            'http2 stream cut once' => [$refused('error: RPC failed; curl 92 HTTP/2 stream 0 was not closed cleanly: CANCEL (err 8)'), 'tok', 1, 'unchecked', 1, [
                'field' => 'git_repo',
                'code' => 'git_repo_interrupted',
                'message' => 'The connection to example.test was cut before it answered: error: RPC failed; curl 92 HTTP/2 stream 0 was not closed cleanly: CANCEL (err 8). This says nothing about whether the repository exists or is public: it was not checked, so nothing was created. Retry; if it keeps happening, the network between this engine and example.test is dropping connections.',
                'retryable' => true,
            ]],
            'an HTTP error is an answer, not a cut' => [$refused('error: RPC failed; HTTP 500 curl 22 The requested URL returned error: 500'), null, 2, 'refused', 1, [
                'field' => 'git_repo',
                'code' => 'git_repo_unreadable',
                'message' => 'The repository could not be read: error: RPC failed; HTTP 500 curl 22 The requested URL returned error: 500',
            ]],
            'anything else' => [$refused("fatal: something odd\nsecond line"), null, 2, 'refused', 1, [
                'field' => 'git_repo',
                'code' => 'git_repo_unreadable',
                'message' => 'The repository could not be read: fatal: something odd',
            ]],
            'nothing said' => [$refused(''), null, 2, 'refused', 1, [
                'field' => 'git_repo',
                'code' => 'git_repo_unreadable',
                'message' => 'The repository could not be read: no output from git',
            ]],
        ];
    }

    /** One cut connection is the network, not the repository: the second attempt's answer is the probe's. */
    public function test_a_connection_reset_once_is_retried_and_the_retry_answers(): void
    {
        $probe = new class(7, 2) extends GitRemoteProbe
        {
            public int $runs = 0;

            protected function run(array $command): array
            {
                return ++$this->runs === 1
                    ? ['timedOut' => false, 'ok' => false, 'stderr' => "fatal: unable to access 'https://example.test/o/r.git/': Recv failure: Connection reset by peer"]
                    : ['timedOut' => false, 'ok' => true, 'stderr' => ''];
            }
        };

        $this->assertSame(GitProbeResult::VERIFIED, $probe->check('git_repo', self::URL, null)->outcome);
        $this->assertSame(2, $probe->runs);
    }

    /** A refusal after a reset is still a refusal: only the cut is retried. */
    public function test_a_refusal_is_not_retried_after_a_reset(): void
    {
        $probe = new class(7, 3) extends GitRemoteProbe
        {
            public int $runs = 0;

            protected function run(array $command): array
            {
                return ++$this->runs === 1
                    ? ['timedOut' => false, 'ok' => false, 'stderr' => 'error: RPC failed; curl 56 Recv failure: Connection reset by peer']
                    : ['timedOut' => false, 'ok' => false, 'stderr' => 'remote: Repository not found.'];
            }
        };

        $result = $probe->check('git_repo', self::URL, null);

        $this->assertSame(GitProbeResult::REFUSED, $result->outcome);
        $this->assertSame('git_repo_requires_token', $result->problem['code'] ?? null);
        $this->assertSame(2, $probe->runs);
    }

    /**
     * @return list<array{0: array{timedOut: bool, ok: bool, stderr: string}|\Throwable}>
     */
    public static function tokenRuns(): array
    {
        return [
            'answered' => [['timedOut' => false, 'ok' => true, 'stderr' => '']],
            'refused' => [['timedOut' => false, 'ok' => false, 'stderr' => 'remote: HTTP Basic: Access denied']],
            'engine failure' => [new \RuntimeException('boom')],
            'egress refusal' => [new \InvalidArgumentException('nope')],
        ];
    }

    /**
     * @param array{timedOut: bool, ok: bool, stderr: string}|\Throwable $answer
     */
    #[DataProvider('tokenRuns')]
    public function test_the_credential_helper_exists_while_git_runs_and_is_gone_after(array|\Throwable $answer): void
    {
        $probe = $this->probe($answer);

        $probe->check('git_repo', self::URL, 'tok');

        $this->assertCount(1, $probe->askPassSeen);
        $askPass = $probe->askPassSeen[0];
        $this->assertNotNull($askPass, 'git ran without the credential helper on disk');
        $this->assertFileDoesNotExist($askPass);
        $this->assertDirectoryDoesNotExist(dirname($askPass));
    }

    /** A script left on disk by a write that stopped partway, or whose mode could not be set, goes with its directory. */
    public function test_a_credential_helper_that_was_not_prepared_leaves_nothing_behind(): void
    {
        $probe = $this->probeWithAnUnpreparedAskPass();

        $this->assertSame(GitProbeResult::UNCHECKED, $probe->check('git_repo', self::URL, 'tok')->outcome);
        try {
            $probe->refs(self::URL, 'tok');
            $this->fail('The ref listing ran without its credential helper');
        } catch (GitRefsUnavailableException) {
        }

        $this->assertCount(2, $probe->workspaces);
        foreach ($probe->workspaces as $workspace) {
            $this->assertDirectoryDoesNotExist($workspace);
        }
        $this->assertSame(0, $probe->runs);
    }

    private function probeWithAnUnpreparedAskPass(): object
    {
        return new class (7, 1) extends GitRemoteProbe {
            /** @var list<string> */
            public array $workspaces = [];

            public int $runs = 0;

            protected function writeAskPass(string $workspace, string $token, string $repoUrl): ?string
            {
                $this->workspaces[] = $workspace;
                parent::writeAskPass($workspace, $token, $repoUrl);

                return null;
            }

            protected function run(array $command): array
            {
                $this->runs++;

                return ['timedOut' => false, 'ok' => true, 'stderr' => ''];
            }
        };
    }
}
