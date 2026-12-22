<?php

namespace App\Lib\Deploy\Detect;

use App\Lib\Deploy\Registry\ImageReference;

/**
 * Whether a `FROM` image is a language's or an operating system's own, which holds no application: a Dockerfile built from
 * one has only the files it puts there itself. Any other image may carry an application's files.
 */
final class PlainBaseImage
{
    /** Repositories on Docker Hub, an official one under its own name. */
    private const DOCKER_HUB = [
        'library/alpine', 'library/debian', 'library/ubuntu', 'library/fedora', 'library/centos', 'library/rockylinux',
        'library/almalinux', 'library/amazonlinux', 'library/oraclelinux', 'library/archlinux', 'library/busybox',
        'library/buildpack-deps', 'opensuse/leap', 'opensuse/tumbleweed', 'rockylinux/rockylinux',
        'library/python', 'library/pypy', 'library/node', 'library/ruby', 'library/jruby', 'library/php', 'library/composer',
        'library/golang', 'library/rust', 'library/perl', 'library/elixir', 'library/erlang', 'library/haskell',
        'library/swift', 'library/dart', 'library/julia', 'library/r-base', 'library/mono', 'library/clojure',
        'library/openjdk', 'library/eclipse-temurin', 'library/amazoncorretto', 'library/maven', 'library/gradle',
        'oven/bun', 'denoland/deno', 'continuumio/miniconda3', 'continuumio/anaconda3',
        'condaforge/miniforge3', 'condaforge/mambaforge',
    ];

    /** Registries that serve Docker Hub's official images under a path of their own. */
    private const OFFICIAL_MIRRORS = ['public.ecr.aws' => 'docker/library/', 'mirror.gcr.io' => 'library/'];

    private const DOTNET = '~^dotnet/(?:nightly/)?(?:sdk|aspnet|runtime|runtime-deps)$~';

    /** An `onbuild` tag copies the build context in by itself. */
    private const COPIES_THE_CONTEXT = '/(?:^|-)onbuild$/i';

    public static function is(string $reference): bool
    {
        $image = ImageReference::parse(self::withoutVariableTag($reference));
        if ($image === null || preg_match(self::COPIES_THE_CONTEXT, (string) $image->tag) === 1) {
            return false;
        }
        if ($image->registry === 'mcr.microsoft.com') {
            return preg_match(self::DOTNET, $image->repository) === 1;
        }

        return in_array(self::dockerHubRepository($image), self::DOCKER_HUB, true);
    }

    /** `python:${VERSION}-slim` as `python`: the tag of a plain image does not make it another one. */
    private static function withoutVariableTag(string $reference): string
    {
        return (string) preg_replace('~:[^/$]*\$[^/]*$~', '', $reference);
    }

    private static function dockerHubRepository(ImageReference $image): ?string
    {
        if ($image->isDockerHub()) {
            return $image->repository;
        }
        $prefix = self::OFFICIAL_MIRRORS[$image->registry] ?? null;

        return $prefix !== null && str_starts_with($image->repository, $prefix)
            ? 'library/'.substr($image->repository, strlen($prefix))
            : null;
    }
}
