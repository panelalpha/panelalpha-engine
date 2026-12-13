<?php

namespace Tests\Unit\Deploy\Source;

use App\Lib\Deploy\Source\GitTransport;
use App\Lib\Deploy\Source\GitUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

class GitUrlTest extends TestCase
{
    public function test_rejects_empty_askpass_token(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        GitUrl::askPassScript('  ');
    }

    #[DataProvider('gitHostProvider')]
    public function test_it_reads_the_host_of_a_remote(string $url, ?string $host): void
    {
        $this->assertSame($host, GitUrl::hostOf($url));
    }

    public static function gitHostProvider(): array
    {
        return [
            'https' => ['https://github.com/o/r.git', 'github.com'],
            'https with port' => ['https://git.example.com:8443/o/r.git', 'git.example.com'],
            'scp-style' => ['git@github.com:o/r.git', 'github.com'],
            'ssh scheme' => ['ssh://git@git.example.com:2222/o/r.git', 'git.example.com'],
            'schemeless' => ['github.com/o/r', null],
            'empty' => ['', null],
        ];
    }

    #[DataProvider('redirectProvider')]
    public function test_it_reads_the_url_a_git_redirect_was_refused(string $output, ?string $expected): void
    {
        $this->assertSame($expected, GitUrl::redirectedTo($output));
    }

    public static function redirectProvider(): array
    {
        return [
            'url base' => [
                "fatal: unable to update url base from redirection:\n"
                . "  asked for: https://example.com/o/r.git/info/refs?service=git-upload-pack\n"
                . "   redirect: https://evil.example/o/r.git/info/refs?service=git-upload-pack",
                'https://evil.example/o/r.git',
            ],
            'redirecting to' => ["fatal: redirecting to 'https://evil.example/o/r.git'", 'https://evil.example/o/r.git'],
            'not a redirect' => ['fatal: repository not found', null],
            'authentication' => ['fatal: Authentication failed for https://example.com/o/r.git/', null],
        ];
    }

    /** A query string makes every address redirect again: advising one sent the caller round the same refusal. */
    public function test_a_redirect_to_an_address_with_a_query_string_is_not_advised(): void
    {
        $target = GitUrl::redirectedTo("warning: redirecting to https://github.com/octocat/Hello-World?x=1/info/refs?service=git-upload-pack\n");
        $this->assertSame('https://github.com/octocat/Hello-World?x=1', $target);

        $message = GitUrl::redirectRefusal($target);

        $this->assertStringNotContainsString('use https://github.com/octocat/Hello-World?x=1 instead', $message);
        $this->assertStringContainsString('cannot carry a query string', $message);
        $this->assertSame(
            'The repository redirects to https://gitlab.example.test/acme/app.git. This engine does not follow Git redirects; use https://gitlab.example.test/acme/app.git instead.',
            GitUrl::redirectRefusal('https://gitlab.example.test/acme/app.git'),
        );
    }

    public function test_the_network_command_is_pinned_and_does_not_follow_redirects(): void
    {
        $command = GitUrl::withResolve(
            GitUrl::withoutRedirects(['git', '-C', '/p', 'fetch', 'origin']),
            'files.example.com:443:' . TestNetwork::routable(34)
        );

        $this->assertSame(
            ['git', '-c', 'http.curloptResolve=files.example.com:443:' . TestNetwork::routable(34), '-c', 'http.followRedirects=false',
                '-C', '/p', 'fetch', 'origin'],
            $command
        );
        $this->assertSame(['git', 'fetch'], GitUrl::withResolve(['git', 'fetch'], null));
    }

    public function test_sanitize_strips_credentials(): void
    {
        $this->assertSame(
            'https://github.com/org/repo.git',
            GitUrl::sanitize('https://git:s3cret%20token@github.com/org/repo.git')
        );
    }

    public function test_sanitize_keeps_an_ssh_user_and_drops_only_its_password(): void
    {
        $this->assertSame(
            'ssh://git@' . TestNetwork::private(44) . ':22277/home/git/r7.git',
            GitUrl::sanitize('ssh://git@' . TestNetwork::private(44) . ':22277/home/git/r7.git')
        );
        $this->assertSame(
            'ssh://deploy@git.example.com/org/repo.git',
            GitUrl::sanitize('ssh://deploy:s3cret@git.example.com/org/repo.git')
        );
        $this->assertSame(
            'https://github.com/org/repo.git',
            GitUrl::sanitize('https://ghp_token@github.com/org/repo.git')
        );
    }

    public function test_sanitize_leaves_clean_url(): void
    {
        $this->assertSame(
            'https://github.com/org/repo.git',
            GitUrl::sanitize('https://github.com/org/repo.git')
        );
    }

    #[DataProvider('unsafeTokenUrlProvider')]
    public function test_rejects_token_for_unsafe_repository_url(string $url): void
    {
        $this->assertFalse(GitUrl::isHttpsWithoutCredentials($url));

        $this->expectException(\InvalidArgumentException::class);
        GitUrl::assertSafeForToken($url);
    }

    public static function unsafeTokenUrlProvider(): array
    {
        return [
            'plaintext HTTP' => ['http://git.example.com/org/repo.git'],
            'embedded username' => ['https://user@git.example.com/org/repo.git'],
            'embedded password' => ['https://user:password@git.example.com/org/repo.git'],
            'non-HTTP scheme' => ['ftp://git.example.com/org/repo.git'],
        ];
    }

    public function test_accepts_clean_https_repository_for_token(): void
    {
        $this->assertTrue(
            GitUrl::isHttpsWithoutCredentials('https://git.example.com/org/repo.git')
        );
    }

