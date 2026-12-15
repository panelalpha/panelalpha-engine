<?php

namespace Tests\Unit\System\Privileged;

use App\System\Privileged;
use App\System\Privileged\AccountGit;
use App\System\Privileged\GitRemote;
use App\System\Privileged\InvalidArgument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

final class AccountGitBrokerTest extends TestCase
{
    private const CASES = '/dockerfiles/root-broker/tests/accountgit-cases.json';

    private const CHECKOUT = '/home/u/public html';

    public function test_the_cases_the_broker_is_checked_against_are_the_gateways_own(): void
    {
        $cases = json_decode((string) file_get_contents(dirname(__DIR__, 5).self::CASES), true, flags: JSON_THROW_ON_ERROR);

        $this->assertNotEmpty($cases);
        foreach ($cases as $case) {
            $this->assertSame($case['broker'], $this->call($case), $case['method']);
        }
    }

    public function test_a_command_asks_for_the_hosts_namespaces_with_the_account_and_the_checkout_first(): void
    {
        $this->assertSame(
            ['/usr/local/lib/panelalpha/pa-root', '--host', 'account-git.resetHard', '--', 'u', self::CHECKOUT, 'origin/main'],
            Privileged::accountGit('u')->resetHard(self::CHECKOUT, 'origin/main'),
        );
    }

    public function test_a_remote_command_sends_the_credential_paths_its_http_version_and_its_pins_last(): void
    {
        $pin = 'github.com:443:'.TestNetwork::routable(4);
        $remote = new GitRemote('/home/u/.panelalpha-git-askpass-0123456789abcdef', null, null, true, [$pin]);

        $this->assertSame(
            ['/usr/local/lib/panelalpha/pa-root', '--host', 'account-git.push', '--', 'u', self::CHECKOUT,
                '/home/u/.panelalpha-git-askpass-0123456789abcdef', '', '', '1', 'main', $pin],
            Privileged::accountGit('u')->push(self::CHECKOUT, $remote, 'main'),
        );
    }

    /** @return iterable<string, array{\Closure(): mixed}> */
    public static function refused(): iterable
    {
        $git = fn (): AccountGit => new AccountGit('u');
        $none = new GitRemote;

        yield 'account with a space' => [fn () => new AccountGit('alice root')];
        yield 'account that is an option' => [fn () => new AccountGit('-s')];
        yield 'relative checkout' => [fn () => $git()->status('public_html')];
        yield 'checkout climbing out' => [fn () => $git()->status('/home/u/../v')];
        yield 'checkout over two lines' => [fn () => $git()->status("/home/u/a\nb")];
        yield 'branch that is an option' => [fn () => $git()->switchBranch(self::CHECKOUT, '--orphan')];
        yield 'branch that is a range' => [fn () => $git()->merge(self::CHECKOUT, 'a..b', 'Jane', 'jane@example.com')];
        yield 'branch with a space' => [fn () => $git()->fetchBranch(self::CHECKOUT, $none, 'a b')];
        yield 'ref that is an upload pack' => [fn () => $git()->fetchShallow(self::CHECKOUT, $none, '--upload-pack=id')];
        yield 'reset to an option' => [fn () => $git()->resetHard(self::CHECKOUT, '--merge')];
        yield 'object name that is a branch' => [fn () => $git()->resetKeep(self::CHECKOUT, 'main')];
        yield 'config key that runs a program' => [fn () => $git()->configValue(self::CHECKOUT, 'core.fsmonitor')];
        yield 'config key of a bad branch' => [fn () => $git()->configValue(self::CHECKOUT, 'branch.-x.merge')];
        yield 'url that is an option' => [fn () => $git()->addOrigin(self::CHECKOUT, '--upload-pack=id')];
        yield 'url over two lines' => [fn () => $git()->headsAt($none, "https://example.com/r.git\nx")];
        yield 'url with no scheme' => [fn () => $git()->setOriginUrl(self::CHECKOUT, 'example')];
        yield 'relative askpass' => [fn () => $git()->fetchOrigin(self::CHECKOUT, new GitRemote('askpass'))];
        yield 'pin that is not one' => [fn () => $git()->fetchOrigin(self::CHECKOUT, new GitRemote(pins: ['github.com:443:'.TestNetwork::routable(4).' -c x']))];
        yield 'negative commit count' => [fn () => $git()->log(self::CHECKOUT, -1, null)];
        yield 'deepened by none' => [fn () => $git()->deepen(self::CHECKOUT, $none, 0, 'main')];
        yield 'path climbing out of the checkout' => [fn () => $git()->unstage(self::CHECKOUT, ['../x'])];
        yield 'absolute path' => [fn () => $git()->trackedAmong(self::CHECKOUT, ['/etc/passwd'])];
        yield 'identity over two lines' => [fn () => $git()->commit(self::CHECKOUT, "Jane\nDoe", 'jane@example.com')];
        yield 'merge identity over two lines' => [fn () => $git()->merge(self::CHECKOUT, 'main', 'Jane', "jane@\nexample.com")];
    }

    /** @param  \Closure(): mixed  $build */
    #[DataProvider('refused')]
    public function test_a_value_git_could_misread_is_refused_before_the_broker_is_asked(\Closure $build): void
    {
        $this->expectException(InvalidArgument::class);

        $build();
    }

    /**
     * @param  array{method: string, checkout: ?string, remote?: array<string, mixed>, args: list<mixed>}  $case
     * @return list<string>
     */
    private function call(array $case): array
    {
        $values = [
            ...($case['checkout'] !== null ? [$case['checkout']] : []),
            ...(isset($case['remote']) ? [new GitRemote(...$case['remote'])] : []),
            ...$case['args'],
        ];

        return Privileged::accountGit('u')->{$case['method']}(...$values);
    }
}
