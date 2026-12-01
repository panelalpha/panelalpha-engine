<?php

namespace Tests\Unit\Backup\ManifestKey;

use App\Lib\Backup\ManifestKey\ManifestEncryption;
use App\Lib\Backup\ManifestKey\SecretFields;
use App\Lib\Backup\Stored\StoredManifest;
use App\Lib\Backup\Stored\UnsupportedManifestVersion;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedManifestKeys;
use Tests\Support\StoredManifestFixture;

/** The secret values of a manifest sealed with a backup key: what is sealed, what opens them, and what does not. */
class ManifestEncryptionTest extends TestCase
{
    private const array SECRETS = ['base64:abc', 'db-pass', 'site-hash', 'ftp-hash', 'sftp-hash', 'PRIVATE KEY', 'CERTIFICATE'];

    public function test_every_secret_value_is_sealed_and_everything_else_stays_readable(): void
    {
        $plain = self::document();

        $sealed = ManifestEncryption::seal($plain, FixedManifestKeys::key(1));
        $json = StoredManifestFixture::json($sealed);

        foreach ([...self::SECRETS, str_repeat('A', 40), str_repeat('B', 40), '"admin"'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertSame(['schema_version', 'encryption'], array_slice(array_keys($sealed), 0, 2));
        $this->assertSame(2, $sealed['schema_version']);
        $this->assertSame(['cipher' => 'xchacha20-poly1305-ietf', 'key_fingerprint' => FixedManifestKeys::key(1)->fingerprint()], array_diff_key($sealed['encryption'], ['id' => true]));
        $this->assertSame(['APP_KEY'], array_keys($sealed['environment']['env_vars']));
        $this->assertSame(['crt', 'key'], array_keys($sealed['domains'][0]['certificate']['files']));
        $this->assertSame('custom', $sealed['domains'][0]['certificate']['kind']);
        $this->assertSame('mysql_native_password', $sealed['mysql']['users'][0]['sign_in']['plugin']);
        $this->assertSame(['shop_app' => 'ALL PRIVILEGES'], $sealed['mysql']['users'][0]['grants']);
        $this->assertTrue($sealed['access']['site_password']['enabled']);
        $this->assertSame('ftpuser', $sealed['ftp_accounts'][0]['user']);
        $this->assertSame('ssh-ed25519 AAAA', $sealed['sftp_accounts'][0]['public_key']);
        foreach (['project', 'deploy', 'wordpress', 'items', 'backup', 'incomplete'] as $section) {
            $this->assertSame($plain[$section], $sealed[$section]);
        }
        $this->assertCount(10, SecretFields::in($sealed));
    }

    public function test_a_sealed_manifest_opens_to_the_values_it_was_written_with(): void
    {
        $plain = self::document();
        $key = FixedManifestKeys::key(1);

        $opened = ManifestEncryption::open(self::throughJson(ManifestEncryption::seal($plain, $key)), $key);

        $this->assertSame(2, $opened['schema_version']);
        unset($opened['encryption'], $opened['schema_version'], $plain['schema_version']);
        ksort($opened);
        ksort($plain);
        $this->assertSame($plain, $opened);
    }

    public function test_the_same_value_is_sealed_differently_each_time(): void
    {
        $key = FixedManifestKeys::key(1);

        $first = ManifestEncryption::seal(self::document(), $key);
        $second = ManifestEncryption::seal(self::document(), $key);

        $this->assertNotSame($first['environment']['app_database_password'], $second['environment']['app_database_password']);
        $this->assertNotSame($first['encryption']['id'], $second['encryption']['id']);
    }

    public function test_a_short_and_a_longer_secret_seal_to_the_same_length(): void
    {
        $key = FixedManifestKeys::key(1);

        $short = ManifestEncryption::seal(self::document(['environment' => ['app_database_password' => 'a']]), $key);
        $longer = ManifestEncryption::seal(self::document(['environment' => ['app_database_password' => 'a-longer-password']]), $key);

        $this->assertSame(strlen(self::sealedAt($short, ['environment', 'app_database_password'])), strlen(self::sealedAt($longer, ['environment', 'app_database_password'])));
    }

    public function test_another_key_does_not_open_it(): void
    {
        $sealed = ManifestEncryption::seal(self::document(), FixedManifestKeys::key(1));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not open with the key '.FixedManifestKeys::key(2)->fingerprint());

        ManifestEncryption::open($sealed, FixedManifestKeys::key(2));
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $change */
    #[DataProvider('changes')]
    public function test_a_changed_manifest_does_not_open(callable $change, string $reason): void
    {
        $key = FixedManifestKeys::key(1);
        $sealed = ManifestEncryption::seal(self::document(), $key);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        ManifestEncryption::open($change($sealed), $key);
    }

    /** @return iterable<string, array{callable(array<string, mixed>): array<string, mixed>, string}> */
    public static function changes(): iterable
    {
        yield 'a flipped bit' => [static function (array $sealed): array {
            $bytes = base64_decode($sealed['environment']['app_database_password']['$encrypted']);
            $bytes[40] = chr(ord($bytes[40]) ^ 1);
            $sealed['environment']['app_database_password']['$encrypted'] = base64_encode($bytes);

            return $sealed;
        }, 'environment.app_database_password does not open'];
        yield 'two values swapped between fields' => [static function (array $sealed): array {
            [$sealed['ftp_accounts'][0]['password_hash'], $sealed['sftp_accounts'][0]['password_hash']] = [$sealed['sftp_accounts'][0]['password_hash'], $sealed['ftp_accounts'][0]['password_hash']];

            return $sealed;
        }, 'ftp_accounts.0.password_hash does not open'];
        yield 'two values swapped between users' => [static function (array $sealed): array {
            [$sealed['mysql']['users'][0]['sign_in']['authentication_string'], $sealed['mysql']['users'][1]['sign_in']['authentication_string']] = [$sealed['mysql']['users'][1]['sign_in']['authentication_string'], $sealed['mysql']['users'][0]['sign_in']['authentication_string']];

            return $sealed;
        }, 'mysql.users.0.sign_in.authentication_string does not open'];
        yield 'an env value under another name' => [static function (array $sealed): array {
            $sealed['environment']['env_vars'] = ['OTHER' => $sealed['environment']['env_vars']['APP_KEY']];

            return $sealed;
        }, 'environment.env_vars.OTHER does not open'];
        yield 'a value from another manifest of the same project' => [static function (array $sealed): array {
            $other = ManifestEncryption::seal(self::document(), FixedManifestKeys::key(1));
            $sealed['environment']['app_database_password'] = $other['environment']['app_database_password'];

            return $sealed;
        }, 'environment.app_database_password does not open'];
        yield 'the secrets of one backup under the name of another project' => [static function (array $sealed): array {
            $sealed['project']['username'] = 'blog';

            return $sealed;
        }, 'does not open'];
        yield 'the secrets of one backup under another backup id' => [static function (array $sealed): array {
            $sealed['backup']['id'] = 13;

            return $sealed;
        }, 'does not open'];
        yield 'another fingerprint claimed' => [static function (array $sealed): array {
            $sealed['encryption']['key_fingerprint'] = FixedManifestKeys::key(2)->fingerprint();

            return $sealed;
        }, 'does not open'];
        yield 'a plain value where a sealed one belongs' => [static function (array $sealed): array {
            $sealed['environment']['app_database_password'] = 'chosen-by-someone-else';

            return $sealed;
        }, 'environment.app_database_password is not sealed'];
        yield 'a secret value added in plain' => [static function (array $sealed): array {
            $sealed['environment']['env_vars']['ADDED'] = 'plain';

            return $sealed;
        }, 'environment.env_vars.ADDED is not sealed'];
        yield 'an envelope with a second member' => [static function (array $sealed): array {
            $sealed['access']['site_password']['hash']['note'] = 'x';

            return $sealed;
        }, 'access.site_password.hash is not sealed'];
        yield 'a truncated envelope' => [static function (array $sealed): array {
            $sealed['access']['site_password']['hash'] = ['$encrypted' => base64_encode(random_bytes(40))];

            return $sealed;
        }, 'access.site_password.hash is not sealed'];
    }

    /** @param  array<string, mixed>  $encryption */
    #[DataProvider('headers')]
    public function test_an_encryption_block_this_engine_does_not_take_is_refused(array $encryption, string $reason): void
    {
        $sealed = ManifestEncryption::seal(self::document(), FixedManifestKeys::key(1));
        $sealed['encryption'] = [...$sealed['encryption'], ...$encryption];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        StoredManifest::parse(StoredManifestFixture::json($sealed), new FixedManifestKeys(FixedManifestKeys::key(1)));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function headers(): iterable
    {
        yield 'another cipher' => [['cipher' => 'aes-128-ecb'], 'encryption.cipher'];
        yield 'a fingerprint that is not one' => [['key_fingerprint' => '../../etc'], 'encryption.key_fingerprint'];
        yield 'an id that is not one' => [['id' => 'short'], 'encryption.id'];
    }

    public function test_the_reader_restores_from_a_sealed_manifest_with_the_current_or_an_earlier_key(): void
    {
        $json = StoredManifestFixture::json(ManifestEncryption::seal(self::document(), FixedManifestKeys::key(1)));

        foreach ([new FixedManifestKeys(FixedManifestKeys::key(1)), new FixedManifestKeys(FixedManifestKeys::key(2), FixedManifestKeys::key(1))] as $keys) {
            $manifest = StoredManifest::parse($json, $keys);

            $this->assertNull($manifest->missingKey());
            $this->assertSame(['cipher' => 'xchacha20-poly1305-ietf', 'key_fingerprint' => FixedManifestKeys::key(1)->fingerprint(), 'readable' => true], $manifest->encryption());
            $this->assertSame('db-pass', $manifest->environment()['app_database_password']);
            $this->assertSame(['APP_KEY' => 'base64:abc'], $manifest->environment()['env_vars']);
            $this->assertSame(['username' => 'admin'], $manifest->environment()['app_credentials']);
            $this->assertSame('*'.str_repeat('B', 40), $manifest->passwordHashOf('shop_ex'));
            $this->assertSame(hash('sha256', $json), $manifest->sha256());
        }
    }

    public function test_what_is_shown_of_a_sealed_manifest_holds_no_secret_value_with_or_without_the_key(): void
    {
        $json = StoredManifestFixture::json(ManifestEncryption::seal(self::document(), FixedManifestKeys::key(1)));

        foreach ([new FixedManifestKeys(FixedManifestKeys::key(1)), new FixedManifestKeys(FixedManifestKeys::key(2)), null] as $keys) {
            $shown = StoredManifest::parse($json, $keys)->document();
            $text = StoredManifestFixture::json($shown);

            foreach ([...self::SECRETS, str_repeat('A', 40), '$encrypted'] as $secret) {
                $this->assertStringNotContainsString($secret, $text);
            }
            $this->assertSame(['encrypted' => true], $shown['environment']['app_database_password']);
            $this->assertSame(['APP_KEY' => ['encrypted' => true]], $shown['environment']['env_vars']);
            $this->assertSame('shop_', $shown['mysql']['prefix']);
            $this->assertSame(2, $shown['schema_version']);
        }
    }

    public function test_without_the_key_the_manifest_is_still_read_and_names_the_key_it_needs(): void
    {
        $json = StoredManifestFixture::json(ManifestEncryption::seal(self::document(), FixedManifestKeys::key(1)));

        foreach ([new FixedManifestKeys(FixedManifestKeys::key(2)), new FixedManifestKeys, null] as $keys) {
            $manifest = StoredManifest::parse($json, $keys);

            $this->assertSame(FixedManifestKeys::key(1)->fingerprint(), $manifest->missingKey());
            $this->assertFalse($manifest->encryption()['readable']);
            $this->assertSame('container', $manifest->runtime());
            $this->assertSame(['shop_app', 'shop_extra'], $manifest->databases());
            $this->assertCount(5, $manifest->items());
            $this->assertNull($manifest->environment()['app_database_password']);
            $this->assertNull($manifest->passwordHashOf('shop_ex'));
        }
    }

    public function test_a_plain_manifest_names_no_encryption_and_is_read_as_before(): void
    {
        $manifest = StoredManifest::parse(StoredManifestFixture::json(self::document()), new FixedManifestKeys(FixedManifestKeys::key(1)));

        $this->assertNull($manifest->encryption());
        $this->assertNull($manifest->missingKey());
        $this->assertSame('db-pass', $manifest->environment()['app_database_password']);
        $this->assertSame('*'.str_repeat('B', 40), $manifest->passwordHashOf('shop_ex'));
    }

    public function test_what_is_shown_of_a_plain_manifest_hides_every_secret_value_and_nothing_else(): void
    {
        $plain = self::document();
        $plain['environment']['env_vars']['EMPTY'] = null;
        $plain['environment']['app_credentials'] = null;

        $shown = StoredManifest::parse(StoredManifestFixture::json($plain))->document();
        $text = StoredManifestFixture::json($shown);

        foreach ([...self::SECRETS, str_repeat('A', 40), str_repeat('B', 40)] as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
        $this->assertSame(['APP_KEY' => ['hidden' => true], 'EMPTY' => null], $shown['environment']['env_vars']);
        $this->assertNull($shown['environment']['app_credentials']);
        $this->assertSame(['hidden' => true], $shown['environment']['app_database_password']);
        $this->assertSame(['crt' => ['hidden' => true], 'key' => ['hidden' => true]], $shown['domains'][0]['certificate']['files']);
        $this->assertSame(['enabled' => true, 'hash' => ['hidden' => true], 'version' => 2], $shown['access']['site_password']);
        $this->assertSame(['plugin' => 'mysql_native_password', 'authentication_string' => ['hidden' => true]], $shown['mysql']['users'][1]['sign_in']);
        $this->assertSame(['hidden' => true], $shown['ftp_accounts'][0]['password_hash']);
        $this->assertSame(['hidden' => true], $shown['sftp_accounts'][0]['password_hash']);
        $this->assertSame('ssh-ed25519 AAAA', $shown['sftp_accounts'][0]['public_key']);
        $this->assertSame(1, $shown['schema_version']);
        $this->assertArrayNotHasKey('encryption', $shown);
        foreach (['project', 'deploy', 'wordpress', 'items', 'backup', 'incomplete'] as $section) {
            $this->assertSame($plain[$section], $shown[$section]);
        }
    }

    /** @param  array<string, mixed>  $changes */
    #[DataProvider('versions')]
    public function test_the_schema_version_says_whether_the_values_are_sealed(array $changes, bool $sealed, string $exception): void
    {
        $document = $sealed ? ManifestEncryption::seal(self::document(), FixedManifestKeys::key(1)) : self::document();

        $this->expectException($exception);

        StoredManifest::parse(StoredManifestFixture::json([...$document, ...$changes]), new FixedManifestKeys(FixedManifestKeys::key(1)));
    }

    /** @return iterable<string, array{array<string, mixed>, bool, class-string<\Throwable>}> */
    public static function versions(): iterable
    {
        yield 'sealed values under schema_version 1' => [['schema_version' => 1], true, InvalidArgumentException::class];
        yield 'plain values under schema_version 2' => [['schema_version' => 2], false, InvalidArgumentException::class];
        yield 'a later schema, sealed or not' => [['schema_version' => 3], true, UnsupportedManifestVersion::class];
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed> backup 12 of a container project with a secret in every place a manifest holds one
     */
    private static function document(array $changes = []): array
    {
        return StoredManifestFixture::backup([
            'domains' => [[
                'domain' => 'shop.example.test', 'type' => 'main', 'details' => ['document_root' => '/shop.example.test/public_html'],
                'certificate' => ['kind' => 'custom', 'files' => ['crt' => 'CERTIFICATE', 'key' => 'PRIVATE KEY']],
            ]],
            'access' => ['site_password' => ['enabled' => true, 'hash' => 'site-hash', 'version' => 2], 'settings' => ['plan' => 'pro']],
            'ftp_accounts' => [['user' => 'ftpuser', 'directory' => '/', 'details' => [], 'password_hash' => 'ftp-hash']],
            'sftp_accounts' => [['username' => 'sftpuser', 'auth_method' => 'password', 'password_hash' => 'sftp-hash', 'public_key' => 'ssh-ed25519 AAAA', 'details' => []]],
            ...$changes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    private static function throughJson(array $document): array
    {
        return json_decode(StoredManifestFixture::json($document), true, 64, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $sealed
     * @param  list<string>  $path
     */
    private static function sealedAt(array $sealed, array $path): string
    {
        return (string) SecretFields::valueAt($sealed, $path)['$encrypted'];
    }
}
