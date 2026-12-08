<?php

namespace Tests\Integration\Deploy\Platform\Probes;

use App\Lib\Deploy\DetectProjectStrategy;
use App\Lib\Deploy\Platform\Probes\ViteWithoutViteProbe;

/**
 * HazAT/ultimate keeps a root vite.config.ts and takes Vite from `vite-plus` (`defineConfig` imported from it),
 * so `vite` is in neither dependencies nor devDependencies and the root has no `build` script. The platform's
 * default `npx vite build` then has nothing to run and the deploy dies on `sh: 1: vite: not found`.
 */
class ViteWithoutViteProbeTest extends ProbeTestCase
{
    private function evaluate(): bool
    {
        return (new ViteWithoutViteProbe())->evaluate($this->context());
    }

    public function test_a_config_without_the_package_is_not_vite(): void
    {
        $this->writeJson('package.json', [
            'name' => 'ultimate',
            'dependencies' => ['vite-plus' => '1.4.0', 'solid-js' => '2.0.3'],
            'scripts' => ['start' => 'node bin/ultimate.ts'],
        ]);
        $this->write('vite.config.ts', "import { defineConfig } from 'vite-plus'\nexport default defineConfig({ root: 'web' })\n");
        $this->write('pnpm-lock.yaml', "lockfileVersion: '9.0'\n");
        $this->write('pnpm-workspace.yaml', "allowBuilds:\n  esbuild: true\n");

        $this->assertTrue($this->evaluate());
        $this->assertSame('node', DetectProjectStrategy::detect($this->dir)['strategy']);
    }

    public function test_a_declared_vite_keeps_the_claim(): void
    {
        $this->writeJson('package.json', ['devDependencies' => ['vite' => '^8.0.0']]);
        $this->write('vite.config.ts', 'export default {}');
        $this->write('index.html', '<!doctype html>');

        $this->assertFalse($this->evaluate());
        $this->assertSame('vite', DetectProjectStrategy::detect($this->dir)['strategy']);
    }

    /** The project's own script decides what runs, whether it calls vite or something else. */
    public function test_a_build_script_keeps_the_claim(): void
    {
        $this->writeJson('package.json', ['scripts' => ['build' => 'vp build']]);
        $this->write('vite.config.ts', 'export default {}');

        $this->assertFalse($this->evaluate());

        $this->writeJson('package.json', ['scripts' => ['build-only' => 'node scripts/build.mjs']]);

        $this->assertFalse($this->evaluate());
    }
}
