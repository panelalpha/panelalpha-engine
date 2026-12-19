<?php

namespace Tests\Unit\Mail;

use App\Lib\Mail\MailDnsRecords;
use App\Lib\Mail\SpfCheck;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The relay SPF check said ok for records receivers evaluate as permerror (over 10 lookups), for an include of the
 * relay behind ?, ~ or -, and for a redirect that is ignored because the record ends in all.
 */
class SpfRelayIncludeTest extends TestCase
{
    /** @param array<string, list<string>> $txt */
    private static function dns(array $txt, array $failing = []): Closure
    {
        return static function (string $name, int $type) use ($txt, $failing): array|false {
            if (in_array($name, $failing, true)) {
                return false;
            }

            return $type === DNS_TXT
                ? array_map(static fn (string $v): array => ['type' => 'TXT', 'txt' => $v, 'entries' => [$v]], $txt[$name] ?? [])
                : [];
        };
    }

    /** @param array<string, list<string>> $txt */
    private static function relaySpf(array $txt): array
    {
        $records = (new MailDnsRecords(self::dns($txt)))->check('shop.example', 'sendgrid', []);
        foreach ($records as $record) {
            if ($record['type'] === 'spf') {
                return $record;
            }
        }
        self::fail('no spf record in the check');
    }

    /** @return array<string, array{0: array<string, list<string>>, 1: string}> */
    public static function notPassing(): array
    {
        $eleven = implode(' ', array_map(static fn (int $i): string => "a:h{$i}.example", range(1, 10)));
        $nested = ['_spf.example' => ['v=spf1 mx a ptr exists:x.example include:_spf2.example -all'], '_spf2.example' => ['v=spf1 a:1.example a:2.example a:3.example a:4.example ~all']];

        return [
            'ten a terms before the include' => [['shop.example' => ["v=spf1 {$eleven} include:sendgrid.net -all"]], 'needs more than 10 DNS lookups'],
            'lookups spread over includes before the relay' => [$nested + ['shop.example' => ['v=spf1 include:_spf.example include:sendgrid.net ~all']], 'needs more than 10 DNS lookups'],
            'softfail include' => [['shop.example' => ['v=spf1 ~include:sendgrid.net -all']], 'only through ~include:sendgrid.net, so the relay\'s mail gets softfail'],
            'neutral include' => [['shop.example' => ['v=spf1 ?include:sendgrid.net -all']], 'gets neutral'],
            'fail include before a plain one' => [['shop.example' => ['v=spf1 -include:sendgrid.net include:sendgrid.net ~all']], 'gets fail'],
            'qualified include of a record that includes the relay' => [['shop.example' => ['v=spf1 ~include:_spf.example -all'], '_spf.example' => ['v=spf1 include:sendgrid.net -all']], 'only through ~include:_spf.example'],
        ];
    }

    /** @param array<string, list<string>> $txt */
    #[DataProvider('notPassing')]
    public function test_a_record_the_relay_does_not_pass_is_wrong(array $txt, string $problem): void
    {
        $spf = self::relaySpf($txt);

        $this->assertSame('wrong', $spf['status']);
        $this->assertStringStartsWith('Mail through the relay does not pass SPF: ', (string) $spf['problem']);
        $this->assertStringContainsString($problem, (string) $spf['problem']);
    }

    public function test_a_redirect_next_to_all_is_ignored(): void
    {
        $txt = ['shop.example' => ['v=spf1 -all redirect=_spf.example'], '_spf.example' => ['v=spf1 include:sendgrid.net -all']];

        $this->assertFalse((new SpfCheck(self::dns($txt)))->includes('shop.example', 'sendgrid.net'));
        $this->assertSame('wrong', self::relaySpf($txt)['status']);
    }

    public function test_an_include_after_all_is_never_reached(): void
    {
        $this->assertFalse((new SpfCheck(self::dns(['shop.example' => ['v=spf1 -all include:sendgrid.net']])))->includes('shop.example', 'sendgrid.net'));
    }

    /** Guard: a plain include, through a redirect or nested includes, within the limit, stays ok. */
    public function test_a_plain_include_within_the_limit_passes(): void
    {
        $nine = implode(' ', array_map(static fn (int $i): string => "a:h{$i}.example", range(1, 8)));
        $cases = [
            ['shop.example' => ["v=spf1 {$nine} +include:sendgrid.net -all"]],
            ['shop.example' => ['v=spf1 redirect=_spf.example'], '_spf.example' => ['v=spf1 mx include:sendgrid.net ~all']],
            ['shop.example' => ['v=spf1 include:_a.example ~all'], '_a.example' => ['v=spf1 include:_b.example -all'], '_b.example' => ['v=spf1 include:sendgrid.net -all']],
        ];
        foreach ($cases as $txt) {
            $spf = self::relaySpf($txt);
            $this->assertSame('ok', $spf['status'], json_encode($txt));
            $this->assertNull($spf['problem']);
        }

        $absent = self::relaySpf(['shop.example' => ['v=spf1 include:mailgun.org ~all']]);
        $this->assertSame('The record does not include:sendgrid.net, so mail through the relay fails SPF.', $absent['problem']);
    }

    /** A receiver stops at the include that passes the relay's mail, so lookups after it do not count against it. */
    public function test_lookups_after_the_relays_include_do_not_count(): void
    {
        $eleven = implode(' ', array_map(static fn (int $i): string => "a:h{$i}.example", range(1, 11)));
        $nested = ['_spf.example' => ['v=spf1 mx a ptr exists:x.example include:_spf2.example -all'], '_spf2.example' => ['v=spf1 a:1.example a:2.example a:3.example a:4.example ~all']];
        $cases = [
            ['shop.example' => ["v=spf1 include:sendgrid.net {$eleven} -all"]],
            $nested + ['shop.example' => ['v=spf1 include:sendgrid.net include:_spf.example include:_spf.example ~all']],
        ];
        foreach ($cases as $txt) {
            $this->assertTrue((new SpfCheck(self::dns($txt)))->includes('shop.example', 'sendgrid.net'), json_encode($txt));
            $spf = self::relaySpf($txt);
            $this->assertSame('ok', $spf['status'], json_encode($txt));
            $this->assertNull($spf['problem']);
        }
    }

    public function test_a_failed_lookup_before_the_relay_is_unknown(): void
    {
        $spf = new SpfCheck(self::dns(['shop.example' => ['v=spf1 include:_spf.example include:sendgrid.net -all']], ['_spf.example']));

        $this->assertNull($spf->includes('shop.example', 'sendgrid.net'));
    }
}
