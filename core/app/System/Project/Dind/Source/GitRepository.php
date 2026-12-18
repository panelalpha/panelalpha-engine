<?php

namespace App\System\Project\Dind\Source;

use App\Exceptions\DeployCancelledException;
use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use App\Lib\Deploy\DeployLog\DeployStartLine;
use App\Lib\Deploy\Platform\ManifestException;
use App\Lib\Deploy\Source\GitRepoInput;
use App\Lib\Deploy\Source\GitUrl;
use App\Lib\Deploy\Source\RepositoryAddress;
use App\Models\User as ModelsUser;
use App\System as EngineSystem;
use App\System\Privileged;
use App\System\Project\Dind\AppHealth;
use App\System\Project\Dind as DindProject;
use App\System\Project\Dind\ShellOperations;
use App\System\Project\Git\Exception as GitException;
use App\System\Project\Git\Path as GitPath;
use App\System\Project\Git\WorkTree;

/**
 * The deploy ingest's view of ~/project: {@see WorkTree} plus the one-shot clone of the account's configured
 * remote, with every command run through the DinD shell.
 */
class GitRepository extends WorkTree
{
    /** How long a submodule's host gets to accept a connection before the deploy goes on without it. */
    private const SUBMODULE_CONNECT_SECONDS = 10;

    private ?ProjectTree $tree = null;

    private ?ShellOperations $shell = null;

    /** @var ?list<string> the submodules with files in the checkout a re-clone replaces */
    private ?array $replacedCheckout = null;

    public function __construct(
        private DindProject $project,
        ?string $relativePath = null,
    ) {
        $home = rtrim($project->homeDirPath(), '/');
        $trimmed = trim((string) $relativePath);

        if ($trimmed === '') {
            $this->absolutePath = $home.'/project';
        } else {
            $this->absolutePath = $this->resolveRelative($home, $trimmed);
        }

        $this->pathKey = GitPath::key($this->absolutePath, $home);
    }

    public static function forProjectDir(DindProject $project, string $projectDir): self
    {
        $home = rtrim($project->homeDirPath(), '/');
        $relative = str_starts_with($projectDir, $home.'/')
            ? substr($projectDir, strlen($home) + 1)
            : 'project';

        return new self($project, $relative);
    }

    /**
     * Clone the account's configured remote into ~/project (no deploy preparation). With $beforeReplacing it lands in
     * staging, and ~/project is emptied (after $beforeReplacing) only once it worked: a failed clone leaves the app.
     */
    public function cloneConfiguredRepository(?callable $beforeReplacing = null): void
    {
        $user = $this->project->userModel();
        $gitRepo = $user->getGitRepoOrFail();
        if (GitRepoInput::hasControlCharacters($gitRepo)) {
            // Stored before the API refused it; every git argument would otherwise fail in escapeshellarg().
            throw new \RuntimeException('The repository URL saved on this project contains a control character (such as a NUL '
                .'byte), so it cannot be cloned. Set the repository URL again and rebuild.');
        }
        $gitProjectDir = $this->tree()->appDirPath();
        $logger = $this->project->shell()->logger();

        if ($beforeReplacing === null) {
            $this->emptyDirectoryFor($gitProjectDir);
        }

        $gitToken = $user->getGitToken();
        $branch = $user->getGitBranch();
        $logger?->info($this->cloningMessage($gitRepo, $branch));

        $this->cloneAndAdopt($gitRepo, $branch, $gitToken, $gitProjectDir, $beforeReplacing);
        $logger?->ok($this->clonedMessage($branch));
        if ($this->wantsFullHistory($gitRepo)) {
            $logger?->info('Fetching the full history and tags (the recipe sets git: {history: full})');
            $this->rethrowingGitFailure(fn () => $this->fetchFullHistory($gitToken));
        }
        $this->fetchSubmodules($gitRepo, $gitToken);
    }

    private function cloningMessage(string $gitRepo, ?string $branch): string
    {
        $safeRepo = GitUrl::sanitize($gitRepo);

        return $branch !== null
            ? "Cloning repository {$safeRepo} (branch: {$branch})"
            : "Cloning repository {$safeRepo}";
    }

