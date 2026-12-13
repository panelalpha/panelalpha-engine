<?php

namespace Tests\Integration\Project;

use App\Lib\Project\LsphpSettingsChange;
use App\Models\Domain as DomainModel;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Project as ProjectAggregate;
use App\System\Services\Webserver;
use Mockery;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * Saving new LSPHP settings on a running LiteSpeed account restarts its lsphp with them.
 */
class LsphpSettingsChangeTest extends TestCase
{
    /** @var list<string> what each account-container exec ran */
    public array $execs = [];

    /** @var array<string, string> destination => contents of every file copied in */
    public array $written = [];

    private string $projectDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projectDir = sys_get_temp_dir().'/pa-lsphp-change-'.bin2hex(random_bytes(4));
        // An s6 account: the services dir exists.
        mkdir($this->projectDir.'/alice/services', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->setCurrentWebserver(null);
        exec('rm -rf '.escapeshellarg($this->projectDir));
        Mockery::close();
        parent::tearDown();
    }

    public function test_new_settings_rewrite_the_lsphp_command_and_restart_each_used_version(): void
    {
        $this->setCurrentWebserver('openlitespeed');
        $user = $this->user("PHP_LSAPI_CHILDREN=10\nPHP_LSAPI_MAX_REQUESTS=500\nPHP_LSAPI_MAX_IDLE=60\nTRIAL=yes", [
            $this->domain('one.example.test', '8.3'),
            $this->domain('static.example.test', null),
            $this->domain('legacy.example.test', '7.4'),
        ]);
        $before = ['PHP_LSAPI_CHILDREN' => '10', 'PHP_LSAPI_MAX_REQUESTS' => '500'];

        (new LsphpSettingsChange($this->system()))->apply($user, $before);

        $run = $this->written[$this->projectDir.'/alice/services/lsphp83/run'] ?? '';
        $this->assertStringContainsString(
            'env LSPHP_ENABLE_USER_INI=on PHP_LSAPI_CHILDREN=10 PHP_LSAPI_MAX_REQUESTS=500 PHP_LSAPI_MAX_IDLE=60 TRIAL=yes '
                .'/usr/local/lsws/lsphp83/bin/lsphp -b *:9083',
            $run,
        );
        $this->assertArrayHasKey($this->projectDir.'/alice/services/lsphp74/run', $this->written);
        $restarts = array_values(array_filter($this->execs, static fn (string $exec): bool => str_contains($exec, '/lsphp')
            && str_contains($exec, 's6-svc')));
        $this->assertCount(2, $restarts, implode("\n---\n", $this->execs));
        $this->assertStringContainsString('lsphp83', $restarts[0]);
        $this->assertStringContainsString('lsphp74', $restarts[1]);
    }

    public function test_unchanged_settings_touch_nothing(): void
    {
        $this->setCurrentWebserver('openlitespeed');
        $user = $this->user("PHP_LSAPI_CHILDREN=10\nPHP_LSAPI_MAX_REQUESTS=500", [$this->domain('one.example.test', '8.3')]);

        (new LsphpSettingsChange($this->system()))->apply($user, $user->getLsPhpSettings());

        $this->assertSame([], $this->execs);
        $this->assertSame([], $this->written);
    }

    public function test_an_account_on_php_fpm_keeps_its_handlers(): void
    {
        $this->setCurrentWebserver('nginx');
        $user = $this->user("PHP_LSAPI_CHILDREN=10\nEXTRA=1", [$this->domain('one.example.test', '8.3')]);

        (new LsphpSettingsChange($this->system()))->apply($user, ['PHP_LSAPI_CHILDREN' => '10', 'PHP_LSAPI_MAX_REQUESTS' => '5000']);

        $this->assertSame([], $this->execs);
        $this->assertSame([], $this->written);
    }

    /**
     * @param  list<DomainModel>  $domains
     */
    private function user(string $lsphpSettings, array $domains): ModelsUser
    {
        $model = Mockery::mock(ModelsUser::class)->makePartial();
        $model->username = 'alice';
        $model->setDetails(['template' => 'default', 'lsphp_settings' => $lsphpSettings]);
        $model->shouldReceive('getDomains')->andReturn($domains);
        $model->shouldReceive('project')->andReturnUsing(fn (?System $system = null) => new ProjectAggregate($system ?? $this->system(), $model));

        return $model;
    }

    private function domain(string $name, ?string $phpVersion): DomainModel
    {
        $domain = new DomainModel;
        $domain->domain = $name;
        $domain->setDetails(array_filter(['document_root' => "/{$name}/public_html", 'php_version' => $phpVersion]));

        return $domain;
    }

    private function setCurrentWebserver(?string $webserver): void
    {
        (new \ReflectionClass(Webserver::class))->getProperty('currentWebserver')->setValue(null, $webserver);
    }

    private function system(): System
    {
        $test = $this;

        return new class($test, $this->projectDir) extends System
        {
            public function __construct(private readonly LsphpSettingsChangeTest $test, private readonly string $projectDir) {}

            public function projectDirPath(string $username): string
            {
                return $this->projectDir.'/'.$username;
            }

            public function projectFilesTemplateDirPath(?string $template = null): string
            {
                return $this->projectDir.'/template-absent';
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->runProcess($cmd);

                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                if (is_array($cmd) && LocalRoot::action($cmd) === 'files.copy') {
                    $values = LocalRoot::values($cmd);
                    $this->test->written[(string) $values[1]] = (string) file_get_contents((string) $values[0]);

                    return FakeProcess::ok();
                }
                if (is_array($cmd) && LocalRoot::action($cmd) === 'account-container.exec') {
                    $this->test->execs[] = implode(' ', LocalRoot::values($cmd));
                }

                return FakeProcess::forCommand($cmd);
            }
        };
    }
}
