<?php

namespace Tests\Integration\Console;

use App\Lib\Deploy\Workload\Workload;
use App\Lib\Domains\DomainPlan;
use App\Lib\Domains\PanelDomainWithdrawal;
use App\Lib\Domains\PublicUrl;
use App\Models\Domain;
use App\Models\User;
use App\System;
use App\System\PanelSelfProject;
use App\System\Project\Dind\AppCertificate;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * `project:domain:withdraw`: the installer's update takes the engine-hosted panel off the name an earlier install had
 * the engine generate for it, so it is served on the server's own address only. Only the panel, only a generated name,
 * and only when it is the panel's one domain; a second run has nothing to do.
 */
class ProjectDomainWithdrawCommandTest extends TestCase
{
    use InMemoryDatabase;

    private const GENERATED = 'panel.198-51-100-10.panelalpha.direct';

    /** @var list<string> */
    private array $removed = [];

    private int $rebuilds = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        config(['env.APP_LITE_PROXY_ENABLED' => true, 'env.APP_LITE_PROXY_CA_HOST' => 'panel']);

        $test = $this;
        $this->app->instance(PanelDomainWithdrawal::class, new class($test) extends PanelDomainWithdrawal
        {
            public function __construct(private readonly ProjectDomainWithdrawCommandTest $test) {}

            protected function remove(Domain $main): void
            {
                $this->test->recordRemoved((string) $main->domain);
                $main->delete();
            }

            public function rebuildWebserver(): void
            {
                $this->test->recordRebuild();
            }
        });
        $this->app->instance(PanelSelfProject::class, new class(app(System::class)) extends PanelSelfProject
        {
            public function find(?string $callersProject): ?string
            {
                return null;
            }
        });
    }

    public function recordRemoved(string $domain): void
    {
        $this->removed[] = $domain;
    }

    public function recordRebuild(): void
    {
        $this->rebuilds++;
    }

    public function test_the_panels_generated_name_goes_and_it_is_served_on_the_address(): void
    {
        $panel = $this->panel(DomainPlan::SOURCE_PANELALPHA_DIRECT, [
            'deployment_status' => 'partial',
            'deployment_warnings' => [['code' => PublicUrl::CERTIFICATE_REFUSED, 'message' => 'https://'.self::GENERATED.' is served a certificate browsers will refuse (self_signed).']],
            AppCertificate::DETAIL => ['status' => 'self_signed', 'domain' => self::GENERATED],
        ]);

        $code = Artisan::call('project:domain:withdraw', ['--project' => 'panel']);

        $output = Artisan::output();
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Removed '.self::GENERATED.' from panel', $output);
        $this->assertSame([self::GENERATED], $this->removed);
        $this->assertSame(1, $this->rebuilds, 'the catch-all stops sending the engine\'s names to it');
        $panel->refresh();
        $this->assertNull($panel->getMainDomain());
        $this->assertSame(self::GENERATED, $panel->domain, 'the name stays reserved');
        $this->assertTrue(Workload::servedOnHostAddress($panel));
        $this->assertNull(Workload::shownDomain($panel));
        $details = $panel->getDetails();
        $this->assertSame([], $details['domain']);
        $this->assertNull($details[AppCertificate::DETAIL]);
        $this->assertSame([], $details['deployment_warnings'], 'the certificate warning about the removed name goes');
        $this->assertSame('success', $details['deployment_status']);
        $this->assertSame([], PublicUrl::warnings((string) $panel->domain, $details));
    }

    public function test_a_second_run_has_nothing_to_do(): void
    {
        $this->panel(DomainPlan::SOURCE_PANELALPHA_DIRECT);
        Artisan::call('project:domain:withdraw', ['--project' => 'panel']);

        $code = Artisan::call('project:domain:withdraw', ['--project' => 'panel']);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('panel has no domain of its own: nothing to do.', Artisan::output());
        $this->assertSame([self::GENERATED], $this->removed);
        $this->assertSame(1, $this->rebuilds);
    }

    public function test_other_warnings_and_their_status_are_kept(): void
    {
        $panel = $this->panel(DomainPlan::SOURCE_PANELALPHA_ONLINE, [
            'deployment_status' => 'partial',
            'deployment_warnings' => [
                ['code' => PublicUrl::UNRESOLVABLE, 'message' => 'not reachable'],
                ['code' => 'app_restarting', 'message' => 'The application is restarting, not running.'],
            ],
        ]);

        Artisan::call('project:domain:withdraw', ['--project' => 'panel']);

        $details = $panel->refresh()->getDetails();
        $this->assertSame(['app_restarting'], array_column($details['deployment_warnings'], 'code'));
        $this->assertSame('partial', $details['deployment_status']);
    }

    public function test_a_name_someone_gave_the_panel_stays(): void
    {
        $panel = $this->panel(DomainPlan::SOURCE_REQUESTED);

        $code = Artisan::call('project:domain:withdraw', ['--project' => 'panel']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('not generated by the engine: it stays', Artisan::output());
        $this->assertNotNull($panel->getMainDomain());
        $this->assertFalse(Workload::servedOnHostAddress($panel->refresh()));
        $this->assertSame([], $this->removed);
    }

    public function test_a_panel_with_other_domains_keeps_its_main_one(): void
    {
        $panel = $this->panel(DomainPlan::SOURCE_PANELALPHA_DIRECT);
        Domain::create(['user_id' => $panel->id, 'domain' => 'admin.example.test', 'type' => 'addon', 'details' => []]);

        $code = Artisan::call('project:domain:withdraw', ['--project' => 'panel']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('also has admin.example.test', Artisan::output());
        $this->assertNotNull($panel->getMainDomain());
        $this->assertSame([], $this->removed);
    }

    public function test_only_the_panel_is_withdrawn(): void
    {
        $shop = $this->makeUser('shop', ['template' => 'dind', 'domain' => ['source' => DomainPlan::SOURCE_PANELALPHA_DIRECT]], 'shop.198-51-100-10.panelalpha.direct');
        $this->makeMainDomain($shop, 'shop.198-51-100-10.panelalpha.direct');

        $code = Artisan::call('project:domain:withdraw', ['--project' => 'shop']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('shop is not the engine-hosted panel', Artisan::output());
        $this->assertNotNull($shop->getMainDomain());
        $this->assertSame([], $this->removed);
    }

    public function test_an_unknown_project_is_refused(): void
    {
        $this->assertSame(1, Artisan::call('project:domain:withdraw', ['--project' => 'nobody']));
        $this->assertStringContainsString("Project 'nobody' not found.", Artisan::output());
    }

    /** @param  array<string, mixed>  $details */
    private function panel(string $source, array $details = []): User
    {
        $panel = $this->makeUser('panel', ['template' => 'dind', 'domain' => ['source' => $source], ...$details], self::GENERATED);
        $this->makeMainDomain($panel, self::GENERATED);

        return $panel;
    }
}
