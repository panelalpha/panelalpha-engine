<?php

namespace Tests\Unit\Deploy\Platform\Runtime\Php;

use App\Lib\Deploy\CacheManager\PhpBaseImage;
use App\Lib\Deploy\ProjectCache;
use App\Lib\Deploy\Platform\Runtime\Php\PhpHostBuild;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhpHostBuildTest extends TestCase
{
    public function test_dependencies_run_before_assets(): void
    {
        $script = PhpHostBuild::script('composer install --no-dev', 'composer run-script post-autoload-dump');

        $dependencies = strpos($script, 'composer install --no-dev');
        $assets = strpos($script, 'post-autoload-dump');

        $this->assertNotFalse($dependencies);
        $this->assertNotFalse($assets);
        $this->assertLessThan(
            $assets,
            $dependencies,
            'post-autoload-dump has nothing to dump until composer install has finished'
        );
    }

    /**
     * Which commands may fail is the manifest's to say: an `optional: true` command arrives with its own `|| true`, and an
     * unmarked one is load-bearing. Adminer's `compile.php` produces the only index.php there is.
     */
    public function test_the_manifest_decides_what_may_fail_not_this_layer(): void
    {
        $strict = PhpHostBuild::script('composer install', 'php compile.php');
        $this->assertStringNotContainsString('|| true', $strict);
        $this->assertStringNotContainsString('continuing', $strict);

        $optional = PhpHostBuild::script('composer install', 'composer run-script dump || true');
        $this->assertStringContainsString('composer run-script dump || true', $optional);
    }

    /**
     * Most shipped PHP manifests declare no build commands, so a project with Composer gets an install anyway; without it
     * the container starts with no vendor/ and 500s on its first request.
     */
    public function test_a_project_with_composer_gets_an_install_its_manifest_never_declared(): void
    {
        $script = PhpHostBuild::script('', '', true);

        $this->assertStringContainsString('composer install', $script);
        $this->assertStringContainsString('--no-scripts', $script);
        $this->assertStringContainsString('--no-plugins', $script);
    }

    /**
     * osTicket vendors its dependencies and ships no composer.json. Running
     * composer there fails a deploy for an application that never needed it.
     */
    public function test_a_project_without_composer_gets_no_install(): void
    {
        $this->assertSame('', PhpHostBuild::script('', '', false));
        $this->assertSame('', PhpHostBuild::script('   ', "\n", false));
    }

    public function test_a_manifest_that_declares_its_own_install_keeps_it(): void
    {
        $script = PhpHostBuild::script('composer install --prefer-dist', '', true);

        $this->assertStringContainsString('composer install --prefer-dist', $script);
        $this->assertStringNotContainsString(PhpHostBuild::DEFAULT_INSTALL, $script);
    }

    /**
     * Composer resolves require-dev under --no-dev and, since 2.7, refuses the whole graph over a security advisory that
     * only touches it (Islandora pins phpunit 6 and php_codesniffer 2.7). Verified with Composer 2.10.2.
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

    /**
     * A root inline alias in require-dev applies to the whole graph: hiqdev/asset-packagist aliases opis/closure
     * 3.x-dev as 3.6.x-dev, which yiisoft/composer-config-plugin (a runtime dependency) requires. Dropping it left
     * the lockless resolve unsolvable.
     */
    public function test_the_runtime_manifest_keeps_the_inline_aliases_of_require_dev(): void
    {
        $manifest = <<<'JSON'
        {
            "name": "hiqdev/asset-packagist",
            "require": { "hiqdev/hisite": "dev-master" },
            "require-dev": {
                "phpunit/phpunit": "^12.0",
                "opis/closure": "3.x-dev as 3.6.x-dev",
                "a/fork": "dev-fix#abc123 as 1.2.0",
                "b/range": "^1.0 || ^2.0"
            }
        }
        JSON;

        $runtime = json_decode((string) PhpHostBuild::runtimeManifest($manifest), true);

        $this->assertSame(
            ['opis/closure' => '3.x-dev as 3.6.x-dev', 'a/fork' => 'dev-fix#abc123 as 1.2.0'],
            $runtime['require-dev']
        );
        $this->assertSame(['hiqdev/hisite' => 'dev-master'], $runtime['require']);

        // Still no lock to mirror: the rest of require-dev was dropped.
        $this->assertFalse(PhpHostBuild::mirrorsRuntimeLock($manifest, null));

        // With a lock, require-dev travels whole as before.
        $locked = json_decode((string) PhpHostBuild::runtimeManifest($manifest, '{"packages": []}'), true);
        $this->assertCount(4, $locked['require-dev']);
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
     * The written manifest keeps the shape Composer validated: omeka's `"require": {}` must not come back as `[]`, which
     * `composer validate` rejects with "Array value found, but an object is required".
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
     * A committed lock is the resolution the project ships, so a project with one installs from it. Exporting
     * COMPOSER=.pa-runtime-composer.json hides composer.lock behind a name nothing writes, and Composer then resolves the
     * whole graph remotely, hitting GitHub's rate limit on VCS repositories (espocrm, dreamfactory). An install from a lock
     * resolves nothing, so the advisory rule the runtime manifest avoids does not apply; islandora (no lock) keeps the
     * manifest. {@see test_a_lock_gets_the_manifest_once_a_pin_needs_somewhere_to_land()} is the case where a lock needs it.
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
     * writes the platform pin wherever `COMPOSER` points, and the engine never
     * writes composer.json. Everything but allow-plugins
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

    public function test_only_the_declared_half_is_emitted(): void
    {
        $this->assertStringNotContainsString('assets', PhpHostBuild::script('composer install', ''));
        $this->assertStringNotContainsString('dependencies', PhpHostBuild::script('', 'php compile.php'));
    }

    /**
     * The pin is shared with the Composer-image pass rather than spelled
     * twice, so this is the one place it is asserted -- `.99` and all.
     */
    public function test_the_platform_pin_is_the_engine_minor_and_any_patch_of_it(): void
    {
        $this->assertSame(
            'composer config --no-plugins platform.php 8.4.99',
            PhpHostBuild::platformPin('8.4')
        );
    }

    /**
     * The value reaches here from the customer's own composer.json and ends up
     * inside a shell command. Anything not shaped like a minor contributes no
     * pin at all rather than being pasted in.
     */
    public function test_a_version_that_is_not_a_minor_contributes_no_pin(): void
    {
        foreach ([null, '', '8', '8.4.25', '$(id)', '8.4; rm -rf /'] as $notAMinor) {
            $this->assertSame('', PhpHostBuild::platformPin($notAMinor), var_export($notAMinor, true));
        }
    }

    /**
     * The engine selects the PHP minor from composer.json and builds its base image, so the project's own
     * `config.platform` (YOURLS pins `8.1.0` while requiring `^8.4`; htmly 7.2) must not decide the resolve. `--no-file`
     * matters: composer config inherits the COMPOSER manifest, so the pin lands in the runtime manifest and never in the
     * customer's composer.json.
     */
    public function test_a_project_pinning_its_own_php_still_resolves_for_the_engines_minor(): void
    {
        $script = PhpHostBuild::script('composer install --no-dev', '', true, '8.4');

        $this->assertStringContainsString('composer config --no-plugins platform.php 8.4.99', $script);
        $this->assertStringNotContainsString('--file', $script);
        $this->assertStringNotContainsString('--ignore-platform-reqs', $script);
        // The pin has to be written before the resolve reads the platform.
        $this->assertLessThan(
            strpos($script, 'composer install'),
            strpos($script, 'composer config'),
            'the platform has to be pinned before composer reads it'
        );
    }

    /**
     * osTicket vendors its dependencies and ships no composer.json, so the
     * pin has nothing to resolve against and no minor to resolve for.
     */
    public function test_no_install_means_no_pin(): void
    {
        $this->assertSame('', PhpHostBuild::script('', '', false, '8.4'));
    }

    /**
     * A project with an asset step and no Composer still gets no pin: the pin
     * belongs to the dependency step, and there is no Composer to configure.
     */
    public function test_an_asset_only_script_carries_no_pin(): void
    {
        $script = PhpHostBuild::script('', 'php compile.php', false, '8.4');

        $this->assertStringContainsString('build: assets', $script);
        $this->assertStringNotContainsString('platform.php', $script);
    }

    /**
     * An app whose declared install is empty but ships Composer gets the
     * default install -- and the pin that makes it answerable to the image
     * the engine chose.
     */
    public function test_the_default_install_is_pinned_too(): void
    {
        $script = PhpHostBuild::script('', '', true, '8.4');

        $this->assertStringContainsString(PhpHostBuild::DEFAULT_INSTALL, $script);
        $this->assertStringContainsString('composer config --no-plugins platform.php 8.4.99', $script);
        // The marker survives the extra step, so the deploy log still shows
        // where the dependency step began.
        $this->assertStringContainsString('echo "[panelalpha] build: dependencies" >&2', $script);
    }

    /**
     * A lock whose own packages reject the PHP it pins (egroupware locks under `--ignore-platform-reqs`, so
     * `platform-overrides` says 8.2 while the set needs 8.4) installs with only the `php` requirement ignored. Never the
     * blanket `--ignore-platform-reqs`: a genuinely absent extension must still fail the deploy.
     */
    public function test_a_self_contradicting_lock_installs_with_php_ignored(): void
    {
        $script = PhpHostBuild::script('composer install --no-dev', '', true, '8.2', true);

        $this->assertStringContainsString('--ignore-platform-req=php', $script);
        $this->assertStringNotContainsString('--ignore-platform-reqs', $script);
        // Still pinned, so the resolve the install is measured against is the
        // image the account was built on.
        $this->assertStringContainsString('composer config --no-plugins platform.php 8.2.99', $script);
        // And said out loud, or the only trace is Composer's own warning.
        $this->assertStringContainsString(PhpHostBuild::lockContradictionNote(), $script);
    }

    /** The escape hatch belongs to a contradicted lock, not to every deploy. */
    public function test_a_consistent_lock_is_installed_strictly(): void
    {
        $script = PhpHostBuild::script('composer install --no-dev', '', true, '8.2');

        $this->assertStringNotContainsString('--ignore-platform-req', $script);
        $this->assertStringNotContainsString(PhpHostBuild::lockContradictionNote(), $script);
    }

    /** An asset-only step installs nothing, so there is nothing to relax. */
    public function test_a_contradicted_lock_relaxes_no_asset_only_step(): void
    {
        $script = PhpHostBuild::script('', 'php compile.php', false, '8.2', true);

        $this->assertStringNotContainsString('--ignore-platform-req', $script);
        $this->assertStringContainsString('build: assets', $script);
    }

    /**
     * Null -- no composer.json, so no minor -- leaves the install exactly as
     * the manifest declared it, which is what every other runtime does.
     */
    public function test_with_no_minor_the_install_is_left_exactly_as_declared(): void
    {
        $this->assertSame(
            "echo \"[panelalpha] build: dependencies\" >&2\ncomposer install --no-dev",
            PhpHostBuild::script('composer install --no-dev', '', true)
        );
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