    /**
     * Names the branch and the commit the clone landed on: a create or a rebuild logs its
     * start before either is known, and the deploy history reads both from here.
     */
    private function clonedMessage(?string $branch): string
    {
        return DeployStartLine::cloned(
            $branch ?? $this->readHeadBranch(),
            $this->quietly(fn (): ?string => $this->readHeadCommit()),
        );
    }

    private function cloneAndAdopt(
        string $gitRepo,
        ?string $branch,
        ?string $gitToken,
        string $gitProjectDir,
        ?callable $beforeReplacing,
    ): void {
        $this->rethrowingGitFailure(function () use ($gitRepo, $branch, $gitToken, $gitProjectDir, $beforeReplacing): void {
            if ($beforeReplacing === null) {
                $this->clone($gitRepo, $branch, $gitToken);
            } else {
                $this->cloneThenReplace($gitRepo, $branch, $gitToken, $gitProjectDir, $beforeReplacing);
            }
            $this->adoptCheckout($gitRepo, $branch, $gitToken);
        });
    }

    /**
     * Runs $operation with a git failure turned into a RuntimeException carrying its message.
     */
    private function rethrowingGitFailure(callable $operation): void
    {
        try {
            $operation();
        } catch (GitException $e) {
            throw new \RuntimeException($e->getMessage(), 0, $e);
        }
    }

    private function cloneThenReplace(
        string $gitRepo,
        ?string $branch,
        ?string $gitToken,
        string $gitProjectDir,
        callable $beforeReplacing,
    ): void {
        $this->tree()->removeAbandonedStaging();
        $stagingDir = $this->tree()->stagingDirPath();
        $this->emptyDirectoryFor($stagingDir, clear: false);

        try {
            $this->clone($gitRepo, $branch, $gitToken, $stagingDir);
        } catch (\Throwable $e) {
            $this->tree()->removeStaging($stagingDir);
            throw $e;
        }

        $this->replacedCheckout = $this->checkedOutSubmodulesOfHead();
        $beforeReplacing();
        $this->emptyDirectoryFor($gitProjectDir);
        $this->tree()->moveStagingInto($stagingDir, $gitProjectDir);
    }

    private function emptyDirectoryFor(string $dir, bool $clear = true): void
    {
        $system = $this->project->system();
        $chown = $this->project->userModel()->getChownString();

        $system->exec(Privileged::files()->makeDirectories($dir));
        if ($chown) {
            $system->exec(Privileged::files()->changeOwner($chown, $dir));
        }
        if ($clear) {
            $this->tree()->clearContents($dir);
        }
    }

    /**
     * Read after the clone, so a repository's own `.panelalpha/` can ask too. A malformed
     * app config reads as no, and is reported by the preparation that follows.
     */
    private function wantsFullHistory(string $gitRepo): bool
    {
        try {
            return $this->project->appConfig($gitRepo)?->fullGitHistory() ?? false;
        } catch (ManifestException) {
            return false;
        }
    }

    /**
     * The submodules the checkout records or the app config names. One not fetched is left out with a warning naming it,
     * unless a rebuild's re-clone would drop the checkout of it the running app has. One whose host the engine refuses,
     * or that does not answer at all, is not handed to git: git waits minutes on an address that never answers.
     */
    public function fetchSubmodules(string $gitRepo, ?string $gitToken): void
    {
        if (! is_file($this->absolutePath.'/.gitmodules')) {
            $this->rememberMissingSubmodules(null);

            return;
        }
        $logger = $this->project->shell()->logger();
        $paths = $this->wantedSubmodules($gitRepo);
        if ($paths !== null && $paths !== []) {
            $logger?->info('Fetching only the submodules the app config names: '.implode(', ', $paths));
        }

        $skipped = $paths === [] ? [] : $this->unfetchableSubmodules($paths);
        foreach ($skipped as $path => $reason) {
            $logger?->info("Not fetching submodule {$path}: {$reason}");
        }
        $failure = $skipped === [] ? null : new \RuntimeException((string) reset($skipped));
        $fetching = $skipped === [] ? $paths : array_values(array_diff($this->declaredSubmodules('HEAD', $paths) ?? [], array_keys($skipped)));

        try {
            if (! $this->initSubmodules($gitToken, $fetching) && $failure === null) {
                $this->rememberMissingSubmodules(null);

                return;
            }
        } catch (DeployCancelledException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $failure = $this->fetchEachSubmodule($gitToken, $fetching, $e) ?? $failure;
        }

        if ($failure === null) {
            $this->rememberMissingSubmodules(null);
            $logger?->ok('Submodules fetched');

            return;
        }
        $this->submodulesNotFetched($failure, $paths);
    }

