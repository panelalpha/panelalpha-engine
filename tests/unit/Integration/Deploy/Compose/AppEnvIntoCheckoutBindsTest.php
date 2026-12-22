<?php

namespace Tests\Integration\Deploy\Compose;

use App\Lib\Deploy\Compose\RuntimeSidecars;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

/**
 * An app env key naming a file inside a bind the build does not get stays when the checkout holds that file, looked
 * for inside the checkout only.
 */
class AppEnvIntoCheckoutBindsTest extends TestCase
{
    private string $root;

    private string $project;

    private string $outside;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/pa-app-env-binds-'.bin2hex(random_bytes(6));
        $this->project = $this->root.'/project';
        $this->outside = $this->root.'/outside';
        mkdir($this->project, 0755, true);
        mkdir($this->outside);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->remove($this->root);
        parent::tearDown();
    }

    public function test_a_file_or_directory_the_checkout_holds_stays(): void
    {
        mkdir($this->project.'/config/conf.d', 0755, true);
        file_put_contents($this->project.'/config/x.yaml', 'a: 1');

        $result = $this->appBinding('./config:/app/config', [
            'CONFIG_FILE' => '/app/config/x.yaml',
            'CONF_DIR' => '/app/config/conf.d',
            'STATE_FILE' => '/app/config/state.json',
        ]);

        $this->assertSame('/app/config/x.yaml', $result['app_env']['CONFIG_FILE'] ?? null);
        $this->assertSame('/app/config/conf.d', $result['app_env']['CONF_DIR'] ?? null);
        $this->assertArrayNotHasKey('STATE_FILE', $result['app_env']);
        $this->assertSame(['web: STATE_FILE (./config:/app/config)'], $result['unmounted_app_env']);
    }

    public function test_a_link_or_a_parent_path_out_of_the_checkout_counts_as_absent(): void
    {
        mkdir($this->project.'/config');
        mkdir($this->project.'/other');
        file_put_contents($this->project.'/other/in.yaml', 'a: 1');
        file_put_contents($this->outside.'/secret.yaml', 'a: 1');
        symlink($this->outside.'/secret.yaml', $this->project.'/config/file.yaml');
        symlink($this->outside, $this->project.'/config/dir');
        symlink('../other/in.yaml', $this->project.'/config/in.yaml');

        $env = $this->appBinding('./config:/app/config', [
            'LINKED_FILE' => '/app/config/file.yaml',
            'LINKED_DIR_FILE' => '/app/config/dir/secret.yaml',
            'PARENT_FILE' => '/app/config/../../outside/secret.yaml',
            'INSIDE_FILE' => '/app/config/in.yaml',
        ])['app_env'];

        $this->assertSame(['INSIDE_FILE'], array_values(array_filter(
            array_keys($env),
            static fn (string $key): bool => str_ends_with($key, '_FILE')
        )));
    }

    public function test_a_bind_whose_source_is_a_link_out_of_the_checkout_counts_as_absent(): void
    {
        file_put_contents($this->outside.'/secret.yaml', 'a: 1');
        symlink($this->outside, $this->project.'/config');

        $env = $this->appBinding('./config:/app/config', ['CONFIG_FILE' => '/app/config/secret.yaml'])['app_env'];

        $this->assertArrayNotHasKey('CONFIG_FILE', $env);
    }

    public function test_the_innermost_of_nested_binds_holds_the_file(): void
    {
        mkdir($this->project.'/data/conf', 0755, true);
        mkdir($this->project.'/conf');
        file_put_contents($this->project.'/data/conf/a.yaml', 'a: 1');
        file_put_contents($this->project.'/conf/b.yaml', 'a: 1');

        $env = $this->appBinding(['./data:/data', './conf:/data/conf'], [
            'A_FILE' => '/data/conf/a.yaml',
            'B_FILE' => '/data/conf/b.yaml',
        ])['app_env'];

        $this->assertArrayNotHasKey('A_FILE', $env);
        $this->assertSame('/data/conf/b.yaml', $env['B_FILE'] ?? null);
    }

    /**
     * @param  string|list<string>  $binds
     * @param  array<string, string>  $env
     * @return array<string, mixed>
     */
    private function appBinding(string|array $binds, array $env): array
    {
        return RuntimeSidecars::fromYaml(Yaml::dump(['services' => [
            'redis' => ['image' => 'redis:7'],
            'web' => ['build' => '.', 'depends_on' => ['redis'], 'environment' => $env, 'volumes' => (array) $binds],
        ]], 6), false, null, 'github.com/acme/web', projectDir: $this->project);
    }
}
