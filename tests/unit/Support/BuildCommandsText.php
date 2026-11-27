<?php

namespace Tests\Support;

use App\Lib\Deploy\Platform\Runtime\JsPackageManager;
use App\Lib\Deploy\Platform\Runtime\NodeRuntime;
use App\Lib\Deploy\Platform\Runtime\YarnPath;
use App\System\Privileged\BuildCommands;
use App\System\Privileged\BuildStep;

/**
 * A host build's values as the install and build text the engine wrote for them, so a stubbed builder records what a
 * test reads: a kept lockfile is marked, a broker-written step named by its kind and values.
 */
final class BuildCommandsText
{
    public static function install(BuildCommands $commands): string
    {
        $corepack = match ($commands->corepack) {
            '' => '',
            BuildCommands::COREPACK_ENABLED => JsPackageManager::ENSURE_COREPACK.' && corepack enable && ',
            default => JsPackageManager::ENSURE_COREPACK.' && corepack enable && corepack prepare '.$commands->corepack.' --activate && ',
        };

        return ($commands->ciInstallEnv ? JsPackageManager::CI_INSTALL_ENV : '').$corepack
            .($commands->ignoreYarnPath ? YarnPath::IGNORE_ENV.'=1 ' : '')
            .($commands->keepLockfiles ? '[lockfiles kept] ' : '').self::steps($commands->install);
    }

    public static function build(BuildCommands $commands): string
    {
        return ($commands->legacyOpenssl ? NodeRuntime::LEGACY_OPENSSL_ENV.' && ' : '').self::steps($commands->build);
    }

    /** @param  list<BuildStep>  $steps */
    public static function steps(array $steps): string
    {
        return implode(' && ', array_map(self::step(...), $steps));
    }

    private static function step(BuildStep $step): string
    {
        $text = $step->kind === BuildStep::COMMAND ? $step->values[0] : $step->kind.' '.implode(' ', $step->values);

        return $step->optional ? '{ { '.$text.'; } || true; }' : $text;
    }
}
