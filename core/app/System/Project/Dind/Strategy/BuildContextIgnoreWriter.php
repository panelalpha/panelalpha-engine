<?php

namespace App\System\Project\Dind\Strategy;

use App\Lib\Deploy\Platform\Dockerfile\BuildContextIgnore;
use App\Lib\Deploy\Platform\Dockerfile\DockerIgnore;
use App\Lib\Deploy\Platform\Dockerfile\GitHistoryUse;
use App\Lib\Deploy\Platform\ManifestException;
use App\Lib\Deploy\Platform\ProjectContext;
use App\System\Privileged;
use App\System\Project\Dind as DindProject;

/**
 * Writes `<Dockerfile>.dockerignore` ({@see BuildContextIgnore}) for every image built from the checkout, so the
 * engine's files and `.git` stay out of the context; after the environment for a repository Dockerfile.
 */
class BuildContextIgnoreWriter
{
    public function __construct(private DindProject $dind) {}

    /**
     * @param  string  $dockerfile  relative to $projectDir, which is the build context
     * @param  bool  $generated  the engine wrote this Dockerfile
     */
    public function write(string $projectDir, string $dockerfile, bool $generated, ?string $chown): void
    {
        $tree = $this->dind->projectTree();
        $logger = $this->dind->shell()->logger();
        $target = BuildContextIgnore::pathFor($dockerfile);
        $this->removeOrphans($projectDir, $target);

        $existing = $tree->readIn($projectDir, $target);
        if ($existing !== null && ! BuildContextIgnore::isEngineWritten($existing)) {
            $logger?->info("Using the project's own {$target} for the build context");

            return;
        }

        $projectIgnore = $tree->readIn($projectDir, DockerIgnore::FILENAME);
        $manifests = [];
        foreach (GitHistoryUse::manifestFiles() as $file) {
            $manifests[$file] = $tree->readIn($projectDir, $file);
        }
        $reason = $this->fullHistoryAsked() ? 'the app config asks for the full git history' : GitHistoryUse::reason(
            $generated ? null : $tree->readIn($projectDir, $dockerfile),
            $projectIgnore,
            $manifests,
            fn (string $file): ?string => $tree->readIn($projectDir, $file)
        );

        $excludeEnv = ! $generated && $this->emptyEnvIsUnread($projectDir, $dockerfile);

        $this->dind->system()->filesystem()->writeFileReplacingPath(
            rtrim($projectDir, '/').'/'.$target,
            BuildContextIgnore::render($projectIgnore, $dockerfile, $reason === null, $generated, $excludeEnv),
            $chown,
            '644'
        );

        $engineFiles = $excludeEnv ? "the engine's compose files and the empty .env" : "the engine's compose files";
        $logger?->info($reason === null
            ? "Build context: .git and {$engineFiles} left out ({$target})"
            : "Build context: .git kept because {$reason}, so the build cannot reuse its cache "
                ."past `COPY . .`; {$engineFiles} left out ({$target})");
    }

    /** The engine's root `<Dockerfile>.dockerignore` files whose Dockerfile is gone; a project's own stay. */
    private function removeOrphans(string $projectDir, string $target): void
    {
        $root = rtrim($projectDir, '/');
        foreach (ProjectContext::entries($root) as $entry) {
            if ($entry === $target || ! $this->isOrphan($root, $entry)) {
                continue;
            }
            $this->dind->system()->exec(Privileged::files()->removeIfExists($root.'/'.$entry));
            $this->dind->shell()->logger()?->info("Removed {$entry}: the Dockerfile it was written for is gone");
        }
    }

    private function isOrphan(string $root, string $entry): bool
    {
        $dockerfile = str_ends_with($entry, BuildContextIgnore::SUFFIX)
            ? substr($entry, 0, -strlen(BuildContextIgnore::SUFFIX))
            : '';
        if ($dockerfile === '') {
            return false;
        }

        return BuildContextIgnore::isEngineWritten($this->dind->projectTree()->readIn($root, $entry))
            && ! $this->dind->system()->filesystem()->fileExists($root.'/'.$dockerfile);
    }

    /**
     * `git: {history: full}` is fetched for the build to read it, which it cannot when `.git` stays out of the
     * context: saasyland's changelog runs `git log` from a Vite plugin no file scan reaches.
     */
    private function fullHistoryAsked(): bool
    {
        try {
            return $this->dind->appConfig($this->dind->userModel()->getGitRepo())?->fullGitHistory() ?? false;
        } catch (ManifestException) {
            return false;
        }
    }

    /**
     * {@see BuildContextIgnore::excludesEnv()} for a repository Dockerfile, once `.env` holds what the build sees.
     * The file is checked for first because readIn() reads an empty file as null, the same as a missing one.
     */
    private function emptyEnvIsUnread(string $projectDir, string $dockerfile): bool
    {
        $tree = $this->dind->projectTree();
        $envPath = rtrim($projectDir, '/').'/.env';
        $env = $this->dind->system()->filesystem()->fileExists($envPath) ? ($tree->read($envPath) ?? '') : null;

        return BuildContextIgnore::excludesEnv($env, $tree->readIn($projectDir, $dockerfile));
    }
}
