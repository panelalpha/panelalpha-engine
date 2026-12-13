<?php

namespace Tests\Unit\Deploy\Port;

use App\Lib\Deploy\Port\ListeningSockets;
use App\Lib\Deploy\Port\SilentPort;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * A container that is up and does not answer on the port it publishes, and
 * what it listens on instead.
 */
class SilentPortTest extends TestCase
{
    /** `docker compose ps --format json`, one object per line. */
    private const PS = '{"Name":"project-app-1","Service":"app","State":"running","Publishers":[{"URL":"'.TestNetwork::ANY.'","TargetPort":4000,"PublishedPort":4000,"Protocol":"tcp"}]}'."\n"
        .'{"Name":"project-db-1","Service":"db","State":"running","Publishers":[]}'."\n"
        .'{"Name":"project-web-1","Service":"web","State":"exited","Publishers":[{"URL":"'.TestNetwork::ANY.'","TargetPort":80,"PublishedPort":8080,"Protocol":"tcp"}]}';

    /** /proc/<pid>/net/tcp header plus one LISTEN (0A) line. */
    private static function procNet(string $hexAddr, int $port): string
    {
        return "  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode\n"
            .sprintf("   0: %s:%04X 00000000:0000 0A 00000000:00000000 00:00000000 00000000  1000        0 12345 1 0000000000000000 100 0 0 10 0\n", $hexAddr, $port);
    }

    public function test_the_running_container_publishing_the_silent_port_is_found(): void
    {
        $this->assertSame(
            [['name' => 'project-app-1', 'service' => 'app', 'published' => 4000, 'target' => 4000, 'php' => false]],
            SilentPort::publishers(self::PS, [4000, 8080])
        );
    }

    public function test_the_array_form_of_ps_is_read_too(): void
    {
        $ps = '[{"Name":"p-app-1","Service":"app","State":"running","Publishers":[{"TargetPort":3000,"PublishedPort":8080}]}]';

        $this->assertSame([['name' => 'p-app-1', 'service' => 'app', 'published' => 8080, 'target' => 3000, 'php' => false]], SilentPort::publishers($ps, [8080]));
    }

    /** teslamate's shape: Phoenix bound to loopback inside the container. */
    public function test_a_port_bound_to_loopback_only_is_named(): void
    {
        $sockets = ListeningSockets::fromProcNet(self::procNet('0100007F', 4000));

        $this->assertSame(
            'app listens on 4000 on '.TestNetwork::LOOPBACK.' only, inside its container, so connections from outside it are refused. It has to listen on '.TestNetwork::ANY.'.',
            SilentPort::diagnose('app', 4000, 4000, $sockets)
        );
    }

    public function test_a_different_port_is_named(): void
    {
        $sockets = ListeningSockets::fromProcNet(self::procNet('00000000', 3000));

        $this->assertSame('app listens on 3000, not on 8000 (published as 8080).', SilentPort::diagnose('app', 8080, 8000, $sockets));
    }

    /** ofbiz's 8443 is TLS; the probe asked in plain HTTP. */
    public function test_a_port_that_is_bound_but_did_not_answer_http_says_so(): void
    {
        $sockets = ListeningSockets::fromProcNet(self::procNet('00000000', 8443));

        $this->assertStringContainsString('may expect HTTPS', SilentPort::diagnose('ofbiz', 8443, 8443, $sockets));
    }

    public function test_docker_dns_and_loopback_internals_are_not_named_as_the_apps_port(): void
    {
        // Floppy while migrating: gunicorn on loopback port 8001 and Docker's DNS
        // on its own loopback address, nginx not yet on 8000.
        $sockets = [['addr' => '0100007F', 'port' => 8001], ['addr' => '0B00007F', 'port' => 42273]];

        $diagnosis = SilentPort::diagnose('floppy', 8000, 8000, $sockets);

        $this->assertStringContainsString('listens only on 8001 on '.TestNetwork::LOOPBACK.', inside its container, not on 8000', $diagnosis);
        $this->assertStringContainsString('still starting', $diagnosis);
        $this->assertStringNotContainsString('42273', $diagnosis);
    }

