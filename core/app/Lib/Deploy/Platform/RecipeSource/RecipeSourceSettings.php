<?php

namespace App\Lib\Deploy\Platform\RecipeSource;

use App\Support\EngineSetting;
use App\Support\EnvFile;

/**
 * Where this engine downloads its app recipes from, for `pae configure recipes` and the API alike: on or off, the Git
 * repository and its branch. Each is an {@see EngineSetting} over RECIPES_DOWNLOAD, RECIPES_SOURCE and RECIPES_BRANCH.
 */
class RecipeSourceSettings
{
    public const DEFAULT_SOURCE = 'https://github.com/panelalpha/panelalpha-engine-recipes';

    public const DEFAULT_BRANCH = 'master';

    public function __construct(private readonly ?EnvFile $env = null) {}

    public static function downloadSetting(): EngineSetting
    {
        return new EngineSetting('RECIPES_DOWNLOAD', 'deploy.recipes.download');
    }

    public static function sourceSetting(): EngineSetting
    {
        return new EngineSetting('RECIPES_SOURCE', 'deploy.recipes.source');
    }

    public static function branchSetting(): EngineSetting
    {
        return new EngineSetting('RECIPES_BRANCH', 'deploy.recipes.branch');
    }

    public function enabled(): bool
    {
        $value = self::downloadSetting()->value();

        return $value === null || $value === '' || filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function source(): string
    {
        $value = trim((string) self::sourceSetting()->value());

        return $value === '' ? self::DEFAULT_SOURCE : $value;
    }

    public function branch(): string
    {
        $value = trim((string) self::branchSetting()->value());

        return $value === '' ? self::DEFAULT_BRANCH : $value;
    }

    /** An https or http URL, as the download goes over git's smart HTTP and nothing else. */
    public static function validSource(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)
            && ($parts['host'] ?? '') !== ''
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ! preg_match('/\s/', $url);
    }

    /** A branch name git accepts and no command line can mistake for an option. */
    public static function validBranch(string $branch): bool
    {
        return preg_match('#^[A-Za-z0-9_][A-Za-z0-9._/-]{0,199}$#', $branch) === 1
            && ! str_contains($branch, '..')
            && ! str_contains($branch, '//')
            && ! str_ends_with($branch, '/')
            && ! str_ends_with($branch, '.lock')
            && ! str_ends_with($branch, '.');
    }

    /**
     * Applies each given field; one left out stays, null puts it back to `.env-core` or the default. Turning the
     * download off takes the downloaded recipes out of use at once; turning it on makes the next scheduled run check.
     *
     * @param  array{download?: ?bool, source?: ?string, branch?: ?string}  $changes
     */
    public function set(array $changes, ?RecipeStore $store = null): void
    {
        $before = [$this->enabled(), $this->source(), $this->branch()];
        if (array_key_exists('download', $changes)) {
            $download = $changes['download'];
            self::downloadSetting()->set($download === null ? null : ($download ? 'true' : 'false'));
        }
        if (array_key_exists('source', $changes)) {
            self::sourceSetting()->set($changes['source']);
        }
        if (array_key_exists('branch', $changes)) {
            self::branchSetting()->set($changes['branch']);
        }

        if ($before === [$this->enabled(), $this->source(), $this->branch()]) {
            return;
        }
        $store ??= RecipeStore::fromConfig();
        if (! $this->enabled()) {
            $store->deactivate();
        }
        $store->markDue();
    }

    /**
     * @return array{
     *     download: array{value: bool, source: string},
     *     source: array{value: string, source: string},
     *     branch: array{value: string, source: string}
     * }
     */
    public function toArray(): array
    {
        return [
            'download' => ['value' => $this->enabled(), 'source' => self::downloadSetting()->source($this->env)],
            'source' => ['value' => $this->source(), 'source' => self::sourceSetting()->source($this->env)],
            'branch' => ['value' => $this->branch(), 'source' => self::branchSetting()->source($this->env)],
        ];
    }
}
