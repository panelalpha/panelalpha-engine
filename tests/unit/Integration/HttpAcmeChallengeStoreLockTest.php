<?php

namespace Tests\Integration;

use App\Exceptions\ProblemException;
use App\Lib\HttpAcmeChallengeStore;
use App\System;
use Illuminate\Support\Facades\Cache;
use Tests\Support\HttpAcmeChallengeStoreFixtures;
use Tests\TestCase;

/**
 * One change of a domain's challenges at a time: a delete read the directory as empty and then removed it, so a create
 * of another token in between was removed with it while it answered 201.
 */
class HttpAcmeChallengeStoreLockTest extends TestCase
{
    use HttpAcmeChallengeStoreFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        config(['webserver.acme_challenge_lock_wait_seconds' => 0]);
    }

    public function test_a_create_landing_while_the_last_token_is_deleted_is_never_lost(): void
    {
        $system = self::host([self::DIR.'/alpha' => 'alpha.key']);
        $system->dirs = [self::DIR];
        $racing = new HttpAcmeChallengeStore($system);
        $accepted = null;
        $store = self::storeRacing($system, function () use ($racing, &$accepted): void {
            try {
                $racing->put('site.test', 'beta', 'beta.key');
                $accepted = true;
            } catch (ProblemException $e) {
                $this->assertSame(409, $e->status);
                $this->assertSame(HttpAcmeChallengeStore::LOCK_CODE, $e->problems[0]['code']);
                $accepted = false;
            }
        });

        $store->delete('site.test', 'alpha');

        $this->assertNotNull($accepted, 'the create ran while the delete was under way');
        if ($accepted) {
            $this->assertSame('beta.key', $system->files[self::DIR.'/beta'] ?? null, 'a create that was answered as done keeps its token');
        } else {
            $this->assertArrayNotHasKey(self::DIR.'/beta', $system->files, 'a refused create wrote nothing');
        }
        $this->assertFalse($accepted, 'the create waits for the delete instead of running inside it');
    }

    public function test_a_delete_all_landing_inside_a_create_waits_for_it(): void
    {
        $system = self::host();
        $racing = new HttpAcmeChallengeStore($system);
        $refused = false;
        $store = self::storeRacing($system, function () use ($racing, &$refused): void {
            try {
                $racing->deleteAll('site.test');
            } catch (ProblemException) {
                $refused = true;
            }
        }, always: true);

        $this->assertSame(['became_enabled' => true], $store->put('site.test', 'alpha', 'alpha.key'));

        $this->assertTrue($refused, 'the delete of every token does not run inside the create');
        $this->assertSame('alpha.key', $system->files[self::DIR.'/alpha'] ?? null);
    }

    public function test_every_change_waits_for_the_domain_lock_and_is_refused_without_it(): void
    {
        $system = self::host([self::DIR.'/alpha' => 'alpha.key']);
        $store = new HttpAcmeChallengeStore($system);
        $held = Cache::lock('acme-challenges:site.test', 10);
        $this->assertTrue($held->get());

        try {
            foreach ([
                'put' => fn () => $store->put('site.test', 'beta', 'beta.key'),
                'delete' => fn () => $store->delete('site.test', 'alpha'),
                'deleteAll' => fn () => $store->deleteAll('site.test'),
            ] as $change => $call) {
                try {
                    $call();
                    $this->fail("{$change} went ahead while another change of the domain held its lock");
                } catch (ProblemException $e) {
                    $this->assertSame(409, $e->status, $change);
                    $this->assertSame(HttpAcmeChallengeStore::LOCK_CODE, $e->problems[0]['code'], $change);
                }
            }
        } finally {
            $held->release();
        }

        $this->assertSame([self::DIR.'/alpha' => 'alpha.key'], $system->files, 'nothing was written or removed');
    }

    public function test_the_lock_of_another_domain_holds_nothing_back(): void
    {
        $system = self::host();
        $store = new HttpAcmeChallengeStore($system);
        $held = Cache::lock('acme-challenges:other.test', 10);
        $this->assertTrue($held->get());

        try {
            $this->assertSame(['became_enabled' => true], $store->put('site.test', 'alpha', 'alpha.key'));
        } finally {
            $held->release();
        }
    }

    /**
     * A store that runs $race right after one of its listings has been read: once, after the token being deleted is
     * gone (the moment the delete decides the directory is empty), or after every listing.
     */
    private static function storeRacing(System $system, \Closure $race, bool $always = false): HttpAcmeChallengeStore
    {
        return new class($system, $race, $always) extends HttpAcmeChallengeStore
        {
            private bool $raced = false;

            public function __construct(System $system, private \Closure $race, private bool $always)
            {
                parent::__construct($system);
            }

            public function listTokens(string $primaryDomain): array
            {
                $tokens = parent::listTokens($primaryDomain);
                if (! $this->raced && ($this->always || $tokens === [])) {
                    $this->raced = true;
                    ($this->race)();
                }

                return $tokens;
            }
        };
    }
}
