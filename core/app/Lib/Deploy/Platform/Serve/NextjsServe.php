<?php

namespace App\Lib\Deploy\Platform\Serve;

use App\Lib\Deploy\Compose\AppRoot;
use App\Lib\Deploy\Platform\PlatformManifest;
use App\Lib\Deploy\Platform\Probes\NextExportConfig;
use App\Lib\Deploy\Platform\Probes\NextExportProbe;
use App\Lib\Deploy\Platform\Probes\NextWorkspaceProbe;
use App\Lib\Deploy\Platform\ProjectContext;

/**
 * `next build` writes an export's pages to `out/` (or its `distDir`) with `output: "export"`, a standalone server with
 * `output: "standalone"`, and `.next/BUILD_ID` for `next start` otherwise, in the workspace the app sits in, and records
 * which in `.next/required-server-files.json` (`config.output`, `appDir`, `relativeAppDir`) and an export's folder in
 * `.next/export-detail.json` (`outDirectory`), as Next.js 16.4 writes them.
 */
final class NextjsServe extends FrameworkServe
{
    private const EXPORT_DIR = 'out';

    private const BUILD_DIR = '.next';

    private const BUILD_CACHE = 'cache';

    private const BUILD_ID = '.next/BUILD_ID';

    private const STANDALONE_DIR = '.next/standalone';

    /** `next build` records its config, the app's folder and that folder below the tracing root here, whatever it built. */
    private const SERVER_RECORD = '.next/required-server-files.json';

    /** …and an export's absolute folder here. */
    private const EXPORT_RECORD = '.next/export-detail.json';

    private const OUTPUT_EXPORT = 'export';

    private const OUTPUT_STANDALONE = 'standalone';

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

    /** `output: "standalone"` is started from the standalone server the build will write, where Next.js writes it. */
    protected function configuredServing(array $decision, string $appDir): ?ServePlan
    {
        $workspace = trim((string) ($decision['workspace_relative'] ?? ''), '/');
        $config = NextExportConfig::read(rtrim($appDir.'/'.$workspace, '/'));
        if ($config === null || ! NextExportConfig::buildsDefaultStandalone($config)) {
            return null;
        }

        return ServePlan::node(
            BuildOutput::checkoutPath(AppRoot::relative($decision), BuildOutput::under($workspace, self::BUILD_DIR)),
            self::standaloneStart($workspace, self::standaloneServerDir($workspace, $workspace)),
            ServePlan::PREDICTED
        );
    }

    protected function predictedSite(string $appDir): string
    {
        return ServePlan::SITE_NEXT_EXPORT;
    }

    /** The build's own records first, `required-server-files.json` and `export-detail.json`; then the files it wrote. */
    protected function fromWhatWasBuilt(BuildOutput $build): ?ServePlan
    {
        $workspace = $build->workspace();

        return $this->recorded($build, $workspace)
            ?? $this->exported($build, $workspace)
            ?? $this->standalone($build, $workspace)
            ?? $this->server($build, $workspace);
    }

    /**
     * What `next build` recorded: the export's folder, a standalone server below the tracing root at its `relativeAppDir`,
     * or a server for `next start`. Null when it recorded nothing, or something its files do not bear out.
     */
    private function recorded(BuildOutput $build, string $workspace): ?ServePlan
    {
        $files = $build->record(BuildOutput::under($workspace, self::SERVER_RECORD));
        if ($files === null) {
            return null;
        }
        $config = is_array($files['config'] ?? null) ? $files['config'] : [];
        $output = $config['output'] ?? null;
        if ($output === self::OUTPUT_EXPORT) {
            return $this->recordedExport($build, $workspace, $files);
        }
        if ($output === self::OUTPUT_STANDALONE) {
            return $this->recordedStandalone($build, $workspace, $files);
        }

        return $output === null ? $this->server($build, $workspace, 'the build recorded a server for next start in '.self::SERVER_RECORD) : null;
    }

    /** @param  array<string, mixed>  $files  required-server-files.json, whose `appDir` the export's absolute folder is below */
    private function recordedExport(BuildOutput $build, string $workspace, array $files): ?ServePlan
    {
        $detail = $build->record(BuildOutput::under($workspace, self::EXPORT_RECORD));
        $appDir = is_string($files['appDir'] ?? null) ? $files['appDir'] : null;
        $out = ($detail['success'] ?? null) === true && $appDir !== null
            ? BuildOutput::recordedFolder($detail['outDirectory'] ?? null, $appDir)
            : null;
        if ($out === null || $out === '') {
            return null;
        }
        $export = BuildOutput::under($workspace, $out);

        return $build->wrote($export.'/index.html')
            ? $this->exportPlan($build, $workspace, $export, 'the build recorded its export to '.$export.'/ in '.self::EXPORT_RECORD)
            : null;
    }

    /** @param  array<string, mixed>  $files */
    private function recordedStandalone(BuildOutput $build, string $workspace, array $files): ?ServePlan
    {
        $relative = BuildOutput::recordedFolder($files['relativeAppDir'] ?? null);
        if ($relative === null) {
            return null;
        }
        $serverDir = self::standaloneServerDir($workspace, $relative);

        return $build->wrote($serverDir.'/server.js')
            ? $this->standalonePlan($build, $workspace, $serverDir, 'the build recorded a standalone server, '.$serverDir.'/server.js, in '.self::SERVER_RECORD)
            : null;
    }

    private function exported(BuildOutput $build, string $workspace): ?ServePlan
    {
        $export = self::firstWrittenSite($build, ...self::exportCandidates($build, $workspace));

        return $export === null ? null : $this->exportPlan($build, $workspace, $export, "the build wrote {$export}/index.html, a static export");
    }

    private function exportPlan(BuildOutput $build, string $workspace, string $export, string $reason): ServePlan
    {
        return ServePlan::staticSite(
            $build->inCheckout($export),
            $reason,
            ServePlan::SITE_NEXT_EXPORT,
            self::basePath($build->appDir().'/'.$workspace)
        );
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
                return $this->standalonePlan($build, $workspace, $serverDir, "the build wrote {$serverDir}/server.js, a standalone Next.js server");
            }
        }

        return null;
    }

    private function standalonePlan(BuildOutput $build, string $workspace, string $serverDir, string $reason): ServePlan
    {
        return ServePlan::node(
            $build->inCheckout(BuildOutput::under($workspace, self::BUILD_DIR)),
            self::standaloneStart($workspace, $serverDir),
            $reason
        );
    }

    private function server(BuildOutput $build, string $workspace, ?string $reason = null): ?ServePlan
    {
        $buildId = BuildOutput::under($workspace, self::BUILD_ID);

        return $build->wrote($buildId)
            ? ServePlan::node($build->inCheckout(BuildOutput::under($workspace, self::BUILD_DIR)), null, $reason ?? "the build wrote {$buildId}, a Next.js server build")
            : null;
    }

    /** Where server.js sits in the standalone tree of the app in $workspace: at $relative, the app's folder below the tracing root. */
    private static function standaloneServerDir(string $workspace, string $relative): string
    {
        $root = BuildOutput::under($workspace, self::STANDALONE_DIR);

        return $relative === '' ? $root : BuildOutput::under($root, $relative);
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
