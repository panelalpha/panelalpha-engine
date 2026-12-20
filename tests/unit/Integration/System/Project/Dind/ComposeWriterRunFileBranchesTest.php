<?php

namespace Tests\Integration\System\Project\Dind;

use App\Lib\Deploy\Checkout\EngineArtifacts;
use App\Lib\Deploy\Compose\GeneratedCompose;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\Detect\PlaceholderPage;
use App\Lib\Deploy\Platform\Dockerfile\NginxConfig;
use App\Lib\Project\ApiAccess;
use App\Lib\Project\PublicRouting\ProjectPublicRouting;
use App\Lib\Ssl\LocalApiCertificate;
use App\Models\User as ModelsUser;
use App\System\Project as ProjectAggregate;
use App\System\Project\Dind as DindProject;
use App\System\Project\Dind\ComposeWriter;
use Symfony\Component\Yaml\Yaml;
use Tests\Integration\System\Project\LocalHostSystem;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The run file edits {@see \App\System\Project\Dind\ComposeWriter} refuses, the image swap it declines, and the
 * placeholder pages and nginx config it writes.
 */
class ComposeWriterRunFileBranchesTest extends TestCase
{
    private string $tmpRoot;

    private string $projectDir;

    private string $username = '';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        $this->username = 'cwb'.bin2hex(random_bytes(3));
        $username = $this->username;
        $this->beforeApplicationDestroyed(static fn () => DeployLogger::deleteUserLogs($username));
        $this->tmpRoot = sys_get_temp_dir().'/pa-compose-writer-'.bin2hex(random_bytes(4));
        $this->projectDir = $this->tmpRoot.'/home/'.$this->username.'/project';
        mkdir($this->projectDir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->tmpRoot));
        parent::tearDown();
    }

    public function test_no_run_file_means_nothing_to_merge(): void
    {
        $this->assertFalse($this->dind()->composeWriter()->mergeAccountEnv(['A' => '1'], []));
        $this->assertFileDoesNotExist($this->runFilePath());
    }

    public function test_api_access_is_not_written_into_a_generated_file_without_an_app_service(): void
    {
        $path = $this->writeRunFile("services:\n  web:\n    image: nginx\n    labels:\n      ".GeneratedCompose::LABEL.": framework\n  app: null\n");
        $before = (string) file_get_contents($path);

        $this->assertFalse($this->dind()->composeWriter()->mergeApiAccessEnv([ApiAccess::ENV_URL => 'https://engine.example.test']));
        $this->assertSame($before, file_get_contents($path));
    }

    public function test_api_access_is_not_written_into_a_list_environment(): void
    {
        $path = $this->writeRunFile($this->generated(['A=1']));
        $before = (string) file_get_contents($path);

        $this->assertFalse($this->dind()->composeWriter()->mergeApiAccessEnv([ApiAccess::ENV_URL => 'https://engine.example.test']));
        $this->assertSame($before, file_get_contents($path));
    }

    public function test_api_access_that_is_already_absent_leaves_the_file_alone(): void
    {
        $path = $this->writeRunFile($this->generated(['APP_ENV' => 'production']));
        $before = (string) file_get_contents($path);

        $this->assertFalse($this->dind()->composeWriter()->mergeApiAccessEnv([]));
        $this->assertSame($before, file_get_contents($path));
    }

    public function test_api_access_is_set_and_then_taken_out_again(): void
    {
        $path = $this->writeRunFile($this->generated(['APP_ENV' => 'production']));
        $writer = $this->dind()->composeWriter();

        $this->assertTrue($writer->mergeApiAccessEnv([ApiAccess::ENV_URL => 'https://engine.example.test']));
        $this->assertSame('https://engine.example.test', $this->environment($path)[ApiAccess::ENV_URL]);

        $this->assertTrue($writer->mergeApiAccessEnv([]));
        $this->assertSame(['APP_ENV' => 'production'], $this->environment($path));
    }

    public function test_the_api_access_written_is_read_back_as_written(): void
    {
        $this->writeRunFile($this->generated(['APP_ENV' => 'production']));
        $writer = $this->dind()->composeWriter();
        $env = [ApiAccess::ENV_URL => 'https://engine.example.test:2012/api', ApiAccess::ENV_TOKEN => '1|a$b', ApiAccess::ENV_CA => "-----BEGIN-----\nx\n"];

        $this->assertSame([], $writer->apiAccessEnv());
        $writer->mergeApiAccessEnv($env);

        $this->assertSame($env, $writer->apiAccessEnv());
    }

    public function test_no_api_access_is_read_without_a_run_file(): void
    {
        $this->assertNull($this->dind()->composeWriter()->apiAccessEnv());
    }

    public function test_a_repository_s_own_file_holds_its_api_access_in_the_engine_env_file(): void
    {
        $path = $this->writeRunFile("services:\n  app:\n    image: nginx\n");
        file_put_contents(dirname($path).'/'.EngineArtifacts::ENV_OVERRIDES, "APP_KEY=x\n".ApiAccess::ENV_URL."=https://engine.example.test/api\n");

        $this->assertSame([ApiAccess::ENV_URL => 'https://engine.example.test/api'], $this->dind()->composeWriter()->apiAccessEnv());
    }

    public function test_the_internal_name_is_pinned_beside_other_hosts_and_replaces_its_own_old_pin(): void
    {
        $entry = LocalApiCertificate::NAME.':'.TestNetwork::PRIVATE_10;
        $service = ['image' => 'x', 'extra_hosts' => ['sites-db:'.TestNetwork::PRIVATE_172, LocalApiCertificate::NAME.':'.TestNetwork::PRIVATE_192]];

        $this->assertSame(['sites-db:'.TestNetwork::PRIVATE_172, $entry], ComposeWriter::withEngineHost($service, $entry)['extra_hosts']);
        $this->assertSame(['sites-db:'.TestNetwork::PRIVATE_172], ComposeWriter::withEngineHost($service, null)['extra_hosts']);
        $this->assertArrayNotHasKey('extra_hosts', ComposeWriter::withEngineHost(['image' => 'x'], null));
        $this->assertSame(
            ['db' => TestNetwork::PRIVATE_172, LocalApiCertificate::NAME => TestNetwork::PRIVATE_10],
            ComposeWriter::withEngineHost(['extra_hosts' => ['db' => TestNetwork::PRIVATE_172]], $entry)['extra_hosts']
        );
    }

    public function test_a_repository_s_own_file_gets_the_pin_on_every_service_and_reads_it_back(): void
    {
        $entry = LocalApiCertificate::NAME.':'.TestNetwork::PRIVATE_10;
        $compose = ComposeWriter::withEngineHostOnEvery(['services' => ['web' => ['image' => 'a'], 'worker' => ['image' => 'b'], 'odd' => null]], $entry);
        $this->writeRunFile(Yaml::dump($compose, 6, 2));

        $this->assertSame([$entry], $compose['services']['web']['extra_hosts']);
        $this->assertSame([$entry], $compose['services']['worker']['extra_hosts']);
        $this->assertNull($compose['services']['odd']);
        $this->assertSame($entry, $this->dind()->composeWriter()->engineHostEntry());
    }

    public function test_taking_the_api_access_out_takes_the_pin_out_of_either_kind_of_run_file(): void
    {
        $entry = LocalApiCertificate::NAME.':'.TestNetwork::PRIVATE_10;
        $path = $this->writeRunFile(Yaml::dump(ComposeWriter::withEngineHostOnEvery(['services' => ['web' => ['image' => 'a']]], $entry), 6, 2));
        $writer = $this->dind()->composeWriter();

        $this->assertTrue($writer->mergeApiAccessEnv([]));
        $this->assertArrayNotHasKey('extra_hosts', Yaml::parseFile($path)['services']['web']);
        $this->assertNull($writer->engineHostEntry());

        $generated = Yaml::parse($this->generated([ApiAccess::ENV_URL => 'https://'.LocalApiCertificate::NAME.':2011/api']));
        $generated['services']['app']['extra_hosts'] = [$entry];
        $this->writeRunFile(Yaml::dump($generated, 6, 2));

        $this->assertTrue($writer->mergeApiAccessEnv([]));
        $this->assertArrayNotHasKey('extra_hosts', Yaml::parseFile($path)['services']['app']);
        $this->assertSame([], $this->environment($path));
    }

    public function test_an_app_image_other_than_the_one_named_is_not_replaced(): void
    {
        $path = $this->writeRunFile($this->generated([], 'node:22'));

        $this->assertFalse($this->dind()->composeWriter()->replaceAppImage('node:20', 'node:24', '1000:1000'));
        $this->assertSame('node:22', Yaml::parseFile($path)['services']['app']['image']);
    }

    public function test_an_image_written_where_the_line_cannot_be_rewritten_is_not_replaced(): void
    {
        $path = $this->writeRunFile("services:\n  app: { image: node:22 }\n");

        $this->assertFalse($this->dind()->composeWriter()->replaceAppImage('node:22', 'node:24', '1000:1000'));
        $this->assertSame('node:22', Yaml::parseFile($path)['services']['app']['image']);
    }

    public function test_the_placeholder_nginx_config_is_written_beside_the_project(): void
    {
        $this->dind()->composeWriter()->writePlaceholderNginxConf($this->projectDir, '1000:1000');

        $this->assertSame(NginxConfig::placeholder(), file_get_contents($this->projectDir.'/'.NginxConfig::FILENAME));
    }

    public function test_the_welcome_page_says_the_environment_is_ready(): void
    {
        $this->dind()->composeWriter()->writeWelcomeIndexHtml($this->projectDir);

        $page = (string) file_get_contents($this->projectDir.'/index.html');
        $this->assertStringContainsString('<title>'.PlaceholderPage::WELCOME_TITLE.'</title>', $page);
        $this->assertStringContainsString('Your environment is ready', $page);
        $this->assertTrue(PlaceholderPage::isOneOf($this->projectDir.'/index.html'));
    }

    public function test_a_generated_file_that_builds_its_app_freezes_no_image(): void
    {
        $model = $this->model();

        $this->dindFor($model)->composeWriter()->writeGeneratedCompose(
            $this->projectDir,
            "services:\n  app:\n    build: .\n    labels:\n      ".GeneratedCompose::LABEL.": framework\n",
            '1000:1000'
        );

        $this->assertSame('.', Yaml::parseFile($this->runFilePath())['services']['app']['build']);
        $this->assertArrayNotHasKey('deploy_image', $model->getDetails());
    }

    public function test_a_declared_public_port_is_published_on_the_app_service(): void
    {
        $model = $this->model([ProjectPublicRouting::DETAIL => ['declared' => [
            'ports' => [['listen' => 25565, 'to' => 25565, 'transport' => 'tcp']],
        ]]]);
        $logger = DeployLogger::start($this->username);

        $this->dindFor($model)->composeWriter()->writeGeneratedCompose($this->projectDir, $this->generated([], 'itzg/minecraft-server'), '1000:1000');

        $this->assertContains('Published tcp 25565 on app for public_ports', array_column($logger->entries(), 'msg'));
        $this->assertSame(['25565:25565'], Yaml::parseFile($this->runFilePath())['services']['app']['ports']);
    }

    private function dind(): DindProject
    {
        return $this->dindFor($this->model());
    }

    private function dindFor(ModelsUser $model): DindProject
    {
        $runtime = (new ProjectAggregate(new LocalHostSystem($this->tmpRoot, $this->tmpRoot.'/home'), $model))->runtime();
        $this->assertInstanceOf(DindProject::class, $runtime);

        return $runtime;
    }

    /** @param array<string, mixed> $details */
    private function model(array $details = []): ModelsUser
    {
        $model = new class extends ModelsUser
        {
            public function save(array $options = []): bool
            {
                return true;
            }
        };
        $model->username = $this->username;
        $model->domain = $this->username.'.example.test';
        $model->setDetails(array_merge(['template' => 'dind', 'UID' => 1000, 'GID' => 1000], $details));

        return $model;
    }

    /** @param array<mixed> $environment */
    private function generated(array $environment, string $image = 'nginx:alpine'): string
    {
        $app = ['image' => $image, 'labels' => [GeneratedCompose::LABEL => 'framework']];
        if ($environment !== []) {
            $app['environment'] = $environment;
        }

        return Yaml::dump(['services' => ['app' => $app]], 6, 2);
    }

    private function runFilePath(): string
    {
        return $this->dind()->userAppComposeFilePath();
    }

    private function writeRunFile(string $yaml): string
    {
        $path = $this->runFilePath();
        file_put_contents($path, $yaml);

        return $path;
    }

    /** @return array<string, mixed> */
    private function environment(string $path): array
    {
        return (array) (Yaml::parseFile($path)['services']['app']['environment'] ?? []);
    }
}
