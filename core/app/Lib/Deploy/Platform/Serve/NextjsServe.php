<?php

namespace App\Lib\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\PlatformManifest;
use App\Lib\Deploy\Platform\Probes\NextExportConfig;
use App\Lib\Deploy\Platform\Probes\NextExportProbe;
use App\Lib\Deploy\Platform\Probes\NextWorkspaceProbe;
use App\Lib\Deploy\Platform\ProjectContext;

/**
 * `next build` writes an export's pages to `out/` (or its `distDir`) with `output: "export"`, a standalone server with
 * `output: "standalone"`, and `.next/BUILD_ID` for `next start` otherwise, in the workspace the app sits in.
 */
final class NextjsServe extends FrameworkServe
{
    private const EXPORT_DIR = 'out';

    private const BUILD_DIR = '.next';

    private const BUILD_CACHE = 'cache';

    private const BUILD_ID = '.next/BUILD_ID';

    private const STANDALONE_DIR = '.next/standalone';

    public function predictsStatic(ProjectContext $context, array $decision): bool
    {
        return is_array((new NextExportProbe)->evaluate($context));
    }

    public function predictedStaticOutput(ProjectContext $context, array $decision): string
    {
        $workspace = self::workspaceOf($context, $decision);

        $appDir = $workspace === '' ? $context->projectDir : rtrim($context->projectDir, '/').'/'.$workspace;

        return BuildOutput::under($workspace, self::exportDirectory($appDir));
    }

    public function outputFolders(array $decision, string $appDir): array
    {
        $workspace = trim((string) ($decision['workspace_relative'] ?? ''), '/');
        $folders = [BuildOutput::under($workspace, self::BUILD_DIR) => [self::BUILD_CACHE]];
        foreach ([self::exportDirectory(rtrim($appDir.'/'.$workspace, '/')), self::EXPORT_DIR] as $export) {
            $folders[BuildOutput::under($workspace, $export)] = [];
        }

        return $folders;
    }

    protected function fromWhatWasBuilt(BuildOutput $build): ?ServePlan
    {
        $workspace = $build->workspace();
        $export = self::firstWrittenSite($build, ...self::exportCandidates($build, $workspace));
        if ($export !== null) {
            return ServePlan::staticSite(
                $build->inCheckout($export),
                "the build wrote {$export}/index.html, a static export",
                ServePlan::SITE_NEXT_EXPORT,
                self::basePath($build->appDir().'/'.$workspace)
            );
        }

        return $this->standalone($build, $workspace) ?? $this->server($build, $workspace);
    }

    /**
     * The folder detection predicted for an export, then the config's and Next.js's own.
     *
     * @return list<string>
     */
    private static function exportCandidates(BuildOutput $build, string $workspace): array
    {
        $predicted = ($build->decision['runtime'] ?? null) === PlatformManifest::RUNTIME_NGINX ? [$build->predictedOutput()] : [];

        return [
            ...$predicted,
            BuildOutput::under($workspace, self::exportDirectory($build->appDir().'/'.$workspace)),
            BuildOutput::under($workspace, self::EXPORT_DIR),
        ];
    }

    /** `server.js` is where the app sits in the traced tree: the standalone root, or its workspace path below it. */
    private function standalone(BuildOutput $build, string $workspace): ?ServePlan
    {
        $root = BuildOutput::under($workspace, self::STANDALONE_DIR);
        foreach (array_unique([$root, BuildOutput::under($root, $workspace)]) as $serverDir) {
            if ($build->wrote($serverDir.'/server.js')) {
                return ServePlan::node(
                    $build->inCheckout(BuildOutput::under($workspace, self::BUILD_DIR)),
                    self::standaloneStart($workspace, $serverDir),
                    "the build wrote {$serverDir}/server.js, a standalone Next.js server"
                );
            }
        }

        return null;
    }

    private function server(BuildOutput $build, string $workspace): ?ServePlan
    {
        $buildId = BuildOutput::under($workspace, self::BUILD_ID);

        return $build->wrote($buildId)
            ? ServePlan::node($build->inCheckout(BuildOutput::under($workspace, self::BUILD_DIR)), null, "the build wrote {$buildId}, a Next.js server build")
            : null;
    }

    /** The standalone tree serves `.next/static` and `public/` only from beside server.js, where Next.js leaves them uncopied. */
    private static function standaloneStart(string $workspace, string $serverDir): string
    {
        $static = BuildOutput::under($workspace, self::BUILD_DIR.'/static');
        $public = BuildOutput::under($workspace, 'public');

        return "mkdir -p {$serverDir}/.next && cp -R {$static} {$serverDir}/.next/"
            ." && if [ -d {$public} ]; then cp -R {$public} {$serverDir}/; fi"
            ." && exec node {$serverDir}/server.js";
    }

    /** @param  array<string, mixed>  $decision */
    private static function workspaceOf(ProjectContext $context, array $decision): string
    {
        $workspace = $decision['workspace_relative'] ?? null;
        if (! is_string($workspace)) {
            $found = (new NextWorkspaceProbe)->evaluate($context);
            $workspace = is_array($found) ? (string) ($found['workspace_relative'] ?? '') : '';
        }

        return trim($workspace, '/');
    }

    private static function exportDirectory(string $appDir): string
    {
        $config = NextExportConfig::read($appDir);

        return $config === null ? self::EXPORT_DIR : NextExportConfig::exportDirectory($config, self::EXPORT_DIR);
    }

    private static function basePath(string $appDir): ?string
    {
        $config = NextExportConfig::read($appDir);

        return $config === null ? null : NextExportConfig::basePath($config);
    }
}
