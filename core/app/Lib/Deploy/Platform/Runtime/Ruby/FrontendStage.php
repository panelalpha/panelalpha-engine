<?php

namespace App\Lib\Deploy\Platform\Runtime\Ruby;

use App\Lib\Deploy\Platform\Dockerfile\BuildRecipe;
use App\Lib\Deploy\Platform\Dockerfile\NodeInstallLayer;
use App\Lib\Deploy\Platform\PlatformManifest;
use App\Lib\Deploy\Platform\Runtime\JsPackageManager;
use App\Lib\Deploy\Platform\Runtime\NodeRuntime;
use App\Lib\Deploy\Template\Template;

/**
 * The Node stage compiling a Rails frontend by its package.json script, not `rails assets:precompile`, which boots
 * the app against a database the image build lacks; NODE_ENV unset at install keeps the devDependencies.
 */
final class FrontendStage
{
    private const PNPM_INSTALL = 'pnpm install';

    private const IGNORE_SCRIPTS = ' --ignore-scripts';

    /** @var array<string, mixed> */
    private readonly array $package;

    private readonly string $packageManager;

    public function __construct(private readonly RubyApp $app)
    {
        $this->package = $app->project->package() ?? [];
        $this->packageManager = JsPackageManager::detectPackageManager($app->project->files, $this->package);
    }

    public static function render(RubyApp $app): string
    {
        return (new self($app))->build();
    }

    /**
     * jsbundling-rails / cssbundling-rails: the bundles go to app/assets/builds,
     * which the asset pipeline then serves.
     */
    public static function bundlesIntoAssets(RubyApp $app): bool
    {
        $gemfile = $app->gemfile();
        foreach (['jsbundling-rails', 'cssbundling-rails'] as $gem) {
            if ($gemfile->requires($gem) || $gemfile->locks($gem)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Runs jsbundling's `build` and cssbundling's `build:css`; app/assets/builds always exists, as the app
     * stage copies it back whether or not a bundle was written.
     */
    public function build(): string
    {
        $scripts = array_values(array_filter(
            ['build', 'build:css'],
            fn (string $script): bool => $this->app->project->script($script) !== ''
        ));
        if ($scripts === []) {
            return '';
        }
        $build = implode(' && ', array_map(
            fn (string $script): string => JsPackageManager::scriptCommand($this->packageManager, $script),
            $scripts
        ));
        if (self::bundlesIntoAssets($this->app)) {
            $build .= ' && mkdir -p app/assets/builds';
        }

        return Template::named('dockerfile/ruby-assets')->render([
            'node_image' => NodeRuntime::defaultImage(),
            'install_layer' => $this->installLayer(),
            'build_command' => $build,
        ]);
    }

    /**
     * The install is rendered by the layer every Node recipe uses, not by copies
     * spelled out in this stage's template.
     *
     * pnpm reads `overrides`, `patchedDependencies` and `allowBuilds` from
     * `pnpm-workspace.yaml`, and checks them against the lockfile: an install
     * that copies only `package.json` and the lockfile sees an empty setting and
     * dies on ERR_PNPM_LOCKFILE_CONFIG_MISMATCH (exercism/website,
     * discourse/discourse). `.npmrc` matters for the same reason, and a
     * workspace needs every package manifest before pnpm can link at all.
     */
    private function installLayer(): string
    {
        $install = $this->installCommand();
        $recipe = new BuildRecipe(
            [
                'runtime' => PlatformManifest::RUNTIME_NODE,
                'package_manager' => $this->packageManager,
                'install_command' => $install,
            ],
            $this->app->project->files,
            $this->app->project->projectDir
        );

        return rtrim((new NodeInstallLayer($recipe, $install))->render(), "\n");
    }

    /**
     * pnpm runs a project's own postinstall scripts, which for a Rails app
     * often shell out to `bundle` — absent from the Node stage.
     */
    private function installCommand(): string
    {
        $install = JsPackageManager::installCommand(
            $this->packageManager,
            $this->app->project->files,
            $this->package,
            $this->app->project->projectDir
        );

        return str_contains($install, self::PNPM_INSTALL) ? $install.self::IGNORE_SCRIPTS : $install;
    }
}
