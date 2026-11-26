<?php

namespace App\Lib\Deploy\Platform\Serve;

/**
 * Decides, after a host build, how what it wrote is served. A recipe names its framework's with `serve_from`
 * ({@see ServeResolvers}); one that names none is served by {@see GenericServe}.
 */
interface ServeResolver
{
    /** @throws \Exception when the build left nothing this resolver can serve */
    public function resolve(BuildOutput $build): ServePlan;

    /**
     * The plan for a build of $decision that writes what detection expects, made before it runs, as the deploy plan states
     * it: what {@see resolve()} returns when the prediction holds.
     *
     * @param  array<string, mixed>  $decision
     */
    public function predict(array $decision, string $appDir): ServePlan;

    /**
     * The folders, relative to the application's directory $appDir, that this resolver reads the build's output from and
     * that are removed before it builds, each with the entries inside it that are kept: a build cache.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, list<string>>
     */
    public function outputFolders(array $decision, string $appDir): array;
}
