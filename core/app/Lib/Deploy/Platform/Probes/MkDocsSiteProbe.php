<?php

namespace App\Lib\Deploy\Platform\Probes;

use App\Lib\Deploy\Platform\PlatformProbe;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\DotnetRuntime;
use App\Lib\Deploy\Platform\Runtime\PythonRuntime;

/**
 * An MkDocs site with nothing else in the repository to serve: a docs-only repository, or a Python library (httpx,
 * mkdocs itself) whose mkdocs.yml is its site. A Python web app keeps its docs out of the way, a program in another
 * language (Trivy's Go) is what its docs describe, and a package.json starts nothing but `mkdocs serve` (pi-hole/docs).
 */
final class MkDocsSiteProbe implements PlatformProbe
{
    /** Root manifests of a program in another language, which the site documents. */
    private const OTHER_PROGRAMS = ['go.mod', 'cargo.toml', 'pom.xml', 'build.gradle', 'build.gradle.kts', 'composer.json', 'gemfile'];

    /** The files node.yaml starts when package.json has no start script. */
    private const NODE_ENTRIES = ['index.js', 'index.mjs', 'server.js', 'app.js', 'src/index.js'];

    public function id(): string
    {
        return 'mkdocs-site';
    }

    public function evaluate(ProjectContext $context): bool
    {
        return MkDocsConfig::fileName($context->projectDir) !== null
            && ! $this->documentsAnotherProgram($context)
            && (new DjangoProbe)->evaluate($context) === false
            && PythonRuntime::servesNothing($context->projectDir, PythonRuntime::manifestContents($context))
            && ! $this->nodeServesSomething($context);
    }

    private function documentsAnotherProgram(ProjectContext $context): bool
    {
        foreach (self::OTHER_PROGRAMS as $manifest) {
            if ($context->hasFile($manifest)) {
                return true;
            }
        }

        return DotnetRuntime::hasProject($context->projectDir);
    }

    /** What node.yaml would start, unless all it starts is MkDocs. */
    private function nodeServesSomething(ProjectContext $context): bool
    {
        if (! $context->hasFile('package.json')) {
            return false;
        }
        $start = $context->script('start');
        if ($start !== '') {
            return preg_grep('/\bmkdocs\b/', BuildScriptChain::bodies($context->scripts(), ['start' => $start])) === [];
        }
        foreach (self::NODE_ENTRIES as $entry) {
            if ($context->isFile($entry)) {
                return true;
            }
        }

        return false;
    }
}
