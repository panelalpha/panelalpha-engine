<?php

namespace Tests\Unit\Domains;

use App\Lib\Domains\PublicUrlOverrides;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which override values follow a project's public URL when its main domain or port moves.
 */
final class PublicUrlOverridesTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, ?string}> */
    public static function values(): iterable
    {
        yield 'the old URL' => ['https://panel.example.test', 'https://panel.example.test', 'https://panel2.example.com', 'https://panel2.example.com'];
        yield 'the old URL with a slash' => ['https://panel.example.test/', 'https://panel.example.test', 'https://panel2.example.com', 'https://panel2.example.com/'];
        yield 'the old URL in capitals' => ['HTTPS://Panel.Example.Test', 'https://panel.example.test', 'https://panel2.example.com', 'https://panel2.example.com'];
        yield 'the old URL on a new port' => ['https://shop.example.test', 'https://shop.example.test', 'https://shop.example.test:8444', 'https://shop.example.test:8444'];
        yield 'another port of the old host' => ['https://panel.example.test:8443', 'https://panel.example.test', 'https://panel2.example.com', 'https://panel2.example.com:8443'];
        yield 'a path on the old host' => ['http://panel.example.test/hook?x=1', 'https://panel.example.test', 'https://panel2.example.com', 'http://panel2.example.com/hook?x=1'];
        yield 'another port when only the port moved' => ['https://shop.example.test:8443', 'https://shop.example.test', 'https://shop.example.test:8444', null];
        yield 'another host' => ['https://cdn.example.org', 'https://panel.example.test', 'https://panel2.example.com', null];
        yield 'a subdomain of the old host' => ['https://api.panel.example.test', 'https://panel.example.test', 'https://panel2.example.com', null];
        yield 'the old host without a scheme' => ['panel.example.test', 'https://panel.example.test', 'https://panel2.example.com', null];
        yield 'a URL with credentials' => ['https://user:pw@panel.example.test', 'https://panel.example.test', 'https://panel2.example.com', null];
        yield 'no URL' => ['secret', 'https://panel.example.test', 'https://panel2.example.com', null];
    }

    #[DataProvider('values')]
    public function test_a_value_follows_only_when_it_names_the_old_address(string $value, string $before, string $after, ?string $expected): void
    {
        $this->assertSame($expected, PublicUrlOverrides::moved($value, $before, $after));
    }
}
