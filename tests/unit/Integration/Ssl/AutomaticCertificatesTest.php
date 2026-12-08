<?php

namespace Tests\Integration\Ssl;

use App\Console\Kernel;
use App\Lib\Ssl\AutomaticCertificates;
use App\Lib\Ssl\RateLimited;
use App\Models\CertificateAttempt;
use App\Models\Domain;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A project domain still on the engine's self-signed certificate gets a trusted one by itself once its DNS points here,
 * within the shared-zone rule, and a name not ready yet is asked about less and less often.
 */
class AutomaticCertificatesTest extends TestCase
{
    use InMemoryDatabase;

    /** @var list<string> */
    private array $ordered = [];

    /** @var array<string, list<string>> name => A records */
    private array $dns = [];

    /** @var list<string> names that carry a certificate somebody installed or an authority issued */
    private array $trusted = [];

    /** @var list<string> */
    private array $refused = [];

    /** @var list<string> */
    private array $resolved = [];

    /** @var array<string, Carbon> name => the authority's retry time */
    private array $rateLimited = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Setting::setRuntimeSettings(['default_ipv4' => self::engineIpv4()]);
        Http::fake(['*' => Http::response('', 200)]);
        Carbon::setTestNow('2026-12-07 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_a_new_domain_pointing_here_gets_a_certificate_without_anyone_asking(): void
    {
        $this->project('shop', 'shop.example.com');

        $result = $this->certificates()->run();

        $this->assertSame(['shop.example.com'], $this->ordered);
        $this->assertSame(['shop.example.com'], $result['issued']);
        $this->assertNull(CertificateAttempt::for('shop.example.com'));
    }

    public function test_the_scheduled_command_issues_for_a_domain_created_while_issuance_was_self_signed(): void
    {
        Setting::setRuntimeSettings(['default_ipv4' => self::engineIpv4(), 'ssl_issuer' => null]);
        $this->project('shop', 'shop.example.com');
        $this->app->instance(AutomaticCertificates::class, $this->certificates());

        $exit = Artisan::call('ssl:project-cert:auto');

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('1 issued, 0 waiting for DNS, 0 failed', Artisan::output());
        $this->assertSame(['shop.example.com'], $this->ordered);
    }

    public function test_the_check_runs_every_five_minutes_and_never_twice_at_once(): void
    {
        /** @var Kernel $kernel */
        $kernel = $this->app->make(\Illuminate\Contracts\Console\Kernel::class);
        $events = array_values(array_filter(
            $kernel->resolveConsoleSchedule()->events(),
            static fn ($event): bool => str_contains((string) $event->command, 'ssl:project-cert:auto'),
        ));

        $this->assertCount(1, $events);
        $this->assertSame('*/5 * * * *', $events[0]->expression);
        $this->assertTrue($events[0]->withoutOverlapping);
    }

    public function test_a_shared_zone_name_is_left_self_signed_while_shared_zone_issuance_is_off(): void
    {
        $name = 'shop.'.str_replace('.', '-', self::engineIpv4()).'.nip.io';
        $this->project('shop', $name);

        $this->certificates()->run();

        $this->assertSame([], $this->ordered);
        $this->assertSame([], $this->resolved);
        $this->assertNull(CertificateAttempt::for($name));
    }

    public function test_a_shared_zone_name_is_issued_once_the_operator_allows_it(): void
    {
        Setting::setRuntimeSettings(['default_ipv4' => self::engineIpv4(), 'ssl_shared_zone_issuance' => '1']);
        $name = 'shop.'.str_replace('.', '-', self::engineIpv4()).'.nip.io';
        $this->project('shop', $name);

        $this->certificates()->run();

        $this->assertSame([$name], $this->ordered);
    }

    public function test_a_domain_not_pointing_here_waits_longer_after_each_check(): void
    {
        $this->project('shop', 'shop.example.com');
        $this->dns['shop.example.com'] = [TestNetwork::public2(99)];

        $result = $this->certificates()->run();
        $this->assertSame(['shop.example.com'], $result['waiting']);
        $this->assertWaitUntil('2026-12-07 12:05:00', attempts: 1);

        Carbon::setTestNow('2026-12-07 12:04:00');
        $this->resolved = [];
        $this->certificates()->run();
        $this->assertSame([], $this->resolved, 'checked again before its wait was over');

        Carbon::setTestNow('2026-12-07 12:05:00');
        $this->certificates()->run();
        $this->assertSame(['shop.example.com'], $this->resolved);
        $this->assertWaitUntil('2026-12-07 12:15:00', attempts: 2);
        $this->assertSame([], $this->ordered, 'ordered for a name that resolves elsewhere');
        $this->assertStringContainsString('does not resolve to this server', (string) CertificateAttempt::for('shop.example.com')?->last_reason);
    }

    public function test_a_run_that_reaches_the_name_seconds_into_its_minute_is_due_again_on_the_run_the_wait_lands_on(): void
    {
        Carbon::setTestNow('2026-12-07 12:00:16');
        $this->project('shop', 'shop.example.com');
        $this->dns['shop.example.com'] = [TestNetwork::public2(99)];

        $this->certificates()->run();

        $this->assertWaitUntil('2026-12-07 12:05:00', attempts: 1);
    }

    public function test_once_dns_moves_here_the_next_due_check_issues_and_forgets_the_wait(): void
    {
        $this->project('shop', 'shop.example.com');
        $this->dns['shop.example.com'] = [TestNetwork::public2(99)];
        $this->certificates()->run();

        unset($this->dns['shop.example.com']);
        Carbon::setTestNow('2026-12-07 12:05:00');
        $this->certificates()->run();

        $this->assertSame(['shop.example.com'], $this->ordered);
        $this->assertNull(CertificateAttempt::for('shop.example.com'));
    }

    public function test_a_domain_that_does_not_answer_here_is_not_ordered(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        $this->project('shop', 'shop.example.com');

        $result = $this->certificates()->run();

        $this->assertSame([], $this->ordered);
        $this->assertSame(['shop.example.com'], $result['waiting']);
    }

    public function test_an_authority_refusal_is_reported_and_backed_off(): void
    {
        $this->project('shop', 'shop.example.com');
        $this->project('blog', 'blog.example.com');
        $this->refused = ['shop.example.com'];

        $result = $this->certificates()->run();

        $this->assertSame(['shop.example.com', 'blog.example.com'], $this->ordered);
        $this->assertSame(['blog.example.com'], $result['issued']);
        $this->assertSame(['shop.example.com: urn:ietf:params:acme:error:connection'], $result['failures']);
        $this->assertWaitUntil('2026-12-07 12:05:00', attempts: 1);
    }

    /** Let's Encrypt's 429 names when to come back; the run stops ordering, as the next order would be refused too. */
    public function test_a_rate_limit_waits_for_the_authoritys_retry_time_and_ends_the_runs_orders(): void
    {
        $this->project('shop', 'shop.example.com');
        $this->project('blog', 'blog.example.com');
        $this->rateLimited = ['shop.example.com' => Carbon::parse('2026-12-07 13:18:48')];

        $result = $this->certificates()->run();

        $this->assertSame(['shop.example.com'], $this->ordered, 'a second order in the same run');
        $this->assertSame([], $result['failures']);
        $this->assertSame(['shop.example.com: too many certificates, retry after 2026-12-07 13:18:48 UTC'], $result['rate_limited']);
        $this->assertWaitUntil('2026-12-07 13:19:00', attempts: 1);
        $this->assertNull(CertificateAttempt::for('blog.example.com'), 'blog is ordered on the next run');
    }

    public function test_a_retry_time_sooner_than_the_usual_wait_keeps_the_usual_wait(): void
    {
        $this->project('shop', 'shop.example.com');
        $this->rateLimited = ['shop.example.com' => Carbon::parse('2026-12-07 12:01:00')];

        $this->certificates()->run();

        $this->assertWaitUntil('2026-12-07 12:05:00', attempts: 1);
    }

    public function test_the_scheduled_command_reports_a_rate_limit_as_a_warning_and_succeeds(): void
    {
        $this->project('shop', 'shop.example.com');
        $this->rateLimited = ['shop.example.com' => Carbon::parse('2026-12-07 13:18:48')];
        $this->app->instance(AutomaticCertificates::class, $this->certificates());

        $exit = Artisan::call('ssl:project-cert:auto');

        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('rate limited, waiting for the authority\'s retry time: shop.example.com', $output);
        $this->assertStringContainsString('0 issued, 0 waiting for DNS, 0 failed, 1 rate limited', $output);
    }

    public function test_a_certificate_somebody_chose_is_never_replaced(): void
    {
        $this->project('shop', 'shop.example.com');
        $this->trusted = ['shop.example.com'];

        $this->certificates()->run();

        $this->assertSame([], $this->ordered);
        $this->assertSame([], $this->resolved);
    }

    public function test_a_domain_with_ssl_turned_off_is_left_alone(): void
    {
        $domain = $this->project('shop', 'shop.example.com');
        $domain->details = [...(array) $domain->details, 'ssl_disabled' => true];
        $domain->save();

        $this->certificates()->run();

        $this->assertSame([], $this->ordered);
    }

    public function test_nothing_is_ordered_once_the_operator_turns_it_off(): void
    {
        Setting::setRuntimeSettings(['default_ipv4' => self::engineIpv4(), 'ssl_auto_issuance' => '0']);
        $this->project('shop', 'shop.example.com');

        $this->certificates()->run();
        $exit = Artisan::call('ssl:project-cert:auto');

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Automatic certificates are off', Artisan::output());
        $this->assertSame([], $this->ordered);
    }

    public function test_one_run_orders_at_most_its_share(): void
    {
        for ($i = 1; $i <= AutomaticCertificates::ORDERS_PER_RUN + 2; $i++) {
            $this->project("site{$i}", "site{$i}.example.com");
        }

        $this->certificates()->run();
        $this->assertCount(AutomaticCertificates::ORDERS_PER_RUN, $this->ordered);
    }

    public function test_the_wait_doubles_from_five_minutes_up_to_a_day(): void
    {
        $waits = array_map(AutomaticCertificates::waitMinutes(...), range(1, 12));

        $this->assertSame([5, 10, 20, 40, 80, 160, 320, 640, 1280, 1440, 1440, 1440], $waits);
    }

    public function test_the_wait_of_a_removed_domain_is_forgotten(): void
    {
        $domain = $this->project('shop', 'shop.example.com');
        $this->dns['shop.example.com'] = [TestNetwork::public2(99)];
        $this->certificates()->run();
        $domain->delete();

        $this->certificates()->run();

        $this->assertSame(0, CertificateAttempt::query()->count());
    }

    public function test_one_named_domain_is_tried_now_whatever_its_wait_and_no_other(): void
    {
        // The installer asks for the panel's name as soon as the panel answers on it.
        $this->project('panel', 'panel.example.com');
        $this->project('shop', 'shop.example.com');
        $this->dns['panel.example.com'] = [TestNetwork::public2(99)];
        $this->certificates()->run();
        $this->assertSame(['shop.example.com'], $this->ordered);

        unset($this->dns['panel.example.com']);
        $result = $this->certificates()->run('panel.example.com');

        $this->assertSame(['shop.example.com', 'panel.example.com'], $this->ordered);
        $this->assertSame(['panel.example.com'], $result['issued']);
        $this->assertNull(CertificateAttempt::for('panel.example.com'));
    }

    public function test_the_command_says_in_one_line_what_became_of_the_named_domain(): void
    {
        $this->project('panel', 'panel.example.com');
        $this->project('shop', 'shop.example.com');
        $this->trusted = ['shop.example.com'];
        $this->app->instance(AutomaticCertificates::class, $this->certificates());

        $this->dns['panel.example.com'] = [TestNetwork::public2(99)];
        $this->assertSame(0, Artisan::call('ssl:project-cert:auto', ['--domain' => 'panel.example.com']));
        $this->assertSame('waiting panel.example.com: panel.example.com does not resolve to this server yet', trim(Artisan::output()));

        unset($this->dns['panel.example.com']);
        $this->assertSame(0, Artisan::call('ssl:project-cert:auto', ['--domain' => 'Panel.Example.com']));
        $this->assertSame('issued panel.example.com', trim(Artisan::output()));

        $this->assertSame(0, Artisan::call('ssl:project-cert:auto', ['--domain' => 'shop.example.com']));
        $this->assertStringStartsWith('skipped shop.example.com: it already has a certificate', trim(Artisan::output()));

        $this->assertSame(1, Artisan::call('ssl:project-cert:auto', ['--domain' => 'nowhere.example.com']));
        $this->assertSame('nowhere.example.com is not a domain on this engine', trim(Artisan::output()));
        $this->assertSame(['panel.example.com'], $this->ordered);
    }

    public function test_the_named_domain_on_a_rate_limit_is_a_warning_line_not_a_failure(): void
    {
        $this->project('panel', 'panel.example.com');
        $this->rateLimited = ['panel.example.com' => Carbon::parse('2026-12-07 13:18:48')];
        $this->app->instance(AutomaticCertificates::class, $this->certificates());

        $this->assertSame(0, Artisan::call('ssl:project-cert:auto', ['--domain' => 'panel.example.com']));
        $this->assertSame('rate limited panel.example.com: too many certificates, retry after 2026-12-07 13:18:48 UTC', trim(Artisan::output()));
    }

    private function certificates(): AutomaticCertificates
    {
        return new AutomaticCertificates(
            resolveIpv4: function (string $name): array {
                $this->resolved[] = $name;

                return $this->dns[$name] ?? [self::engineIpv4()];
            },
            onSelfSigned: fn (Domain $domain): bool => ! in_array($domain->domain, $this->trusted, true),
            requestCertificate: function (Domain $domain): void {
                $this->ordered[] = (string) $domain->domain;
                if (isset($this->rateLimited[$domain->domain])) {
                    $at = $this->rateLimited[$domain->domain];

                    throw new RateLimited("too many certificates, retry after {$at->format('Y-m-d H:i:s')} UTC", $at);
                }
                if (in_array($domain->domain, $this->refused, true)) {
                    throw new RuntimeException('urn:ietf:params:acme:error:connection');
                }
            },
        );
    }

    private function project(string $username, string $name): Domain
    {
        return $this->makeMainDomain($this->makeUser($username, [], $name), $name);
    }

    private function assertWaitUntil(string $at, int $attempts): void
    {
        $attempt = CertificateAttempt::for('shop.example.com');
        $this->assertNotNull($attempt);
        $this->assertSame($attempts, $attempt->attempts);
        $this->assertSame($at, $attempt->next_attempt_at?->format('Y-m-d H:i:s'));
    }

    private static function engineIpv4(): string
    {
        return TestNetwork::public(7);
    }
}
