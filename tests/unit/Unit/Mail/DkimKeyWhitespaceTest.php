<?php

namespace Tests\Unit\Mail;

use App\Lib\Mail\MailDnsRecords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A DKIM key with whitespace around the = of p= read as revoked ("no public key"). */
class DkimKeyWhitespaceTest extends TestCase
{
    private static function dkim(string $record): array
    {
        $dns = static fn (string $name, int $type): array => $type === DNS_TXT && $name === 's1._domainkey.shop.example'
            ? [['type' => 'TXT', 'txt' => $record, 'entries' => [$record]]]
            : [];
        foreach ((new MailDnsRecords($dns))->check('shop.example', 'sendgrid', [], 's1') as $row) {
            if ($row['type'] === 'dkim') {
                return $row;
            }
        }
        self::fail('no dkim record in the check');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function records(): array
    {
        return [
            'space after =' => ['v=DKIM1; k=rsa; p= MIIBIjANBgkq', 'ok'],
            'spaces around =' => ['v=DKIM1; k=rsa; p = MIIBIjANBgkq', 'ok'],
            'tab before =' => ["v=DKIM1;k=rsa;p\t=MIIBIjANBgkq", 'ok'],
            'no whitespace' => ['v=DKIM1; k=rsa; p=MIIBIjANBgkq', 'ok'],
            'empty key revokes' => ['v=DKIM1; k=rsa; p= ', 'wrong'],
            'empty key before another tag' => ['v=DKIM1; p = ; t=y', 'wrong'],
        ];
    }

    #[DataProvider('records')]
    public function test_whitespace_around_the_key_tag(string $record, string $status): void
    {
        $this->assertSame($status, self::dkim($record)['status']);
    }
}