    /**
     * Git gives up on the remaining submodules once one fails twice, leaving those it cloned unchecked-out, so each
     * is fetched and checked out on its own.
     *
     * @param  ?list<string>  $paths
     * @return ?\Throwable the first failure left, null when each came down on its own
     */
    private function fetchEachSubmodule(?string $gitToken, ?array $paths, \Throwable $failure): ?\Throwable
    {
        $declared = $this->declaredSubmodules('HEAD', $paths);
        if ($declared === null || $declared === []) {
            return $failure;
        }
        $failures = array_filter(array_map(fn (string $path): ?\Throwable => $this->fetchOneSubmodule($gitToken, $path), $declared));

        return $failures === [] ? null : reset($failures);
    }

    private function fetchOneSubmodule(?string $gitToken, string $path): ?\Throwable
    {
        try {
            $this->initSubmodules($gitToken, [$path], checkout: true);

            return null;
        } catch (\Throwable $e) {
            if ($e instanceof DeployCancelledException) {
                throw $e;
            }

            return $e;
        }
    }

    /**
     * The submodules of $paths (null: every one) whose URL host is refused or does not answer, with the reason; a
     * relative URL is on the remote's own host, which the clone just reached, and git fetches nested ones itself.
     *
     * @param  ?list<string>  $paths
     * @return array<string, string> path => reason
     */
    private function unfetchableSubmodules(?array $paths): array
    {
        $refused = [];
        $probed = [];
        foreach ($this->submoduleUrls() as $path => $url) {
            if (($paths !== null && ! in_array($path, $paths, true)) || str_starts_with($url, './') || str_starts_with($url, '../')) {
                continue;
            }
            $problem = RepositoryAddress::problem($url);
            if ($problem !== null) {
                $refused[$path] = (string) $problem['message'];
            } elseif (in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                $probed[$path] = $url;
            }
        }
        $probedPaths = array_keys($probed);
        foreach ($this->unansweredUrls(array_values($probed)) as $index) {
            $path = $probedPaths[$index];
            $refused[$path] = GitUrl::hostOf($probed[$path]).' did not answer within '.self::SUBMODULE_CONNECT_SECONDS.' seconds';
        }

        return $refused;
    }

    /**
     * Each submodule's URL as `.gitmodules` in the checkout writes it, by path; none when git cannot read it.
     *
     * @return array<string, string>
     */
    private function submoduleUrls(): array
    {
        try {
            $out = $this->quietly(fn (): string => $this->git($this->commands()->submoduleUrls()));
        } catch (GitException) {
            return [];
        }
        $byName = [];
        foreach (explode("\0", $out) as $entry) {
            if (preg_match('/^submodule\.(.+)\.(path|url)\n(.*)$/s', $entry, $m) === 1) {
                $byName[$m[1]][$m[2]] = trim($m[3]);
            }
        }
        $urls = [];
        foreach ($byName as $entry) {
            if (($entry['path'] ?? '') !== '' && ($entry['url'] ?? '') !== '') {
                $urls[$entry['path']] = $entry['url'];
            }
        }

        return $urls;
    }

