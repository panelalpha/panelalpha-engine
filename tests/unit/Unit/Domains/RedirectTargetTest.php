<?php

namespace Tests\Unit\Domains;

use App\Lib\Domains\RedirectTarget;
use PHPUnit\Framework\TestCase;

/**
 * A redirect URL goes out in a `Location:` header, which carries ASCII only: a Unicode host was sent as raw UTF-8.
 */
class RedirectTargetTest extends TestCase
{
    public function test_a_unicode_host_is_written_in_punycode_and_other_bytes_percent_encoded(): void
    {
        $this->assertSame(
            'https://xn--za-6ja4f8n1l.example.com/%C5%9Bcie%C5%BCka?q=%C5%BC',
            RedirectTarget::ascii('https://zażółć.example.com/ścieżka?q=ż'),
        );
    }

    public function test_an_ascii_url_is_unchanged(): void
    {
        foreach (['https://example.com/', 'http://xn--bcher-kva.example/a%20b?x=1#y', 'mailto:owner@example.com'] as $url) {
            $this->assertSame($url, RedirectTarget::ascii($url));
        }
    }

    public function test_the_host_is_read_lower_case_in_ascii(): void
    {
        $this->assertSame('shop.test', RedirectTarget::host('HTTPS://Shop.Test./x'));
        $this->assertSame('xn--bcher-kva.example', RedirectTarget::host('https://bücher.example/'));
        $this->assertNull(RedirectTarget::host('mailto:owner@example.com'));
    }
}
