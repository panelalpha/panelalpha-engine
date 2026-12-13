<?php

namespace Tests\Integration\System\Project\Dind;

use App\Lib\Domains\HttpsPorts;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use App\System;
use App\System\Project\Dind;
use App\System\Project\Dind\AppHealth;
use App\System\Project\Dind\AppReachability;
use App\System\Project\Dind\ShellOperations;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\Support\TestNetwork;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * check() end to end: the app asked in its container, the edge asked on the host at the
 * address the vhost listens on, and the two fingerprints compared.
 */
class AppReachabilityProbeTest extends TestCase
{
    use InMemoryDatabase;

    private const PAGE = 'a3f1c2d4e5b6a7980123456789abcdef0123456789abcdef0123456789abcdef';

    private const OTHER = 'ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff';

    /** @var list<list<string>> host requests, as the broker gets them */
    private array $edge = [];

    /** @var list<string> scripts run in the account's container */
    private array $inAccount = [];

    private string $edgeAnswers = '';

    /** @var array<string, string> what the edge answers over https on a port, before $edgeAnswers */
    private array $edgeAnswersOn = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Setting::clearRuntimeSettings();
        Setting::set('default_ipv4', TestNetwork::public(7));
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_a_domain_serving_the_apps_own_page_is_reachable(): void
    {
        $this->edgeAnswers = "200\t" . self::PAGE . "\tno\t\t\thttps";

        $result = $this->reachability('shop.example.com')->check(self::answering(), 4);

        $this->assertSame(AppReachability::OK, $result['verdict']);
        $this->assertSame('shop.example.com', $result['domain']);
        $this->assertSame('https', $result['scheme']);
        $this->assertCount(1, $this->inAccount);
        $this->assertStringContainsString("'http://".TestNetwork::LOOPBACK.":8080/'", $this->inAccount[0]);
        $this->assertStringContainsString('-m 4', $this->inAccount[0]);
        $this->assertSame([['shop.example.com', TestNetwork::public(7), '4', 'https', '443']], $this->edge);
        $this->assertStringContainsString("'X-Forwarded-Port: 443'", $this->inAccount[0]);
        $this->assertSame(443, $result['https_port']);
        $this->assertSame('Reachable: https://shop.example.com/ answered 200 through the webserver', AppReachability::describe($result));
    }

    public function test_a_domain_only_on_another_https_port_is_probed_there_and_reachable(): void
    {
        $this->edgeAnswersOn = ['443' => "404\t" . self::OTHER . "\tyes\t\t\thttps", '10443' => "200\t" . self::PAGE . "\tno\t\t\thttps"];

        $result = $this->reachability('shop.example.com', details: ['https_ports' => [10443], 'https_port' => 10443])->check(self::answering(), 4);

        $this->assertSame(AppReachability::OK, $result['verdict']);
        $this->assertSame([['shop.example.com', TestNetwork::public(7), '4', 'https', '10443']], $this->edge);
        $this->assertStringContainsString("'X-Forwarded-Port: 10443'", $this->inAccount[0]);
        $this->assertSame('Reachable: https://shop.example.com:10443/ answered 200 through the webserver', AppReachability::describe($result));
    }

    public function test_a_redirect_to_the_domains_own_https_port_is_followed_there(): void
    {
        $this->edgeAnswersOn = ['10443' => "200\t" . self::PAGE . "\tno\t\t\thttps"];
        $this->edgeAnswers = "301\t" . self::OTHER . "\tno\t\thttps://shop.example.com:10443/\thttp";

        $result = $this->reachability('shop.example.com', ssl: false, details: ['https_ports' => [10443], 'https_port' => 10443])->check(self::answering(), 4);

        $this->assertSame(AppReachability::OK, $result['verdict']);
        $this->assertSame('https', $result['scheme']);
        $this->assertSame(
            [['shop.example.com', TestNetwork::public(7), '4', '', '10443'], ['shop.example.com', TestNetwork::public(7), '4', 'https', '10443']],
            $this->edge
        );
    }

    /**
     * The port `ssl-check` shakes hands on: the domain's `https_port` when it is one of its `https_ports`, else the first
     * of them.
     *
     * @param  array<string, mixed>  $details
     */
    #[DataProvider('severalHttpsPorts')]
    public function test_a_domain_on_several_https_ports_is_probed_on_the_one_ssl_check_uses(array $details, string $probed): void
    {
        $this->edgeAnswersOn = [$probed => "200\t" . self::PAGE . "\tno\t\t\thttps"];
        $this->edgeAnswers = "404\t" . self::OTHER . "\tyes\t\t\thttps";
        $domain = new Domain();
        $domain->details = $details;

        $result = $this->reachability('shop.example.com', details: $details)->check(self::answering(), 4);

        $this->assertSame((string) HttpsPorts::main($domain), $probed);
        $this->assertSame(AppReachability::OK, $result['verdict']);
        $this->assertSame([['shop.example.com', TestNetwork::public(7), '4', 'https', $probed]], $this->edge);
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string}> */
    public static function severalHttpsPorts(): iterable
    {
        yield 'the main one named' => [['https_ports' => [443, 10443], 'https_port' => 10443], '10443'];
        yield '443 named among others' => [['https_ports' => [10443, 443], 'https_port' => 443], '443'];
        yield 'none named, the first' => [['https_ports' => [8443, 10443]], '8443'];
        yield 'a main one it does not answer on, the first' => [['https_ports' => [8443, 10443], 'https_port' => 9443], '8443'];
    }

