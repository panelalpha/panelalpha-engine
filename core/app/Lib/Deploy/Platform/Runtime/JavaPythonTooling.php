<?php

namespace App\Lib\Deploy\Platform\Runtime;

use App\Lib\Deploy\AccountHomeRead;

/**
 * Whether a Java build runs python3 (Ranger's `generate-version-annotation` antrun step), which neither the Maven nor
 * the Gradle image carries; every other Java build is left alone.
 */
final class JavaPythonTooling
{
    /**
     * maven-antrun's `<exec executable="python3">` and exec-maven-plugin's `<executable>python3</executable>`. `python`
     * is the same interpreter on a build server, so a build asking for it by that name is answered too.
     */
    private const MAVEN_PYTHON = '/<executable>\s*python3?\s*<\/executable>|\bexecutable\s*=\s*["\']python3?["\']/i';

    /** A Gradle script running the interpreter: `commandLine 'python3'`, `exec { executable 'python3' }`. */
    private const GRADLE_PYTHON = '/\bcommandLine\s*\(?\s*["\']python3?["\']|["\']python3?["\']/';

    /** Build scripts are small; anything bigger is not one. */
    private const MAX_BYTES = 1048576;

    /** Whether any build script the project keeps names the interpreter. */
    public static function needed(string $projectDir): bool
    {
        $root = rtrim($projectDir, '/');
        if ($root === '' || ! is_dir($root)) {
            return false;
        }

        foreach (self::buildScripts($root) as $path => $pattern) {
            if (! is_file($path) || (int) @filesize($path) > self::MAX_BYTES) {
                continue;
            }
            $contents = AccountHomeRead::contents($path);
            if (is_string($contents) && preg_match($pattern, $contents) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The same scripts {@see JavaNodeTooling} reads for a JS tool: Gradle scripts at the root, in gradle/ and
     * buildSrc/, and in modules two levels down; poms at the same depths.
     *
     * @return array<string, string> path => pattern to match it with
     */
    private static function buildScripts(string $root): array
    {
        $scripts = [];
        foreach (['/', '/gradle/', '/buildSrc/', '/*/', '/*/*/'] as $dir) {
            foreach (['*.gradle', '*.gradle.kts'] as $name) {
                foreach (glob($root.$dir.$name) ?: [] as $path) {
                    $scripts[$path] = self::GRADLE_PYTHON;
                }
            }
        }
        foreach (['/', '/*/', '/*/*/'] as $dir) {
            foreach (glob($root.$dir.'pom.xml') ?: [] as $path) {
                $scripts[$path] = self::MAVEN_PYTHON;
            }
        }

        return $scripts;
    }
}
