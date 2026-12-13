<?php

namespace Tests\Integration\Deploy\Health;

use App\Lib\Deploy\Health\LibraryExit;
use App\Lib\Deploy\Plan\DeploySpec;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Strategies;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which deploys of a published package the library sentence is true of: those whose start nobody named. */
class LibraryExitTest extends TestCase
{
    private const PACKAGE = '{"name":"express","version":"5.1.0","files":["index.js","lib/"]}';

    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/library-exit-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0o777, true);
        $this->write('index.js', "module.exports = require('./lib/express');\n");
        $this->write('package.json', self::PACKAGE);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    public function test_a_package_a_recipe_started_is_a_library(): void
    {
        $this->assertTrue($this->isLibrary());
    }

    #[DataProvider('repositoryRunStrategies')]
    public function test_a_package_that_says_itself_how_it_runs_is_not(string $strategy): void
    {
        $this->assertFalse($this->isLibrary($strategy));
    }

    /** @return array<string, array{string}> */
    public static function repositoryRunStrategies(): array
    {
        return [
            'its own Dockerfile' => [Strategies::DOCKERFILE],
            'its own compose file' => [Strategies::COMPOSE],
            'an app config page' => [Strategies::PAEMD],
        ];
    }

    #[DataProvider('namedStarts')]
    public function test_a_package_that_names_a_start_command_is_not(string $file, string $contents): void
    {
        $this->write($file, $contents);

        $this->assertFalse($this->isLibrary());
    }

    /** @return array<string, array{string, string}> */
    public static function namedStarts(): array
    {
        return [
            'package.json' => ['package.json', '{"name":"x","files":["index.js"],"scripts":{"start":"node index.js"}}'],
            'Procfile' => ['Procfile', "web: node index.js\n"],
            'railway.json' => ['railway.json', '{"deploy":{"startCommand":"node index.js"}}'],
            'nixpacks.toml' => ['nixpacks.toml', "[start]\ncmd = \"node index.js\"\n"],
            'the app config' => [
                'panelalpha.yaml',
                "extends: node\ncommands:\n  - id: serve\n    stage: start\n    run: node index.js\n    serve: true\n",
            ],
        ];
    }

    public function test_the_app_in_a_subfolder_is_judged_not_the_library_around_it(): void
    {
        $this->write('web/package.json', '{"name":"web","private":true}');

        $this->assertFalse($this->isLibrary(appRoot: 'web'));
    }

    public function test_a_library_in_a_subfolder_is_one(): void
    {
        $this->write('package.json', '{"name":"root","private":true}');
        $this->write('lib/package.json', self::PACKAGE);

        $this->assertTrue($this->isLibrary(appRoot: 'lib'));
    }

    public function test_a_deploy_that_left_no_plan_says_nothing(): void
    {
        $this->assertFalse(LibraryExit::isLibrary(ProjectContext::at($this->dir), null));
    }

    private function isLibrary(string $strategy = Strategies::NODE, ?string $appRoot = null): bool
    {
        $spec = DeploySpec::fromArray(['strategy' => $strategy, 'app_root' => $appRoot]);

        return LibraryExit::isLibrary(ProjectContext::at($this->dir), $spec);
    }

    private function write(string $relative, string $contents): void
    {
        $path = $this->dir.'/'.$relative;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }
        file_put_contents($path, $contents);
    }
}
