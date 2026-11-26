<?php

namespace App\Lib\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\Probes\ReactRouterServerProbe;
use App\Lib\Deploy\Platform\ProjectContext;

/**
 * React Router's framework mode and Remix write a server to `build/server/index.js` (Remix 1 to `build/index.js`);
 * with `ssr: false` only the client, `build/client/index.html`, for a static host.
 */
final class ReactRouterServe extends FrameworkServe
{
    private const BUILD_DIR = 'build';

    private const CLIENT_DIR = 'build/client';

    private const SERVERS = ['build/server/index.js', 'build/index.js'];

    public function predictsStatic(ProjectContext $context, array $decision): bool
    {
        return ReactRouterServerProbe::buildsOnlyTheClient($context);
    }

    public function predictedStaticOutput(ProjectContext $context, array $decision): string
    {
        return self::CLIENT_DIR;
    }

    public function outputFolders(array $decision, string $appDir): array
    {
        return [self::BUILD_DIR => []];
    }

    protected function fromWhatWasBuilt(BuildOutput $build): ?ServePlan
    {
        foreach (self::SERVERS as $server) {
            if ($build->wrote($server)) {
                return ServePlan::node($build->inCheckout(self::BUILD_DIR), null, "the build wrote {$server}, a Node server");
            }
        }

        return $build->wrote(self::CLIENT_DIR.'/index.html')
            ? ServePlan::staticSite($build->inCheckout(self::CLIENT_DIR), 'the build wrote '.self::CLIENT_DIR.'/index.html and no server')
            : null;
    }
}
