<?php

namespace Tests\Unit\Mail;

use App\Lib\Mail\EximFailureLog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * A sender or recipient with a quoted local part was cut at its first space or lost its quoting. The lines are as
 * Exim 4.98 writes them: the arrival keeps the quotes, a failure logs the address unquoted and then the original.
 */
class EximFailureLogQuotedTest extends TestCase
{
    private const ID = '1xeaNU-000000000yt-1No1';

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function quoted(): array
    {
        return [
            'space' => ['"a b"@shop.test', 'c d@nx.invalid <"c d"@nx.invalid>: Unrouteable address', '"c d"@nx.invalid'],
            'escaped quote' => ['"a\"b"@shop.test', 'a"b@nx.invalid <"a\"b"@nx.invalid>: Unrouteable address', '"a\"b"@nx.invalid'],
            'escaped backslash' => ['"a\\\\b"@shop.test', 'x\y@nx.invalid <"x\\\\y"@nx.invalid>: Unrouteable address', '"x\\\\y"@nx.invalid'],
            'colon and brackets' => ['"a@b"@shop.test', 'r: s <t>@nx.invalid <"r: s <t>"@nx.invalid>: Unrouteable address', '"r: s <t>"@nx.invalid'],
            'with fields' => ['"a b"@shop.test', 'c d@nx.invalid <"c d"@nx.invalid> R=dnslookup T=remote_smtp H=mx.nx.invalid ['.TestNetwork::public(1).']: 550 5.1.1 <"c d"@nx.invalid>: no such user', '"c d"@nx.invalid'],
        ];
    }

    #[DataProvider('quoted')]
    public function test_a_quoted_local_part_is_kept_whole(string $sender, string $failureLine, string $recipient): void
    {
        $senders = [];
        $this->assertNull(EximFailureLog::read('2026-12-18 16:00:16 '.self::ID.' <= '.$sender.' H=localhost (x) ['.TestNetwork::LOOPBACK.'] U=root P=smtp S=356', $senders));
        $failure = EximFailureLog::read('2026-12-18 16:00:16 '.self::ID.' ** '.$failureLine, $senders);

        $this->assertSame($sender, $failure['sender']);
        $this->assertSame($recipient, $failure['recipient']);
        $this->assertNotSame('', $failure['error']);
    }

    public function test_the_bounce_to_a_quoted_sender_names_it_whole(): void
    {
        $senders = [];
        EximFailureLog::read('2026-12-18 15:59:22 1xeaMc-000000000yp-0nvn <= <> R=1xeaMc-000000000yl-0CPO U=Debian-exim P=local S=1685', $senders);
        $failure = EximFailureLog::read('2026-12-18 15:59:22 1xeaMc-000000000yp-0nvn ** a b@shop.test <"a b"@shop.test>: Unrouteable address', $senders);

        $this->assertSame('', $failure['sender']);
        $this->assertSame('"a b"@shop.test', $failure['recipient']);
        $this->assertSame('Unrouteable address', $failure['error']);
    }

    /** Guard: a redirect still names the address delivered to, and an error quoting an address does not move it. */
    public function test_a_redirect_and_an_error_with_an_address_keep_their_recipient(): void
    {
        $senders = [];
        $redirect = EximFailureLog::read('2026-12-18 16:00:16 '.self::ID.' ** a@example.com <b@example.com> F=<app@shop.example> R=dnslookup T=remote_smtp: 550 rejected', $senders);
        $this->assertSame('a@example.com', $redirect['recipient']);
        $this->assertSame('app@shop.example', $redirect['sender']);

        $error = EximFailureLog::read('2026-12-18 16:00:16 '.self::ID.' ** bob@example.com R=dnslookup T=remote_smtp H=mx.example.com ['.TestNetwork::public(1).']: 550 5.1.1 <"x y"@example.com>: unknown', $senders);
        $this->assertSame('bob@example.com', $error['recipient']);
        $this->assertSame('550 5.1.1 <"x y"@example.com>: unknown', $error['error']);
    }
}