    /** OpenSuperBot's gateway defaults to loopback port 4747; the deploy expected 3000. */
    public function test_a_loopback_only_listener_on_another_port_is_named_not_called_nothing(): void
    {
        $sockets = ListeningSockets::fromProcNet(self::procNet('0100007F', 4747));

        $diagnosis = SilentPort::diagnose('app', 3000, 3000, $sockets);

        $this->assertStringContainsString('listens only on 4747 on '.TestNetwork::LOOPBACK, $diagnosis);
        $this->assertStringContainsString(TestNetwork::ANY.':3000', $diagnosis);
        $this->assertStringNotContainsString('no TCP port', $diagnosis);
    }

    /** OpenSuperBot already listened on loopback port 4747; Floppy's gunicorn opens loopback 8001 before nginx binds 8000. */
    public function test_a_loopback_listener_on_another_port_is_told_apart(): void
    {
        $this->assertTrue(SilentPort::listensOnlyOnLoopbackElsewhere(ListeningSockets::fromProcNet(self::procNet('0100007F', 4747)), 3000));
        $this->assertTrue(SilentPort::listensOnlyOnLoopbackElsewhere([['addr' => '0100007F', 'port' => 8001], ['addr' => '0B00007F', 'port' => 42273]], 8000));
        $this->assertFalse(SilentPort::listensOnlyOnLoopbackElsewhere([['addr' => '00000000', 'port' => 3000]], 8080));
        $this->assertFalse(SilentPort::listensOnlyOnLoopbackElsewhere([], 3000));
    }

    public function test_a_process_bound_to_nothing_but_docker_dns_is_still_starting(): void
    {
        $this->assertTrue(SilentPort::listensOnNothing([], 3000));
        $this->assertTrue(SilentPort::listensOnNothing([['addr' => '0B00007F', 'port' => 42273]], 3000));
        $this->assertFalse(SilentPort::listensOnlyOnLoopbackElsewhere([['addr' => '0B00007F', 'port' => 42273]], 3000));
    }

    public function test_docker_dns_alone_is_still_nothing_listening(): void
    {
        $sockets = [['addr' => '0B00007F', 'port' => 42273]];

        $this->assertStringContainsString('listens on no TCP port yet', SilentPort::diagnose('app', 8080, 8080, $sockets));
    }

    public function test_a_loopback_listener_on_the_target_is_still_named(): void
    {
        $sockets = [['addr' => '0000000000000000FFFF00000100007F', 'port' => 8081], ['addr' => '0B00007F', 'port' => 42273]];

        $this->assertStringContainsString('8081 on '.TestNetwork::LOOPBACK.' only', SilentPort::diagnose('app', 8081, 8081, $sockets));
    }

    public function test_nothing_listening_yet_is_said_plainly(): void
    {
        $this->assertStringContainsString('listens on no TCP port yet', SilentPort::diagnose('app', 8080, 8080, []));
    }

    /** A Dockerfile FROM php:8.3-fpm with an index.php: FPM answers FastCGI on 9000, the probe asked in HTTP. */
    public function test_php_fpm_on_9000_is_named_with_what_to_put_in_front_of_it(): void
    {
        $diagnosis = SilentPort::diagnose('app', 9000, 9000, ListeningSockets::fromProcNet(self::procNet('00000000', 9000)), php: true);

        $this->assertStringContainsString('app listens on 9000, but did not answer HTTP there', $diagnosis);
        $this->assertStringContainsString('PHP-FPM serves FastCGI', $diagnosis);
        $this->assertStringContainsString('php:<version>-apache', $diagnosis);
        $this->assertStringNotContainsString('may expect HTTPS', $diagnosis);
    }

    /** A bare php:8.3-fpm image the engine routed to 80: FPM listens on 9000 only, and routing there would not help. */
    public function test_php_fpm_alone_on_9000_is_named_when_another_port_was_checked(): void
    {
        $fpm = SilentPort::diagnose('app', 8080, 80, ListeningSockets::fromProcNet(self::procNet('00000000', 9000)), php: true);
        $this->assertStringContainsString('app listens on 9000, not on 80 (published as 8080): 9000 is where PHP-FPM serves FastCGI', $fpm);

        $sockets = [['addr' => '00000000', 'port' => 9000], ['addr' => '00000000', 'port' => 3000]];
        $this->assertSame('app listens on 3000, 9000, not on 80 (published as 8080).', SilentPort::diagnose('app', 8080, 80, $sockets, php: true));
    }

