<?php

namespace Tests\Integration\Deploy\Dind;

use App\Lib\Deploy\Platform\Runtime\Php\PhpHostBuild;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\HostCompilePhpPlatformPinFixtures;
use Tests\Support\LocalRoot;

/**
 * A committed composer.lock the manifest has moved past makes composer install refuse the install (Monitoring:
 * github.com/Zakarialabib/myStockMaster, github.com/bpocallaghan/laravel-admin-starter). The lock is not copied
 * beside the runtime manifest on the retry and require-dev is dropped, as for a project that commits no lock.
 */
class HostCompilePhpStaleLockTest extends TestCase
{
    use HostCompilePhpPlatformPinFixtures;

    private const IMAGE = 'panelalpha/php:8.4-apache-bookworm-pa20260910';

    private const REFUSAL = "Installing dependencies from lock file\n"
        ."Verifying lock file contents can be installed on current platform.\n"
        .'Warning: The lock file is not up to date with the latest changes in composer.json. You may be getting outdated '
        ."dependencies. It is recommended that you run `composer update` or `composer update <package name>`.\n"
        ."- Required package \"carlos-meneses/laravel-mpdf\" is not present in the lock file.\n";

    /** @return array<string, mixed> */
    private function phpDecision(): array
    {
        return [
            'install_command' => 'composer install --no-dev --no-interaction --no-scripts --no-plugins --optimize-autoloader',
            'build_command' => '',
        ];
    }

    /** @return array<string, mixed> */
    private function project(): array
    {
        return [
            'composer.json' => (string) json_encode([
                'require' => ['php' => '^8.3', 'carlos-meneses/laravel-mpdf' => '^2.1'],
                'require-dev' => ['phpunit/phpunit' => '^9'],
            ]),
            'composer.lock' => '{"packages": []}',
        ];
    }

    public function test_a_refused_stale_lock_is_resolved_from_composer_json_on_a_second_build(): void
    {
        $builds = 0;
        $answer = function (array $argv) use (&$builds): ?Process {
            if (! in_array(self::IMAGE, $argv, true)) {
                return null;
            }
            $builds++;
            if ($builds > 1) {
                return null;
            }
            $process = new Process(['php', '-r', 'fwrite(STDERR, base64_decode($argv[1])); exit(1);', base64_encode(self::REFUSAL)]);
            $process->run();

            return $process;
        };

        $argv = $this->build($this->project(), $this->phpDecision(), '', true, $answer);

        $this->assertNotNull($argv);
        $this->assertSame(2, $builds, 'composer install refused the lock, so the host build runs again');
        $this->assertSame(
            PhpHostBuild::RUNTIME_MANIFEST_FILE,
            LocalRoot::build($argv)['environment'][PhpHostBuild::MANIFEST_ENV] ?? null
        );

        $manifest = '/home/acme/project/'.PhpHostBuild::RUNTIME_MANIFEST_FILE;
        $lock = '/home/acme/project/'.PhpHostBuild::RUNTIME_LOCK_FILE;
        $written = json_decode($this->copiedTo[$manifest] ?? '', true);
        $this->assertIsArray($written);
        $this->assertArrayNotHasKey('require-dev', $written, 'a lockless resolve must not meet the dev dependencies');
        $this->assertArrayNotHasKey($lock, $this->copiedTo, 'the stale lock copy must not sit beside the manifest on the retry');
        $this->assertTrue($this->removed($lock), 'the lock copy written by the first attempt must be removed');
    }

    /** A failure that is not composer refusing a stale lock is never retried. */
    public function test_a_failure_of_another_kind_fails_the_deploy_once(): void
    {
        $builds = 0;
        $answer = function (array $argv) use (&$builds): ?Process {
            if (! in_array(self::IMAGE, $argv, true)) {
                return null;
            }
            $builds++;
            $process = new Process(['php', '-r', 'fwrite(STDERR, base64_decode($argv[1])); exit(1);', base64_encode("- Root composer.json requires acme/x, it could not be found in any version.\n")]);
            $process->run();

            return $process;
        };

        try {
            $this->build($this->project(), $this->phpDecision(), '', true, $answer);
            $this->fail('the build was expected to fail');
        } catch (\Exception $e) {
            $this->assertStringContainsString('could not be found in any version', $e->getMessage());
        }

        $this->assertSame(1, $builds);
    }

    private function removed(string $path): bool
    {
        foreach ($this->execCommands as $argv) {
            if (LocalRoot::action($argv) === 'files.removeIfExists' && in_array($path, LocalRoot::values($argv), true)) {
                return true;
            }
        }

        return false;
    }
}
