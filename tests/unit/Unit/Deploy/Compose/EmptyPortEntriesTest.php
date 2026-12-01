<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\EmptyPortEntries;
use PHPUnit\Framework\TestCase;

/**
 * `"${DATABASE_PORT}:${DATABASE_PORT}"` with nothing setting the variable interpolates to `":"`, and compose
 * refuses the whole file ("no port specified: :<empty>") instead of starting the services beside it.
 */
class EmptyPortEntriesTest extends TestCase
{
    public function test_a_port_mapping_whose_variable_nothing_sets_is_dropped(): void
    {
        $result = EmptyPortEntries::dropped(
            ['services' => ['database' => ['image' => 'postgres:16', 'ports' => ['${DATABASE_PORT}:${DATABASE_PORT}']]]],
            ['DATABASE_PORT' => [null]]
        );

        $this->assertArrayNotHasKey('ports', $result['compose']['services']['database']);
        $this->assertSame(['database ${DATABASE_PORT}:${DATABASE_PORT}'], $result['dropped']);
    }

    public function test_the_same_mapping_is_kept_once_the_variable_is_set(): void
    {
        $services = ['services' => ['database' => ['image' => 'postgres:16', 'ports' => ['${DATABASE_PORT}:${DATABASE_PORT}']]]];

        $result = EmptyPortEntries::dropped($services, ['DATABASE_PORT' => ['5432']]);

        $this->assertSame($services, $result['compose']);
        $this->assertSame([], $result['dropped']);
    }

    public function test_a_blank_value_in_dot_env_is_not_a_port(): void
    {
        // `.env` holds `DATABASE_PORT=` : set, so compose interpolates nothing, and the file is still refused.
        $result = EmptyPortEntries::dropped(
            ['services' => ['database' => ['ports' => ['${DATABASE_PORT}:${DATABASE_PORT}']]]],
            ['DATABASE_PORT' => ['']]
        );

        $this->assertSame([], $result['compose']['services']['database']);
    }

    public function test_an_entry_with_a_written_container_port_is_left_alone(): void
    {
        $services = ['services' => ['app' => ['ports' => ['${APP_PORT}:3000', ':3000', '8080:80', '3000']]]];

        $result = EmptyPortEntries::dropped($services, ['APP_PORT' => [null]]);

        $this->assertSame($services, $result['compose']);
        $this->assertSame([], $result['dropped']);
    }

    public function test_a_default_is_the_port(): void
    {
        $services = ['services' => ['app' => ['ports' => ['${APP_PORT:-8080}:8080']]]];

        $result = EmptyPortEntries::dropped($services, ['APP_PORT' => [null]]);

        $this->assertSame($services, $result['compose']);
    }

    public function test_a_host_side_variable_that_is_unset_still_publishes_the_container_port(): void
    {
        // Compose reads `:3000` as "publish on a port of its own choosing", which it accepts.
        $services = ['services' => ['app' => ['ports' => ['${BIND_HOST}:3000']]]];

        $result = EmptyPortEntries::dropped($services, ['BIND_HOST' => [null]]);

        $this->assertSame($services, $result['compose']);
    }

    public function test_a_variable_a_process_sets_is_left_to_compose(): void
    {
        // PATH is set in the account container's own environment, which the engine cannot read.
        $services = ['services' => ['app' => ['ports' => ['${PATH}:3000']]]];

        $result = EmptyPortEntries::dropped($services, []);

        $this->assertSame($services, $result['compose']);
    }

    public function test_the_long_syntax_is_left_to_compose(): void
    {
        $services = ['services' => ['app' => ['ports' => [['target' => 3000, 'published' => '8080']]]]];

        $result = EmptyPortEntries::dropped($services, []);

        $this->assertSame($services, $result['compose']);
    }

    public function test_a_protocol_suffix_is_a_port(): void
    {
        $services = ['services' => ['app' => ['ports' => ['${DNS_PORT}/udp']]]];

        // Unset, the entry is `/udp`: a protocol and no container port, which compose refuses.
        $this->assertSame([], EmptyPortEntries::dropped($services, ['DNS_PORT' => [null]])['compose']['services']['app']);

        $result = EmptyPortEntries::dropped($services, ['DNS_PORT' => ['53']]);
        $this->assertSame($services, $result['compose']);
    }
}
