<?php

namespace App\Lib\Deploy\Platform\Runtime;

use App\System\Privileged\BuildCommands;
use App\System\Privileged\BuildStep;
use App\System\Privileged\InvalidArgument;

/**
 * An install and a build as the engine wrote them, as the values a host build takes: the corepack line and the
 * environment it put in front of the install, the `optional` wrapper and the steps it resolved become options and
 * steps the root broker writes itself, and what is left stays the project's command as written. The broker's line for
 * each is the engine's, so nothing a build runs changes.
 */
final class HostBuildCommands
{
    private const AND = ' && ';

    private const OPTIONAL_START = '{ { ';

    private const OPTIONAL_END = '; } || true; }';

    private const ENABLE_COREPACK = ' && corepack enable && ';

    private const PNPM_PREPARE = '/\Acorepack prepare (pnpm@[0-9]+(?:\.[0-9]+){0,2}) --activate && /';

    /**
     * @param  array<string, BuildStep>  $engineSteps  the steps the engine resolved for this project, by the text it
     *                                                 writes for each ({@see GoRuntime::buildSteps()})
     */
    public static function of(string $install, string $build, array $engineSteps = []): BuildCommands
    {
        [$corepack, $ciInstallEnv, $ignoreYarnPath, $at] = self::jsInstall($install);

        return new BuildCommands(
            $corepack,
            $ciInstallEnv,
            $ignoreYarnPath,
            false,
            false,
            self::steps(substr($install, $at), $engineSteps),
            self::steps($build, $engineSteps),
        );
    }

    /**
     * What the engine put in front of the project's own install command in $install, and that command.
     *
     * @return array{string, string}
     */
    public static function jsCommand(string $install): array
    {
        $at = self::jsInstall($install)[3];

        return [substr($install, 0, $at), substr($install, $at)];
    }

    /**
     * $text as steps one after another: each `optional` wrapper and each of $engineSteps that the engine wrote between
     * two `&&` a step of its own, and the text between them the project's command.
     *
     * @param  array<string, BuildStep>  $engineSteps
     * @return list<BuildStep>
     */
    public static function steps(string $text, array $engineSteps = []): array
    {
        if (trim($text) === '') {
            return [];
        }
        try {
            [$steps, $texts] = self::split($text, $engineSteps);
        } catch (InvalidArgument) {
            return [BuildStep::command($text)];
        }

        return implode(self::AND, $texts) === $text ? $steps : [BuildStep::command($text)];
    }

    /**
     * The corepack provisioning ('', `enable` or the pnpm it prepares), whether the CI environment and Yarn's ignored
     * release lead the install, and where the install's own command starts.
     *
     * @return array{string, bool, bool, int}
     */
    private static function jsInstall(string $install): array
    {
        $at = 0;
        $ciInstallEnv = self::leads($install, $at, JsPackageManager::CI_INSTALL_ENV);
        $corepack = '';
        if (self::leads($install, $at, JsPackageManager::ENSURE_COREPACK.self::ENABLE_COREPACK)) {
            $corepack = BuildCommands::COREPACK_ENABLED;
            if (preg_match(self::PNPM_PREPARE, substr($install, $at), $prepare) === 1) {
                $corepack = $prepare[1];
                $at += strlen($prepare[0]);
            }
        }
        $ignoreYarnPath = $corepack !== '' && self::leads($install, $at, YarnPath::IGNORE_ENV.'=1 ');
        if (trim(substr($install, $at)) === '') {
            return ['', false, false, 0];
        }

        return [$corepack, $ciInstallEnv, $ignoreYarnPath, $at];
    }

    private static function leads(string $text, int &$at, string $prefix): bool
    {
        if (substr($text, $at, strlen($prefix)) !== $prefix) {
            return false;
        }
        $at += strlen($prefix);

        return true;
    }

