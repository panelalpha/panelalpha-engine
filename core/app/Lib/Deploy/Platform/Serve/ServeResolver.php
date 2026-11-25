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
}
