<?php

namespace App\System\Privileged;

/** Containers on the host's daemon that fill a repository's build cache. */
final class RootBuildCache
{
    private const AREA = 'build-cache';

    private const MEMORY = '/\A[0-9]+[bkmgBKMG]?\z/';

    private const REGISTRY = '/\A[A-Za-z0-9.-]+:[0-9]{1,5}\z/';

    private const TAG = '/\A[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}\z/';

    private const STAGE = '/\A[A-Za-z][A-Za-z0-9_.-]*\z/';

    private const BUILD_ARG_NAME = '/\A[^\s=\x00-][^\s=\x00]*\z/';

    private const DIGEST = '/\A[A-Za-z][A-Za-z0-9]*(?:[-_+.][A-Za-z][A-Za-z0-9]*)*:[0-9a-fA-F]{32,}\z/';

    /**
     * One Dockerfile of the checkout at $source, built from $context (relative, '' for the checkout) with $dockerfile
     * relative to it; each layout is an operator base the build starts `FROM`, copied by {@see copyImageToLayout()}.
     *
     * @param  array<string, string>  $args
     * @param  list<array{ref: string, tag: string, digest: string, dir: string}>  $layouts
     * @return list<string>
     */
    public function buildDockerfile(?string $network, string $memory, int $pids, string $source, string $out, string $context, string $dockerfile, ?string $target, array $args, array $layouts): array
    {
        return $this->docker(__FUNCTION__, [
            ...$this->sandboxValues($network, $memory, $pids),
            Arguments::mountPath($source),
            Arguments::mountPath($out),
            $context === '' ? '' : $this->belowCheckout('build context', $context),
            $this->belowCheckout('Dockerfile', $dockerfile),
            $this->stage((string) $target),
            ...$this->buildArgValues($args),
            ...$this->layoutValues($layouts),
        ]);
    }

    /**
     * The plan `railpack prepare` wrote to $planDir, built from the checkout at $source.
     *
     * @return list<string>
     */
    public function buildRailpack(?string $network, string $memory, int $pids, string $source, string $planDir, string $out): array
    {
        return $this->docker(__FUNCTION__, [
            ...$this->sandboxValues($network, $memory, $pids),
            Arguments::mountPath($source),
            Arguments::mountPath($planDir),
            Arguments::mountPath($out),
        ]);
    }

    /** @return list<string> */
    public function railpackPrepare(?string $network, string $memory, int $pids, string $accountImage, string $source, string $planDir): array
    {
        return $this->docker(__FUNCTION__, [
            ...$this->sandboxValues($network, $memory, $pids),
            Arguments::image($accountImage),
            Arguments::mountPath($source),
            Arguments::mountPath($planDir),
        ]);
    }

    /** @return list<string> */
    public function copyImageToLayout(string $registry, string $ref, string $dir, string $tag): array
    {
        return $this->docker(__FUNCTION__, [$this->registry($registry), Arguments::image($ref), Arguments::mountPath($dir), $this->tag($tag)]);
    }

    /**
     * Network ('' for Docker's default), memory and pids limit.
     *
     * @return list<string>
     */
    private function sandboxValues(?string $network, string $memory, int $pids): array
    {
        if (preg_match(self::MEMORY, $memory) !== 1) {
            throw InvalidArgument::of('memory limit', $memory);
        }
        if ($pids < 1) {
            throw InvalidArgument::of('pids limit', (string) $pids);
        }

        return [$network === null ? '' : Arguments::name($network), $memory, (string) $pids];
    }

    /** A path inside the checkout: relative, never climbing out, never an option. */
    private function belowCheckout(string $kind, string $path): string
    {
        if ($path === '' || str_starts_with($path, '/') || str_starts_with($path, '-')
            || preg_match('~[\x00\n\r]~', $path) === 1 || in_array('..', explode('/', $path), true)
        ) {
            throw InvalidArgument::of($kind, $path);
        }

        return $path;
    }

    /** The target stage, '' for the Dockerfile's last. */
    private function stage(string $target): string
    {
        if ($target !== '' && preg_match(self::STAGE, $target) !== 1) {
            throw InvalidArgument::of('build stage', $target);
        }

        return $target;
    }

    /**
     * @param  array<string, string>  $args
     * @return list<string>
     */
    private function buildArgValues(array $args): array
    {
        foreach ($args as $name => $value) {
            if (preg_match(self::BUILD_ARG_NAME, (string) $name) !== 1 || str_contains($value, "\0")) {
                throw InvalidArgument::of('build argument', (string) $name);
            }
        }

        return ActionValues::pairs($args);
    }

    /**
     * @param  list<array{ref: string, tag: string, digest: string, dir: string}>  $layouts
     * @return list<string>
     */
    private function layoutValues(array $layouts): array
    {
        $values = [(string) count($layouts)];
        foreach ($layouts as $layout) {
            if (preg_match(self::DIGEST, $layout['digest']) !== 1) {
                throw InvalidArgument::of('image digest', $layout['digest']);
            }
            array_push($values, Arguments::image($layout['ref']), $this->tag($layout['tag']), $layout['digest'], Arguments::mountPath($layout['dir']));
        }

        return $values;
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function docker(string $action, array $values): array
    {
        return Root::action(self::AREA, $action, $values);
    }

    private function registry(string $registry): string
    {
        if (preg_match(self::REGISTRY, $registry) !== 1 || str_starts_with($registry, '-')) {
            throw InvalidArgument::of('registry', $registry);
        }

        return $registry;
    }

    private function tag(string $tag): string
    {
        if (preg_match(self::TAG, $tag) !== 1) {
            throw InvalidArgument::of('tag', $tag);
        }

        return $tag;
    }
}