    /**
     * @param  array<string, BuildStep>  $engineSteps
     * @return array{list<BuildStep>, list<string>}
     */
    private static function split(string $text, array $engineSteps): array
    {
        $steps = [];
        $texts = [];
        $plain = [];
        $at = 0;
        while ($at < strlen($text)) {
            $found = self::stepAt($text, $at, $engineSteps);
            if ($found === null) {
                $end = strpos($text, self::AND, $at);
                $end = $end === false ? strlen($text) : $end;
                $plain[] = substr($text, $at, $end - $at);
                $at = $end + strlen(self::AND);

                continue;
            }
            [$step, $end] = $found;
            self::flush($plain, $steps, $texts);
            $steps[] = $step;
            $texts[] = substr($text, $at, $end - $at);
            $at = $end + strlen(self::AND);
        }
        self::flush($plain, $steps, $texts);

        return [$steps, $texts];
    }

    /**
     * @param  list<string>  $plain
     * @param  list<BuildStep>  $steps
     * @param  list<string>  $texts
     */
    private static function flush(array &$plain, array &$steps, array &$texts): void
    {
        if ($plain === []) {
            return;
        }
        $run = implode(self::AND, $plain);
        $steps[] = BuildStep::command($run);
        $texts[] = $run;
        $plain = [];
    }

    /**
     * The step written at $at, ending where the text or its `&&` does, and that end.
     *
     * @param  array<string, BuildStep>  $engineSteps
     * @return ?array{BuildStep, int}
     */
    private static function stepAt(string $text, int $at, array $engineSteps): ?array
    {
        return self::optionalAt($text, $at, $engineSteps) ?? self::engineStepAt($text, $at, $engineSteps);
    }

    /**
     * @param  array<string, BuildStep>  $engineSteps
     * @return ?array{BuildStep, int}
     */
    private static function engineStepAt(string $text, int $at, array $engineSteps): ?array
    {
        foreach ($engineSteps as $written => $step) {
            $end = $at + strlen((string) $written);
            if ($written !== '' && substr($text, $at, strlen((string) $written)) === (string) $written && self::endsStep($text, $end)) {
                return [$step, $end];
            }
        }

        return null;
    }

    /**
     * `{ { <run>; } || true; }`, the step <run> allowed to fail.
     *
     * @param  array<string, BuildStep>  $engineSteps
     * @return ?array{BuildStep, int}
     */
    private static function optionalAt(string $text, int $at, array $engineSteps): ?array
    {
        if (substr($text, $at, strlen(self::OPTIONAL_START)) !== self::OPTIONAL_START) {
            return null;
        }
        $from = $at + strlen(self::OPTIONAL_START);
        for ($close = strpos($text, self::OPTIONAL_END, $from); $close !== false; $close = strpos($text, self::OPTIONAL_END, $close + 1)) {
            $end = $close + strlen(self::OPTIONAL_END);
            $run = substr($text, $from, $close - $from);
            if (self::endsStep($text, $end) && self::bracesBalance($run)) {
                return [($engineSteps[$run] ?? BuildStep::command($run))->optional(), $end];
            }
        }

        return null;
    }

    private static function endsStep(string $text, int $end): bool
    {
        return $end === strlen($text) || substr($text, $end, strlen(self::AND)) === self::AND;
    }

    /** Whether every `{` outside quotes in $run has its `}`, so a wrapper ends after the command it holds. */
    private static function bracesBalance(string $run): bool
    {
        $depth = 0;
        $quote = null;
        for ($i = 0; $i < strlen($run); $i++) {
            $char = $run[$i];
            if ($char === '\\' && $quote !== "'") {
                $i++;
            } elseif ($quote !== null) {
                $quote = $char === $quote ? null : $quote;
            } elseif ($char === "'" || $char === '"') {
                $quote = $char;
            } elseif ($char === '{' || $char === '}') {
                $depth += $char === '{' ? 1 : -1;
                if ($depth < 0) {
                    return false;
                }
            }
        }

        return $depth === 0 && $quote === null;
    }
}
