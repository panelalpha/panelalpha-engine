<?php

namespace Tests\Unit\Backup\ManifestKey;

use App\Lib\Backup\ManifestKey\ManifestKey;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A backup key as the panel sends it: 32 bytes in canonical base64, named by a fingerprint that is not the key. */
class ManifestKeyTest extends TestCase
{
    public function test_a_key_is_named_by_the_first_sixteen_hex_characters_of_its_sha256(): void
    {
        $bytes = random_bytes(32);
        $key = ManifestKey::fromBase64(base64_encode($bytes));

        $this->assertSame(substr(hash('sha256', $bytes), 0, 16), $key->fingerprint());
        $this->assertTrue(ManifestKey::isFingerprint($key->fingerprint()));
        $this->assertSame($bytes, $key->bytes());
        $this->assertSame(base64_encode($bytes), $key->encoded());
    }

    public function test_a_dump_of_a_key_shows_its_fingerprint_only(): void
    {
        $key = ManifestKey::fromBase64(base64_encode(random_bytes(32)));

        $dump = print_r($key, true);

        $this->assertStringContainsString($key->fingerprint(), $dump);
        $this->assertStringNotContainsString($key->encoded(), $dump);
        $this->assertStringNotContainsString($key->bytes(), $dump);
    }

    #[DataProvider('notKeys')]
    public function test_anything_but_32_bytes_in_canonical_base64_is_refused(string $encoded): void
    {
        $this->expectException(InvalidArgumentException::class);

        ManifestKey::fromBase64($encoded);
    }

    /** @return iterable<string, array{string}> */
    public static function notKeys(): iterable
    {
        $key = base64_encode(hash('sha256', 'a key', true));
        yield 'empty' => [''];
        yield '31 bytes' => [base64_encode(str_repeat('ab', 15).'c')];
        yield '33 bytes' => [base64_encode(str_repeat('abc', 11))];
        yield 'hex of 32 bytes' => [hash('sha256', 'a key')];
        yield 'url-safe base64' => [strtr($key, '+/', '-_') === $key ? '-'.substr($key, 1) : strtr($key, '+/', '-_')];
        yield 'without padding' => [rtrim($key, '=')];
        yield 'with a newline' => [$key."\n"];
        yield 'spare bits set in the last character' => [substr($key, 0, 42).'B='];
        yield 'one byte repeated' => [base64_encode(str_repeat("\0", 32))];
    }

    public function test_a_fingerprint_is_sixteen_lower_case_hex_characters(): void
    {
        $this->assertFalse(ManifestKey::isFingerprint('3F9A1C0B77D2E4A6'));
        $this->assertFalse(ManifestKey::isFingerprint('3f9a1c0b77d2e4a'));
        $this->assertFalse(ManifestKey::isFingerprint("3f9a1c0b77d2e4a6\n"));
        $this->assertFalse(ManifestKey::isFingerprint(null));
    }
}
