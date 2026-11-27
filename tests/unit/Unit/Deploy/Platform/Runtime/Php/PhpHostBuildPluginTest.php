<?php

namespace Tests\Unit\Deploy\Platform\Runtime\Php;

use App\Lib\Deploy\Platform\Runtime\Php\PhpHostBuild;
use PHPUnit\Framework\TestCase;

/**
 * Which Composer plugins the host install may run: the installers in
 * {@see PhpHostBuild::INSTALLER_PLUGINS}, and nothing else, whatever the
 * project says and whether or not it commits a lock.
 *
 * The rule used to be keyed on composer.lock and all-or-nothing, so a
 * lockless project was always installed `--no-plugins`:
 * composer/installers never placed anything, and symfony/runtime's
 * vendor/autoload_runtime.php appeared only if the later `run-script` step
 * happened to load it. Composer 2.2's `allow-plugins` is enforced per plugin,
 * so the engine now writes its own into the runtime manifest and lets
 * Composer refuse the rest.
 */
class PhpHostBuildPluginTest extends TestCase
{
    /** @return array<string, mixed> */
    private function allowOf(?string $runtime): array
    {
        $this->assertNotNull($runtime);
        $decoded = json_decode((string) $runtime, true);

        return $decoded['config']['allow-plugins'];
    }

    /**
     * First match wins in Composer, so the catch-all must come last, and it
     * must be an explicit false: an unmentioned plugin throws
     * PluginBlockedException under --no-interaction.
     */
    public function test_the_allowlist_names_the_installers_then_refuses_everything_else(): void
    {
        $rules = PhpHostBuild::allowPlugins();

        $this->assertSame([...PhpHostBuild::INSTALLER_PLUGINS, '*'], array_keys($rules));
        foreach (PhpHostBuild::INSTALLER_PLUGINS as $plugin) {
            $this->assertTrue($rules[$plugin]);
        }
        $this->assertFalse($rules['*']);
    }

    /** The lockless case: bolt/project's allow-plugins, abridged. */
    public function test_a_lockless_project_gets_the_engines_allow_plugins(): void
    {
        $composerJson = (string) json_encode([
            'require' => ['symfony/runtime' => '^6.4', 'symfony/flex' => '^2'],
            'config' => ['allow-plugins' => ['symfony/flex' => true, 'symfony/runtime' => true]],
        ]);

        $this->assertSame(PhpHostBuild::allowPlugins(), $this->allowOf(PhpHostBuild::runtimeManifest($composerJson)));
    }

    /**
     * The project's own allow-plugins is replaced, never merged: a blanket
     * `"*": true`, `allow-plugins: true`, or a named plugin cannot put
     * anything back.
     */
    public function test_the_projects_own_allow_plugins_cannot_widen_it(): void
    {
        foreach ([
            ['*' => true],
            ['acme/build-plugin' => true, '*' => true],
            true,
            [],
        ] as $theirs) {
            $composerJson = (string) json_encode([
                'require' => ['acme/build-plugin' => '^1'],
                'config' => ['allow-plugins' => $theirs, 'sort-packages' => true],
            ]);
            foreach ([null, '{"packages": []}'] as $lock) {
                $runtime = PhpHostBuild::runtimeManifest($composerJson, $lock);

                $this->assertSame(PhpHostBuild::allowPlugins(), $this->allowOf($runtime), (string) json_encode($theirs));
                // The rest of `config` is the project's.
                $this->assertTrue(json_decode((string) $runtime, true)['config']['sort-packages']);
            }
        }
    }

    /** A `config` that is not an object is replaced, not written into. */
    public function test_a_missing_or_malformed_config_still_gets_the_allowlist(): void
    {
        foreach (['{"require": {}}', '{"require": {}, "config": []}', '{"require": {}, "config": "x"}'] as $composerJson) {
            $this->assertSame(PhpHostBuild::allowPlugins(), $this->allowOf(PhpHostBuild::runtimeManifest($composerJson)));
        }
    }

    /**
     * contao's container runs `composer install` against the lock the host
     * wrote. A lockless project with no require-dev used to resolve from
     * composer.json, so that lock was composer.lock; under the runtime
     * manifest it is the engine's name, and is copied back.
     */
    public function test_a_lockless_build_with_nothing_dropped_still_leaves_composer_lock(): void
    {
        $this->assertTrue(PhpHostBuild::mirrorsRuntimeLock('{"require": {"psr/log": "^3"}}', null));
        $this->assertTrue(PhpHostBuild::mirrorsRuntimeLock('{"require-dev": {"a/b": "^1"}}', ''));
        // require-dev dropped: that lock was never composer.lock.
        $this->assertFalse(PhpHostBuild::mirrorsRuntimeLock('{"require": {}, "require-dev": {"a/b": "^1"}}', null));
        // The project has its own lock.
        $this->assertFalse(PhpHostBuild::mirrorsRuntimeLock('{"require": {}}', '{"packages": []}'));
        $this->assertFalse(PhpHostBuild::mirrorsRuntimeLock('not json', null));
    }

    /**
     * Allowed during the install that installs it, the merge plugin re-runs `composer update` in a Composer of its
     * own, with the project's scripts on: the broker allows it only once installed, so it is never an installer.
     */
    public function test_only_a_required_merge_plugin_asks_for_the_merge_steps(): void
    {
        $this->assertTrue(PhpHostBuild::steps('', '', true, '8.3', false, true, false, '{"require": {"php": "^8.3", "wikimedia/composer-merge-plugin": "^2.1"}}')->mergesManifests);
        foreach (['{"require": {"laravel/framework": "^12"}}', '{"require-dev": {"wikimedia/composer-merge-plugin": "^2.1"}}', 'not json', null] as $composerJson) {
            $this->assertFalse(PhpHostBuild::steps('', '', true, '8.3', false, true, false, $composerJson)->mergesManifests, (string) $composerJson);
        }
        $this->assertArrayNotHasKey(PhpHostBuild::MERGE_PLUGIN, PhpHostBuild::allowPlugins());
    }
}
