<?php

namespace Tests\Unit\Rules;

use App\Rules\DomainName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A domain the engine takes is one whose files (`<name>.conf.tmp-<16 hex>`) fit a 255-byte file name. */
class DomainNameTest extends TestCase
{
    public function test_a_name_up_to_the_longest_the_engine_can_name_files_after_is_a_domain(): void
    {
        $name = self::nameOfLength(DomainName::MAX_LENGTH);

        $this->assertSame(1, preg_match(DomainName::REGEX, $name));
        $this->assertTrue(DomainName::isHostname($name));
        $this->assertLessThanOrEqual(255, strlen($name.'.conf.tmp-'.str_repeat('0', 16)));
    }

    #[DataProvider('tooLong')]
    public function test_a_longer_name_is_refused(int $length): void
    {
        $name = self::nameOfLength($length);

        $this->assertSame(0, preg_match(DomainName::REGEX, $name));
        $this->assertFalse(DomainName::isHostname($name));
    }

    /** @return iterable<string, array{int}> */
    public static function tooLong(): iterable
    {
        yield 'one over' => [DomainName::MAX_LENGTH + 1];
        yield 'the DNS limit' => [253];
        yield 'over the DNS limit' => [254];
        yield 'the vhost name limit' => [255];
    }

    public function test_a_label_is_at_most_63_characters_the_last_one_too(): void
    {
        $this->assertSame(1, preg_match(DomainName::REGEX, str_repeat('a', 63).'.'.str_repeat('b', 63)));
        $this->assertSame(0, preg_match(DomainName::REGEX, str_repeat('a', 64).'.test'));
        $this->assertSame(0, preg_match(DomainName::REGEX, 'a.'.str_repeat('b', 64)));
        $this->assertFalse(DomainName::isHostname(str_repeat('a', 64).'.test'));
    }

    public function test_an_alias_that_is_no_string_or_no_hostname_is_refused(): void
    {
        $this->assertFalse(DomainName::isHostname(null));
        $this->assertFalse(DomainName::isHostname('under_score!.test'));
        $this->assertTrue(DomainName::isHostname('shop.test'));
    }

    /** A bare label is a hostname, but no alias: it would serve `Host: com` from the customer's site. */
    public function test_an_alias_needs_at_least_two_labels(): void
    {
        foreach (['com', 'intranet', 'com.', '.com'] as $name) {
            $this->assertFalse(DomainName::isAliasName($name), $name);
        }
        $this->assertTrue(DomainName::isAliasName('shop.test'));
        $this->assertTrue(DomainName::isAliasName('www.shop.test'));
        $this->assertFalse(DomainName::isAliasName('under_score!.test'));
    }

    /** Labels of 63 characters joined by dots, ending in a letters-only label, exactly $length long. */
    private static function nameOfLength(int $length): string
    {
        $labels = [];
        $left = $length;
        while ($left > 64 + 3) {
            $labels[] = str_repeat('a', 63);
            $left -= 64;
        }
        $labels[] = str_repeat('a', $left - 4);
        $labels[] = 'bcd';
        $name = implode('.', $labels);
        assert(strlen($name) === $length);

        return $name;
    }
}
