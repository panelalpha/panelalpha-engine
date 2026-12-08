<?php

namespace Tests\Integration\Deploy\Platform\RecipeSource;

use App\Lib\Deploy\Platform\RecipeSource\RecipeFetcher;
use App\Lib\Deploy\Platform\RecipeSource\RecipeFetchFailed;

/** The recipes repository without the network: a branch head and the tree each commit holds. */
final class FakeRecipeFetcher implements RecipeFetcher
{
    public string $head = '';

    /** @var array<string, array<string, string>> commit => path => contents; a value `->target` is a link */
    public array $trees = [];

    public ?string $failure = null;

    public int $heads = 0;

    public int $fetches = 0;

    public function head(string $url, string $branch): string
    {
        $this->heads++;
        if ($this->failure !== null) {
            throw new RecipeFetchFailed($this->failure);
        }

        return $this->head;
    }

    public function fetch(string $url, string $branch, string $target): string
    {
        $this->fetches++;
        foreach ($this->trees[$this->head] ?? [] as $path => $contents) {
            $file = $target.'/'.$path;
            if (! is_dir(dirname($file))) {
                mkdir(dirname($file), 0755, true);
            }
            if (str_starts_with($contents, '->')) {
                symlink(substr($contents, 2), $file);
            } else {
                file_put_contents($file, $contents);
            }
        }

        return $this->head;
    }

    /** @param  array<string, string>  $tree */
    public function publish(string $commit, array $tree): void
    {
        $this->head = $commit;
        $this->trees[$commit] = $tree;
    }
}
