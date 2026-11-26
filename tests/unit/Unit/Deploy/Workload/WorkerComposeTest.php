<?php

namespace Tests\Unit\Deploy\Workload;

use App\Lib\Deploy\Workload\WorkerCompose;
use PHPUnit\Framework\TestCase;

/** A worker service publishes nothing and comes back when it exits, unless the file names a policy of its own. */
class WorkerComposeTest extends TestCase
{
    public function test_a_worker_publishes_no_port_and_restarts(): void
    {
        $compose = WorkerCompose::apply(['services' => [
            'app' => ['image' => 'bot', 'ports' => ['3000:3000'], 'expose' => ['3000']],
            'db' => ['image' => 'postgres', 'ports' => ['5432:5432']],
        ]], ['app']);

        $this->assertSame(['image' => 'bot', 'expose' => ['3000'], 'restart' => 'unless-stopped'], $compose['services']['app']);
        $this->assertSame(['5432:5432'], $compose['services']['db']['ports']);
    }

    public function test_a_policy_of_its_own_is_kept(): void
    {
        $compose = WorkerCompose::apply(['services' => ['app' => ['image' => 'bot', 'restart' => 'always']]], ['app']);

        $this->assertSame('always', $compose['services']['app']['restart']);
    }

    public function test_a_name_the_file_lacks_changes_nothing(): void
    {
        $compose = ['services' => ['app' => ['image' => 'bot']]];

        $this->assertSame($compose, WorkerCompose::apply($compose, ['queue']));
    }
}
