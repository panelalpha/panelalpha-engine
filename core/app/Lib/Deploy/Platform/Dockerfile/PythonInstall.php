<?php

namespace App\Lib\Deploy\Platform\Dockerfile;

/**
 * Puts python3 in the builder image: a Java build's helper scripts run it (Ranger's `maven-antrun-plugin` generates a
 * version annotation that way), and the Maven and Gradle images ship a JDK and little else.
 */
final class PythonInstall
{
    private const APK = 'apk add --no-cache python3';

    private const APT = 'apt-get update && apt-get install -y --no-install-recommends python3'
        .' && rm -rf /var/lib/apt/lists/*';

    public static function command(string $baseImage): string
    {
        return self::isAlpine($baseImage) ? self::APK : self::APT;
    }

    private static function isAlpine(string $baseImage): bool
    {
        return str_contains(strtolower($baseImage), 'alpine');
    }
}