    /**
     * Which of $urls (http or https) cannot be connected to from the project's container, the network git fetches over,
     * all asked at once; an answer of any kind, an error page included, is a host that answers.
     *
     * @param  list<string>  $urls
     * @return list<int> indexes into $urls
     */
    protected function unansweredUrls(array $urls): array
    {
        if ($urls === []) {
            return [];
        }
        $script = 'i=0; for u in "$@"; do (t=$(curl -s -o /dev/null --connect-timeout '.self::SUBMODULE_CONNECT_SECONDS
            .' --max-time '.(2 * self::SUBMODULE_CONNECT_SECONDS).' -w "%{time_connect}" "${u%/}/info/refs?service=git-upload-pack");'
            .' echo "$i $? $t") & i=$((i+1)); done; wait';
        try {
            $out = $this->shell()->execAsUserQuiet(['sh', '-c', $script, 'sh', ...$urls], [], 4 * self::SUBMODULE_CONNECT_SECONDS);
        } catch (DeployCancelledException $e) {
            throw $e;
        } catch (\Throwable) {
            return [];
        }
        $unanswered = [];
        foreach (explode("\n", trim($out)) as $line) {
            $index = self::indexNeverConnected($line);
            if ($index !== null && isset($urls[$index])) {
                $unanswered[] = $index;
            }
        }

        return $unanswered;
    }

    /** curl's 28 is a timeout, and no connect time means it never got as far as a connection. */
    private static function indexNeverConnected(string $line): ?int
    {
        if (preg_match('/^(\d+) 28 ([0-9.,]+)$/', trim($line), $m) === 1 && (float) strtr($m[2], ',', '.') === 0.0) {
            return (int) $m[1];
        }

        return null;
    }

    /**
     * Kept on the project so submodules the deploy went on without reach its warnings ({@see AppHealth::servingWarnings()}).
     * Only a deploy, which has a log, decides it.
     */
    private function rememberMissingSubmodules(?string $warning): void
    {
        $user = $this->user();
        if ($this->project->shell()->logger() === null || ($user->getDetails()[AppHealth::DETAIL_SUBMODULES_MISSING] ?? null) === $warning) {
            return;
        }
        $user->setDetails([AppHealth::DETAIL_SUBMODULES_MISSING => $warning]);
        if ($user->exists) {
            $user->save();
        }
    }

    /**
     * @param  ?list<string>  $paths
     *
     * @throws \RuntimeException when a rebuild would drop a submodule checkout the running app has
     */
    private function submodulesNotFetched(\Throwable $e, ?array $paths): void
    {
        $failure = DeployFailureExplainer::SUBMODULE_FAILURE.': '.self::gitReason(GitUrl::sanitize($e->getMessage()));
        $missing = $this->submodulesWithoutCheckout($paths);
        $lost = $this->droppedByReclone($missing);
        if ($lost !== []) {
            throw new \RuntimeException($failure.self::lostByReclone($lost), 0, $e);
        }
        $this->rememberMissingSubmodules($failure.'. '.self::deployedWithout($missing));
        $this->project->shell()->logger()?->warn($failure.'. '.self::goesOnWithout($missing));
    }

    /**
     * The submodules the running app has checked out that this re-clone came without.
     *
     * @param  ?list<string>  $missing
     * @return list<string>
     */
    private function droppedByReclone(?array $missing): array
    {
        if ($this->replacedCheckout === null || $missing === null || ! $this->user()->deploysAsUpgrade()) {
            return [];
        }

        return array_values(array_intersect($missing, $this->replacedCheckout));
    }

    /** The line git explained the failure in (its own output is already in the deploy log): `fatal:` first, then `error:`. */
    private static function gitReason(string $output): string
    {
        foreach (['fatal', 'error'] as $prefix) {
            if (preg_match('/^\s*'.$prefix.': ([^\n]+)/m', $output, $m) === 1) {
                return rtrim(trim($m[1]), '.');
            }
        }

        return rtrim(trim(strtok($output, "\n") ?: $output), '.');
    }

    /** @param list<string> $lost */
    private static function lostByReclone(array $lost): string
    {
        return '. A rebuild clones the repository afresh, so the checkout of '.implode(', ', $lost)
            .' the running app has cannot be kept';
    }

    /** @param ?list<string> $missing */
    private static function deployedWithout(?array $missing): string
    {
        return match (true) {
            $missing === null => 'The site may be missing the submodules that did not come down.',
            $missing === [] => 'The site runs with the submodule checkout it had before.',
            default => 'The site runs without '.implode(', ', $missing).'.',
        };
    }

