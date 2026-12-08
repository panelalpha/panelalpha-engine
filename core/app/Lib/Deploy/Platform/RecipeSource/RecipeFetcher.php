<?php

namespace App\Lib\Deploy\Platform\RecipeSource;

/** Reads the recipes repository: which commit a branch is at, and that commit's files. */
interface RecipeFetcher
{
    /**
     * The commit $branch points at.
     *
     * @throws RecipeFetchFailed
     */
    public function head(string $url, string $branch): string;

    /**
     * The files of $branch's newest commit, written into the empty directory $target, without the repository's own
     * metadata; the commit they are from is returned, which may be newer than a head read a moment before.
     *
     * @throws RecipeFetchFailed
     */
    public function fetch(string $url, string $branch, string $target): string;
}