    public function test_a_domain_serving_another_page_differs(): void
    {
        $this->edgeAnswers = "200\t" . self::OTHER . "\tno\t\t\thttp";

        $result = $this->reachability('shop.example.com', ssl: false)->check(self::answering());

        $this->assertSame(AppReachability::DIFFERS, $result['verdict']);
        $this->assertSame([['shop.example.com', TestNetwork::public(7), '5', '', '443']], $this->edge);
        $this->assertStringStartsWith('Not reachable: http://shop.example.com/', AppReachability::describe($result));
    }

    public function test_nothing_is_compared_when_no_port_served_a_page_or_there_is_no_domain(): void
    {
        $failing = [['port' => 8080, 'scheme' => 'http', 'status' => AppHealth::STATUS_FAIL, 'http_code' => 502]];

        $unserved = $this->reachability('shop.example.com')->check($failing);
        $nameless = $this->reachability(null)->check(self::answering());

        $this->assertSame(
            ['verdict' => AppReachability::SKIPPED, 'domain' => 'shop.example.com', 'http_code' => null, 'detail' => 'no port served a page, so there is nothing to compare'],
            $unserved
        );
        $this->assertSame('Reachability check skipped: no port served a page, so there is nothing to compare', AppReachability::describe($unserved));
        $this->assertSame(AppReachability::SKIPPED, $nameless['verdict']);
        $this->assertSame('the project has no domain yet', $nameless['detail']);
        $this->assertSame([], $this->inAccount);
        $this->assertSame([], $this->edge);
    }

    /** The proxy answers 503 with the maintenance page on purpose: compared, it was a gateway error and the deploy partial. */
    public function test_a_project_in_maintenance_is_not_compared(): void
    {
        $this->edgeAnswers = "503\t" . self::OTHER . "\tno\t\t\thttps";

        $result = $this->reachability('shop.example.com', inMaintenance: true)->check(self::answering(), 4);

        $this->assertSame(AppReachability::SKIPPED, $result['verdict']);
        $this->assertSame('shop.example.com', $result['domain']);
        $this->assertSame([], $this->edge);
        $this->assertStringContainsString('maintenance', AppReachability::describe($result));
    }

    public function test_a_check_that_cannot_run_is_skipped_with_its_reason(): void
    {
        $user = $this->createStub(User::class);
        $user->method('getMainDomain')->willThrowException(new \RuntimeException("database gone\nat line 3"));
        $dind = $this->createStub(Dind::class);
        $dind->method('userModel')->willReturn($user);

        $result = (new AppReachability($dind))->check(self::answering());

        $this->assertSame(AppReachability::SKIPPED, $result['verdict']);
        $this->assertSame('the check could not run: database gone', $result['detail']);
    }

    /** @return list<array<string, mixed>> */
    private static function answering(): array
    {
        return [
            ['port' => 3000, 'scheme' => 'http', 'status' => AppHealth::STATUS_FAIL, 'http_code' => 502],
            ['port' => 8080, 'scheme' => 'http', 'status' => AppHealth::STATUS_OK, 'http_code' => 200],
        ];
    }

    /** @param  array<string, mixed>  $details */
    private function reachability(?string $domain, bool $ssl = true, array $details = [], bool $inMaintenance = false): AppReachability
    {
        $main = null;
        if ($domain !== null) {
            $main = new Domain();
            $main->domain = $domain;
            $main->details = $ssl ? $details : ['ssl_disabled' => true] + $details;
        }
        $user = $this->createStub(User::class);
        $user->method('getMainDomain')->willReturn($main);
        $user->method('getDetails')->willReturn($inMaintenance ? ['maintenance_enabled' => true] : []);

        $system = $this->createStub(System::class);
        $system->method('exec')->willReturnCallback(function (string|array $cmd): string {
            $argv = (array) $cmd;
            if (LocalRoot::action($argv) === 'host.edgeProbe') {
                $values = LocalRoot::values($argv);
                $this->edge[] = $values;

                return $values[3] === 'https' ? ($this->edgeAnswersOn[$values[4]] ?? $this->edgeAnswers) : $this->edgeAnswers;
            }
            $this->inAccount[] = implode(' ', $argv);

            return "200\t" . self::PAGE . "\tno\t" . self::PAGE;
        });

        $dind = $this->createStub(Dind::class);
        $dind->method('userModel')->willReturn($user);
        $dind->method('username')->willReturn('acme');
        $dind->method('homeDirPath')->willReturn('/home/acme');
        $dind->method('system')->willReturn($system);
        $dind->method('shell')->willReturnCallback(static fn (): ShellOperations => new ShellOperations($dind));

        return new AppReachability($dind);
    }
}