    /** @param ?list<string> $missing */
    private static function goesOnWithout(?array $missing): string
    {
        return match (true) {
            $missing === null => 'The deploy goes on without the submodules that did not come down.',
            $missing === [] => 'The deploy goes on with the submodule checkout it has.',
            default => 'The deploy goes on without '.implode(', ', $missing).'.',
        };
    }

    /**
     * The submodules HEAD declares that have no files, or null when git could not tell.
     *
     * @param  ?list<string>  $paths
     * @return ?list<string>
     */
    private function submodulesWithoutCheckout(?array $paths): ?array
    {
        $declared = $this->declaredSubmodules('HEAD', $paths);
        if ($declared === null) {
            return null;
        }
        $checkedOut = $this->checkedOutSubmodules($declared);

        return $checkedOut === null ? null : array_values(array_diff($declared, $checkedOut));
    }

    /** @return list<string> */
    private function checkedOutSubmodulesOfHead(): array
    {
        $declared = $this->declaredSubmodules('HEAD', null) ?? [];

        return $this->checkedOutSubmodules($declared) ?? $declared;
    }

    /**
     * The submodule paths `.gitmodules` declares at $rev, of $paths when the app config names them;
     * null when git could not read them.
     *
     * @param  ?list<string>  $paths
     * @return ?list<string>
     */
    private function declaredSubmodules(string $rev, ?array $paths): ?array
    {
        try {
            $out = $this->quietly(fn (): string => $this->git($this->commands()->submodulePathsAt($rev)));
        } catch (GitException) {
            return null;
        }
        $declared = [];
        foreach (explode("\0", $out) as $entry) {
            $newline = strpos($entry, "\n");
            if ($newline !== false) {
                $declared[] = substr($entry, $newline + 1);
            }
        }

        return array_values(array_unique($paths === null ? $declared : array_intersect($declared, $paths)));
    }

    /**
     * The submodules of $paths with files checked out, or null when git could not tell. An
     * initialised but empty submodule lists nothing, an uninitialised one only its own path.
     *
     * @param  list<string>  $paths
     * @return ?list<string>
     */
    private function checkedOutSubmodules(array $paths): ?array
    {
        if ($paths === []) {
            return [];
        }
        try {
            $files = explode("\0", $this->quietly(fn (): string => $this->git($this->commands()->filesWithSubmodules($paths))));
        } catch (GitException) {
            return null;
        }

        return array_values(array_filter($paths, static fn (string $path): bool => self::anyUnder($files, $path)));
    }

    /** @param list<string> $files */
    private static function anyUnder(array $files, string $path): bool
    {
        foreach ($files as $file) {
            if (str_starts_with($file, $path.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * `git: {submodules: [...]}`; null for every one. A malformed app config reads as
     * every one, and is reported by the preparation that follows.
     *
     * @return ?list<string>
     */
    private function wantedSubmodules(string $gitRepo): ?array
    {
        try {
            return $this->project->appConfig($gitRepo)?->gitSubmodules();
        } catch (ManifestException) {
            return null;
        }
    }

    protected function user(): ModelsUser
    {
        return $this->project->userModel();
    }

    protected function system(): EngineSystem
    {
        return $this->project->system();
    }

    protected function homeDirPath(): string
    {
        return $this->project->homeDirPath();
    }

    public function accountHomePath(): string
    {
        return $this->homeDirPath();
    }

    /** A fresh `git init` stays empty here until a pull: this class never synced it on connect. */
    protected function fetchAndSyncFreshInit(string $branch, ?string $token): ?string
    {
        return null;
    }

    protected function runCommand(array $cmd, int $timeout): string
    {
        return $this->shell()->execAsUser($cmd, [], $timeout);
    }

    protected function runQuietCommand(array $cmd, int $timeout): string
    {
        return $this->shell()->execAsUserQuiet($cmd, [], $timeout);
    }

    private function tree(): ProjectTree
    {
        return $this->tree ??= new ProjectTree($this->project);
    }

    private function shell(): ShellOperations
    {
        return $this->shell ??= new ShellOperations($this->project);
    }

    private function resolveRelative(string $home, string $trimmed): string
    {
        if (str_starts_with($trimmed, '/')) {
            throw new \InvalidArgumentException('Project-relative paths only.');
        }

        return $home.'/'.ltrim($trimmed, '/');
    }
}
