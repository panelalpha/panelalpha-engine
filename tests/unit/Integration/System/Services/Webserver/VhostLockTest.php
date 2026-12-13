<?php

namespace Tests\Integration\System\Services\Webserver;

use App\Models\Domain;
use App\System;
use App\System\Services\Webserver;
use App\System\Services\Webserver\NginxProxy;
use App\System\Services\Webserver\VhostLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A render of every vhost (a dind deploy's route switch) ran beside another project's domain add or removal: it
 * self-signed the new name's certificate at the same time as the add, and wrote a vhost back after the removal had
 * taken its log directory, so `nginx -t` failed for the whole host.
 */
class VhostLockTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['webserver.vhost_lock_wait_seconds' => 1]);
    }

    public function test_a_render_of_many_domains_skips_one_removed_after_it_loaded_them(): void
    {
        $user = $this->makeUser('alice', ['template' => 'dind'], 'shop.test');
        $kept = $this->makeMainDomain($user, 'shop.test');
        $removed = Domain::make(['user_id' => $user->id, 'domain' => 'gone.test', 'type' => 'addon', 'details' => []]);
        $removed->save();
        $loaded = [$kept, $removed];

        // Removed by another worker: the render's own copy of the row still says it exists.
        Domain::query()->whereKey($removed->getKey())->delete();
        $rendered = $this->renderer()->render($loaded);

        $this->assertSame(['shop.test'], $rendered);
    }

    public function test_each_domain_is_rendered_holding_the_lock(): void
    {
        $user = $this->makeUser('alice', ['template' => 'dind'], 'shop.test');
        $this->makeMainDomain($user, 'shop.test');

        $renderer = $this->renderer(function (): void {
            // Another change (a domain add on another worker) cannot take the lock while this vhost is written.
            $this->assertFalse(Cache::lock(VhostLock::KEY, 10)->get());
        });
        $this->assertSame(['shop.test'], $renderer->render(Domain::getAll()));

        $this->assertTrue(Cache::lock(VhostLock::KEY, 10)->get(), 'released once the render is done');
    }

    public function test_the_lock_is_entered_again_by_its_holder_without_waiting(): void
    {
        Log::spy();

        $inner = VhostLock::run(static fn (): string => VhostLock::run(static fn (): string => 'inner'));

        $this->assertSame('inner', $inner);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_a_change_that_waited_too_long_goes_ahead_and_says_so(): void
    {
        Log::spy();
        $other = Cache::lock(VhostLock::KEY, 10);
        $this->assertTrue($other->get());

        $this->assertSame('done', VhostLock::run(static fn (): string => 'done'));

        Log::shouldHaveReceived('warning')->once();
        $other->release();
    }

    /**
     * A cache lock whose file root wrote (the operator CLI) cannot be opened by the engine: every vhost change then ran
     * without any lock, and a host-wide render wrote a project's vhost back without its maintenance block.
     */
    public function test_a_cache_that_cannot_hold_the_lock_hands_it_to_a_file_lock(): void
    {
        $file = sys_get_temp_dir().'/pa-vhost-lock-'.bin2hex(random_bytes(4));
        config(['webserver.vhost_lock_file' => $file]);
        touch($file);
        $broken = \Mockery::mock(\Illuminate\Contracts\Cache\Lock::class);
        $broken->shouldReceive('block')->andThrow(new \ErrorException('fopen(/var/www/html/storage/framework/cache/data/a6/e6/x): Failed to open stream: Permission denied'));
        $broken->shouldNotReceive('release');
        Cache::shouldReceive('lock')->andReturn($broken);

        try {
            $whileHeld = VhostLock::run(static function () use ($file): bool {
                $other = fopen($file, 'r');
                $taken = flock($other, LOCK_EX | LOCK_NB);
                fclose($other);

                return $taken;
            });

            $this->assertFalse($whileHeld, 'another change could take the lock while this one held it');
            $other = fopen($file, 'r');
            $this->assertTrue(flock($other, LOCK_EX | LOCK_NB), 'released once the change is done');
            fclose($other);
        } finally {
            @unlink($file);
        }
    }

    /**
     * `nginx -t` and the reload hold the lock too, so they never see another project's vhost written before the
     * certificate it names.
     */
    public function test_nginx_is_tested_and_reloaded_holding_the_lock(): void
    {
        $system = new class extends System
        {
            /** @var list<string> */
            public array $steps = [];

            public function webserver(): Webserver
            {
                $steps = &$this->steps;

                return new class($this, $steps) extends Webserver
                {
                    /** @param  list<string>  $steps */
                    public function __construct(System $system, private array &$steps)
                    {
                        parent::__construct($system);
                    }

                    public function assertNginxConfigAccepted(string $service = 'sites-http'): void
                    {
                        $this->steps[] = 'test:'.VhostLockTest::lockState();
                    }
                };
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->steps[] = 'reload:'.VhostLockTest::lockState();

                return '';
            }
        };
        $front = new class($system) extends NginxProxy
        {
            public function testAndReload(): void
            {
                $this->reloadNginx();
            }
        };

        $front->testAndReload();

        $this->assertSame(['test:held', 'reload:held'], $system->steps);
        $this->assertTrue(Cache::lock(VhostLock::KEY, 10)->get(), 'released once the reload is sent');
    }

    /** Whether another worker could take the lock now; a lock taken to find out is given back. */
    public static function lockState(): string
    {
        $probe = Cache::lock(VhostLock::KEY, 10);
        if (! $probe->get()) {
            return 'held';
        }
        $probe->release();

        return 'free';
    }

    /** @param  ?\Closure(): void  $whileWriting */
    private function renderer(?\Closure $whileWriting = null): object
    {
        return new class(new System, $whileWriting) extends NginxProxy
        {
            /** @var list<string> */
            private array $written = [];

            public function __construct(System $system, private readonly ?\Closure $whileWriting)
            {
                parent::__construct($system);
            }

            /**
             * @param  array<Domain>  $domains
             * @return list<string>
             */
            public function render(array $domains): array
            {
                $this->rebuildDomainConfigs($domains);

                return $this->written;
            }

            public function rendersDomain(Domain $domain): bool
            {
                return true;
            }

            public function createDomainConfig(Domain $domain): void
            {
                if ($this->whileWriting !== null) {
                    ($this->whileWriting)();
                }
                $this->written[] = (string) $domain->domain;
            }

            public function pruneDomainConfigs(?array $liveDomains = null): array
            {
                return [];
            }
        };
    }
}
