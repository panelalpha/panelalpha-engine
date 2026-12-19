<?php

namespace App\Lib\Deploy\Platform\Dockerfile;

/**
 * Points apt at archive.debian.org in an image built on a Debian release past its end of life. Its mirror then
 * still lists packages whose files are pruned (bullseye's security pool answers 404) or no longer serves the
 * release at all (buster has no Release file), so the image's own sources make every `apt-get install` fail.
 */
final class ArchivedDebianSources
{
    /**
     * Codename => its security suite on the archive; Debian 11 renamed `<codename>/updates` to `-security`.
     *
     * @var array<string, string>
     */
    private const RELEASES = [
        'bullseye' => 'bullseye-security',
        'buster' => 'buster/updates',
    ];

    private const ARCHIVE = 'http://archive.debian.org';

    /** The archived Debian release $image is tagged with (`ruby:2.7.8-slim-bullseye` → bullseye), or null. */
    public static function releaseOf(string $image): ?string
    {
        $tag = substr(strrchr(trim($image), ':') ?: '', 1);
        if (preg_match('/(?:^|-)('.implode('|', array_keys(self::RELEASES)).')$/', $tag, $m) !== 1) {
            return null;
        }

        return $m[1];
    }

    /** The `RUN` line that rewrites apt's sources before the first `apt-get update`; empty for a supported release. */
    public static function runLine(string $image): string
    {
        $release = self::releaseOf($image);
        if ($release === null) {
            return '';
        }

        return sprintf(
            "RUN printf '%%s\\n' 'deb %s/debian %s main' 'deb %s/debian-security %s main' > /etc/apt/sources.list \\\n"
                .' && rm -f /etc/apt/sources.list.d/*.list /etc/apt/sources.list.d/*.sources',
            self::ARCHIVE,
            $release,
            self::ARCHIVE,
            self::RELEASES[$release]
        );
    }
}
