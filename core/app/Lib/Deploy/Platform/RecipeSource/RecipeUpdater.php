<?php

namespace App\Lib\Deploy\Platform\RecipeSource;

use App\Lib\Deploy\Platform\SourceRecipes;
use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Brings the downloaded recipes up to date with the recipes repository: reads the branch head, downloads that commit
 * when no set of it is here yet, checks it and switches to it. Anything that goes wrong leaves the set in use as it is,
 * and a deploy never waits for or fails on this. The installer, the engine update and the daily job all run it through
 * `recipes:update`.
 */
final class RecipeUpdater
{
    public const UPDATED = 'updated';

    public const UNCHANGED = 'unchanged';

    public const FAILED = 'failed';

    public const DISABLED = 'disabled';

    public const BUSY = 'busy';

    public const NOT_DUE = 'not_due';

    /** A daily job ticking hourly checks again after a day, give or take the half hour a tick may slip. */
    private const INTERVAL = 86400 - 1800;

    private readonly Closure $now;

    public function __construct(
        private readonly RecipeStore $store,
        private readonly RecipeFetcher $fetcher,
        private readonly RecipeSourceSettings $settings,
        private readonly RecipeSetCheck $check = new RecipeSetCheck,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): int => time();
    }

    public static function fromConfig(): self
    {
        return new self(RecipeStore::fromConfig(), GitRecipeFetcher::fromConfig(), new RecipeSourceSettings);
    }

    public function store(): RecipeStore
    {
        return $this->store;
    }

    /**
     * @param  bool  $onlyIfDue  skip when the last check was less than a day ago
     * @return array{result: string, message: string, commit: ?string}
     */
    public function run(bool $onlyIfDue = false): array
    {
        if (! $this->settings->enabled()) {
            $this->store->deactivate();

            return $this->record(self::DISABLED, 'Downloading recipes is turned off; the recipes the engine ships are used.');
        }
        if ($onlyIfDue && ! $this->due()) {
            return ['result' => self::NOT_DUE, 'message' => 'Checked less than a day ago.', 'commit' => $this->store->activeCommit()];
        }

        $lock = $this->store->lock();
        if ($lock === null) {
            return ['result' => self::BUSY, 'message' => 'Another update is running.', 'commit' => $this->store->activeCommit()];
        }
        try {
            return $this->update();
        } finally {
            $this->store->unlock($lock);
        }
    }

    public function due(): bool
    {
        $attempted = $this->store->state()['attempted_at'] ?? null;

        return ! is_int($attempted) || ($this->now)() - $attempted >= self::INTERVAL;
    }

    /** @return array{result: string, message: string, commit: ?string} */
    private function update(): array
    {
        $url = $this->settings->source();
        $branch = $this->settings->branch();
        try {
            if (! RecipeSourceSettings::validSource($url) || ! RecipeSourceSettings::validBranch($branch)) {
                throw new RecipeFetchFailed("The recipe source {$url} (branch {$branch}) is not an http(s) Git URL and branch name.");
            }
            $head = $this->fetcher->head($url, $branch);
            if ($this->store->hasSet($head)) {
                return $this->reuse($head, $url, $branch);
            }

            return $this->download($url, $branch);
        } catch (RecipeFetchFailed|UnusableRecipeSet|\RuntimeException $e) {
            Log::warning('Recipe update failed; the recipes in use stay: '.$e->getMessage());

            return $this->record(self::FAILED, $e->getMessage());
        }
    }

    /** @return array{result: string, message: string, commit: ?string} */
    private function reuse(string $commit, string $url, string $branch): array
    {
        $state = $this->store->state();
        $same = $this->store->activeCommit() === $commit;
        $this->store->activate($commit);
        $this->store->prune();
        $known = ($state['commit'] ?? null) === $commit;
        $recipes = $known && is_int($state['recipes'] ?? null)
            ? $state['recipes']
            : count(SourceRecipes::directories($this->store->setDirectory($commit)));

        return $this->record(
            $same ? self::UNCHANGED : self::UPDATED,
            $same ? 'Up to date.' : 'Switched back to the recipes of this commit, downloaded before.',
            [
                'commit' => $commit, 'url' => $url, 'branch' => $branch, 'recipes' => $recipes,
                'left_out' => $known && is_array($state['left_out'] ?? null) ? $state['left_out'] : [],
            ]
        );
    }

    /** @return array{result: string, message: string, commit: ?string} */
    private function download(string $url, string $branch): array
    {
        $staging = $this->store->newStaging();
        try {
            $commit = $this->fetcher->fetch($url, $branch, $staging);
            $checked = $this->check->check($staging, $this->store->activeDirectory());
            $this->store->install($staging, $commit);
        } catch (\Throwable $e) {
            RecipeStore::removeTree($staging);
            throw $e;
        }
        $this->store->prune();

        $message = $checked['left_out'] === []
            ? "{$checked['recipes']} recipes."
            : sprintf('%d recipes; %d could not be read and were left out.', $checked['recipes'], count($checked['left_out']));

        return $this->record(self::UPDATED, $message, [
            'commit' => $commit,
            'url' => $url,
            'branch' => $branch,
            'recipes' => $checked['recipes'],
            'left_out' => $checked['left_out'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $set  what describes the set now in use, when it changed
     * @return array{result: string, message: string, commit: ?string}
     */
    private function record(string $result, string $message, array $set = []): array
    {
        $now = ($this->now)();
        $this->store->writeState([...$set, 'result' => $result, 'message' => $message, 'checked_at' => $now, 'attempted_at' => $now]);

        return ['result' => $result, 'message' => $message, 'commit' => $this->store->activeCommit()];
    }

    /**
     * What system/info and `recipes:status` report: the configured source, the set in use and the last check.
     *
     * @return array{
     *     download: bool, url: string, branch: string, commit: ?string, checked_at: ?string, result: ?string,
     *     message: ?string, downloaded: int, left_out: int, local: int, bundled: int
     * }
     */
    public function status(): array
    {
        $state = $this->store->state();
        $active = $this->settings->enabled() ? $this->store->activeCommit() : null;
        $inUse = $active !== null && ($state['commit'] ?? null) === $active;
        $checked = $state['checked_at'] ?? null;
        $local = $this->store->localDirectory();

        return [
            'download' => $this->settings->enabled(),
            'url' => $this->settings->source(),
            'branch' => $this->settings->branch(),
            'commit' => $active,
            'checked_at' => is_int($checked) ? gmdate('Y-m-d\TH:i:s\Z', $checked) : null,
            'result' => is_string($state['result'] ?? null) ? $state['result'] : null,
            'message' => is_string($state['message'] ?? null) ? $state['message'] : null,
            'downloaded' => $inUse && is_int($state['recipes'] ?? null) ? $state['recipes'] : 0,
            'left_out' => $inUse && is_array($state['left_out'] ?? null) ? count($state['left_out']) : 0,
            'local' => is_dir($local) ? count(SourceRecipes::directories($local)) : 0,
            'bundled' => count(SourceRecipes::directories(SourceRecipes::defaultDirectory())),
        ];
    }
}
