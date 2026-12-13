<?php

namespace Tests\Integration\System\Services\Webserver;

use App\Models\Domain;
use App\Models\User;
use App\System;
use App\System\Services\Webserver\NginxProxy;
use App\System\Services\Webserver\Openlitespeed;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A WordPress install ran a rebuild of every vhost while another project was being deleted. That
 * project's user row was already gone, `Domain::getUser()` threw "User related to domain … not found in database."
 * for it, and the install failed after 13 minutes and was rolled back, taking its own project and domain with it.
 */
class RebuildWithDeletedAccountTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['webserver.vhost_lock_wait_seconds' => 1]);
    }

    public function test_a_rebuild_skips_a_domain_whose_account_was_deleted_after_it_loaded_the_domains(): void
    {
        $alice = $this->makeUser('alice', [], 'shop.test');
        $this->makeMainDomain($alice, 'shop.test');
        $bob = $this->makeUser('bob', [], 'gone.test');
        $this->makeMainDomain($bob, 'gone.test');
        $loaded = Domain::getAll();

        // Another project's delete: its user row goes first, its domains are still listed.
        User::query()->whereKey($bob->getKey())->delete();

        $this->assertSame(['shop.test'], $this->renderer()->render($loaded));
    }

    public function test_a_litespeed_rebuild_renders_from_the_accounts_it_read(): void
    {
        $bob = $this->makeUser('bob', [], 'gone.test');
        $this->makeMainDomain($bob, 'gone.test');
        $server = (new Openlitespeed(new System))->placeBehindFront();

        $listenersByIp = new \ReflectionMethod($server, 'listenersByIp');
        /** @var array{0: array<string, mixed>, 1: array<Domain>} $result */
        $result = $listenersByIp->invoke($server, User::getAll(), null);
        $domains = $result[1];
        $this->assertCount(1, $domains);

        // The account is deleted while the rebuild still renders its vhost.
        User::query()->whereKey($bob->getKey())->delete();

        $this->assertSame('bob', $domains[0]->getUser()->username);
    }

    private function renderer(): object
    {
        return new class(new System) extends NginxProxy
        {
            /** @var list<string> */
            private array $written = [];

            /**
             * @param  array<Domain>  $domains
             * @return list<string>
             */
            public function render(array $domains): array
            {
                $this->rebuildDomainConfigs($domains);

                return $this->written;
            }

            public function createDomainConfig(Domain $domain): void
            {
                // Every real vhost names its account's home, PHP and log paths.
                $domain->getUser();
                $this->written[] = (string) $domain->domain;
            }

            public function pruneDomainConfigs(?array $liveDomains = null): array
            {
                return [];
            }
        };
    }
}