    /** MinIO, SonarQube and Portainer serve HTTP on 9000, so 9000 is published as-is rather than put behind a web server. */
    public function test_9000_is_php_fpm_only_in_a_php_container(): void
    {
        $sockets = ListeningSockets::fromProcNet(self::procNet('00000000', 9000));

        $this->assertSame('app listens on 9000, not on 80 (published as 8080).', SilentPort::diagnose('app', 8080, 80, $sockets));
        $this->assertStringContainsString('may expect HTTPS', SilentPort::diagnose('app', 9000, 9000, $sockets));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function containers(): iterable
    {
        yield 'the official image' => ['php:8.3-fpm', '"docker-php-entrypoi…"', true];
        yield 'built from it' => ['project-app', '"docker-php-entrypoi…"', true];
        yield 'another image of FPM' => ['wordpress:6-fpm', '"docker-entrypoint.s…"', true];
        yield 'MinIO' => ['minio/minio', '"/usr/bin/docker-ent…"', false];
        yield 'SonarQube' => ['sonarqube:community', '"/opt/sonarqube/dock…"', false];
    }

    #[DataProvider('containers')]
    public function test_a_php_container_is_known_by_its_image_or_command(string $image, string $command, bool $php): void
    {
        $ps = json_encode(['Name' => 'p-app-1', 'Service' => 'app', 'State' => 'running', 'Image' => $image, 'Command' => $command,
            'Publishers' => [['TargetPort' => 9000, 'PublishedPort' => 9000]]]);

        $this->assertSame($php, SilentPort::publishers((string) $ps, [9000])[0]['php']);
    }

    /** Every sentence {@see SilentPort::diagnose()} writes has a cause, so the telemetry signature never falls back to none. */
    public function test_every_diagnosis_has_its_cause(): void
    {
        $diagnoses = [
            [SilentPort::CAUSE_LISTENS_NOWHERE, SilentPort::diagnose('app', 8080, 8080, [])],
            [SilentPort::CAUSE_LOOPBACK_ELSEWHERE, SilentPort::diagnose('app', 3000, 3000, ListeningSockets::fromProcNet(self::procNet('0100007F', 4747)))],
            [SilentPort::CAUSE_LOOPBACK_ONLY, SilentPort::diagnose('app', 4000, 4000, ListeningSockets::fromProcNet(self::procNet('0100007F', 4000)))],
            [SilentPort::CAUSE_NOT_HTTP, SilentPort::diagnose('ofbiz', 8443, 8443, ListeningSockets::fromProcNet(self::procNet('00000000', 8443)))],
            [SilentPort::CAUSE_PHP_FPM, SilentPort::diagnose('app', 9000, 9000, ListeningSockets::fromProcNet(self::procNet('00000000', 9000)), php: true)],
            [SilentPort::CAUSE_PHP_FPM, SilentPort::diagnose('app', 8080, 80, ListeningSockets::fromProcNet(self::procNet('00000000', 9000)), php: true)],
            [SilentPort::CAUSE_OTHER_PORT, SilentPort::diagnose('app', 8080, 8000, ListeningSockets::fromProcNet(self::procNet('00000000', 3000)))],
        ];

        foreach ($diagnoses as [$cause, $diagnosis]) {
            $this->assertSame($cause, SilentPort::cause($diagnosis), $diagnosis);
            $this->assertSame($cause, SilentPort::cause('The application is running but does not answer on the port it publishes. '.$diagnosis.' Its output is in the deploy log.'), $diagnosis);
        }
    }

    public function test_the_cause_is_the_first_containers(): void
    {
        $message = SilentPort::diagnose('web', 8080, 8000, ListeningSockets::fromProcNet(self::procNet('00000000', 3000)))
            .' '.SilentPort::diagnose('worker', 9000, 9000, []);

        $this->assertSame(SilentPort::CAUSE_OTHER_PORT, SilentPort::cause($message));
        $this->assertNull(SilentPort::cause('The application is running but does not answer on the port it publishes.'));
    }
}
