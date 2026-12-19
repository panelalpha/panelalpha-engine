<?php

namespace Tests\Support;

use App\System;
use Symfony\Component\Process\Process;

/**
 * A host whose interface keeps the addresses `ip addr add` puts on it and `ip addr del` takes off, and records every
 * command, so a test can tell what the engine left on the interface.
 */
class FakeIpHost extends System
{
    /** @var list<list<string>|string> */
    public array $commands = [];

    /** @var list<string> CIDRs the interface carries */
    public array $interface = [];

    /** An add that reports success but leaves the interface as it was. */
    public bool $addIgnored = false;

    /** A webserver rebuild after a delete that fails, as one that cannot write the config. */
    public bool $rebuildFails = false;

    /** @var ?callable(list<string>): void runs after each host command has been answered, before it returns */
    public $afterRun = null;

    public function rebuildDomains(): bool
    {
        $this->commands[] = 'rebuild';

        return true;
    }

    public function rebuildAfterDomainsRemoved(): bool
    {
        $this->commands[] = 'rebuild';
        if ($this->rebuildFails) {
            throw new \RuntimeException('nginx -t failed');
        }

        return true;
    }

    public function runProcessOnHost(string|array $cmd, array $env = [], int $timeout = 600): Process
    {
        $argv = HostCommand::argv($cmd);
        $argv = is_array($argv) ? array_values($argv) : [$argv];
        $this->commands[] = $argv;
        $process = $this->answer($argv);
        if ($this->afterRun !== null) {
            ($this->afterRun)($argv);
        }

        return $process;
    }

    /** @param list<string> $argv */
    private function answer(array $argv): Process
    {
        $joined = implode(' ', $argv);

        if (str_contains($joined, 'route show default')) {
            return FakeProcess::ok(str_contains($joined, '-6')
                ? "default via fe80::1 dev eth0\n"
                : 'default via '.TestNetwork::private(1)." dev eth0\n");
        }
        if (array_slice($argv, 0, 3) === ['ip', 'addr', 'add'] || array_slice($argv, 0, 4) === ['ip', '-6', 'addr', 'add']) {
            if (! $this->addIgnored) {
                $this->interface[] = $this->cidrOf($argv);
            }

            return FakeProcess::ok();
        }
        if (array_slice($argv, 0, 3) === ['ip', 'addr', 'del'] || array_slice($argv, 0, 4) === ['ip', '-6', 'addr', 'del']) {
            $cidr = $this->cidrOf($argv);
            $this->interface = array_values(array_filter($this->interface, static fn (string $held): bool => $held !== $cidr));

            return FakeProcess::ok();
        }
        if (str_contains($joined, 'addr show')) {
            return FakeProcess::ok("2: eth0: <UP>\n    inet ".TestNetwork::private(5)."/24 scope global eth0\n"
                .implode('', array_map(static fn (string $cidr): string => '    inet'.(str_contains($cidr, ':') ? '6' : '')." {$cidr} scope global eth0\n", $this->interface)));
        }

        return FakeProcess::ok();
    }

    /** @param list<string> $argv */
    private function cidrOf(array $argv): string
    {
        foreach ($argv as $arg) {
            if (str_contains($arg, '/')) {
                return $arg;
            }
        }

        return '';
    }
}
