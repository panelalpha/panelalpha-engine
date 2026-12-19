<?php

namespace Tests\Unit\Mail;

use App\Lib\Mail\SpfCheck;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/** ip4:x/33 passed as a match on the whole address, and a failed MX or A lookup read as a fail instead of a temperror. */
class SpfEvaluationErrorsTest extends TestCase
{
    /**
     * @param  array<string, list<string>>  $a
     * @param  array<string, list<string>>  $mx
     * @param  list<array{0: string, 1: int}>  $failing
     */
    private static function spf(string $record, array $a = [], array $mx = [], array $failing = []): SpfCheck
    {
        return new SpfCheck(static function (string $name, int $type) use ($record, $a, $mx, $failing): array|false {
            if (in_array([$name, $type], $failing, true)) {
                return false;
            }

            return match ($type) {
                DNS_TXT => $name === 'example.test' ? [['type' => 'TXT', 'txt' => $record, 'entries' => [$record]]] : [],
                DNS_MX => array_map(static fn (string $t): array => ['type' => 'MX', 'pri' => 10, 'target' => $t], $mx[$name] ?? []),
                DNS_A => array_map(static fn (string $ip): array => ['type' => 'A', 'ip' => $ip], $a[$name] ?? []),
                default => [],
            };
        });
    }

    /** @return array<string, array{0: string}> */
    public static function badPrefixes(): array
    {
        $ip = TestNetwork::public(7);

        return [
            'ip4 /33' => ["v=spf1 ip4:{$ip}/33 -all"],
            'ip6 /129' => ['v=spf1 ip6:2001:db8::/129 ~all'],
            'a /33' => ['v=spf1 a/33 -all'],
            'mx //129' => ['v=spf1 mx//129 -all'],
        ];
    }

    #[DataProvider('badPrefixes')]
    public function test_a_prefix_longer_than_the_address_is_a_permerror(string $record): void
    {
        $spf = self::spf($record, a: ['example.test' => [TestNetwork::public(7)]]);

        $this->assertSame('permerror', $spf->resultFor('example.test', TestNetwork::public(7)));
        $this->assertStringContainsString('prefix length that does not fit the address', $spf->reason());
    }

    public function test_a_failed_mx_lookup_is_a_temperror(): void
    {
        $spf = self::spf('v=spf1 mx -all', failing: [['example.test', DNS_MX]]);

        $this->assertSame('temperror', $spf->resultFor('example.test', TestNetwork::public(7)));
        $this->assertSame('the MX lookup for example.test failed', $spf->reason());
    }

    public function test_a_failed_address_lookup_is_a_temperror(): void
    {
        $spf = self::spf('v=spf1 a:mail.test mx -all', mx: ['example.test' => ['mx1.test']], failing: [['mail.test', DNS_A]]);
        $this->assertSame('temperror', $spf->resultFor('example.test', TestNetwork::public(7)));
        $this->assertSame('the A lookup for mail.test failed', $spf->reason());

        $spf = self::spf('v=spf1 mx -all', mx: ['example.test' => ['mx1.test']], failing: [['mx1.test', DNS_A]]);
        $this->assertSame('temperror', $spf->resultFor('example.test', TestNetwork::public(7)));
    }

    /** Guard: valid prefixes still match, a host with no address and a null MX are no match. */
    public function test_valid_prefixes_and_empty_answers_keep_their_results(): void
    {
        $ip = TestNetwork::public(7);

        $this->assertSame('pass', self::spf("v=spf1 ip4:{$ip}/32 -all")->resultFor('example.test', $ip));
        $this->assertSame('pass', self::spf('v=spf1 ip6:2001:db8::/128 ip6:2001:db8::/32 -all')->resultFor('example.test', '2001:db8::10'));
        $this->assertSame('fail', self::spf('v=spf1 a:nowhere.test -all')->resultFor('example.test', $ip));
        $this->assertSame('fail', self::spf('v=spf1 mx -all', mx: ['example.test' => ['']])->resultFor('example.test', $ip));
    }
}
