<?php

namespace Tests\Unit\System;

use App\Models\Domain;
use App\System;
use App\System\Services\Webserver\Nginx;
use App\System\Services\Webserver\NginxProxy;
use PHPUnit\Framework\TestCase;

/**
 * A deleted project's vhosts are removed with its domains, and no other domain's vhost depends on it: the rebuild
 * after a delete renders what spans the domains (the main config, the app proxy, the proxy rules) and prunes, but
 * writes none of the vhosts left. On a host with 86 domains the full rebuild was 14 s of a 22 s delete.
 */
class NginxProxyRebuildAfterDomainsRemovedTest extends TestCase
{
    /** @var list<string> */
    private array $calls = [];

    public function test_after_a_delete_no_vhost_is_written_again(): void
    {
        $this->proxy()->rebuildAfterDomainsRemoved($this->domains());

        $this->assertSame(['shared a.test,b.test', 'prune'], $this->calls);
    }

    public function test_a_full_rebuild_still_writes_every_vhost(): void
    {
        $this->proxy()->rebuildConfig($this->domains());

        $this->assertSame(['shared a.test,b.test', 'vhosts a.test,b.test'], $this->calls);
    }

    public function test_a_webserver_that_cannot_tell_the_vhosts_apart_rebuilds_everything(): void
    {
        $nginx = new class ($this->calls) extends Nginx {
            /** @param list<string> $calls */
            public function __construct(private array &$calls) {}

            public function rebuildConfig(?array $domains = null): void
            {
                $this->calls[] = 'full';
            }
        };

        $nginx->rebuildAfterDomainsRemoved($this->domains());

        $this->assertSame(['full'], $this->calls);
    }

    /** @return list<Domain> */
    private function domains(): array
    {
        return [new Domain(['domain' => 'a.test']), new Domain(['domain' => 'b.test'])];
    }

    private function proxy(): NginxProxy
    {
        return new class (new System, $this->calls) extends NginxProxy {
            /** @param list<string> $calls */
            public function __construct(System $system, private array &$calls)
            {
                parent::__construct($system);
            }

            protected function rebuildSharedConfig(array $domains): void
            {
                $this->calls[] = 'shared '.implode(',', array_map(static fn (Domain $domain): string => $domain->domain, $domains));
            }

            protected function rebuildDomainConfigs(?array $domains = null): void
            {
                $this->calls[] = 'vhosts '.implode(',', array_map(static fn (Domain $domain): string => $domain->domain, $domains ?? []));
            }

            public function pruneDomainConfigs(?array $liveDomains = null): array
            {
                $this->calls[] = 'prune';

                return [];
            }
        };
    }
}
