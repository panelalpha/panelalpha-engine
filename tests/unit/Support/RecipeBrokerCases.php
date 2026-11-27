<?php

namespace Tests\Support;

use App\Lib\Deploy\CacheManager\BuildToolsRecipe;
use App\Lib\Deploy\CacheManager\HostImageRecipe;
use App\Lib\Deploy\CacheManager\NodeBuildRecipe;
use App\Lib\Deploy\CacheManager\PhpBaseRecipe;
use App\Lib\Deploy\CacheManager\RuntimeBaseRecipe;

/** Broker requests and Dockerfile hashes for the cases in recipe-cases.json, which the broker renders the same way. */
final class RecipeBrokerCases
{
    public const FILE = '/dockerfiles/root-broker/tests/recipe-cases.json';

    private const PHP = 'panelalpha/php:';

    /**
     * @return list<array{name: string, broker: string, dockerfile_sha256: string}>
     */
    public static function all(): array
    {
        $cases = [];
        foreach (self::recipes() as $name => [$recipe, $tag, $pull]) {
            $cases[] = ['name' => $name, 'broker' => $recipe->buildLine($tag, $pull), 'dockerfile_sha256' => hash('sha256', $recipe->dockerfile())];
        }

        return $cases;
    }

    /** @return iterable<string, array{HostImageRecipe, string, bool}> */
    private static function recipes(): iterable
    {
        $runtime = ['build-essential', 'curl', 'git', 'libjemalloc2', 'libpq-dev', 'libyaml-dev'];

        yield 'php base 8.3' => [new PhpBaseRecipe('php:8.3-apache-bookworm', [], []), self::PHP.'8.3-apache-bookworm-pa20261007', true];
        yield 'php base 8.3, no pull' => [new PhpBaseRecipe('php:8.3-apache-bookworm', [], []), self::PHP.'8.3-apache-bookworm-pa20261007', false];
        yield 'php base 8.3 with imap' => [new PhpBaseRecipe('php:8.3-apache-bookworm', ['imap'], []), self::PHP.'8.3-apache-bookworm-pa20261007-x0c3a5a9f', true];
        yield 'php base 8.3 with ffmpeg and mediainfo' => [
            new PhpBaseRecipe('php:8.3-apache-bookworm', [], ['ffmpeg', 'mediainfo']),
            self::PHP.'8.3-apache-bookworm-pa20261007-x357d1a10',
            true,
        ];
        yield 'php base 8.4 with imap and mediainfo' => [
            new PhpBaseRecipe('php:8.4-apache-bookworm', ['imap'], ['mediainfo']),
            self::PHP.'8.4-apache-bookworm-pa20261007-x22eecd45',
            true,
        ];
        yield 'php base 8.2 with four extras' => [
            new PhpBaseRecipe('php:8.2-apache-bookworm', ['imap', 'mailparse', 'mongodb', 'zmq'], []),
            self::PHP.'8.2-apache-bookworm-pa20261007-xfd70beb7',
            true,
        ];
        yield 'ruby base 3.3' => [new RuntimeBaseRecipe('ruby', 'ruby:3.3-slim-bookworm', $runtime), 'panelalpha/ruby:3.3-slim-bookworm-paa8965b04', true];
        yield 'python base 3.12' => [
            new RuntimeBaseRecipe('python', 'python:3.12-slim', ['build-essential', 'curl', 'git', 'libpq-dev', 'pkg-config']),
            'panelalpha/python:3.12-slim-pa2a0d75ad',
            true,
        ];
        yield 'node build in gradle' => [new NodeBuildRecipe('gradle:8-jdk21', 'node:22-bookworm-slim'), 'panelalpha/build-node:gradle-8-jdk21-pac5cbf98b', true];
        yield 'node build in the php base' => [
            new NodeBuildRecipe(self::PHP.'8.3-apache-bookworm-pa20261007', 'node:22-bookworm-slim'),
            'panelalpha/build-node:panelalpha-php-8.3-apache-bookworm-pa20261007-pa5521621a',
            true,
        ];
        yield 'rust build tools' => [new BuildToolsRecipe('rust:1-bookworm', ['libprotobuf-dev', 'protobuf-compiler']), 'panelalpha/build-rust:rust-1-bookworm-pac78c6cee', true];
        yield 'bun build tools' => [new BuildToolsRecipe('oven/bun:1', ['g++', 'make', 'python3']), 'panelalpha/build-node-tools:oven-bun-1-pa792ad31c', true];
    }
}
