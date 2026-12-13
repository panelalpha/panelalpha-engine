<?php

namespace Tests\Integration\Ssl;

use App\Http\Middleware\Authenticate;
use App\Lib\Ssl\CertificateOrderLock;
use App\Lib\Ssl\ProjectCertificate;
use App\Models\Domain;
use App\Models\User;
use App\System\Services\Webserver;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/**
 * One certificate order per name at a time: orders sent together raced on the challenge directory (a shell
 * `mkdir: … File exists` came back to the caller) and spent the authority's failed-validation limit for the name;
 * a domain deleted while its order ran got its certificate files and vhost back from the order.
 */
class CertificateOrderLockHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const NAME = 'shop.example.com';

    private ScriptedBroker $broker;

    private User $alice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->broker = new ScriptedBroker;
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->answer('compose.serviceContainers', json_encode(['Labels' => 'com.panelalpha.webserver=nginx-proxy']));
        $this->alice = $this->makeUser('alice', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001], 'shop.test');
        $this->makeMainDomain($this->alice, 'shop.test');
        (new Domain([
            'user_id' => $this->alice->id,
            'domain' => self::NAME,
            'type' => 'addon',
            'details' => ['document_root' => '/'.self::NAME.'/public_html'],
        ]))->save();
    }

    protected function tearDown(): void
    {
        Cache::lock(CertificateOrderLock::key(self::NAME))->forceRelease();
        Cache::lock('certificate-order-delete-lock:'.self::NAME)->forceRelease();
        Cache::forget(CertificateOrderLock::deleteKey(self::NAME));
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->uninstall();
        parent::tearDown();
    }

    public function test_an_order_while_another_runs_for_the_name_is_409_and_asks_nothing(): void
    {
        $this->holdOrder();

        $this->postJson('/api/projects/alice/domains/'.self::NAME.'/request-ssl-cert')
            ->assertStatus(409)
            ->assertJsonPath('message', 'A certificate order for '.self::NAME.' is already running; wait for it to finish.')
            ->assertJsonPath('problems.0.code', CertificateOrderLock::CODE)
            ->assertJsonPath('problems.0.field', 'domain');

        $this->assertSame([], $this->broker->requests(), 'no challenge was published and nothing was written');
    }

    public function test_the_lock_is_per_name_and_matches_any_case(): void
    {
        $this->assertSame(CertificateOrderLock::key('Shop.Example.COM'), CertificateOrderLock::key(self::NAME));
        $this->holdOrder();

        $this->assertSame('other', CertificateOrderLock::forOrder('other.example.com', fn (): string => 'other'));
    }

    public function test_a_delete_while_an_order_runs_is_409_and_keeps_the_domain(): void
    {
        $running = $this->holdOrder();

        $this->deleteJson('/api/projects/alice/domains/'.self::NAME)
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', CertificateOrderLock::CODE)
            ->assertJsonPath('message', 'A certificate order for '.self::NAME.' is running; delete the domain when it has finished.');

        $this->assertTrue(Domain::query()->where('domain', self::NAME)->exists());
        $this->assertSame([], $this->broker->valuesOf('files.removeIfExists'), 'no vhost or certificate was removed');

        $running->release();
        $this->deleteJson('/api/projects/alice/domains/'.self::NAME)->assertOk();
        $this->assertFalse(Domain::query()->where('domain', self::NAME)->exists());
    }

    /**
     * Of five parallel deletes of a domain with SSL turned off, four were told "A certificate order for …
     * is running" although no order existed. A delete or an order refused while a delete runs names the delete.
     */
    public function test_a_delete_or_an_order_while_a_delete_runs_is_409_that_names_the_delete(): void
    {
        CertificateOrderLock::forDelete(self::NAME, function (): void {
            $this->deleteJson('/api/projects/alice/domains/'.self::NAME)
                ->assertStatus(409)
                ->assertJsonPath('message', 'A delete of '.self::NAME.' is already running.')
                ->assertJsonPath('problems.0.code', CertificateOrderLock::DELETE_CODE)
                ->assertJsonPath('problems.0.field', 'domain');

            $this->postJson('/api/projects/alice/domains/'.self::NAME.'/request-ssl-cert')
                ->assertStatus(409)
                ->assertJsonPath('message', 'A delete of '.self::NAME.' is already running.')
                ->assertJsonPath('problems.0.code', CertificateOrderLock::DELETE_CODE);
        });

        $this->assertFalse(Cache::has(CertificateOrderLock::deleteKey(self::NAME)), 'the finished delete took its mark away');
        $this->assertTrue(Domain::query()->where('domain', self::NAME)->exists());
        $this->assertSame([], $this->broker->requests(), 'neither refused call touched the host');
    }

    /**
     * Of six parallel deletes one was still told "A certificate order for … is running". It came in after
     * the first delete had taken the lock and before that delete had written its mark. A second delete arriving in
     * that moment (here: while the first one is about to write its mark) names the delete too.
     */
    public function test_a_delete_that_comes_in_before_the_first_delete_marks_itself_names_the_delete(): void
    {
        /** @var TestResponse<\Symfony\Component\HttpFoundation\Response>|null $refused */
        $refused = null;
        Event::listen(WritingKey::class, function (WritingKey $event) use (&$refused): void {
            if ($refused === null && $event->key === CertificateOrderLock::deleteKey(self::NAME)) {
                $refused = $this->deleteJson('/api/projects/alice/domains/'.self::NAME);
            }
        });

        $this->assertSame('first', CertificateOrderLock::forDelete(self::NAME, fn (): string => 'first'));

        $this->assertNotNull($refused, 'the second delete came in before the first one wrote its mark');
        $refused->assertStatus(409)
            ->assertJsonPath('message', 'A delete of '.self::NAME.' is already running.')
            ->assertJsonPath('problems.0.code', CertificateOrderLock::DELETE_CODE)
            ->assertJsonPath('problems.0.field', 'domain');
        $this->assertTrue(Domain::query()->where('domain', self::NAME)->exists());
        $this->assertSame([], $this->broker->requests(), 'the refused delete touched nothing');
        $this->assertSame('ran', CertificateOrderLock::forDelete(self::NAME, fn (): string => 'ran'), 'both locks were let go');
    }

    /** Guard: a delete that fails still lets go of the lock and its mark, so the next one runs. */
    public function test_a_failed_delete_leaves_no_mark_behind(): void
    {
        try {
            CertificateOrderLock::forDelete(self::NAME, static function (): void {
                throw new \RuntimeException('webserver gone');
            });
            $this->fail('the delete did not fail');
        } catch (\RuntimeException $e) {
            $this->assertSame('webserver gone', $e->getMessage());
        }

        $this->assertFalse(Cache::has(CertificateOrderLock::deleteKey(self::NAME)));
        $this->assertSame('ran', CertificateOrderLock::forOrder(self::NAME, fn (): string => 'ran'));
    }

    /** The order read the domain before a delete took the lock; when its turn comes the domain is gone. */
    public function test_an_order_for_a_domain_deleted_while_it_waited_orders_nothing(): void
    {
        /** @var Domain $domain */
        $domain = Domain::query()->where('domain', self::NAME)->firstOrFail();
        Domain::query()->whereKey($domain->id)->delete();

        try {
            ProjectCertificate::request($domain);
            $this->fail('an order for a deleted domain went ahead');
        } catch (\RuntimeException $e) {
            $this->assertSame(self::NAME.' was deleted, so no certificate was ordered for it.', $e->getMessage());
        }

        $this->assertSame([], $this->broker->requests());
        $this->assertTrue(Cache::lock(CertificateOrderLock::key(self::NAME), 1)->get(), 'the order let go of the lock');
    }

    private function holdOrder(): Lock
    {
        $running = Cache::lock(CertificateOrderLock::key(self::NAME), CertificateOrderLock::SECONDS);
        $this->assertTrue($running->get());

        return $running;
    }
}
