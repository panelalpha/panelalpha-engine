<?php

namespace Tests\Unit\Mail;

use App\Lib\Mail\MailDnsRecords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A DMARC record without p= (or with a policy that does not exist) was reported as ok; receivers apply no policy. */
class DmarcPolicyTagTest extends TestCase
{
    private static function dmarc(string $record): array
    {
        $dns = static fn (string $name, int $type): array => $type === DNS_TXT && $name === '_dmarc.shop.example'
            ? [['type' => 'TXT', 'txt' => $record, 'entries' => [$record]]]
            : [];
        foreach ((new MailDnsRecords($dns))->check('shop.example', 'sendgrid', []) as $row) {
            if ($row['type'] === 'dmarc') {
                return $row;
            }
        }
        self::fail('no dmarc record in the check');
    }

    /** @return array<string, array{0: string}> */
    public static function withoutPolicy(): array
    {
        return [
            'only the version' => ['v=DMARC1'],
            'reports but no policy' => ['v=DMARC1; rua=mailto:dmarc@shop.example'],
            'unknown policy' => ['v=DMARC1; p=block'],
            'only a subdomain policy' => ['v=DMARC1; sp=reject'],
        ];
    }

    #[DataProvider('withoutPolicy')]
    public function test_a_record_without_a_valid_policy_is_wrong(string $record): void
    {
        $dmarc = self::dmarc($record);

        $this->assertSame('wrong', $dmarc['status']);
        $this->assertSame([$record], $dmarc['found']);
        $this->assertStringContainsString('no valid policy tag', (string) $dmarc['problem']);
    }

    /** @return array<string, array{0: string}> */
    public static function withPolicy(): array
    {
        return [
            'none' => ['v=DMARC1; p=none'],
            'reject with reports' => ['v=DMARC1; p=reject; rua=mailto:dmarc@shop.example'],
            'spaces and case' => ['v=DMARC1 ;  P = Quarantine ; pct=50'],
        ];
    }

    #[DataProvider('withPolicy')]
    public function test_a_record_with_a_policy_stays_ok(string $record): void
    {
        $this->assertSame('ok', self::dmarc($record)['status']);
    }
}
