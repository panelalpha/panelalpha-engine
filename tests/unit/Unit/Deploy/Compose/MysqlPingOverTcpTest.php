<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\MysqlPingOverTcp;
use App\Lib\Deploy\Compose\ServiceHardener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * afaneca/myfin on GO!: `db` (mysql:8.4) checks `mysqladmin ping --silent`, over the socket. Hardened,
 * the CPU-capped `db` got a 60s start period, so Docker probed every 5s and caught the temporary
 * `--skip-networking` server the image runs while it initialises: `db` turned healthy, `myfin-api`
 * ran `prisma migrate deploy` against `db:3306` while nothing listened there and failed with P1001.
 */
class MysqlPingOverTcpTest extends TestCase
{
    /** @return iterable<string, array{mixed, mixed}> */
    public static function socketPings(): iterable
    {
        yield 'myfin: exec form, no host' => [
            ['CMD', 'mysqladmin', 'ping', '--silent'],
            ['CMD', 'mysqladmin', '-h'.TestNetwork::LOOPBACK, 'ping', '--silent'],
        ];
        yield 'exec form, -h localhost' => [
            ['CMD', 'mysqladmin', 'ping', '-h', 'localhost'],
            ['CMD', 'mysqladmin', 'ping', '-h', TestNetwork::LOOPBACK],
        ];
        yield 'exec form, -hlocalhost' => [
            ['CMD', 'mariadb-admin', 'ping', '-hlocalhost', '-uroot'],
            ['CMD', 'mariadb-admin', 'ping', '-h'.TestNetwork::LOOPBACK, '-uroot'],
        ];
        yield 'exec form, --host=localhost' => [
            ['CMD', '/usr/bin/mysqladmin', 'ping', '--host=localhost'],
            ['CMD', '/usr/bin/mysqladmin', 'ping', '--host='.TestNetwork::LOOPBACK],
        ];
        yield 'shell form, no host' => [
            ['CMD-SHELL', 'mysqladmin ping -u root -p$$MYSQL_ROOT_PASSWORD'],
            ['CMD-SHELL', 'mysqladmin -h'.TestNetwork::LOOPBACK.' ping -u root -p$$MYSQL_ROOT_PASSWORD'],
        ];
        yield 'shell form, -h localhost' => [
            ['CMD-SHELL', 'mysqladmin ping -h localhost -u root --silent'],
            ['CMD-SHELL', 'mysqladmin ping -h '.TestNetwork::LOOPBACK.' -u root --silent'],
        ];
        yield 'shell form, quoted --host localhost' => [
            ['CMD-SHELL', 'mariadb-admin ping --host "localhost"'],
            ['CMD-SHELL', 'mariadb-admin ping --host "'.TestNetwork::LOOPBACK.'"'],
        ];
        yield 'shell form, only the ping in a chain' => [
            ['CMD-SHELL', 'mysqladmin ping --silent && echo ok || exit 1'],
            ['CMD-SHELL', 'mysqladmin -h'.TestNetwork::LOOPBACK.' ping --silent && echo ok || exit 1'],
        ];
        yield 'string form' => [
            'mysqladmin ping',
            'mysqladmin -h'.TestNetwork::LOOPBACK.' ping',
        ];
    }

    #[DataProvider('socketPings')]
    public function test_a_socket_ping_goes_over_tcp(mixed $test, mixed $expected): void
    {
        $this->assertSame($expected, MysqlPingOverTcp::test($test));
        $this->assertSame($expected, MysqlPingOverTcp::apply(['healthcheck' => ['test' => $test]])['healthcheck']['test']);
    }

    /** @return iterable<string, array{mixed}> */
    public static function leftAlone(): iterable
    {
        yield 'already TCP' => [['CMD', 'mysqladmin', 'ping', '-h', TestNetwork::LOOPBACK]];
        yield 'another host' => [['CMD-SHELL', 'mysqladmin ping -h db']];
        yield 'host in the same word' => [['CMD', 'mysqladmin', 'ping', '-hdb']];
        yield 'a chosen protocol' => [['CMD', 'mysqladmin', 'ping', '--protocol=socket']];
        yield 'a chosen socket' => [['CMD-SHELL', 'mysqladmin ping -S /run/mysqld/mysqld.sock']];
        yield 'not a ping' => [['CMD', 'mysqladmin', 'status']];
        yield 'MariaDB\'s own script' => [['CMD', 'healthcheck.sh', '--connect', '--innodb_initialized']];
        yield 'postgres' => [['CMD-SHELL', 'pg_isready -U app']];
        yield 'mysql client' => [['CMD-SHELL', 'mysql -e "SELECT 1"']];
        yield 'NONE' => [['NONE']];
        yield 'engine sidecar' => [['CMD-SHELL', 'mariadb-admin ping -h'.TestNetwork::LOOPBACK.' -uroot -p"$$MYSQL_ROOT_PASSWORD" 2>/dev/null || mysqladmin ping -h'.TestNetwork::LOOPBACK.' -uroot -p"$$MYSQL_ROOT_PASSWORD"']];
    }

    #[DataProvider('leftAlone')]
    public function test_anything_else_is_left_alone(mixed $test): void
    {
        $this->assertNull(MysqlPingOverTcp::test($test));
        $this->assertSame(['test' => $test], MysqlPingOverTcp::apply(['healthcheck' => ['test' => $test]])['healthcheck']);
    }

    public function test_a_service_without_a_healthcheck_is_unchanged(): void
    {
        $this->assertSame(['image' => 'mysql:8.4'], MysqlPingOverTcp::apply(['image' => 'mysql:8.4']));
        $this->assertSame(['healthcheck' => ['disable' => true]], MysqlPingOverTcp::apply(['healthcheck' => ['disable' => true]]));
    }

    /** The hardened myfin `db`: TCP ping, and the start period it got before is still there. */
    public function test_the_hardener_pings_myfin_s_database_over_tcp(): void
    {
        $db = ServiceHardener::harden('db', [
            'image' => 'mysql:8.4',
            'healthcheck' => ['test' => ['CMD', 'mysqladmin', 'ping', '--silent']],
        ]);

        $this->assertSame(['CMD', 'mysqladmin', '-h'.TestNetwork::LOOPBACK, 'ping', '--silent'], $db['healthcheck']['test']);
        $this->assertSame('60s', $db['healthcheck']['start_period']);
    }
}
