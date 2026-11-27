<?php

namespace Tests\Unit\Deploy\Platform\Runtime\Php;

use App\Lib\Deploy\CacheManager\PhpBaseImage;
use App\Lib\Deploy\ProjectCache;
use App\Lib\Deploy\Platform\Runtime\Php\AssetPublish;
use App\Lib\Deploy\Platform\Runtime\Php\PhpHostBuild;
use App\System\Privileged\BuildStep;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhpHostBuildTest extends TestCase
{
    /**
     * Ten of the fourteen shipped PHP manifests declare no build commands at all; a project with Composer still
     * gets the broker's default install, and osTicket, which vendors its dependencies, gets nothing.
     */
    public function test_a_build_runs_when_there_is_composer_or_a_declared_command(): void
    {
        $this->assertTrue(PhpHostBuild::runsAnything(PhpHostBuild::steps('', '', true)));
        $this->assertTrue(PhpHostBuild::runsAnything(PhpHostBuild::steps('', 'php compile.php')));
        $this->assertTrue(PhpHostBuild::runsAnything(PhpHostBuild::steps('composer install', '')));
        $this->assertFalse(PhpHostBuild::runsAnything(PhpHostBuild::steps('', '', false, '8.4')));
        $this->assertFalse(PhpHostBuild::runsAnything(PhpHostBuild::steps('   ', ' ', false)));
    }

    /** The manifest's own commands travel as they are: the broker decides nothing about what may fail. */
    public function test_the_steps_carry_the_manifests_commands_and_flags_as_given(): void
    {
        $steps = PhpHostBuild::steps('composer install --prefer-dist', 'composer run-script dump || true', true, '8.2', true, true, true);

        $this->assertEquals([BuildStep::command('composer install --prefer-dist')], $steps->install);
        $this->assertEquals([BuildStep::command('composer run-script dump || true')], $steps->build);
        $this->assertTrue($steps->hasComposer);
        $this->assertSame('8.2', $steps->phpMinor);
        $this->assertTrue($steps->lockPhpContradicted);
        $this->assertTrue($steps->pluginsRestricted);
        $this->assertTrue($steps->mirrorLock);
        $this->assertFalse($steps->mergesManifests);
        $this->assertSame([], $steps->classmapDirs);
    }

    /** The `optional` wrapper the manifest's joined commands carry, and the artisan publishes, are the broker's to write. */
    public function test_an_optional_command_and_the_artisan_publishes_are_steps_the_broker_writes(): void
    {
        $composer = ['scripts' => ['post-update-cmd' => ['@php artisan vendor:publish --tag=laravel-assets --ansi --force']]];
        $build = '{ { composer run-script --no-interaction post-autoload-dump; } || true; } && { { '.AssetPublish::buildCommand($composer).'; } || true; } && php artisan optimize';

        $steps = PhpHostBuild::steps('composer install --no-dev', $build, true, '8.3', false, false, false, (string) json_encode($composer));

        $this->assertEquals([
            BuildStep::command('composer run-script --no-interaction post-autoload-dump')->optional(),
            BuildStep::publish(['vendor:publish --tag=laravel-assets --ansi --force'])->optional(),
            BuildStep::command('php artisan optimize'),
        ], $steps->build);
        $this->assertEquals([BuildStep::command('composer install --no-dev')], $steps->install);
    }

    /** A publish the project does not register is the manifest's own command, run as it is written. */
    public function test_publish_text_the_project_does_not_register_stays_a_command(): void
    {
        $build = AssetPublish::buildCommand(['scripts' => ['post-update-cmd' => ['@php artisan filament:assets']]]);

        $this->assertEquals([BuildStep::command($build)], PhpHostBuild::steps('', $build, true, '8.3', false, false, false, '{}')->build);
    }

    /** YOURLS pins `8.1.0` while requiring `^8.4`: the engine's minor is what Composer is pinned to, any patch. */
    public function test_the_pinned_minor_is_the_engines(): void
    {
        $this->assertSame('8.4', PhpHostBuild::pinnedMinor('8.4'));
        $this->assertSame('8.4', PhpHostBuild::steps('composer install', '', true, '8.4')->phpMinor);
    }

    /**
     * The value reaches here from the customer's own composer.json and ends up in a shell command. Anything not
     * shaped like a minor pins nothing.
     */
    public function test_a_version_that_is_not_a_minor_pins_nothing(): void
    {
        foreach ([null, '', '8', '8.4.25', '$(id)', '8.4; rm -rf /'] as $notAMinor) {
            $this->assertSame('', PhpHostBuild::pinnedMinor($notAMinor), var_export($notAMinor, true));
        }
    }

    /**
     * Composer resolves require-dev under --no-dev and, since 2.7, refuses
     * the whole graph over a security advisory that only touches it.
     * Islandora is the case: its require-dev pins phpunit 6 and
     * php_codesniffer 2.7, both end-of-life and both carrying advisories, and
     * the build died on them with the runtime requirements resolving
     * perfectly. Verified against the repository with Composer 2.10.2 -- the
     * same `install --no-dev` succeeds once require-dev is gone.
     */
    public function test_the_runtime_manifest_drops_require_dev(): void
    {
        $manifest = <<<'JSON'
        {
            "name": "drupal/islandora",
            "require": { "drupal/action": "^0.2" },
            "require-dev": { "phpunit/phpunit": "^6" }
        }
        JSON;

        $runtime = PhpHostBuild::runtimeManifest($manifest);

        $this->assertNotNull($runtime);
        $this->assertStringNotContainsString('require-dev', $runtime);
        $this->assertStringNotContainsString('phpunit', $runtime);
        // Only require-dev goes: dropping anything else would resolve a
        // different tree than the project asked for.
        $this->assertStringContainsString('drupal/action', $runtime);
    }

    /** Nothing to drop still gets a manifest -- it carries the allow-plugins -- and nothing else changes. */
    public function test_a_manifest_without_dev_requirements_only_gains_the_allow_plugins(): void
    {
        $manifest = '{"name": "acme/app", "require": {"psr/log": "^1.0"}}';

        $runtime = json_decode((string) PhpHostBuild::runtimeManifest($manifest), true);
        $this->assertSame(PhpHostBuild::allowPlugins(), $runtime['config']['allow-plugins']);
        unset($runtime['config']);
        $this->assertSame(json_decode($manifest, true), $runtime);

        // No `require` to keep: require-dev stays rather than leaving an empty graph.
        $runtime = json_decode((string) PhpHostBuild::runtimeManifest('{"require-dev": {"phpunit/phpunit": "^6"}}'), true);
        $this->assertSame(['phpunit/phpunit' => '^6'], $runtime['require-dev']);
    }

    /**
     * The written manifest has to be the *shape* Composer validated, or the
     * copy is refused wholesale.
     *
     * omeka ships `"require": {}` beside a require-dev and no lock, so this is
     * the path it takes. Decoded as an associative array, that empty map came
     * back as `[]` and Composer answered
     *
     *     require : Array value found, but an object is required
     *     ".pa-runtime-composer.json" does not match the expected JSON schema
     *
     * and the deploy died on the engine's own manifest, naming the engine's
     * own file. Verified with `composer validate`: the `[]` form is rejected
     * exactly there, and the `{}` form is accepted.
     */
    public function test_an_empty_map_stays_a_map_when_the_manifest_is_rewritten(): void
    {
        $manifest = '{"name": "omeka/omeka", "require": {}, "require-dev": {"phpunit/phpunit": "^7|^8"}}';

        $runtime = PhpHostBuild::runtimeManifest($manifest);

        $this->assertNotNull($runtime);
        $this->assertStringContainsString('"require": {}', $runtime);
        $this->assertStringNotContainsString('"require": []', $runtime);
        $this->assertSame('object', gettype(json_decode($runtime)->require),
            'Composer\'s schema requires every one of these maps to be an object');
    }

    /** Rewriting must not turn a real list into an object either. */
    public function test_lists_are_left_as_lists_when_the_manifest_is_rewritten(): void
    {
        $manifest = '{"require": {"php": "^8.1"}, "require-dev": {"a/b": "^1"},'
            . ' "classmap": ["src/"], "authors": [{"name": "A"}]}';

        $runtime = PhpHostBuild::runtimeManifest($manifest);
        $decoded = json_decode((string) $runtime);

        $this->assertIsArray($decoded->classmap);
        $this->assertIsArray($decoded->authors);
        $this->assertIsObject($decoded->require);
    }

    /**
     * A committed lock is the resolution the project ships, and a project
     * that has one must install from it.
     *
     * This is the case that made the workaround harmful rather than merely
     * useless. Composer looks for a lock named after the manifest it was
     * given, so exporting COMPOSER=.pa-runtime-composer.json hid the
     * project's composer.lock behind a name nothing writes. Composer then did
     * not install from the lock at all -- it announced
     * "No composer.lock file present. Updating dependencies to latest
     * instead" and resolved the whole graph remotely, reaching the VCS
     * repositories a manifest may declare and dying on GitHub's
     * unauthenticated rate limit. espocrm (2 VCS repositories) and
     * dreamfactory (11) both failed that way, on projects that shipped a
     * 375KB and a 565KB lock respectively.
     *
     * The workaround also cannot be needed here: the advisory rule it dodges
     * is applied while resolving, and an install from a lock resolves
     * nothing. So islandora -- composer.json and no composer.lock -- keeps
     * the manifest, and everything with a lock keeps its lock -- as long as
     * nothing else needs the manifest; {@see
     * test_a_lock_gets_the_manifest_once_a_pin_needs_somewhere_to_land()} is
     * the case where something does.
     */
    public function test_a_project_that_ships_a_lock_resolves_from_it_not_from_a_manifest(): void
    {
        $manifest = <<<'JSON'
        {
            "name": "espocrm/espocrm",
            "require": { "cboden/ratchet": "0.4.x-dev" },
            "require-dev": { "phpunit/phpunit": "^6" }
        }
        JSON;

        // Without a lock the manifest is still what gets written -- the
        // require-dev that can block an unlocked resolve is still dropped.
        $this->assertNotNull(PhpHostBuild::runtimeManifest($manifest));

        // With one, require-dev stays so the lock's content-hash still
        // matches; the caller copies the lock beside the manifest
        // ({@see \App\System\Project\Dind\HostCompile}).
        foreach (['{"packages": []}', '{}'] as $lock) {
            $runtime = json_decode((string) PhpHostBuild::runtimeManifest($manifest, $lock), true);
            $this->assertSame(['phpunit/phpunit' => '^6'], $runtime['require-dev']);
        }
    }

    /**
     * A lock with nothing to drop still gets the manifest: `composer config`
     * writes the platform pin wherever `COMPOSER` points, and ADR-0001 says
     * the engine never writes composer.json. Everything but allow-plugins
     * travels unchanged.
     */
    public function test_a_locked_manifest_travels_unchanged_but_for_allow_plugins(): void
    {
        $manifest = '{"require": {"php": "^8.4", "psr/log": "^3"}, "extra": {"ratio": 1.0}}';

        $runtime = json_decode((string) PhpHostBuild::runtimeManifest($manifest, '{"packages": []}'), true);

        $this->assertSame(PhpHostBuild::allowPlugins(), $runtime['config']['allow-plugins']);
        unset($runtime['config']);
        $this->assertSame(json_decode($manifest, true), $runtime);
    }

    /**
     * An empty or absent lock is not a lock. composer.lock is a tracked file
     * in some projects and empty in none worth believing, but the read is a
     * file that may not exist, and null is how that arrives.
     */
    public function test_an_absent_or_empty_lock_still_gets_the_manifest(): void
    {
        $manifest = '{"require": {"psr/log": "^1.0"}, "require-dev": {"phpunit/phpunit": "^6"}}';

        $this->assertNotNull(PhpHostBuild::runtimeManifest($manifest, null));
        $this->assertNotNull(PhpHostBuild::runtimeManifest($manifest, ''));
        $this->assertNotNull(PhpHostBuild::runtimeManifest($manifest, '   '));
        $this->assertNotNull(PhpHostBuild::runtimeManifest($manifest, "\n"));
    }

    public function test_a_manifest_that_is_not_one_is_refused_rather_than_guessed_at(): void
    {
        // A manifest rebuilt from a file we could not parse would resolve a
        // different tree; the caller falls back to composer.json instead.
        foreach (['', 'not json', '[]', '"a string"'] as $broken) {
            $this->assertNull(PhpHostBuild::runtimeManifest($broken), $broken);
        }
    }

    /**
     * The application's root inside the repository is the manifest's to
     * declare; the build has to work in the same place the compose file
     * mounts, or composer resolves a composer.json nobody will run.
     */
    public function test_the_working_directory_follows_the_manifests_app_root(): void
    {
        $this->assertSame('/app', PhpHostBuild::workingDir(''));
        $this->assertSame('/app/phpBB', PhpHostBuild::workingDir('phpBB'));
        $this->assertSame('/app/phpBB', PhpHostBuild::workingDir('/phpBB/'));
    }

    public function test_the_cache_is_per_account(): void
    {
        $this->assertSame(
            '/var/cache/panelalpha/projects/alice/composer',
            PhpHostBuild::cacheDirFor('alice')
        );
        $this->assertNotSame(
            PhpHostBuild::cacheDirFor('alice'),
            PhpHostBuild::cacheDirFor('bob')
        );
    }

    public function test_a_username_that_is_not_one_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        PhpHostBuild::cacheDirFor('../../etc');
    }

    /**
     * The container writes into the account's directory as the account, and
     * composer that cannot write a home directory stops before it starts.
     */
    public function test_composer_is_pointed_at_a_writable_home_and_the_mounted_cache(): void
    {
        $env = PhpHostBuild::environment();

        $this->assertSame('/tmp/composer', $env['COMPOSER_HOME']);
        $this->assertSame(PhpBaseImage::COMPOSER_CACHE_DIR, $env['COMPOSER_CACHE_DIR']);
    }

    /**
     * Composer 2.9+ drops every version with a security advisory, so a lockless
     * project whose runtime dependency has one on every allowed version
     * (providence, Islandora) could not be resolved. Every host composer run
     * gets this environment: the install, the lockless update and the build step.
     */
    public function test_security_advisories_do_not_block_the_resolve(): void
    {
        $this->assertSame('1', PhpHostBuild::environment()['COMPOSER_NO_BLOCKING']);
        $this->assertSame('1', PhpHostBuild::environment(false)['COMPOSER_NO_BLOCKING']);
    }

    /**
     * The application's compose file is run by the account's nested daemon,
     * which resolves bind-mount sources inside the account container. Nothing
     * mounts /var/cache/panelalpha in there, so the running container's cache
     * has to live under the account home -- the one path both daemons agree
     * on -- or the daemon creates it as root and composer cannot write it.
     */
    public function test_the_container_cache_lives_under_the_account_home(): void
    {
        $this->assertSame(
            '/home/alice/.cache/composer',
            PhpHostBuild::accountCacheDirFor('/home/alice')
        );
        $this->assertSame(
            '/home/alice/.cache/composer',
            PhpHostBuild::accountCacheDirFor('/home/alice/')
        );
    }

    public function test_the_container_cache_is_not_the_host_build_cache(): void
    {
        $this->assertNotSame(
            PhpHostBuild::cacheDirFor('alice'),
            PhpHostBuild::accountCacheDirFor('/home/alice')
        );
        $this->assertStringStartsNotWith(
            ProjectCache::ROOT,
            PhpHostBuild::accountCacheDirFor('/home/alice')
        );
    }

    #[DataProvider('notAHomeDirectory')]
    public function test_a_home_directory_that_is_not_one_is_refused(string $home): void
    {
        $this->expectException(\InvalidArgumentException::class);

        PhpHostBuild::accountCacheDirFor($home);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notAHomeDirectory(): array
    {
        return [
            'traversal' => ['/home/../etc'],
            'trailing traversal' => ['/home/alice/..'],
            'relative' => ['home/alice'],
            'empty' => [''],
            'root' => ['/'],
            'space' => ['/home/al ice'],
        ];
    }
}