    // ---- git may never stop and ask a human ----------------------------

    /** A tokenless clone cannot prompt either: the guard applies outside withAskPass() too. */
    public function test_a_command_without_a_token_still_cannot_prompt(): void
    {
        $command = GitUrl::withoutPrompts(['git', 'clone', '--depth=1', 'https://h/o/r.git', '/p']);

        $this->assertSame('env', $command[0]);
        $this->assertContains('GIT_TERMINAL_PROMPT=0', $command);
        $this->assertContains('GIT_ASKPASS=/bin/false', $command);
        $this->assertContains('SSH_ASKPASS=/bin/false', $command);
        // The command itself is untouched and still last.
        $this->assertSame(
            ['git', 'clone', '--depth=1', 'https://h/o/r.git', '/p'],
            array_slice($command, -5)
        );
    }

    /**
     * GIT_TERMINAL_PROMPT alone only closes the terminal -- an askpass helper
     * still launches and can sit there waiting, which is the hang this guards.
     */
    public function test_closing_the_terminal_is_not_enough_on_its_own(): void
    {
        $command = GitUrl::withoutPrompts(['git', 'fetch']);

        $this->assertNotContains(
            'GIT_ASKPASS=',
            $command,
            'an unset GIT_ASKPASS lets a configured helper run'
        );
        $this->assertContains('GIT_ASKPASS=/bin/false', $command);
    }

    /** `env` applies assignments left to right, so the real helper must be last. */
    public function test_the_token_askpass_overrides_the_tokenless_placeholder(): void
    {
        $command = GitUrl::withAskPass(['git', 'fetch'], '/home/u/.pa-askpass');

        $this->assertContains('GIT_TERMINAL_PROMPT=0', $command);
        $this->assertContains('GIT_ASKPASS=/home/u/.pa-askpass', $command);

        $askPass = array_values(array_filter(
            $command,
            static fn (string $arg): bool => str_starts_with($arg, 'GIT_ASKPASS=')
        ));
        $this->assertSame(['GIT_ASKPASS=/home/u/.pa-askpass'], $askPass, 'only the real helper');
    }

    /** Every wrapped command is limited to the transports the engine clones over; ssh only with a key. */
    public function test_every_wrapped_command_carries_the_transport_policy(): void
    {
        $clone = GitUrl::withoutPrompts(['git', 'clone', 'https://h/o/r.git'], GitTransport::schemes());
        $this->assertContains('GIT_ALLOW_PROTOCOL=http:https', $clone);

        $askPass = GitUrl::withAskPass(['git', 'fetch'], '/tmp/ap', GitTransport::schemes());
        $this->assertContains('GIT_ALLOW_PROTOCOL=http:https', $askPass);

        $withSsh = GitUrl::withoutPrompts(['git', 'fetch'], GitTransport::schemes(true));
        $this->assertContains('GIT_ALLOW_PROTOCOL=ssh:http:https', $withSsh);
    }

    /** One helper for the create-time probe and the account's clone and fetches. */
    public function test_the_http11_retry_goes_right_after_git_bare_or_wrapped(): void
    {
        $this->assertTrue(GitUrl::refusedOverHttp2("error: RPC failed\nfatal: Expected flush after ref listing"));
        $this->assertFalse(GitUrl::refusedOverHttp2('fatal: repository not found'));

        $this->assertSame(
            ['git', '-c', 'http.version=HTTP/1.1', '-C', '/p', 'fetch', 'origin'],
            GitUrl::overHttp11(['git', '-C', '/p', 'fetch', 'origin'])
        );
        $wrapped = GitUrl::withAskPass(['git', 'ls-remote', '--', 'https://x.test/r.git'], '/tmp/ap');
        $retried = GitUrl::overHttp11($wrapped);
        $git = array_search('git', $retried, true);
        $this->assertSame(['git', '-c', 'http.version=HTTP/1.1', 'ls-remote'], array_slice($retried, (int) $git, 4));
        $this->assertSame(array_slice($wrapped, 0, (int) $git), array_slice($retried, 0, (int) $git), 'the env wrapper is kept');
    }

    /** A host that cuts the connection said nothing about the repository: that is what the clone retries. */
    public function test_only_a_cut_connection_counts_as_a_cut_connection(): void
    {
        $this->assertTrue(GitUrl::connectionCut(
            "fatal: unable to access 'https://github.com/MickyGX/curatorr/': Send failure: Connection reset by peer"
        ));
        $this->assertTrue(GitUrl::connectionCut(
            "fatal: unable to access 'https://github.com/koel/koel/': Recv failure: Connection reset by peer"
        ));
        $this->assertTrue(GitUrl::connectionCut('kex_exchange_identification: read: Connection reset by peer'));
        $this->assertTrue(GitUrl::connectionCut('error: RPC failed; curl 92 HTTP/2 stream 0 was not closed cleanly: PROTOCOL_ERROR (err 1)'));
        $this->assertTrue(GitUrl::connectionCut('fatal: the remote end hung up unexpectedly: unexpected disconnect while reading sideband packet'));

        $this->assertFalse(GitUrl::connectionCut("fatal: repository 'https://github.com/acme/app/' not found"));
        $this->assertFalse(GitUrl::connectionCut("fatal: could not read Username for 'https://github.com': terminal prompts disabled"));
        $this->assertFalse(GitUrl::connectionCut('fatal: expected flush after ref listing'));
        $this->assertFalse(GitUrl::connectionCut('error: RPC failed; HTTP 500 curl 22 The requested URL returned error: 500'));
    }
}
